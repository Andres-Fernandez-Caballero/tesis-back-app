{{-- CU015: buscador de direcciones de CABA (Google Places), igual que en el registro de la landing.
     Sin GOOGLE_MAPS_BROWSER_KEY el campo queda como texto y la dirección se geocodifica al guardar.
     Parámetro: $callback (nombre único de la función que llama Google al cargar). --}}
@if (config('services.google.maps_browser_key'))
    <script src="{{ asset('js/direccion-caba.js') }}?v={{ filemtime(public_path('js/direccion-caba.js')) }}"></script>
    <script>
        window.{{ $callback }} = function () {
            const wire = @this;
            BodyFixDireccionCaba.attach({
                getInput: () => document.getElementById('data.direccion'),
                barrios: @json(\App\Support\BarriosCaba::all()),
                bounds: {
                    south: {{ \App\Services\Geo\CabaBounds::SOUTH }},
                    north: {{ \App\Services\Geo\CabaBounds::NORTH }},
                    west: {{ \App\Services\Geo\CabaBounds::WEST }},
                    east: {{ \App\Services\Geo\CabaBounds::EAST }},
                },
                onChoose: ({ direccion, barrio, lat, lng }) => {
                    wire.set('data.direccion', direccion, false);
                    wire.set('data.localidad', barrio, false);
                    wire.set('barrioElegido', barrio, false);
                    wire.set('latitudElegida', lat, false);
                    // El último va en vivo: re-renderiza y el mapa se mueve a la dirección elegida.
                    wire.set('longitudElegida', lng);
                },
                // Si edita a mano después de elegir, esa ubicación y ese barrio ya no valen.
                onType: () => {
                    if (wire.latitudElegida !== null) {
                        wire.set('latitudElegida', null, false);
                        wire.set('longitudElegida', null, false);
                        wire.set('barrioElegido', null, false);
                    }
                },
            });
        };
    </script>
    <script async src="https://maps.googleapis.com/maps/api/js?key={{ urlencode(config('services.google.maps_browser_key')) }}&loading=async&language=es&region=AR&callback={{ $callback }}"></script>
@endif
