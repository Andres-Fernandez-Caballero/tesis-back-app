{{-- CU024: aviso mientras el usuario siga con la contraseña temporal --}}
<div role="alert" class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-600 dark:bg-warning-950 dark:text-warning-200">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p>
            <strong>Tenés que cambiar tu contraseña temporal.</strong>
            Hasta que lo hagas, solo vas a poder usar el Escritorio y la Suscripción.
        </p>
        <x-filament::button
            tag="a"
            color="warning"
            size="sm"
            :href="\App\Filament\App\Pages\CambiarContrasena::getUrl()"
        >
            Cambiar contraseña
        </x-filament::button>
    </div>
</div>
