<?php

namespace App\Filament\Admin\Pages;

use App\Models\Setting;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class BookingSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Configuración de turnos';

    protected static ?string $title = 'Configuración de turnos';

    protected static string $view = 'filament.admin.pages.booking-settings';

    public ?array $data = [];

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Reprogramación de turnos')
                    ->description('Controla cuántas veces puede reprogramarse un mismo turno. Regla del negocio (R4): una sola vez, hasta 15 minutos después del inicio del turno, a una fecha de como máximo 14 días después de la original. Si el cliente cancela un turno reprogramado, se le reembolsa el 50%.')
                    ->schema([
                        Forms\Components\TextInput::make('booking_max_reschedules')
                            ->label('Máximo de reprogramaciones por turno')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(20)
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function mount(): void
    {
        $this->form->fill([
            'booking_max_reschedules' => (int) Setting::get('booking_max_reschedules', '1'),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        Setting::set('booking_max_reschedules', (string) $data['booking_max_reschedules']);

        Notification::make()->success()->title('Configuración guardada')->send();
    }
}
