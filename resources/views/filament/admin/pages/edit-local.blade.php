<x-filament-panels::page>
    <form wire:submit="save">
        {{ $this->form }}

        <div class="mt-6 flex justify-end gap-3">
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Admin\Resources\LocalResource::getUrl('view', ['record' => $this->record])">
                Volver
            </x-filament::button>
            <x-filament::button type="submit" size="lg">
                Guardar cambios
            </x-filament::button>
        </div>
    </form>

    @include('filament.partials.buscador-direccion-caba', ['callback' => 'initDireccionAdminLocal'])
</x-filament-panels::page>
