<?php

namespace App\Filament\Support;

use App\Models\Therapists\Booking;
use App\Services\ActiveBookingsGuard;
use Carbon\Carbon;
use Filament\Actions\MountableAction;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Configura las acciones de borrado de Filament (individuales, de encabezado
 * y masivas) para que no procedan si el registro tiene reservas activas
 * futuras (CU012 5A, CU017 5A/6B, CU018 5A/6B, CU019 7A).
 *
 * - El modal de confirmación muestra la advertencia con la cantidad y un
 *   listado breve de los turnos afectados.
 * - Si igual se confirma, el borrado se cancela y se envía una notificación.
 */
final class ProtegeBorradoConReservas
{
    public const TITULO_BLOQUEO = 'No se puede eliminar: hay turnos activos';

    private const MAX_LISTADO = 5;

    /**
     * Para DeleteAction (tabla o encabezado de página).
     *
     * @param  (callable(Model, MountableAction): void)|null  $despues  Chequeo adicional si no hay reservas.
     */
    public static function individual(MountableAction $action, ?callable $despues = null): MountableAction
    {
        return $action
            ->modalDescription(fn (Model $record) => self::descripcion(self::guard()->affectedBy($record)))
            ->before(function (Model $record, MountableAction $action) use ($despues): void {
                if (self::bloquearSiHayReservas(self::guard()->affectedBy($record), $action)) {
                    return;
                }

                if ($despues) {
                    $despues($record, $action);
                }
            });
    }

    /**
     * Para DeleteBulkAction: si algún registro seleccionado tiene reservas
     * activas futuras no se elimina ninguno.
     */
    public static function masivo(DeleteBulkAction $action): DeleteBulkAction
    {
        return $action
            ->modalDescription(fn (Collection $records) => self::descripcion(self::guard()->affectedByMany($records)))
            ->before(function (Collection $records, DeleteBulkAction $action): void {
                self::bloquearSiHayReservas(self::guard()->affectedByMany($records), $action);
            });
    }

    /**
     * @param  Collection<int, Booking>  $reservas
     */
    private static function bloquearSiHayReservas(Collection $reservas, MountableAction $action): bool
    {
        if ($reservas->isEmpty()) {
            return false;
        }

        Notification::make()
            ->danger()
            ->title(self::TITULO_BLOQUEO)
            ->body(self::resumen($reservas).' Cancelá o reasigná los turnos antes de eliminar.')
            ->persistent()
            ->send();

        $action->cancel();

        return true;
    }

    /**
     * @param  Collection<int, Booking>  $reservas
     */
    private static function descripcion(Collection $reservas): string|HtmlString
    {
        if ($reservas->isEmpty()) {
            return __('filament-actions::modal.confirmation');
        }

        $items = $reservas->take(self::MAX_LISTADO)
            ->map(fn (Booking $b) => '<li>'.e(self::lineaTurno($b)).'</li>')
            ->implode('');

        $resto = $reservas->count() - self::MAX_LISTADO;
        if ($resto > 0) {
            $items .= '<li>'.e("y {$resto} más…").'</li>';
        }

        return new HtmlString(
            '<strong>'.e(self::resumen($reservas)).'</strong>'
            .'<ul style="text-align:left;margin:.5rem 0;list-style:disc;padding-left:1.25rem">'.$items.'</ul>'
            .e('No se puede eliminar mientras existan. Cancelá o reasigná los turnos antes de eliminar.')
        );
    }

    /**
     * @param  Collection<int, Booking>  $reservas
     */
    private static function resumen(Collection $reservas): string
    {
        $n = $reservas->count();

        return $n === 1
            ? 'Hay 1 turno activo futuro afectado.'
            : "Hay {$n} turnos activos futuros afectados.";
    }

    private static function lineaTurno(Booking $booking): string
    {
        $cliente = trim(($booking->user?->name ?? '').' '.($booking->user?->last_name ?? '')) ?: 'Cliente sin nombre';

        return Carbon::parse($booking->date)->format('d/m/Y')
            .' '.Carbon::parse($booking->start_time)->format('H:i')
            .' · '.$cliente;
    }

    private static function guard(): ActiveBookingsGuard
    {
        return app(ActiveBookingsGuard::class);
    }
}
