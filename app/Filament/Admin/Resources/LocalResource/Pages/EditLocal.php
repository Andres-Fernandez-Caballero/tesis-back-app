<?php

namespace App\Filament\Admin\Resources\LocalResource\Pages;

use App\Filament\Admin\Resources\LocalResource;
use App\Filament\Concerns\UbicaDireccionDelLocal;
use App\Models\Local;
use App\Support\BarriosCaba;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\Rule;

/**
 * CU015/CU013 (cambio del 17/12/2026): solo el administrador cambia la dirección,
 * el piso y el correo de contacto de un local. El local lo pide a soporte.
 * El correo con el que el local inicia sesión (users.email) no se toca.
 */
class EditLocal extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithRecord;
    use UbicaDireccionDelLocal;

    protected static string $resource = LocalResource::class;

    protected static string $view = 'filament.admin.pages.edit-local';

    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->form->fill($this->record->only(['direccion', 'piso', 'email', 'localidad']));
    }

    public function getTitle(): string
    {
        return 'Editar '.$this->record->nombre_local;
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Datos que solo puede cambiar el administrador')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('direccion')
                            ->label('Dirección')
                            ->placeholder('Empezá a escribir: Av. Corrientes 1234')
                            ->helperText('Elegí la dirección de la lista: el barrio y el mapa se completan solos.')
                            ->autocomplete('off')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('piso')
                            ->label('Piso / Depto. (opcional)')
                            ->placeholder('Ej: 3° B')
                            ->maxLength(30),

                        Forms\Components\Select::make('localidad')
                            ->label('Barrio (CABA)')
                            ->helperText('Se completa solo con la dirección.')
                            ->disabled()
                            ->dehydrated(false)
                            ->options(array_combine(BarriosCaba::all(), BarriosCaba::all())),

                        Forms\Components\TextInput::make('email')
                            ->label('Correo electrónico de contacto')
                            ->helperText('No cambia el correo con el que el local inicia sesión.')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->rules(fn () => [Rule::unique('locals', 'email')->ignore($this->record->getKey())])
                            ->validationMessages(['unique' => 'Ya hay otro local con este correo electrónico.'])
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Ubicación en el mapa')
                    ->schema([
                        Forms\Components\Placeholder::make('mapa')
                            ->label('')
                            ->content(fn () => $this->mapaDelLocal($this->record)),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        /** @var Local $local */
        $local = $this->record;

        $state = $this->form->getState();
        $local->fill([
            'direccion' => $state['direccion'],
            'piso' => filled($state['piso'] ?? null) ? $state['piso'] : null,
            'email' => $state['email'],
        ]);

        $ubicado = $this->ubicarDireccion($local);
        $local->save();
        $this->data['localidad'] = $local->localidad;

        if (! $ubicado) {
            Notification::make()->warning()
                ->title('Guardado, pero no pudimos ubicar la dirección en el mapa')
                ->body('Revisá que tenga calle y altura (por ejemplo: Av. Corrientes 1234).')
                ->send();

            return;
        }

        Notification::make()->success()->title('Cambios guardados correctamente')->send();
    }
}
