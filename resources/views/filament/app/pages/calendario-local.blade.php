<x-filament-panels::page>
    <x-filament::section>
        {{ $this->form }}
    </x-filament::section>

    @livewire(\App\Filament\App\Widgets\CalendarioLocalWidget::class)
</x-filament-panels::page>
