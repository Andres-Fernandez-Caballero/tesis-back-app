<?php

namespace App\Filament\Admin\Resources;

use App\Enums\LocalRegistrationStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\LocalRegistrationResource\Pages;
use App\Mail\LocalRegistrationApproved;
use App\Mail\LocalRegistrationRejected;
use App\Models\Local;
use App\Models\LocalRegistration;
use App\Models\User;
use App\Models\Users\UserData;
use App\Services\SlackAccountNotifier;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as SpatieRole;

class LocalRegistrationResource extends Resource
{
    protected static ?string $model = LocalRegistration::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Solicitudes';

    protected static ?string $navigationGroup = 'Locales';

    protected static ?string $pluralModelLabel = 'Solicitudes de Alta';

    protected static ?string $modelLabel = 'Solicitud';

    protected static ?int $navigationSort = 1;

    /**
     * Mostrar badge con la cantidad de solicitudes pendientes en el menú.
     */
    public static function getNavigationBadge(): ?string
    {
        return (string) static::getModel()::where('status', LocalRegistrationStatus::PENDING)->count() ?: null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * CU015 5B: true si ya hay un local con el CUIT o el email de la solicitud
     * (locals.cuit y locals.email tienen índice único).
     */
    public static function hasConflictingLocal(LocalRegistration $record): bool
    {
        return Local::query()
            ->where('cuit', $record->cuit)
            ->orWhere('email', $record->email)
            ->exists();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Estado de la solicitud')
                    ->schema([
                        Infolists\Components\TextEntry::make('status')
                            ->label('Estado')
                            ->badge(),
                        // CU016 5A/7A
                        Infolists\Components\TextEntry::make('rejection_reason')
                            ->label('Motivo del rechazo')
                            ->visible(fn (LocalRegistration $record) => filled($record->rejection_reason))
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Datos del dueño')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('nombre')
                            ->label('Nombre')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('apellido')
                            ->label('Apellido')
                            ->placeholder('—'),
                    ]),

                Infolists\Components\Section::make('Datos del local')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('nombre_local')
                            ->label('Nombre del local'),
                        Infolists\Components\TextEntry::make('cuit')
                            ->label('CUIT')
                            ->copyable(),
                        Infolists\Components\TextEntry::make('direccion')
                            ->label('Dirección')
                            ->columnSpanFull(),
                        Infolists\Components\TextEntry::make('localidad')
                            ->label('Localidad (CABA)')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('instagram')
                            ->label('Instagram')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('latitude')
                            ->label('Latitud')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('longitude')
                            ->label('Longitud')
                            ->placeholder('—'),
                    ]),

