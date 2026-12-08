<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Filament\Admin\Resources\ReembolsoResource\Pages;
use App\Models\Payments\PaymentRefund;
use App\Services\Bookings\BookingCancellationService;
use App\Services\Bookings\RefundNotRetryableException;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * CU009: reembolsos de turnos cancelados. Si Mercado Pago rechazó el
 * reembolso automático, el admin lo reintenta desde acá.
 */
class ReembolsoResource extends Resource
{
    protected static ?string $model = PaymentRefund::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?string $navigationLabel = 'Reembolsos';

    protected static ?string $navigationGroup = 'Gestión';

    protected static ?string $modelLabel = 'Reembolso';

    protected static ?string $pluralModelLabel = 'Reembolsos';

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasRole(Role::ADMIN) ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** Badge rojo con la cantidad de reembolsos fallidos (pendientes de resolver). */
    public static function getNavigationBadge(): ?string
    {
        $fallidos = PaymentRefund::where('status', PaymentRefund::STATUS_FAILED)->count();

        return $fallidos > 0 ? (string) $fallidos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['payment.transaction.booking.user', 'payment.transaction.booking.local']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('payment.transaction.booking.id')
                    ->label('Turno')
                    ->formatStateUsing(fn ($state, PaymentRefund $record) => '#'.$state.' · '
                        .($record->payment?->transaction?->booking?->displayDate() ?? '')),
                Tables\Columns\TextColumn::make('payment.transaction.booking.user.email')
                    ->label('Cliente')
                    ->searchable(),
                Tables\Columns\TextColumn::make('payment.transaction.booking.local.nombre_local')
                    ->label('Local'),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Monto')
                    ->money('ARS')
                    ->description(fn (PaymentRefund $record) => "{$record->percentage}% del pago"),
                Tables\Columns\TextColumn::make('cancelled_by')
                    ->label('Canceló')
                    ->formatStateUsing(fn ($state) => $state?->label() ?? '—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        PaymentRefund::STATUS_SUCCEEDED => 'Emitido',
                        PaymentRefund::STATUS_FAILED => 'Fallido',
                        default => 'En curso',
                    })
                    ->color(fn (string $state) => match ($state) {
                        PaymentRefund::STATUS_SUCCEEDED => 'success',
                        PaymentRefund::STATUS_FAILED => 'danger',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('error')
                    ->label('Error de Mercado Pago')
                    ->limit(35)
                    ->tooltip(fn (PaymentRefund $record) => $record->error)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Último intento')
                    ->dateTime('d/m/Y H:i')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        PaymentRefund::STATUS_FAILED => 'Fallido',
                        PaymentRefund::STATUS_SUCCEEDED => 'Emitido',
                        PaymentRefund::STATUS_PENDING => 'En curso',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('reintentar')
                    ->label('Reintentar')
                    ->tooltip('Volver a pedirle el reembolso a Mercado Pago')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (PaymentRefund $record) => $record->status === PaymentRefund::STATUS_FAILED)
                    ->requiresConfirmation()
                    ->modalHeading('Reintentar reembolso')
                    ->modalDescription(fn (PaymentRefund $record) => 'Se le vuelve a pedir a Mercado Pago la devolución de $'
                        .number_format((float) $record->amount, 0, ',', '.')." ({$record->percentage}%) al cliente.")
                    ->modalSubmitActionLabel('Reintentar')
                    ->action(function (PaymentRefund $record) {
                        try {
                            $result = app(BookingCancellationService::class)->retryRefund($record);
                        } catch (RefundNotRetryableException $e) {
                            Notification::make()->warning()->title($e->getMessage())->send();

                            return;
                        }

                        if ($result->refunded()) {
                            Notification::make()->success()->title('Reembolso emitido')
                                ->body("Mercado Pago devolvió {$result->formattedAmount()} al cliente y se le avisó.")
                                ->send();
                        } else {
                            Notification::make()->danger()->title('Mercado Pago volvió a rechazar el reembolso')
                                ->body($record->fresh()->error)
                                ->persistent()
                                ->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReembolsos::route('/'),
        ];
    }
}
