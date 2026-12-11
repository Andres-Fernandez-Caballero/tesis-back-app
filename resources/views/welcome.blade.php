<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>BodyFix - Encontrá tu local de masajes</title>
    <link rel="shortcut icon" href="{{ asset('icon.png') }}" type="image">
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v={{ filemtime(public_path('css/landing.css')) }}">
</head>

<body>
    <!-- Header -->
    <header class="header" id="header">
        <div class="container">
            <div class="logo">
                <a href="#" id="logo-link" aria-label="Ir al inicio"><h2>BodyFix</h2></a>
            </div>
            <nav class="nav" id="nav">
                <a href="#nosotros">Nosotros</a>
                <a href="#como-funciona">Cómo funciona</a>
                <a href="#testimonios">Testimonios</a>
                <a href="#contacto">Contacto</a>
                <a class="btn-outline" href="https://github.com/Andres-Fernandez-Caballero/body-fix-massage-front/releases/latest" target="_blank">Descargar App</a>
                <button class="btn-outline" id="btn-registrar-local">Registrar Local</button>
                @guest
                    <a href="{{ route('login') }}" class="btn-primary">Portal Administrativo</a>
                @else
                    <a href="{{ Auth::User()->canAccessAdminPanel()
                        ? route('filament.admin.pages.dashboard')
                        : route('filament.app.pages.dashboard') }}" class="btn-primary">Dashboard</a>
                @endguest
            </nav>
            <button class="mobile-menu-btn" id="mobile-menu" aria-label="Menú">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </header>

    <!-- Hero Section -->
    <section class="hero">
        <div class="container">
            <div class="hero-content">
                <div class="hero-text">
                    <span class="hero-badge">Locales de masajes en tu barrio</span>
                    <h1>Tu camino al bienestar comienza aquí</h1>
                    <p>Encontrá los mejores locales de masajes en Capital Federal. Elegí el masajista, reservá tu turno y asistí al local que más te convenga.</p>
                    <div class="hero-actions">
                        <a href="#" class="btn-primary btn-lg" onclick="return false;">Descargar App</a>
                        <a href="#como-funciona" class="btn-outline btn-lg">Cómo funciona</a>
                    </div>
                </div>
                <div class="hero-image">
                    <div class="hero-image-wrapper">
                        <img src="{{ asset('assets/home-banner-image.png') }}" alt="Sesión de masajes terapéuticos">
                    </div>
                </div>
            </div>
        </div>
        <div class="hero-bg-shape"></div>
        <div class="hero-bg-shape-2"></div>
    </section>

    <!-- Stats Section -->
    <section class="stats">
        <div class="container">
            <div class="stats-grid">
                <div class="stat-item">
                    <span class="stat-number">200+</span>
                    <span class="stat-label">Locales adheridos</span>
                </div>
                <div class="stat-item">
                    <span class="stat-number">10k+</span>
                    <span class="stat-label">Clientes satisfechos</span>
                </div>
                <div class="stat-item">
                    <span class="stat-number">50k+</span>
                    <span class="stat-label">Sesiones realizadas</span>
                </div>
                <div class="stat-item">
                    <span class="stat-number">4.9★</span>
                    <span class="stat-label">Calificación promedio</span>
                </div>
            </div>
        </div>
    </section>

    <!-- About Section -->
    <section class="about" id="nosotros">
        <div class="container">
            <div class="about-content">
                <div class="about-image">
                    <img src="{{ asset('assets/about-background-image.png') }}" alt="Terapia de masajes">
                    <div class="about-badge">
                        <span class="about-badge-icon">✓</span>
                        <span>Locales verificados</span>
                    </div>
                </div>
                <div class="about-text">
                    <span class="section-label">Nosotros</span>
                    <h2>Conocenos</h2>
                    <p>Somos una plataforma que conecta a clientes con los mejores locales de masajes de Capital Federal. Nuestro objetivo es que encontrés el lugar ideal para tu bienestar, cerca de donde estás.</p>
                    <p>Locales seleccionados con masajistas profesionales, para que tu visita sea siempre una experiencia de calidad.</p>
                    <div class="about-features">
                        <div class="feature-item">
                            <span class="feature-icon">🎯</span>
                            <span>Sesiones personalizadas</span>
                        </div>
                        <div class="feature-item">
                            <span class="feature-icon">🏆</span>
                            <span>Locales verificados</span>
                        </div>
                        <div class="feature-item">
                            <span class="feature-icon">📅</span>
                            <span>Reservas flexibles</span>
                        </div>
                    </div>
                    <div class="about-actions">
                        <a href="#como-funciona" class="btn-primary">Ver cómo funciona</a>
                    </div>
                </div>
            </div>
        </div>
        <div class="about-bg-shape"></div>
    </section>

    <!-- How it Works Section -->
    <section class="how-it-works" id="como-funciona">
        <div class="container">
            <div class="section-header">
                <span class="section-label">Pasos</span>
                <h2>Cómo funciona</h2>
                <p>Con BodyFix encontrás el local de masajes ideal en tu barrio de Capital Federal. Elegí el lugar, el masajista disponible y reservá tu turno en minutos.</p>
            </div>
            <div class="steps">
                <div class="step">
                    <div class="step-number">01</div>
                    <div class="step-icon">
                        <svg viewBox="0 0 100 100" fill="currentColor">
                            <circle cx="50" cy="30" r="15" />
                            <path d="M20 50 Q30 40 50 50 Q70 40 80 50 L75 80 Q50 90 25 80 Z" />
                        </svg>
                    </div>
                    <h3>Explorá locales en tu barrio</h3>
                    <p>Buscá locales de masajes en tu barrio de CABA. Filtrá por ubicación y tipo de servicio para encontrar el que más te convenga.</p>
                </div>
                <div class="step">
                    <div class="step-number">02</div>
                    <div class="step-icon">
                        <svg viewBox="0 0 100 100" fill="currentColor">
                            <rect x="15" y="15" width="70" height="70" rx="8" fill="none" stroke="currentColor" stroke-width="6"/>
                            <line x1="15" y1="35" x2="85" y2="35" stroke="currentColor" stroke-width="6"/>
                            <line x1="35" y1="15" x2="35" y2="30" stroke="currentColor" stroke-width="6"/>
                            <line x1="65" y1="15" x2="65" y2="30" stroke="currentColor" stroke-width="6"/>
                            <rect x="28" y="48" width="12" height="12" rx="2"/>
                            <rect x="46" y="48" width="12" height="12" rx="2"/>
                            <rect x="28" y="65" width="12" height="12" rx="2"/>
                        </svg>
                    </div>
                    <h3>Reservá tu turno</h3>
                    <p>Elegí el masajista disponible en el local y seleccioná el día y horario para asistir. Podés agendar una sesión única o recurrente.</p>
                </div>
                <div class="step">
                    <div class="step-number">03</div>
                    <div class="step-icon">
                        <svg viewBox="0 0 100 100" fill="currentColor">
                            <path d="M50 10 C30 10 15 25 15 45 C15 65 35 80 50 90 C65 80 85 65 85 45 C85 25 70 10 50 10 Z"/>
                            <path d="M35 45 L45 55 L65 35" fill="none" stroke="white" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                    <h3>Asistí al local</h3>
                    <p>Presentate en el local en el horario reservado y disfrutá de tu sesión con un masajista profesional en un espacio dedicado a tu bienestar.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Para dueños de locales -->
    <section class="para-locales" id="para-locales">
        <div class="container">
            <div class="para-locales-header">
                <span class="section-label section-label-light">Para dueños de locales</span>
                <h2>Hacé crecer tu negocio con BodyFix</h2>
                <p>Miles de clientes buscan locales de masajes en CABA todos los días. Registrá el tuyo y empezá a recibir reservas online.</p>
            </div>
            <div class="beneficios-grid">
                <div class="beneficio-card">
                    <div class="beneficio-icon">📍</div>
                    <h3>Mayor alcance de clientes</h3>
                    <p>Tu local aparece en los resultados de búsqueda de miles de usuarios que buscan servicios de masajes en Capital Federal, filtrando por barrio y tipo de servicio.</p>
                </div>
                <div class="beneficio-card">
                    <div class="beneficio-icon">📈</div>
                    <h3>Mejorá tu rentabilidad</h3>
                    <p>Optimizá la ocupación de tu agenda con reservas online. Reducí los tiempos muertos y maximizá el aprovechamiento de cada turno disponible.</p>
                </div>
                <div class="beneficio-card">
                    <div class="beneficio-icon">💼</div>
                    <h3>Incrementá tus ventas</h3>
                    <p>Más visibilidad significa más clientes nuevos. Mostrá tus servicios, precios y disponibilidad antes de la reserva y aumentá tu tasa de conversión.</p>
                </div>
            </div>
            <div class="para-locales-cta">
                <button class="btn-primary btn-lg" onclick="openModal()">Registrar mi local</button>
                <p>Sin costo inicial · Alta en minutos</p>
            </div>
        </div>
    </section>

    <!-- Testimonials Section -->
    <section class="testimonials" id="testimonios">
        <div class="container">
            <div class="section-header">
                <span class="section-label">Testimonios</span>
                <h2>Lo que dicen nuestros usuarios</h2>
                <p>Miles de personas confían en BodyFix para mejorar su bienestar. Conocé sus experiencias.</p>
            </div>
            <div class="testimonials-grid">
                <div class="testimonial-card">
                    <div class="testimonial-header">
                        <div class="testimonial-avatar">
                            <img src="{{ asset('assets/john-doe-image.png') }}" alt="Usuario BodyFix">
                        </div>
                        <div>
                            <h4>María González</h4>
                            <div class="stars">★★★★★</div>
                        </div>
                    </div>
                    <p>"Encontrar el local ideal fue muy fácil. Reservé mi turno en minutos y la atención fue excelente. ¡Totalmente recomendable!"</p>
                </div>
                <div class="testimonial-card testimonial-featured">
                    <div class="testimonial-header">
                        <div class="testimonial-avatar">
                            <img src="{{ asset('assets/john-doe-image.png') }}" alt="Usuario BodyFix">
                        </div>
                        <div>
                            <h4>Carlos Ramírez</h4>
                            <div class="stars">★★★★★</div>
                        </div>
                    </div>
                    <p>"Excelente plataforma. Encontré un local cerca de mi casa con masajistas muy profesionales. La aplicación es súper intuitiva y la reserva muy sencilla."</p>
                </div>
                <div class="testimonial-card">
                    <div class="testimonial-header">
                        <div class="testimonial-avatar">
                            <img src="{{ asset('assets/john-doe-image.png') }}" alt="Usuario BodyFix">
                        </div>
                        <div>
                            <h4>Laura Fernández</h4>
                            <div class="stars">★★★★★</div>
                        </div>
                    </div>
                    <p>"Increíble experiencia. El local estaba impecable y el masajista fue muy profesional. La sesión fue perfecta. Definitivamente vuelvo a usar BodyFix."</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Contact Section -->
    <section class="contact" id="contacto">
        <div class="container">
            <div class="contact-content">
                <span class="section-label">Contacto</span>
                <h2>¿Tenés alguna pregunta?<br>Estamos para ayudarte</h2>
                <p>Dejanos tu email y nos ponemos en contacto a la brevedad.</p>
                <div class="contact-form">
                    <input type="email" placeholder="tuemail@gmail.com" id="contact-email">
                    <button class="btn-primary" onclick="handleContactSubmit()">Enviar</button>
                </div>
                <p class="contact-success hidden" id="contact-success">¡Gracias! Nos pondremos en contacto pronto.</p>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <div class="container">
            <div class="footer-content">
                <div class="footer-brand">
                    <h3>BodyFix</h3>
                    <p>Tu lugar de bienestar, siempre cerca.</p>
                    <div class="social-links">
                        <a href="#" aria-label="Instagram">📷</a>
                        <a href="#" aria-label="LinkedIn">💼</a>
                        <a href="#" aria-label="Email">✉️</a>
                        <a href="#" aria-label="Facebook">📘</a>
                    </div>
                </div>
                <div class="footer-info">
                    <div class="footer-column">
                        <h4>Contacto</h4>
                        <p>844-328-7793</p>
                        <p>contacto@bodyfix.com</p>
                        <p>www.bodyfix.com</p>
                    </div>
                    <div class="footer-column">
                        <h4>Legal</h4>
                        <a href="{{ route('terms') }}">Términos y Condiciones</a>
                        <a href="{{ route('privacy') }}">Política de Privacidad</a>
                    </div>
                    <div class="footer-column">
                        <h4>Plataforma</h4>
                        <a href="{{ route('login') }}">Iniciar sesión</a>
                        <button class="footer-btn-link" onclick="openModal()">Registrar Local</button>
                    </div>
                </div>
            </div>
            <div class="footer-bottom">
                <p>© {{ date('Y') }} BodyFix. Todos los derechos reservados.</p>
            </div>
        </div>
    </footer>

    <!-- Modal: Registrar Local -->
    <div class="modal-overlay" id="modal-registrar" role="dialog" aria-modal="true" aria-labelledby="modal-title">
        <div class="modal">
            <div class="modal-header">
                <div>
                    <h3 id="modal-title">Registrá tu local</h3>
                    <p>Completá el formulario y nos ponemos en contacto a la brevedad.</p>
                </div>
                <button class="modal-close" id="modal-close" aria-label="Cerrar">&times;</button>
            </div>
            <div class="modal-body">
                <form id="form-registrar" novalidate>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="f-nombre">Nombre <span class="required">*</span></label>
                            <input type="text" id="f-nombre" name="nombre" placeholder="Tu nombre" maxlength="100">
                            <span class="field-error" id="error-nombre"></span>
                        </div>
                        <div class="form-group">
                            <label for="f-apellido">Apellido <span class="required">*</span></label>
                            <input type="text" id="f-apellido" name="apellido" placeholder="Tu apellido" maxlength="100">
                            <span class="field-error" id="error-apellido"></span>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="f-nombre-local">Nombre del local <span class="required">*</span></label>
                        <input type="text" id="f-nombre-local" name="nombre_local" placeholder="Nombre de tu local o negocio" maxlength="200">
                        <span class="field-error" id="error-nombre_local"></span>
                    </div>
                    {{-- CU015: la dirección se elige en un buscador (Google Places) y se confirma en un mapa; sin coordenadas a mano --}}
                    <div class="form-group direccion-group">
                        <label for="f-direccion">Dirección del local (CABA) <span class="required">*</span></label>
                        <input type="text" id="f-direccion" name="direccion" placeholder="Empezá a escribir: Av. Corrientes 1234" maxlength="300" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="direccion-sugerencias">
                        <ul class="direccion-sugerencias hidden" id="direccion-sugerencias" role="listbox"></ul>
                        <span class="field-hint" id="direccion-hint">Elegí tu dirección de la lista para ubicar el local en el mapa.</span>
                        <span class="field-error" id="error-direccion"></span>
                        <input type="hidden" id="f-latitude" name="latitude">
                        <input type="hidden" id="f-longitude" name="longitude">
                    </div>
                    <div class="direccion-mapa hidden" id="direccion-mapa-wrap">
                        <div id="direccion-mapa" class="direccion-mapa-canvas" aria-label="Ubicación del local en el mapa"></div>
                        <p class="field-hint">📍 Si el pin no quedó justo en tu local, arrastralo.</p>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="f-localidad">Barrio <span class="required">*</span></label>
                            {{-- Con el buscador de Google el barrio no se elige a mano: lo completa la dirección. --}}
                            <select id="f-localidad" name="localidad"{{ config('services.google.maps_browser_key') ? ' disabled' : '' }}>
                                <option value="">{{ config('services.google.maps_browser_key') ? 'Se completa con la dirección' : 'Seleccioná tu barrio' }}</option>
                                @foreach (\App\Support\BarriosCaba::all() as $barrio)
                                <option value="{{ $barrio }}">{{ $barrio }}</option>
                                @endforeach
                            </select>
                            <span class="field-error" id="error-localidad"></span>
                        </div>
                        <div class="form-group">
                            <label for="f-cuit">CUIT <span class="required">*</span></label>
                            <input type="text" id="f-cuit" name="cuit" placeholder="XX-XXXXXXXX-X" maxlength="20">
                            <span class="field-error" id="error-cuit"></span>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="f-email">Correo electrónico <span class="required">*</span></label>
                            <input type="email" id="f-email" name="email" placeholder="tuemail@ejemplo.com" maxlength="200">
                            <span class="field-error" id="error-email"></span>
                        </div>
                        <div class="form-group">
                            <label for="f-telefono">Teléfono <span class="required">*</span></label>
                            <input type="tel" id="f-telefono" name="telefono" placeholder="11 1234-5678" maxlength="20">
                            <span class="field-error" id="error-telefono"></span>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="f-instagram">Instagram</label>
                        <input type="text" id="f-instagram" name="instagram" placeholder="@tulocal" maxlength="100">
                        <span class="field-error" id="error-instagram"></span>
                    </div>

                    <div class="form-group">
                        <label for="f-descripcion">Descripción</label>
                        <textarea id="f-descripcion" name="descripcion" placeholder="Contanos sobre tu local, los servicios que ofrecés o cualquier consulta..." rows="4" maxlength="1000"></textarea>
                        <span class="field-error" id="error-descripcion"></span>
                    </div>

                    <div class="form-footer">
                        <p class="form-note"><span class="required">*</span> Campos obligatorios</p>
                        <button type="submit" class="btn-primary btn-block" id="btn-submit-registro">Enviar solicitud</button>
                    </div>
                </form>
                <div class="registro-success hidden" id="registro-success">
                    <div class="success-icon">✓</div>
                    <h4>¡Solicitud enviada con éxito!</h4>
                    <p>Recibimos tu registro. Nos pondremos en contacto a la brevedad.</p>
                    <button class="btn-primary" onclick="closeModal()">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        // === Mobile menu ===
        const mobileMenuBtn = document.getElementById('mobile-menu');
        const nav = document.getElementById('nav');
        mobileMenuBtn.addEventListener('click', () => {
            nav.classList.toggle('open');
            mobileMenuBtn.classList.toggle('open');
        });

        // === Logo → scroll al inicio ===
        document.getElementById('logo-link').addEventListener('click', function (e) {
            e.preventDefault();
            nav.classList.remove('open');
            mobileMenuBtn.classList.remove('open');
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });

        // === Smooth scroll ===
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                const target = document.querySelector(this.getAttribute('href'));
                if (target) {
                    e.preventDefault();
                    nav.classList.remove('open');
                    mobileMenuBtn.classList.remove('open');
                    target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });

        // === Header scroll effect ===
        window.addEventListener('scroll', () => {
            document.getElementById('header').classList.toggle('scrolled', window.scrollY > 50);
        });

        // === Modal ===
        const modal = document.getElementById('modal-registrar');

        document.getElementById('btn-registrar-local').addEventListener('click', openModal);
        document.getElementById('modal-close').addEventListener('click', closeModal);
        modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });

        function openModal() {
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeModal() {
            modal.classList.remove('active');
            document.body.style.overflow = '';
            resetModal();
        }

        function resetModal() {
            document.getElementById('form-registrar').reset();
            if (window.resetUbicacion) window.resetUbicacion();
            document.getElementById('form-registrar').classList.remove('hidden');
            document.getElementById('registro-success').classList.add('hidden');
            clearErrors();
        }

        // === Form submit ===
        document.getElementById('form-registrar').addEventListener('submit', async function (e) {
            e.preventDefault();
            if (!validateForm()) return;

            const btn = document.getElementById('btn-submit-registro');
            btn.disabled = true;
            btn.textContent = 'Enviando...';

            const latVal = document.getElementById('f-latitude').value.trim();
            const lngVal = document.getElementById('f-longitude').value.trim();
            const data = {
                nombre:       document.getElementById('f-nombre').value.trim(),
                apellido:     document.getElementById('f-apellido').value.trim(),
                nombre_local: document.getElementById('f-nombre-local').value.trim(),
                direccion:    document.getElementById('f-direccion').value.trim(),
                cuit:         document.getElementById('f-cuit').value.trim(),
                instagram:    document.getElementById('f-instagram').value.trim(),
                email:        document.getElementById('f-email').value.trim(),
                telefono:     document.getElementById('f-telefono').value.trim(),
                descripcion:  document.getElementById('f-descripcion').value.trim(),
                localidad:    document.getElementById('f-localidad').value,
                latitude:     latVal !== '' ? parseFloat(latVal) : null,
                longitude:    lngVal !== '' ? parseFloat(lngVal) : null,
            };

            try {
                const res = await fetch('/registrar-local', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(data),
                });

                if (res.ok) {
                    document.getElementById('form-registrar').classList.add('hidden');
                    document.getElementById('registro-success').classList.remove('hidden');
                } else if (res.status === 422) {
                    const { errors } = await res.json();
                    Object.entries(errors).forEach(([field, messages]) => {
                        const el = document.getElementById('error-' + field);
                        if (el) el.textContent = messages[0];
                        const input = document.getElementById('f-' + field.replace('_', '-'));
                        if (input) input.classList.add('input-error');
                    });
                } else if (res.status === 429) {
                    alert('Hiciste demasiados intentos seguidos. Esperá un minuto y volvé a intentar.');
                } else {
                    alert('Ocurrió un error inesperado. Por favor intentá de nuevo.');
                }
            } catch {
                alert('Error de conexión. Verificá tu internet e intentá de nuevo.');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Enviar solicitud';
            }
        });

        function validateForm() {
            clearErrors();
            let valid = true;

            const required = [
                { id: 'f-nombre',       errorId: 'error-nombre',       msg: 'El nombre es requerido.' },
                { id: 'f-apellido',     errorId: 'error-apellido',     msg: 'El apellido es requerido.' },
                { id: 'f-nombre-local', errorId: 'error-nombre_local', msg: 'El nombre del local es requerido.' },
                { id: 'f-direccion',    errorId: 'error-direccion',    msg: 'La dirección es requerida.' },
                { id: 'f-cuit',         errorId: 'error-cuit',         msg: 'El CUIT es requerido.' },
                { id: 'f-email',        errorId: 'error-email',        msg: 'El correo electrónico es requerido.' },
                { id: 'f-telefono',     errorId: 'error-telefono',     msg: 'El teléfono es requerido.' },
                { id: 'f-localidad',    errorId: 'error-localidad',    msg: document.getElementById('f-localidad').disabled
                    ? 'Elegí la dirección de la lista de sugerencias para completar el barrio.'
                    : 'Seleccioná una localidad.' },
            ];

            required.forEach(({ id, errorId, msg }) => {
                const el = document.getElementById(id);
                if (!el.value.trim()) {
                    document.getElementById(errorId).textContent = msg;
                    el.classList.add('input-error');
                    valid = false;
                }
            });

            const emailEl = document.getElementById('f-email');
            if (emailEl.value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailEl.value)) {
                document.getElementById('error-email').textContent = 'Ingresá un email válido.';
                emailEl.classList.add('input-error');
                valid = false;
            }

            const cuitEl = document.getElementById('f-cuit');
            if (cuitEl.value.trim() && !/^\d{11}$/.test(cuitEl.value.replace(/[\s.\-]+/g, ''))) {
                document.getElementById('error-cuit').textContent = 'El CUIT tiene que tener 11 dígitos (por ejemplo, 30-71234567-8).';
                cuitEl.classList.add('input-error');
                valid = false;
            }

            const telEl = document.getElementById('f-telefono');
            if (telEl.value && !/^[\d\s\-\+\(\)]{6,20}$/.test(telEl.value)) {
                document.getElementById('error-telefono').textContent = 'Ingresá un teléfono válido.';
                telEl.classList.add('input-error');
                valid = false;
            }

            return valid;
        }

        function clearErrors() {
            document.querySelectorAll('.field-error').forEach(el => el.textContent = '');
            document.querySelectorAll('.input-error').forEach(el => el.classList.remove('input-error'));
        }

        function handleContactSubmit() {
            const emailEl = document.getElementById('contact-email');
            if (!emailEl.value || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailEl.value)) {
                emailEl.style.borderColor = '#e53e3e';
                return;
            }
            emailEl.style.borderColor = '';
            document.getElementById('contact-success').classList.remove('hidden');
            emailEl.value = '';
        }

        // === Scroll animations ===
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('visible');
                }
            });
        }, { threshold: 0.1 });

        document.querySelectorAll('.step, .testimonial-card, .stat-item, .feature-item').forEach(el => {
            el.classList.add('fade-in');
            observer.observe(el);
        });
    </script>

    {{-- CU015: buscador de direcciones (Google Places, API nueva) + mapa con pin arrastrable.
         Sin GOOGLE_MAPS_BROWSER_KEY el campo queda como texto y el backend geocodifica la dirección. --}}
    <script>
        (function () {
            const BARRIOS = @json(\App\Support\BarriosCaba::all());
            const CABA = { south: {{ \App\Services\Geo\CabaBounds::SOUTH }}, north: {{ \App\Services\Geo\CabaBounds::NORTH }}, west: {{ \App\Services\Geo\CabaBounds::WEST }}, east: {{ \App\Services\Geo\CabaBounds::EAST }} };

            const input = document.getElementById('f-direccion');
            const list = document.getElementById('direccion-sugerencias');
            const hint = document.getElementById('direccion-hint');
            const error = document.getElementById('error-direccion');
            const lat = document.getElementById('f-latitude');
            const lng = document.getElementById('f-longitude');
            const barrio = document.getElementById('f-localidad');
            const mapWrap = document.getElementById('direccion-mapa-wrap');

            const sinTildes = (t) => (t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
            const enCaba = (la, ln) => la >= CABA.south && la <= CABA.north && ln >= CABA.west && ln <= CABA.east;

            function setCoords(la, ln) { lat.value = la.toFixed(7); lng.value = ln.toFixed(7); }
            // Con el buscador, el barrio depende de la dirección elegida: si cambia, se borra.
            function clearCoords() {
                lat.value = ''; lng.value = ''; mapWrap.classList.add('hidden');
                if (barrio.disabled) barrio.value = '';
                hint.textContent = 'Elegí tu dirección de la lista para ubicar el local en el mapa.';
            }

            // Si edita la dirección a mano después de elegirla, las coordenadas ya no valen:
            // se borran y el backend la geocodifica al enviar.
            input.addEventListener('input', clearCoords);
            window.resetUbicacion = () => { clearCoords(); closeList(); };

            function closeList() { list.classList.add('hidden'); list.innerHTML = ''; input.setAttribute('aria-expanded', 'false'); }

            window.initUbicacion = async function () {
                let places, mapsLib, markerLib;
                try {
                    [places, mapsLib, markerLib] = await Promise.all([
                        google.maps.importLibrary('places'),
                        google.maps.importLibrary('maps'),
                        google.maps.importLibrary('marker'),
                    ]);
                } catch (e) {
                    console.warn('Google Maps no disponible; la dirección se ubica al enviar.', e);
                    return;
                }

                let session = new places.AutocompleteSessionToken();
                let map = null, marker = null, timer = null, current = [], active = -1;

                function showMap(la, ln) {
                    mapWrap.classList.remove('hidden');
                    const pos = { lat: la, lng: ln };
                    if (!map) {
                        map = new mapsLib.Map(document.getElementById('direccion-mapa'), {
                            center: pos, zoom: 17, mapId: 'DEMO_MAP_ID',
                            streetViewControl: false, mapTypeControl: false, fullscreenControl: false,
                        });
                        marker = new markerLib.AdvancedMarkerElement({ map, position: pos, gmpDraggable: true, title: 'Tu local' });
                        marker.addListener('dragend', () => {
                            const p = marker.position;
                            const la2 = typeof p.lat === 'function' ? p.lat() : p.lat;
                            const ln2 = typeof p.lng === 'function' ? p.lng() : p.lng;
                            if (!enCaba(la2, ln2)) {
                                error.textContent = 'El pin tiene que quedar dentro de CABA.';
                                marker.position = { lat: parseFloat(lat.value), lng: parseFloat(lng.value) };
                                return;
                            }
                            error.textContent = '';
                            setCoords(la2, ln2);
                        });
                    } else {
                        map.setCenter(pos);
                        marker.position = pos;
                    }
                }

                function render() {
                    list.innerHTML = '';
                    current.forEach((s, i) => {
                        const p = s.placePrediction;
                        const li = document.createElement('li');
                        li.setAttribute('role', 'option');
                        li.id = 'direccion-op-' + i;
                        li.className = i === active ? 'active' : '';
                        const main = document.createElement('strong');
                        main.textContent = p.mainText ? p.mainText.toString() : p.text.toString();
                        const sec = document.createElement('span');
                        sec.textContent = p.secondaryText ? p.secondaryText.toString() : '';
                        li.append(main, sec);
                        li.addEventListener('mousedown', (ev) => { ev.preventDefault(); choose(i); });
                        list.appendChild(li);
                    });
                    const open = current.length > 0;
                    list.classList.toggle('hidden', !open);
                    input.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (active >= 0) input.setAttribute('aria-activedescendant', 'direccion-op-' + active);
                }

                async function search(text) {
                    try {
                        const { suggestions } = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                            input: text,
                            sessionToken: session,
                            includedRegionCodes: ['ar'],
                            locationRestriction: CABA,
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
                    render();
                }

                async function choose(i) {
                    const prediction = current[i] && current[i].placePrediction;
                    closeList();
                    if (!prediction) return;

                    const place = prediction.toPlace();
                    await place.fetchFields({ fields: ['formattedAddress', 'location', 'addressComponents'] });
                    session = new places.AutocompleteSessionToken(); // la sesión termina al elegir

                    const comp = (type) => (place.addressComponents || []).find((c) => c.types.includes(type));
                    const calle = comp('route'), altura = comp('street_number');
                    const la = place.location.lat(), ln = place.location.lng();

                    const provincia = comp('administrative_area_level_1');
                    if (!enCaba(la, ln) || (provincia && !/ciudad aut[oó]noma/i.test(provincia.longText))) {
                        clearCoords();
                        error.textContent = 'La dirección tiene que estar en CABA.';
                        return;
                    }

                    input.value = calle ? (calle.longText + (altura ? ' ' + altura.longText : '')) : (place.formattedAddress || '').split(',')[0];
                    error.textContent = altura ? '' : 'Agregá la altura de la calle (por ejemplo: Av. Corrientes 1234).';
                    input.classList.toggle('input-error', !altura);
                    setCoords(la, ln);
                    showMap(la, ln);

                    // Barrio: Google lo da como sublocality o neighborhood; se elige solo si es uno de los 48.
                    const candidato = [comp('sublocality_level_1'), comp('sublocality'), comp('neighborhood')]
                        .filter(Boolean).map((c) => sinTildes(c.longText));
                    const match = BARRIOS.find((b) => candidato.includes(sinTildes(b)));
                    barrio.value = match || '';
                    document.getElementById('error-localidad').textContent = match ? '' : 'No pudimos reconocer el barrio de esa dirección. Probá con otra altura o una calle cercana.';
                    hint.textContent = match ? 'Listo. Revisá el pin en el mapa.' : '';
                }

                input.addEventListener('input', () => {
                    clearTimeout(timer);
                    const text = input.value.trim();
                    if (text.length < 3) { closeList(); return; }
                    timer = setTimeout(() => search(text), 250);
                });
                input.addEventListener('keydown', (e) => {
                    if (list.classList.contains('hidden')) return;
                    if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, current.length - 1); render(); }
                    else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); render(); }
                    else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); choose(active); }
                    else if (e.key === 'Escape') { closeList(); }
                });
                input.addEventListener('blur', () => setTimeout(closeList, 150));
            };
        })();
    </script>
    @if (config('services.google.maps_browser_key'))
    <script async src="https://maps.googleapis.com/maps/api/js?key={{ urlencode(config('services.google.maps_browser_key')) }}&loading=async&language=es&region=AR&callback=initUbicacion"></script>
    @endif
</body>

</html>
