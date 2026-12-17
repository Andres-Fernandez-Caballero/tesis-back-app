<?php

namespace App\Filament\App\Pages;

use App\Enums\Role;
use App\Filament\App\Concerns\RequiresActiveSubscription;
use App\Filament\Concerns\UbicaDireccionDelLocal;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Hash;

class LocalConfiguracion extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresActiveSubscription;
    use UbicaDireccionDelLocal;

    /** Cambio del 17/12/2026: dirección y piso solo los modifica el admin. El correo no lo modifica nadie. */
    public const AVISO_SOPORTE = 'Para modificar la dirección o el piso, contactate con soporte@bodyfix.com.';

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Mi Local';

    protected static ?string $title = 'Configuración del Local';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.app.pages.local-configuracion';

    public ?array $data = [];

    public ?array $passwordData = [];

    public static function canAccess(): bool
    {
        return (auth()->user()?->hasRole(Role::SPA_OWNER) ?? false) && static::subscriptionIsActive();
    }

    protected function getForms(): array
    {
        return ['form', 'passwordForm'];
    }

    public function mount(): void
    {
        $local = auth()->user()?->local;

        $this->form->fill($local ? $local->only([
            'nombre_local',
            'direccion',
            'piso',
            'telefono',
            'email',
            'descripcion',
            'instagram',
            'localidad',
            'image',
            'slot_duration_minutes',
        ]) : []);

        $this->passwordForm->fill([]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Imagen del local')
                    ->description('Esta imagen se mostrará en la tarjeta del local dentro de la app.')
                    ->schema([
                        Forms\Components\FileUpload::make('image')
                            ->label('Imagen del local')
                            ->image()
                            // Editor para recortar y encuadrar: en la app se ve en la tarjeta del
                            // listado y en la portada del detalle, los dos apaisados (2:1)
                            ->imageEditor()
                            ->imageCropAspectRatio('2:1')
                            ->imageEditorAspectRatios(['2:1'])
                            ->imageResizeTargetWidth('1200')
                            ->imageResizeTargetHeight('600')
                            ->disk('public')
                            ->directory('locals/images')
                            ->maxSize(2048)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->imagePreviewHeight('200')
                            ->helperText('Formatos permitidos: JPG, PNG, WEBP. Tamaño máximo: 2 MB. Después de elegirla, tocá el lápiz para recortarla y encuadrarla.')
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Datos del local')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('nombre_local')
                            ->label('Nombre del local')
                            ->required()
                            ->maxLength(255),

                        Forms\Components\TextInput::make('telefono')
                            ->label('Teléfono')
                            ->tel()
                            ->maxLength(50),

                        // Cambio del 17/12/2026: dirección y piso los cambia solo el admin; el correo, nadie.
                        Forms\Components\Placeholder::make('aviso_soporte')
                            ->hiddenLabel()
                            ->content(self::AVISO_SOPORTE)
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('direccion')
                            ->label('Dirección')
                            ->disabled()
                            ->dehydrated(false)
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('piso')
                            ->label('Piso / Depto.')
                            ->disabled()
                            ->dehydrated(false),

                        // El barrio no se edita a mano: lo completa la dirección elegida.
                        Forms\Components\Select::make('localidad')
                            ->label('Barrio (CABA)')
                            ->disabled()
                            ->dehydrated(false)
                            ->options($this->localidades()),

                        Forms\Components\TextInput::make('email')
                            ->label('Correo electrónico de contacto')
                            ->disabled()
                            ->dehydrated(false),

                        Forms\Components\TextInput::make('instagram')
                            ->label('Instagram')
                            ->prefix('@')
                            ->maxLength(100),

                        Forms\Components\Textarea::make('descripcion')
                            ->label('Descripción del local')
                            ->placeholder('Contá sobre tu local, servicios y propuesta...')
                            ->rows(5)
                            ->columnSpanFull(),
                    ]),

                // CU013/CU015: la ubicación se calcula sola desde la dirección y el barrio (sin coordenadas a mano).
                Forms\Components\Section::make('Ubicación en el mapa')
                    ->description('Así ven los clientes tu local en el mapa de la app.')
                    ->schema([
                        Forms\Components\Placeholder::make('mapa')
                            ->label('')
                            ->content(fn () => $this->mapaDelLocal(auth()->user()?->local)),
                    ]),

                Forms\Components\Section::make('Configuración de turnos')
                    ->description('Esta duración aplica a todos los masajistas del local.')
                    ->schema([
                        Forms\Components\Select::make('slot_duration_minutes')
                            ->label('Duración de cada turno')
                            ->options([
                                30 => '30 minutos',
                                45 => '45 minutos',
                                60 => '60 minutos (1 hora)',
                                90 => '90 minutos (1h 30min)',
                                120 => '120 minutos (2 horas)',
                            ])
                            ->default(60)
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $local = auth()->user()?->local;

        if (! $local) {
            Notification::make()->danger()->title('No se encontró el local asociado')->send();

            return;
        }

        // Dirección, piso y correo no se guardan desde acá (campos bloqueados, sin dehydrate).
        $state = $this->form->getState();
        $local->fill(collect($state)->except(['direccion', 'piso', 'email', 'localidad'])->all());
        $local->save();

        Notification::make()->success()->title('Cambios guardados correctamente')->send();
    }

    public function passwordForm(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Cambiar contraseña')
                    ->description('Necesitás ingresar tu contraseña actual para poder establecer una nueva.')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('current_password')
                            ->label('Contraseña actual')
                            ->password()
                            ->revealable()
                            ->required()
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('password')
                            ->label('Nueva contraseña')
                            ->password()
                            ->revealable()
                            ->minLength(8)
                            ->required(),

                        Forms\Components\TextInput::make('password_confirmation')
                            ->label('Confirmar nueva contraseña')
                            ->password()
                            ->revealable()
                            ->same('password')
                            ->required(),
                    ]),
            ])
            ->statePath('passwordData');
    }

    public function savePassword(): void
    {
        $data = $this->passwordForm->getState();
        $user = auth()->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            Notification::make()
                ->danger()
                ->title('La contraseña actual es incorrecta')
                ->send();

            return;
        }

        $user->update(['password' => Hash::make($data['password'])]);

        $this->passwordForm->fill([]);

        Notification::make()->success()->title('Contraseña actualizada correctamente')->send();
    }

    private function localidades(): array
    {
        return \App\Support\BarriosCaba::options();
    }
}
