/*
 * CU015/CU013: buscador de direcciones de CABA (Google Places, API nueva) para
 * el panel del local ("Mi Local"). Misma lógica que el registro de la landing:
 * sugiere solo direcciones de la Ciudad y, al elegir una, devuelve la calle con
 * altura, el barrio (si es uno de los 48 oficiales) y las coordenadas.
 *
 * Uso: BodyFixDireccionCaba.attach({ getInput, barrios, bounds, onChoose, onType })
 */
(function () {
    const sinTildes = (t) => (t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

    async function attach(opts) {
        const { getInput, barrios, bounds, onChoose, onType } = opts;
        const enCaba = (la, ln) => la >= bounds.south && la <= bounds.north && ln >= bounds.west && ln <= bounds.east;

        let places;
        try {
            places = await google.maps.importLibrary('places');
        } catch (e) {
            console.warn('Google Places no disponible; la dirección se ubica al guardar.', e);
            return;
        }

        let session = new places.AutocompleteSessionToken();
        let current = [];
        let active = -1;
        let timer = null;

        // La lista va en <body> para que Livewire no la pise al re-renderizar.
        const list = document.createElement('ul');
        list.setAttribute('role', 'listbox');
        list.style.cssText = 'position:fixed;z-index:60;display:none;margin:0;padding:4px 0;list-style:none;'
            + 'background:#fff;color:#111827;border:1px solid #e5e7eb;border-radius:10px;'
            + 'box-shadow:0 10px 25px rgba(0,0,0,.12);max-height:260px;overflow-y:auto;font-size:14px';
        document.body.appendChild(list);

        // Avisos con las notificaciones de Filament (un <p> propio lo borraría Livewire al re-renderizar).
        const hint = (input, text, isError) => {
            if (!text || typeof FilamentNotification === 'undefined') return;
            const n = new FilamentNotification().title(text);
            (isError ? n.danger() : n.success()).send();
        };

        function place(input) {
            const r = input.getBoundingClientRect();
            list.style.left = r.left + 'px';
            list.style.top = (r.bottom + 4) + 'px';
            list.style.width = r.width + 'px';
        }

        function close() { list.style.display = 'none'; list.innerHTML = ''; current = []; active = -1; }

        function render(input) {
            list.innerHTML = '';
            current.forEach((s, i) => {
                const p = s.placePrediction;
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                li.style.cssText = 'padding:8px 12px;cursor:pointer;line-height:1.3;' + (i === active ? 'background:#fef3c7' : '');
                const main = document.createElement('strong');
                main.style.display = 'block';
                main.textContent = p.mainText ? p.mainText.toString() : p.text.toString();
                const sec = document.createElement('span');
                sec.style.cssText = 'font-size:12px;color:#6b7280';
                sec.textContent = p.secondaryText ? p.secondaryText.toString() : '';
                li.append(main, sec);
                li.addEventListener('mouseenter', () => { li.style.background = '#fef3c7'; });
                li.addEventListener('mouseleave', () => { li.style.background = i === active ? '#fef3c7' : ''; });
                li.addEventListener('mousedown', (ev) => { ev.preventDefault(); choose(input, i); });
                list.appendChild(li);
            });
            if (current.length) { place(input); list.style.display = 'block'; } else { list.style.display = 'none'; }
        }

        async function search(input, text) {
            try {
                const { suggestions } = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                    input: text,
                    sessionToken: session,
                    includedRegionCodes: ['ar'],
                    locationRestriction: bounds,
                    language: 'es',
                });
                // El rectángulo de CABA toca el conurbano: se descartan las de Provincia.
                current = suggestions
                    .filter((s) => s.placePrediction && !/provincia de buenos aires/i.test(s.placePrediction.text.toString()))
                    .slice(0, 5);
            } catch (e) {
                console.warn('Places: sin sugerencias', e);
                current = [];
            }
            active = -1;
            render(input);
        }

        async function choose(input, i) {
            const prediction = current[i] && current[i].placePrediction;
            close();
            if (!prediction) return;

            const p = prediction.toPlace();
            await p.fetchFields({ fields: ['formattedAddress', 'location', 'addressComponents'] });
            session = new places.AutocompleteSessionToken();

            const comp = (type) => (p.addressComponents || []).find((c) => c.types.includes(type));
            const calle = comp('route');
            const altura = comp('street_number');
            const la = p.location.lat();
            const ln = p.location.lng();
            const provincia = comp('administrative_area_level_1');

            if (!enCaba(la, ln) || (provincia && !/ciudad aut[oó]noma/i.test(provincia.longText))) {
                hint(input, 'La dirección tiene que estar en CABA.', true);
                return;
            }

            const direccion = calle
                ? calle.longText + (altura ? ' ' + altura.longText : '')
                : (p.formattedAddress || '').split(',')[0];

            // Barrio: Google lo da como sublocality o neighborhood; se usa solo si es uno de los 48.
            const candidatos = [comp('sublocality_level_1'), comp('sublocality'), comp('neighborhood')]
                .filter(Boolean).map((c) => sinTildes(c.longText));
            const barrio = barrios.find((b) => candidatos.includes(sinTildes(b))) || null;

            input.value = direccion;
            onChoose({ direccion, barrio, lat: la, lng: ln });

            if (!altura) {
                hint(input, 'Agregá la altura de la calle (por ejemplo: Av. Corrientes 1234).', true);
            } else {
                hint(input, barrio
                    ? 'Listo: barrio ' + barrio + '. Revisá el mapa y guardá los cambios.'
                    : 'No pudimos reconocer el barrio de esa dirección. Probá con otra altura o una calle cercana.', !barrio);
            }
        }

        // Se delega en document: el input lo re-crea Livewire al re-renderizar.
        document.addEventListener('input', (e) => {
            const input = getInput();
            if (!input || e.target !== input) return;
            onType && onType();
            clearTimeout(timer);
            const text = input.value.trim();
            if (text.length < 3) { close(); return; }
            timer = setTimeout(() => search(input, text), 250);
        });

        document.addEventListener('keydown', (e) => {
            const input = getInput();
            if (!input || e.target !== input || list.style.display === 'none') return;
            if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, current.length - 1); render(input); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); render(input); }
            else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); choose(input, active); }
            else if (e.key === 'Escape') { close(); }
        });

        document.addEventListener('focusout', (e) => {
            if (e.target === getInput()) setTimeout(close, 150);
        });
        window.addEventListener('resize', () => { const i = getInput(); if (i && list.style.display !== 'none') place(i); });
        window.addEventListener('scroll', () => { const i = getInput(); if (i && list.style.display !== 'none') place(i); }, true);
    }

    window.BodyFixDireccionCaba = { attach };
})();
