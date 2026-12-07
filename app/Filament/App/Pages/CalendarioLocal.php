<?php

namespace App\Filament\App\Pages;

use App\Enums\Role;
use App\Filament\App\Concerns\RequiresActiveSubscription;
use App\Filament\App\Widgets\CalendarioLocalWidget;
use App\Models\Therapists\Therapist;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;

class CalendarioLocal extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresActiveSubscription;

    protected static ?string $navigationIcon  = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Calendario';
    protected static ?string $title           = 'Calendario de turnos';
    protected static ?int    $navigationSort  = 0;

    protected static string $view = 'filament.app.pages.calendario-local';

    /** CU008: filtros del calendario (masajista y estados visibles). */
    public ?array $filtros = [];

    public function mount(): void
    {
        $this->form->fill(['masajista_id' => null, 'mostrar_todos' => false]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('masajista_id')
                    ->label('Masajista')
                    ->placeholder('Todos')
                    ->options(fn (): array => $this->masajistasDelLocal())
                    ->live()
                    ->afterStateUpdated(fn () => $this->avisarFiltrosAlCalendario()),

                Forms\Components\Toggle::make('mostrar_todos')
                    ->label('Mostrar también pendientes de pago, vencidos y cancelados')
                    ->inline(false)
                    ->live()
                    ->afterStateUpdated(fn () => $this->avisarFiltrosAlCalendario()),
            ])
            ->columns(2)
            ->statePath('filtros');
    }

    /**
     * Masajistas del local del usuario, para el filtro (id => nombre completo).
     *
     * @return array<int, string>
     */
    public function masajistasDelLocal(): array
    {
        $localId = auth()->user()?->local?->id;

        if (! $localId) {
            return [];
        }

        return Therapist::query()
            ->where('local_id', $localId)
            ->orderBy('nombre')
            ->orderBy('apellido')
            ->get()
            ->mapWithKeys(fn (Therapist $t) => [$t->id => trim("{$t->nombre} {$t->apellido}")])
            ->all();
    }

    private function avisarFiltrosAlCalendario(): void
    {
        $masajistaId = $this->filtros['masajista_id'] ?? null;

        $this->dispatch(
            'calendario-local-filtros',
            masajistaId: $masajistaId ? (int) $masajistaId : null,
            mostrarTodosLosEstados: (bool) ($this->filtros['mostrar_todos'] ?? false),
        )->to(CalendarioLocalWidget::class);
    }

    public static function canAccess(): bool
    {
        return (auth()->user()?->hasRole(Role::SPA_OWNER) ?? false) && static::subscriptionIsActive();
    }
}
