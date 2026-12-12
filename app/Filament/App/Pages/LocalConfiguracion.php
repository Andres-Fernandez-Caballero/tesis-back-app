<?php

namespace App\Filament\App\Pages;

use App\Enums\Role;
use App\Filament\App\Concerns\RequiresActiveSubscription;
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

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Mi Local';

    protected static ?string $title = 'Configuración del Local';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.app.pages.local-configuracion';

    public ?array $data = [];

    public ?array $passwordData = [];

    /** Coordenadas de la dirección elegida en el buscador de Google (las setea el JS). */
    public ?float $latitudElegida = null;

    public ?float $longitudElegida = null;

    /** Barrio de la dirección elegida en el buscador (lo setea el JS). */
    public ?string $barrioElegido = null;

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

                        // El barrio no se edita a mano: lo completa la dirección elegida.
                        Forms\Components\Select::make('localidad')
                            ->label('Barrio (CABA)')
                            ->helperText('Se completa solo con la dirección.')
                            ->disabled()
                            ->dehydrated(false)
                            ->options($this->localidades()),

                        Forms\Components\TextInput::make('email')
                            ->label('Correo electrónico de contacto')
                            ->email()
                            ->required()
                            ->maxLength(255),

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
                    ->description('Se mueve sola cuando elegís una dirección. Guardá para que la vean los clientes.')
                    ->schema([
                        Forms\Components\Placeholder::make('mapa')
                            ->label('')
                            ->content(function () {
                                $local = auth()->user()?->local;

                                // Recién elegida en el buscador: se muestra ya, antes de guardar.
                                if ($this->latitudElegida !== null && $this->longitudElegida !== null) {
                                    $lat = $this->latitudElegida;
                                    $lng = $this->longitudElegida;
                                } else {
                                    $lat = $local?->latitude;
                                    $lng = $local?->longitude;
                                }

                                if (! $lat || ! $lng) {
                                    return 'Todavía no pudimos ubicar tu local en el mapa. Revisá que la dirección tenga calle y altura, y el barrio.';
                                }

                                $q = urlencode($lat.','.$lng);

                                return new \Illuminate\Support\HtmlString(
                                    '<iframe title="Ubicación del local" src="https://www.google.com/maps?q='.$q.'&z=16&output=embed" '
                                    .'style="width:100%;height:260px;border:0;border-radius:12px" loading="lazy"></iframe>'
                                    .'<p style="margin-top:.5rem;font-size:.85rem;color:#6b7280">Así ven los clientes tu local en el mapa de la app. Si el punto no coincide, revisá la dirección.</p>'
                                );
                            }),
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

        $state = $this->form->getState();
        $local->fill($state);

        // Si cambió la dirección o el barrio, se vuelve a ubicar en el mapa. Si Google no la
        // encuentra, se borran las coordenadas viejas (eran de otra dirección).
        $ubicado = true;
        if ($local->isDirty('direccion') || ! $local->latitude) {
            // Si la eligió en el buscador, se usan las coordenadas y el barrio de la
            // sugerencia (solo si caen en CABA); si no, se geocodifica la dirección.
            $elegida = $this->latitudElegida !== null && $this->longitudElegida !== null
                && \App\Services\Geo\CabaBounds::contains($this->latitudElegida, $this->longitudElegida);

            $coords = $elegida
                ? ['lat' => $this->latitudElegida, 'lng' => $this->longitudElegida, 'barrio' => \App\Support\BarriosCaba::match($this->barrioElegido)]
                : app(\App\Services\Geo\GoogleGeocoder::class)->geocode($local->direccion, null); // sin el barrio viejo: puede no corresponder

            $local->latitude = $coords['lat'] ?? null;
            $local->longitude = $coords['lng'] ?? null;
            $local->localidad = $coords['barrio'] ?? $local->localidad;
            $ubicado = $coords !== null;
        }

        $local->save();
        $this->latitudElegida = $this->longitudElegida = null;
        $this->barrioElegido = null;
        $this->data['localidad'] = $local->localidad;

        if (! $ubicado) {
            Notification::make()->warning()
                ->title('Guardado, pero no pudimos ubicar la dirección en el mapa')
                ->body('Revisá que tenga calle y altura (por ejemplo: Av. Corrientes 1234) y el barrio correcto.')
                ->send();

            return;
        }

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