                Infolists\Components\Section::make('Datos de contacto')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('email')
                            ->label('Correo electrónico')
                            ->copyable(),
                        Infolists\Components\TextEntry::make('telefono')
                            ->label('Teléfono'),
                    ]),

                Infolists\Components\Section::make('Descripción')
                    ->schema([
                        Infolists\Components\TextEntry::make('descripcion')
                            ->label('Descripción')
                            ->placeholder('Sin descripción')
                            ->columnSpanFull(),
                    ]),

                Infolists\Components\Section::make('Metadatos')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('created_at')
                            ->label('Fecha de registro')
                            ->dateTime('d/m/Y H:i'),
                        Infolists\Components\TextEntry::make('updated_at')
                            ->label('Última actualización')
                            ->dateTime('d/m/Y H:i'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('nombre_local')
                    ->label('Local')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('nombre')
                    ->label('Responsable')
                    ->formatStateUsing(fn ($record) => trim(($record->nombre ?? '') . ' ' . ($record->apellido ?? '')))
                    ->searchable(['nombre', 'apellido']),

                Tables\Columns\TextColumn::make('email')
                    ->label('Correo')
                    ->searchable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('telefono')
                    ->label('Teléfono'),

                Tables\Columns\TextColumn::make('localidad')
                    ->label('Localidad')
                    ->placeholder('—')
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->sortable(),

                // CU016 5A/7A: motivo del rechazo (vacío en las no rechazadas).
                Tables\Columns\TextColumn::make('rejection_reason')
                    ->label('Motivo del rechazo')
                    ->placeholder('—')
                    ->limit(60)
                    ->tooltip(fn (LocalRegistration $record) => $record->rejection_reason)
                    ->wrap()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado')
                    ->options(LocalRegistrationStatus::class)
                    ->default(LocalRegistrationStatus::PENDING->value),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Ver'),

                Tables\Actions\Action::make('aprobar')
                    ->label('Aprobar')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Aprobar solicitud')
                    ->modalDescription('¿Estás seguro de que querés aprobar este local? Se creará el registro y se notificará al responsable por email.')
                    ->modalSubmitActionLabel('Sí, aprobar')
                    ->visible(fn (LocalRegistration $record) => $record->status === LocalRegistrationStatus::PENDING)
                    ->action(function (LocalRegistration $record): void {
                        // 0. CU015 5B: locals.cuit y locals.email son únicos; si ya hay un local con esos datos no se aprueba.
                        if (self::hasConflictingLocal($record)) {
                            Notification::make()
                                ->title('No se puede aprobar: ya existe un local con el mismo CUIT o email.')
                                ->danger()
                                ->send();

                            return;
                        }

                        // 1. Generar contraseña aleatoria
                        $password = Str::password(12, symbols: false);

                        // 2. Crear usuario dueño del local (o reutilizar si ya existe)
                        $owner = User::where('email', $record->email)->first();

                        if ($owner) {
                            $owner->forceFill([
                                'password'             => Hash::make($password),
                                'must_change_password' => true,
                            ])->save();
                        } else {
                            $owner = User::create([
                                'name'                 => $record->nombre ?? $record->nombre_local,
                                'last_name'            => $record->apellido,
                                'email'                => $record->email,
                                'password'             => Hash::make($password),
                                'must_change_password' => true,
                            ]);
                        }

                        // Crear UserData si no existe
                        UserData::firstOrCreate(['user_id' => $owner->id]);

                        // 3. Asignar rol spa_owner (crear el rol si no existe aún)
                        SpatieRole::firstOrCreate(['name' => Role::SPA_OWNER->value, 'guard_name' => 'web']);
                        $owner->assignRole(Role::SPA_OWNER->value);

                        // 4. Crear el local y linkearlo al usuario
                        $local = Local::create([
                            'nombre_local'          => $record->nombre_local,
                            'direccion'             => $record->direccion,
                            'cuit'                  => $record->cuit,
                            'telefono'              => $record->telefono,
                            'email'                 => $record->email,
                            'descripcion'           => $record->descripcion,
                            'localidad'             => $record->localidad,
                            'latitude'              => $record->latitude,
                            'longitude'             => $record->longitude,
                            'instagram'             => $record->instagram,
                            'status'                => 'active',
                            'local_registration_id' => $record->id,
                            'user_id'               => $owner->id,
                        ]);

                        // 5. Geocodificar si no vienen coordenadas en la solicitud
                        if (! $local->latitude || ! $local->longitude) {
                            self::geocodeLocal($local, $record->direccion, $record->localidad);
                        }

                        // 6. Crear especialidades predefinidas para el local
                        $local->seedDefaultEspecialidades();

                        // 6. Actualizar estado de la solicitud
                        $record->update(['status' => LocalRegistrationStatus::APPROVED]);

                        // 7. Enviar email con credenciales
                        try {
                            Mail::to($record->email)->send(new LocalRegistrationApproved($record, $password));
                        } catch (\Exception) {
                            // El mail falla silenciosamente para no bloquear la acción
                        }

                        app(SlackAccountNotifier::class)->notifyNewAccount('local', $record->email);

                        Notification::make()
                            ->title('Local aprobado y credenciales enviadas')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('rechazar')
                    ->label('Rechazar')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Rechazar solicitud')
                    ->modalDescription('¿Estás seguro de que querés rechazar esta solicitud? Se notificará al responsable por email.')
                    ->modalSubmitActionLabel('Sí, rechazar')
                    // CU016 5A/7A: el motivo es obligatorio y se le envía al responsable por mail.
                    ->form([
                        \Filament\Forms\Components\Textarea::make('rejection_reason')
                            ->label('Motivo del rechazo')
                            ->helperText('Se incluirá en el email que recibe el responsable.')
                            ->required()
                            ->minLength(10)
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->visible(fn (LocalRegistration $record) => $record->status === LocalRegistrationStatus::PENDING)
                    ->action(function (LocalRegistration $record, array $data): void {
                        $record->update([
                            'status' => LocalRegistrationStatus::REJECTED,
                            'rejection_reason' => trim($data['rejection_reason']),
                        ]);

                        try {
                            Mail::to($record->email)->send(new LocalRegistrationRejected($record));
                        } catch (\Exception) {
                            // silencioso
                        }

                        Notification::make()
                            ->title('Solicitud rechazada')
                            ->warning()
                            ->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('aprobar_lote')
                        ->label('Aprobar seleccionados')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Aprobar solicitudes en cadena')
                        ->modalDescription('Se aprobarán todas las solicitudes pendientes seleccionadas, se crearán los locales y se notificará a cada responsable por email. Las solicitudes que no estén en estado pendiente serán ignoradas.')
                        ->modalSubmitActionLabel('Sí, aprobar todas')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records): void {
                            $aprobados  = 0;
                            $omitidos   = 0;
                            $conflictos = 0;
                            $mailFails  = 0;

                            foreach ($records as $record) {
                                if ($record->status !== LocalRegistrationStatus::PENDING) {
                                    $omitidos++;
                                    continue;
                                }

                                // CU015 5B: no aprobar si ya existe un local con el mismo CUIT o email (índices únicos).
                                if (self::hasConflictingLocal($record)) {
                                    $conflictos++;
                                    continue;
                                }

                                $password = Str::password(12, symbols: false);

                                $owner = User::where('email', $record->email)->first();

                                if ($owner) {
                                    $owner->forceFill([
                                        'password'             => Hash::make($password),
                                        'must_change_password' => true,
                                    ])->save();
                                } else {
                                    $owner = User::create([
                                        'name'                 => $record->nombre ?? $record->nombre_local,
                                        'last_name'            => $record->apellido,
                                        'email'                => $record->email,
                                        'password'             => Hash::make($password),
                                        'must_change_password' => true,
                                    ]);
                                }

                                UserData::firstOrCreate(['user_id' => $owner->id]);

                                SpatieRole::firstOrCreate(['name' => Role::SPA_OWNER->value, 'guard_name' => 'web']);
                                $owner->assignRole(Role::SPA_OWNER->value);

                                $local = Local::create([
                                    'nombre_local'          => $record->nombre_local,
                                    'direccion'             => $record->direccion,
                                    'cuit'                  => $record->cuit,
                                    'telefono'              => $record->telefono,
                                    'email'                 => $record->email,
                                    'descripcion'           => $record->descripcion,
                                    'localidad'             => $record->localidad,
                                    'latitude'              => $record->latitude,
                                    'longitude'             => $record->longitude,
                                    'instagram'             => $record->instagram,
                                    'status'                => 'active',
                                    'local_registration_id' => $record->id,
                                    'user_id'               => $owner->id,
                                ]);

                                if (! $local->latitude || ! $local->longitude) {
                                    self::geocodeLocal($local, $record->direccion, $record->localidad);
                                }

                                $local->seedDefaultEspecialidades();

                                $record->update(['status' => LocalRegistrationStatus::APPROVED]);

                                try {
                                    Mail::to($record->email)->send(new LocalRegistrationApproved($record, $password));
                                } catch (\Exception) {
                                    $mailFails++;
                                }

                                app(SlackAccountNotifier::class)->notifyNewAccount('local', $record->email);

                                $aprobados++;
                            }

                            $msg = "Se aprobaron {$aprobados} solicitud(es).";
                            if ($omitidos)  $msg .= " {$omitidos} ignorada(s) por no estar pendientes.";
                            if ($conflictos) $msg .= " {$conflictos} no se aprobaron porque ya existe un local con el mismo CUIT o email.";
                            if ($mailFails) $msg .= " {$mailFails} email(s) no pudieron enviarse.";

                            Notification::make()
                                ->title($msg)
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\BulkAction::make('rechazar_lote')
                        ->label('Rechazar seleccionados')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Rechazar solicitudes en cadena')
                        ->modalDescription('Se rechazarán todas las solicitudes pendientes seleccionadas y se notificará a cada responsable por email. Las solicitudes que no estén en estado pendiente serán ignoradas.')
                        ->modalSubmitActionLabel('Sí, rechazar todas')
                        // CU016 5A/7A: el motivo es obligatorio y se le envía al responsable por mail.
                        ->form([
                            \Filament\Forms\Components\Textarea::make('rejection_reason')
                                ->label('Motivo del rechazo')
                                ->helperText('Se usará el mismo motivo para todas las solicitudes seleccionadas y se incluirá en cada email.')
                                ->required()
                                ->minLength(10)
                                ->maxLength(500)
                                ->rows(3),
                        ])
                        ->deselectRecordsAfterCompletion()
                        ->action(function (\Illuminate\Database\Eloquent\Collection $records, array $data): void {
                            $rechazados = 0;
                            $omitidos   = 0;
                            $mailFails  = 0;

                            foreach ($records as $record) {
                                if ($record->status !== LocalRegistrationStatus::PENDING) {
                                    $omitidos++;
                                    continue;
                                }

                                $record->update([
                                    'status' => LocalRegistrationStatus::REJECTED,
                                    'rejection_reason' => trim($data['rejection_reason']),
                                ]);

                                try {
                                    Mail::to($record->email)->send(new LocalRegistrationRejected($record));
                                } catch (\Exception) {
                                    $mailFails++;
                                }

                                $rechazados++;
                            }

                            $msg = "Se rechazaron {$rechazados} solicitud(es).";
                            if ($omitidos)  $msg .= " {$omitidos} ignorada(s) por no estar pendientes.";
                            if ($mailFails) $msg .= " {$mailFails} email(s) no pudieron enviarse.";

                            Notification::make()
                                ->title($msg)
                                ->warning()
                                ->send();
                        }),

                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLocalRegistrations::route('/'),
            'view'  => Pages\ViewLocalRegistration::route('/{record}'),
        ];
    }

    // ─── Geocodificación ────────────────────────────────────────────────────────

    /**
     * Intenta obtener lat/lng desde la dirección usando Google Geocoding API.
     * Falla silenciosamente — el local queda sin coordenadas si la API no responde.
     */
    private static function geocodeLocal(Local $local, ?string $direccion, ?string $localidad): void
    {
        $key = config('services.google.maps_api_key');

        if (! $key || ! $direccion) {
            return;
        }

        $address = implode(', ', array_filter([
            $direccion,
            $localidad,
            'Buenos Aires',
            'Argentina',
        ]));

        try {
            $response = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => $address,
                'key'     => $key,
            ]);

            $data = $response->json();

            if (($data['status'] ?? '') === 'OK' && ! empty($data['results'])) {
                $loc = $data['results'][0]['geometry']['location'];
                $local->update([
                    'latitude'  => $loc['lat'],
                    'longitude' => $loc['lng'],
                ]);
            }
        } catch (\Exception) {
            // Falla silenciosamente; el admin puede cargar las coords manualmente
        }
    }
}
