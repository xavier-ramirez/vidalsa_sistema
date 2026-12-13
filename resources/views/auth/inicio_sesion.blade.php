<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema de Gestión de Maquinaria - Inicio de Sesión</title>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Solo modo claro. El porqué, en :root de estilos_globales.css. Esta vista tiene su
         PROPIO <head> (no extiende estructura_base), por eso lo declara aparte. --}}
    <meta name="color-scheme" content="light">
    @include('layouts.partials.fuentes')
    <link rel="stylesheet" href="{{ asset('css/maquinaria/inicio_sesion.css') }}?v={{ @filemtime(public_path('css/maquinaria/inicio_sesion.css')) }}">
    <style>
        /* Force hide browser default password reveal button - Inline Critical CSS */
        input[type='password']::-ms-reveal,
        input[type='password']::-ms-clear {
            display: none !important;
        }
        input[type='password']::-webkit-contacts-auto-fill-button,
        input[type='password']::-webkit-credentials-auto-fill-button {
            visibility: hidden;
            display: none !important;
            pointer-events: none;
            height: 0;
            width: 0;
            margin: 0;
        }
    </style>
</head>
<body>
    <!-- Preloader / Splash Screen -->
    <div id="loginPreloader" class="preloader">
        <div class="preloader-content">
            <img class="preloader-logo" src="{{ asset('images/maquinaria/logo.webp') }}" alt="Logo Vidalsa">
            <div class="spinner-circle"></div>
        </div>
    </div>

    <div class="login-container">
        <!-- Figuras geométricas (nuevo diseño), compartidas con el menú vía background_svg. -->
        @include('partials.background_svg')

        <!-- Título, encima del panel de la foto -->
        <div class="page-title-container">
            <h1 class="page-title">
                <span class="page-title-line1">Sistema de Gestión de</span>
                <span class="page-title-line2">Equipos Operacionales</span>
            </h1>
            
            <div class="features-container">
                <div class="feature-card">
                    <i class="material-icons feature-card-icon">description</i>
                    <span class="feature-text">Acceso a Documentación</span>
                </div>
                <div class="feature-card">
                    <i class="material-icons feature-card-icon">location_on</i>
                    <span class="feature-text">Estado y Ubicación</span>
                </div>
                <div class="feature-card">
                    <i class="material-icons feature-card-icon">engineering</i>
                    <span class="feature-text">Control de Mantenimiento</span>
                </div>
            </div>
        </div>

        <!-- Foto: panel derecho de arriba abajo (inicio_sesion.css) -->
        <div class="machinery-fixed-bottom">
            <div>
                {{-- SIN loading="lazy". Esta imagen esta en position:absolute; bottom:0, o sea
                     DENTRO del primer viewport en escritorio: no hay que bajar para verla. Con
                     lazy el navegador la trata como diferida y vuelve a decidir si la pide cada
                     vez que la pestaña recupera visibilidad; al volver de otra pestaña salia
                     todo menos la maquinaria y aparecia unos segundos despues. Lazy solo ayuda
                     con lo que esta por debajo del pliegue.

                     decoding="async" para que decodificarla no retrase el pintado del
                     formulario, y fetchpriority="high": ocupa media pantalla y debe salir ya
                     (con "low" llegaba la ultima).

                     Las fotos son TODAS las de resources/fotos_login/ (misma proporcion: 1600x912);
                     para quitar o agregar una basta con el archivo. Fuera de public/ para que
                     solo las entregue la ruta /foto-login (ver routes/web.php), que no responde
                     al abrir el enlace directo. Elige el navegador y no
                     Blade: el Service Worker sirve '/' desde su cache, asi que una foto elegida
                     aqui se quedaria fija. Sin src en el HTML: el CSS esconde esta zona por
                     debajo de 769px y el telefono no debe descargar una foto que no ve. --}}
                <img id="fotoLogin" width="1600" height="912" alt="Maquinaria Vidalsa" decoding="async" fetchpriority="high">
                <script>
                (function () {
                    // Disuasion para no guardar la pagina con sus fotos: clic derecho (menos en
                    // los campos, que lo usan para pegar), Ctrl+S, Ctrl+U y herramientas.
                    document.addEventListener('contextmenu', function (e) {
                        if (!e.target.closest('input')) e.preventDefault();
                    });
                    document.addEventListener('keydown', function (e) {
                        var ctrl = e.ctrlKey || e.metaKey;
                        var tecla = (e.key || '').toLowerCase(); // el autocompletado dispara keydown sin key
                        if (e.key === 'F12' || (ctrl && (tecla === 's' || tecla === 'u'))
                            || (ctrl && e.shiftKey && /^[ijc]$/.test(tecla))) e.preventDefault();
                    });

                    var fotos = @json(\App\Support\FotosLogin::urls());
                    var img = document.getElementById('fotoLogin');
                    var escritorio = window.matchMedia('(min-width: 769px)');
                    var total = fotos.length;
                    var fallidas = 0;

                    // Cada carga del login = la siguiente foto. Sin sessionStorage: la PWA conserva
                    // la ventana al cerrar sesion y con el se quedaba siempre en la misma.
                    var ultima = NaN;
                    try { ultima = parseInt(localStorage.getItem('login_foto'), 10); } catch (e) {}
                    var inicio = isNaN(ultima) ? Math.floor(Math.random() * total) : ultima + 1;

                    function actual() { return (inicio + fallidas) % total; }
                    // Oculta aqui y no en el CSS: una pagina vieja servida por el SW con el CSS nuevo
                    // nunca pondria la clase y se quedaria sin foto.
                    function pintar() { img.style.opacity = 0; img.src = fotos[actual()]; }
                    function entrar() { img.style.opacity = ''; img.classList.add('foto-lista'); }

                    // Sin red o sin esa foto: prueba las demas, alguna esta guardada en cache.
                    img.onerror = function () {
                        fallidas++;
                        if (fallidas < total) pintar(); else img.style.display = 'none';
                    };
                    // Guarda solo la que cargo y deja lista la siguiente para abrir al instante.
                    img.onload = function () {
                        (img.decode ? img.decode() : Promise.resolve()).then(entrar, entrar);
                        try { localStorage.setItem('login_foto', actual()); } catch (e) {}
                        var siguiente = fotos[(actual() + 1) % total];
                        setTimeout(function () { new Image().src = siguiente; }, 1500);
                    };

                    if (!total) { img.style.display = 'none'; return; }
                    if (escritorio.matches) { pintar(); return; }
                    escritorio.addEventListener('change', function alCrecer(e) {
                        if (!e.matches) return;
                        escritorio.removeEventListener('change', alCrecer);
                        pintar();
                    });
                })();
                </script>
            </div>
        </div>

        <div class="login-container-float-center">
            {{-- Figuras geométricas ARRIBA de la tarjeta, ancladas a ella (bottom:100%).
                 Solo se muestran en móvil (en escritorio las de arriba van en background_svg). --}}
            <div class="login-figs-arriba" aria-hidden="true">
                <svg viewBox="0 0 400 80" preserveAspectRatio="xMidYMax meet" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="55" cy="45" r="20" fill="none" stroke="#0067b1" stroke-width="3" opacity="0.40"/>
                    <circle cx="55" cy="45" r="11" fill="none" stroke="#0067b1" stroke-width="3" opacity="0.50"/>
                    <circle cx="120" cy="22" r="6" fill="#00004d" opacity="0.40"/>
                    <rect x="170" y="30" width="28" height="28" rx="7" fill="none" stroke="#00004d" stroke-width="3" opacity="0.34" transform="rotate(15 184 44)"/>
                    <path d="M255 32 h18 M264 23 v18" stroke="#0067b1" stroke-width="3" opacity="0.45"/>
                    <polygon points="315,68 349,68 332,40" fill="#0067b1" opacity="0.30"/>
                    <circle cx="365" cy="30" r="6" fill="#00004d" opacity="0.40"/>
                </svg>
            </div>

            <div class="login-container-logo">
                <img class="logo-login" src="{{ asset('images/maquinaria/logo.webp') }}" alt="Vidalsa Logo">
            </div>

            <div class="login-container-form">
                <form id="loginForm" action="{{ route('login.post') }}" method="POST">

                    @csrf
                    <div class="form-group">
                        <div class="custom-form-field">
                            <input type="text" name="login_identifier" id="login_identifier" class="custom-input" placeholder=" " required autocomplete="off" value="{{ old('login_identifier') }}">
                            <label for="login_identifier" class="custom-label">Correo corporativo</label>
                        </div>
                    </div>
                    <div class="form-group">
                        <div class="custom-form-field password-field">
                            <input type="password" name="password" id="password" class="custom-input" placeholder=" " required autocomplete="off">
                            <button type="button" class="password-toggle" aria-label="Mostrar contraseña" onclick="togglePassword()">
                                <span id="passwordToggleIcon">
                                    <svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>
                                </span>
                            </button>
                            <label for="password" class="custom-label">Contraseña</label>
                        </div>
                    </div>
                    @error('login_error')
                        <div class="login-alert">
                            <i class="material-icons">error_outline</i>
                            <span>{{ $message }}</span>
                        </div>
                    @enderror
                    <div class="button-login-container">
                        <button type="submit" id="btnOnlineLogin" class="btn-maquinaria-primary">Iniciar sesión</button>
                    </div>
                    <div id="btnBiometricLogin" style="display:none;flex-direction:column;align-items:center;gap:4px;margin-top:16px;cursor:pointer;">
                        <i class="material-icons" style="font-size:48px;color:#00004d;transition:transform 0.15s ease;">fingerprint</i>
                        <span id="bioLabel" style="font-size:11px;font-weight:600;color:#6e7781;letter-spacing:0.2px;">Identificación biométrica</span>
                    </div>
                    {{-- Sin servidor y con una sesión anterior en este equipo: «Iniciar sesión»
                         entra con lo guardado aquí, y esto lo dice antes de pulsar. La pinta
                         refrescarAccesos() en offline-auth.js. --}}
                    {{-- text-wrap:balance: el navegador reparte el texto en líneas parejas (antes
                         quedaba «equipo.» sola en la segunda línea), en cualquier ancho. --}}
                    <div id="loginSinRedNota" style="display:none;margin-top:10px;color:#b45309;font-size:12.5px;text-align:center;font-weight:600;text-wrap:balance;">
                        Sin internet: entrarás con los datos guardados en este equipo.
                    </div>
                    <div id="offlineLoginMsg" style="display:none;margin-top:20px;color:#b45309;font-size:12.5px;text-align:center;font-weight:600;white-space:pre-line;text-wrap:balance;"></div>
                </form>
            </div>
            {{-- Figuras geométricas ABAJO de la tarjeta — ancladas a la propia tarjeta
                 (position:absolute; top:100%) para que SIEMPRE queden justo debajo, sin que la
                 tarjeta las tape, sin importar el alto de la pantalla (la tarjeta va centrada). --}}
            <div class="login-figs-abajo" aria-hidden="true">
                <svg viewBox="0 0 400 120" preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg">
                    <circle cx="48" cy="58" r="22" fill="none" stroke="#0067b1" stroke-width="3" opacity="0.40"/>
                    <circle cx="48" cy="58" r="12" fill="none" stroke="#0067b1" stroke-width="3" opacity="0.50"/>
                    <circle cx="112" cy="30" r="6" fill="#00004d" opacity="0.40"/>
                    <rect x="160" y="40" width="32" height="32" rx="8" fill="none" stroke="#00004d" stroke-width="3" opacity="0.34" transform="rotate(15 176 56)"/>
                    <path class="fig-extra" d="M245 42 h20 M255 32 v20" stroke="#0067b1" stroke-width="3" opacity="0.45"/>
                    <polygon class="fig-extra" points="300,92 336,92 318,60" fill="#0067b1" opacity="0.30"/>
                    <polygon class="fig-extra" points="360,50 380,61 380,83 360,94 340,83 340,61" fill="none" stroke="#00004d" stroke-width="3" opacity="0.30"/>
                    <circle class="fig-extra" cx="210" cy="95" r="6" fill="#00004d" opacity="0.40"/>
                </svg>
            </div>
        </div>
    </div>
</body>
<script>
    function togglePassword() {
        const input = document.getElementById('password');
        const iconSpan = document.getElementById('passwordToggleIcon');
        if (!input || !iconSpan) return;
        if (input.type === 'password') {
            input.type = 'text';
            iconSpan.innerHTML = '<svg viewBox="0 0 24 24"><path d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.44-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7zM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27zM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2zm4.31-.78l3.15 3.15.02-.16c0-1.66-1.34-3-3-3l-.17.01z"/></svg>';
        } else {
            input.type = 'password';
            iconSpan.innerHTML = '<svg viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>';
        }
    }
    // Guard anti-preloader-pegado: independiente de DOMContentLoaded, corre apenas
    // el navegador ejecuta este script (muy al inicio de la carga). Si a los 4 s el
    // preloader sigue de pie (CSS lento desde el cache del Service Worker, servidor que no
    // contesta mientras se confirma una sesión abierta —esperarSesion—, etc.) lo oculta a la
    // fuerza — nunca debe quedar el usuario viendo solo el logo sin
    // poder llegar al formulario.
    // EXCEPTO con un login EN CURSO (_loginEnCurso): ahí el spinner debe seguir
    // hasta el redirect o el error — sin esta condición, un login de >4s quitaba
    // el spinner, se veía el formulario un instante y recién después el menú.
    window._loginEnCurso = false;
    // La app se cerró con la sesión abierta (marca de estructura_base) y no se llega por una
    // salida (?aviso=): lo más probable es que siga abierta. El logo se queda hasta que
    // precalentarCsrf lo confirme y lleve al menú (__yendoAlMenu); si no hay sesión, sale el
    // formulario. Así no se ve el login unos segundos antes de saltar al menú.
    const esperarSesion = (function () {
        try {
            return localStorage.getItem('vidalsa_sesion_abierta') === '1' && !/[?&]aviso=/.test(window.location.search);
        } catch (e) { return false; }
    })();
    window.__yendoAlMenu = false;
    // Punto ÚNICO que muestra u oculta el spinner del inicio de sesión (.fade-out lleva
    // visibility:hidden: oculto no tapa clics). Lo usan el formulario, la huella, los
    // mensajes y la vuelta desde el bfcache.
    window.spinnerLogin = function (ver) {
        var pl = document.getElementById('loginPreloader');
        if (!pl) return;
        if (ver) { pl.classList.remove('fade-out'); pl.style.display = 'flex'; }
        else pl.classList.add('fade-out');
    };
    setTimeout(function () {
        if (!window._loginEnCurso && !window.__yendoAlMenu) window.spinnerLogin(false);
    }, 4000);
    // Punto ÚNICO de salida de esta pantalla con una sesión que ya estaba abierta (precalentarCsrf)
    // o que se recuperó (offline-auth.js · reanudarEnElLogin): con el logo encima y sin aceptar
    // otro inicio de sesión. Antes saltaba sin spinner y, si el formulario ya se veía (servidor
    // lento al reabrir la app), un clic recién dado parecía no hacer nada.
    window.irDesdeLogin = function (url) {
        window.__yendoAlMenu = true;
        window.spinnerLogin(true);
        window.marcarLoginReciente();
        window.location.replace(url);
    };

    // El formulario se limpia YA (este script va después del </form>), no en DOMContentLoaded: ese
    // evento espera a los scripts defer y, recién desplegado o con red lenta, llegaba después de
    // que el seguro de 4 s mostrara el formulario: borraba lo que la persona ya había escrito y el
    // clic en «Iniciar sesión» no hacía nada (clave vacía, required).
    (function () { const f = document.getElementById('loginForm'); if (f) f.reset(); })();

    document.addEventListener('DOMContentLoaded', () => {
        if (!esperarSesion) window.spinnerLogin(false);
        else primerToken.then(function () { if (!window.__yendoAlMenu) window.spinnerLogin(false); });

        // Estamos en el login: limpia cualquier bandera "login reciente" que haya
        // quedado de un intento fallido/cancelado, para que no suprima el spinner
        // general en una página autenticada posterior.
        try { sessionStorage.removeItem('vidalsaJustLoggedIn'); } catch (e) {}

        // NO recargamos la página periódicamente para "refrescar el CSRF": el submit YA hace un
        // handshake /refresh-csrf + reintento automático ante un 419 (ver más abajo), que se
        // autocura si el token de invitado caducó por sesión corta. El reload periódico era
        // redundante y, con un SESSION_LIFETIME corto, recaía a media sesión borrando lo
        // tecleado y reiniciando la precarga WebAuthn. Eliminado.

        const inputs = document.querySelectorAll('.custom-input');
        const checkValue = (input) => {
            if (input.value.trim() !== "") input.classList.add('has-value');
            else input.classList.remove('has-value');
        };
        inputs.forEach(input => {
            checkValue(input);
            input.addEventListener('input', () => checkValue(input));
            input.addEventListener('change', () => checkValue(input));
            input.addEventListener('blur', () => checkValue(input));
            input.addEventListener('focus', () => checkValue(input));
        });
        setTimeout(() => inputs.forEach(input => checkValue(input)), 300);
        setTimeout(() => inputs.forEach(input => checkValue(input)), 1000);
    });

    // Punto ÚNICO para la bandera que consume estructura_base en la primera carga
    // tras el login (para NO mostrar el spinner general: el logo ya cubrió la
    // transición). Centraliza la clave 'vidalsaJustLoggedIn'.
    window.marcarLoginReciente = function () {
        try { sessionStorage.setItem('vidalsaJustLoggedIn', '1'); } catch (e) {}
    };

    // ÚNICO sitio que escribe #offlineLoginMsg: muestra el mensaje y apaga el spinner. Lo
    // usan el aviso "sin conexión", los errores de credenciales, el login biométrico y
    // —por eso es global— offline-auth.js, que antes tenía su propia versión a medias del
    // mismo <div>.
    // `rojo`: los avisos de sesión cerrada (?aviso=, abajo) van en rojo; el resto en ámbar.
    // El color se pone en cada llamada porque el <div> es el mismo para todos los mensajes.
    window.mostrarMsgLogin = function (texto, rojo) {
        if (window.__yendoAlMenu) return; // ya se va (irDesdeLogin): ni mensaje ni quitar el logo
        window._loginEnCurso = false; // el intento terminó: el guard de 4s vuelve a aplicar
        window.spinnerLogin(false);
        const msg = document.getElementById('offlineLoginMsg');
        if (msg) { msg.textContent = texto; msg.style.color = rojo ? '#dc2626' : '#b45309'; msg.style.display = 'block'; }
        // Un aviso a la vez: con el mensaje puesto, la nota «Sin internet» (dice lo mismo) se
        // quita. La decide su único dueño, refrescarAccesos (offline-auth.js).
        if (window.OfflineAuth && window.OfflineAuth.refrescarAccesos) window.OfflineAuth.refrescarAccesos();
    };
    // Sin servidor y con una sesión anterior en este equipo (lo dicen el aviso de la URL y
    // avisarSinConexion): un solo texto.
    const TEXTO_SIN_CONEXION = 'Sin conexión.\nEscribe tu clave para entrar con los datos guardados en este equipo.';
    // Avisos que llegan por la URL (?aviso=). Los mandan el middleware ValidarSesionUnica
    // y los handlers de sesión caducada de bootstrap/app.php. Van en la URL y no en flash
    // porque esta pantalla se sirve desde el caché del Service Worker: un flash se
    // consumía en el servidor sin que nadie lo llegara a pintar. Se muestran por el mismo
    // canal que el resto de los mensajes y se limpia la URL para que no reaparezcan al
    // recargar o al volver atrás.
    //
    // Cualquier aviso puede llegar con "_pendientes" detrás (lo añade el interceptor de
    // fetch cuando queda algo en la bandeja sin internet): se muestra el
    // motivo y además que esos cambios siguen guardados. Una sola frase para lo pendiente,
    // en vez de un texto entero repetido por cada motivo. Cada frase va en su línea (\n +
    // white-space:pre-line en #offlineLoginMsg): qué pasó arriba, qué hacer abajo.
    (function mostrarAvisoDeUrl() {
        const AVISOS = {
            sesion_expirada:  'Tu sesión expiró por seguridad.\nInicia sesión de nuevo.',
            clave_cambiada:   'Tu clave cambió.\nInicia sesión con la nueva.',
            usuario_inactivo: 'Tu usuario fue desactivado.\nContacta al administrador.',
            inactividad:      'Tu sesión se cerró por inactividad.\nInicia sesión de nuevo.',
            // Trabajó sin conexión y el acceso guardado ya no alcanzó para reconectar (fetch_interceptor.js).
            volvio_conexion:  'Volvió la conexión.\nInicia sesión con tu clave para seguir.',
            // Se abrió una página interna sin internet y sin haber escrito la clave (la PC reabre
            // las pestañas de ayer): sin la clave no se abren los datos guardados (llave-local.js).
            sin_conexion:     TEXTO_SIN_CONEXION,
            // «Salir» (window.salirDelSistema): solo se dice algo si quedó algo sin subir.
            salida:           ''
        };
        const PENDIENTES = '\nTus cambios sin subir siguen guardados: al entrar se suben solos.';
        var clave;
        try { clave = new URLSearchParams(window.location.search).get('aviso'); } catch (e) { return; }
        if (!clave) return;
        const conPendientes = /_pendientes$/.test(clave);
        const motivo = clave.replace(/_pendientes$/, '');
        // hasOwnProperty y no `in`: `in` también acepta 'toString' y compañía (?aviso=toString).
        if (!Object.prototype.hasOwnProperty.call(AVISOS, motivo)) return;
        // Viene de salir (el cierre automático de partials/session_timeout o el botón «Salir»,
        // los dos por window.salirDelSistema): ver precalentarCsrf, que termina de cerrar la
        // sesión en el servidor si seguía abierta porque el POST /logout no llegó (sin red).
        // __cierreToken: el token de la sesión que se cerró (lo deja salirDelSistema en esta
        // pestaña). Con él el servidor cierra SOLO esa: si mientras tanto se volvió a entrar
        // (aquí o en otra pestaña), la sesión abierta es otra y no se toca. Se lee una vez.
        if (motivo === 'inactividad' || motivo === 'salida') {
            try {
                window.__cierreToken = sessionStorage.getItem('vidalsa_cierre_token');
                sessionStorage.removeItem('vidalsa_cierre_token');
            } catch (e) {}
            window.__cierrePendiente = !!window.__cierreToken;
        }
        // El texto se pinta cuando el DOM ya tiene el <div>; el guard del preloader lo
        // apaga solo porque mostrarMsgLogin lo oculta.
        const texto = (AVISOS[motivo] + (conPendientes ? PENDIENTES : '')).trim();
        if (texto) document.addEventListener('DOMContentLoaded', function () {
            mostrarMsgLogin(texto, !!AVISOS[motivo]);
        });
        try { window.history.replaceState({}, '', window.location.pathname); } catch (e) {}
    })();

    // El servidor contestó, pero con un error (o una página que no es la suya).
    function avisarServidorConError() {
        if (window.OfflineAuth) window.OfflineAuth.descartar();
        mostrarMsgLogin('El servidor no respondió bien.\nIntenta de nuevo en un momento.');
    }
    // Aviso "sin conexión": evita que el navegador muestre su página de error (la
    // "boba fea") cuando el login no puede contactar al servidor. Con una sesión anterior
    // en este equipo se entra igual escribiendo la clave (lo llama también la huella cuando
    // no pudo abrir lo guardado). Sin ella (nunca entró aquí escribiendo la clave con internet,
    // o el teléfono borró los datos del sitio) se dice qué hacer para tenerla.
    function avisarSinConexion() {
        mostrarMsgLogin(window.OfflineAuth && window.OfflineAuth.tieneOffline()
            ? TEXTO_SIN_CONEXION
            : 'Sin conexión.\nPara entrar sin internet, entra antes una vez con internet escribiendo tu clave.');
    }

    // Punto ÚNICO que escribe el token CSRF. Valida que lo recibido SEA un token (y no el
    // HTML de una página de error) y lo aplica a los DOS sitios que lo usan: el input
    // oculto del formulario y el <meta name="csrf-token"> que lee window.getCsrf()
    // (dom_helpers.js). Antes solo se refrescaba el input: el <meta> se quedaba con el
    // token rancio del HTML que sirve el Service Worker, así que cualquier llamada por
    // apiFetch desde esta pantalla salía con un token caducado.
    function aplicarTokenCsrf(token) {
        token = (token || '').trim();
        if (!token || token.length >= 100 || token.indexOf('<') !== -1) return;
        var form = document.getElementById('loginForm');
        var input = form && form.querySelector('input[name="_token"]');
        if (input) input.value = token;
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', token);
    }

    // ── Precalentar sesión + token CSRF ANTES de que el usuario pulse "Entrar" ──
    // El HTML del login sale de la caché del Service Worker (bajado sin cookies) o lleva
    // abierto un rato, así que su token CSRF puede venir de una sesión de invitado que no existe
    // o ya caducó (SESSION_LIFETIME corto + pestaña abierta un rato). Con ese token viejo, el
    // primer POST daba 419 y, aunque el submit reintenta, a veces caían DOS 419
    // seguidos → window.location.reload(): el usuario veía el spinner irse y tenía
    // que pulsar el botón otra vez para entrar. Pidiendo el token fresco al cargar
    // (y al volver a la pestaña) la sesión queda viva y el primer clic ya entra.
    // Reutiliza el mismo handshake /refresh-csrf del submit (no-store, excluido del SW).
    // NUNCA pisar el token mientras hay un submit en vuelo: el submit hace su PROPIO
    // handshake y arma el FormData justo después. Si un precalentamiento aterrizaba en
    // medio, el POST salía con un token MÁS VIEJO → 419; y si el reintento pillaba otra
    // carrera, el segundo 419 hacía reload() y el usuario veía "presioné Entrar y no pasó
    // nada, tuve que darle otra vez". El guard va DOS VECES a propósito: al entrar (evita
    // la petición inútil) y antes de escribir (una petición YA en vuelo cuando empieza el
    // submit resolvería igual y pisaría el token bueno).
    //
    // Uno a la vez, y se corta al pulsar Entrar (cortarPrecalentar): sin cookie de sesión, su
    // respuesta trae una de invitado que, si llegara después de entrar, pisaría la sesión
    // recién abierta. Cortado no hace falta: el inicio de sesión pide su propio token.
    var precalentando = null;
    function cortarPrecalentar() {
        if (precalentando) precalentando.corta.abort();
        precalentando = null;
    }
    function precalentarCsrf() {
        if (!navigator.onLine) return Promise.resolve(); // sin red: el submit entra con lo guardado en el equipo
        if (window._loginEnCurso) return Promise.resolve();
        if (precalentando) return precalentando.promesa;
        const este = { corta: new AbortController() };
        // Con tope (petición y cuerpo): colgada, su promesa la reciben todos los que la esperan
        // (el canje del pase, la precarga de la huella) y se quedaban esperando para siempre.
        este.tope = setTimeout(function () { este.corta.abort(); }, 10000);
        precalentando = este;
        este.promesa = fetch('/refresh-csrf', { cache: 'no-store', credentials: 'same-origin', signal: este.corta.signal })
            .then(function (r) {
                if (!r.ok) return null;
                // El Service Worker sirve ESTA pantalla desde el caché aunque la sesión
                // siga abierta, así que un usuario ya autenticado se encuentra el login
                // otra vez. /refresh-csrf lo delata con X-Auth-Status y lo mandamos al
                // menú en vez de dejarlo teclear credenciales que no hacen falta.
                if (r.headers.get('X-Auth-Status') === 'authenticated') {
                    // EXCEPTO si se llega aquí por una salida (cierre por inactividad o «Salir»):
                    // entonces la sesión sigue abierta porque el POST /logout no llegó (red
                    // lenta o caída), y volver al menú era "se cerró la sesión y se abrió". Se cierra
                    // aquí y se sigue en el login. Hasta 3 intentos si la red también falla.
                    // Si el servidor dice que no la cerró, es OTRA sesión (se volvió a entrar):
                    // se deja y se va al menú. Nunca con un inicio de sesión en marcha.
                    if (window.__cierrePendiente && !window._loginEnCurso && (window.__intentosCierre || 0) < 3) {
                        window.__intentosCierre = (window.__intentosCierre || 0) + 1;
                        cerrarSesionEnServidor().then(function (cerrada) {
                            if (cerrada === false) window.__cierrePendiente = false;
                        }).finally(precalentarCsrf);
                        return null;
                    }
                    window.irDesdeLogin(@json(route('menu')));
                    return null;
                }
                // Sin sesión: la salida ya se completó y la marca se apaga.
                // Si quedara puesta, al volver a ESTA pestaña (visibilitychange / pageshow)
                // se cerraría la sesión que la persona abra después desde otra pestaña.
                window.__cierrePendiente = false;
                // Y la de sesión abierta (esperarSesion): la próxima vez sale el formulario directo.
                try { localStorage.removeItem('vidalsa_sesion_abierta'); } catch (e) {}
                return r.text();
            })
            .then(function (token) {
                if (token === null) return;
                if (window._loginEnCurso) return; // el submit manda: no le pises el token
                aplicarTokenCsrf(token);
            })
            .catch(function () {})
            .finally(function () { clearTimeout(este.tope); if (precalentando === este) precalentando = null; });
        return este.promesa;
    }
    // Mismo cierre que window.salirDelSistema (POST /logout, exenta de CSRF), con X-Solo-Sesion:
    // un cierre que llegue tarde, con la persona ya adentro otra vez, no saca la sesión nueva.
    // Devuelve si el servidor la cerró (undefined si no contestó); precalentarCsrf vuelve a
    // preguntar y confirma.
    function cerrarSesionEnServidor() {
        return fetch('/logout', {
            method: 'POST', credentials: 'same-origin', redirect: 'manual', cache: 'no-store',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Solo-Sesion': window.__cierreToken }
        }).then(function (r) { return r.json(); }).then(function (d) { return d.cerrada; }).catch(function () {});
    }
    // Promesa: la precarga de la huella espera a que el navegador ya tenga su cookie.
    const primerToken = precalentarCsrf();
    // Para el canje del pase (offline-auth.js · reanudarEnElLogin) y la precarga de la huella
    // (webauthn.js): no salen a la vez que este /refresh-csrf (ver reanudarEnElLogin).
    window.__primerToken = primerToken;
    window.precalentarLogin = precalentarCsrf;
    // Al volver de otra pestaña o del bfcache el token pudo caducar: refréscalo para
    // que el primer clic siga entrando a la primera.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') precalentarCsrf();
    });
    // Del bfcache (Atrás desde el menú) vuelve la página tal como se fue: con el spinner del
    // inicio de sesión que ya terminó y _loginEnCurso puesto, que además frenaba a
    // precalentarCsrf. Se apaga y se pregunta: con la sesión abierta lleva al menú.
    // El botón de la huella también vuelve como se fue («Verificando...» y sin responder).
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        window._loginEnCurso = false;
        window.__yendoAlMenu = false;
        window.spinnerLogin(false);
        restaurarBotonHuella();
        precalentarCsrf();
    });
    // Deja el botón de la huella listo para otro intento (tras uno que no acabó en
    // redirección, o al volver del bfcache).
    function restaurarBotonHuella() {
        const btn = document.getElementById('btnBiometricLogin');
        const label = document.getElementById('bioLabel');
        if (btn) { btn.style.pointerEvents = ''; btn.style.opacity = ''; }
        if (label) label.textContent = 'Identificación biométrica';
    }

    // Destino que el servidor devuelve cuando toca cambiar la clave obligatoriamente.
    // Se compara con data.redirect para NO guardar el verificador offline en ese caso:
    // esa clave está a punto de cambiar, así que nacería caducada.
    const RUTA_CAMBIO_CLAVE = @json(route('password.change'));

    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', function(e) {
            e.preventDefault(); // Stop native submission immediately
            // Un intento a la vez: Enter otra vez durante la espera (el spinner tapa los clics,
            // no el teclado) lanzaba un segundo intento que pisaba el verificador del primero.
            // Ya va al menú (la sesión seguía abierta): un login encima chocaría con esa sesión.
            if (window._loginEnCurso || window.__yendoAlMenu) return;

            // Limpia un mensaje previo y muestra el spinner. La bandera evita que el
            // guard de 4s lo oculte a mitad del intento (ver arriba); se limpia en
            // mostrarMsgLogin (todos los caminos de fallo pasan por ahí).
            window._loginEnCurso = true;
            cortarPrecalentar();
            const msgPrev = document.getElementById('offlineLoginMsg');
            if (msgPrev) msgPrev.style.display = 'none';
            window.spinnerLogin(true);

            // UN solo botón para con y sin internet. Sin servidor (sin red, o el inicio de
            // sesión normal no llega) se entra con lo guardado en el equipo si hubo una
            // sesión anterior aquí; si no, el aviso. El verificador a medio hacer se tira
            // dentro de entrarSinServidor: nadie validó esas credenciales.
            // Solo si offline-auth.js cargó entero (un archivo a medias o de otra versión dejaba
            // el spinner pegado al llamar a una función que no estaba).
            const off = (window.OfflineAuth && window.OfflineAuth.conServidor) ? window.OfflineAuth : null;
            function seguirSinServidor() {
                if (!(off && off.entrarSinServidor())) avisarSinConexion();
            }

            (off ? off.conServidor() : Promise.resolve(navigator.onLine)).then(function (hay) {
                if (!hay) { seguirSinServidor(); return; }

                // Deja LISTO el verificador OFFLINE (hash de correo+clave, nunca la clave en
                // texto) mientras va la petición, para que el PBKDF2 no añada espera. Solo se
                // guarda si el servidor CONFIRMA las credenciales (sincronizar(), más abajo);
                // si el intento falla se descarta y el verificador anterior queda intacto.
                if (off) {
                    off.preparar(
                        (document.getElementById('login_identifier') || {}).value,
                        (document.getElementById('password') || {}).value
                    );
                }

                // Bajón de red / servidor inalcanzable en el handshake O en el POST: NO se
                // navega (eso dispara la página de error del navegador): se sigue sin servidor.
                // Si el servidor SÍ contestó, pero con un error (503 al desplegar, 429, 500), no
                // es falta de red: entrar con lo guardado lo dejaría sin sesión allá y la
                // primera consulta lo sacaría. Se avisa y se reintenta.
                // Una precarga de la huella que ya iba (webauthn.js) termina antes: sin cookie viva,
                // su respuesta trae otra sesión de invitado y, cayendo entre el token y el POST, daba 419.
                // Y el canje del pase (offline-auth.js · reanudarEnElLogin) si va: si recupera la
                // sesión, se va a la página (irDesdeLogin) y este inicio de sesión no sale. Las dos
                // esperas con tope de 3 s: colgadas no pueden dejar el spinner pegado.
                const huellaEnVuelo = (typeof VidalsaWebAuthn !== 'undefined' && VidalsaWebAuthn.precargaEnVuelo) ? VidalsaWebAuthn.precargaEnVuelo() : null;
                const enVuelo = [huellaEnVuelo, window.__reanudando].filter(Boolean).map(function (p) { return Promise.resolve(p).catch(function () {}); });
                Promise.race([Promise.all(enVuelo), new Promise(function (listo) { setTimeout(listo, 3000); })]).then(function () {
                    if (window.__yendoAlMenu) return;
                    return intentarLogin(false);
                }).catch(function (error) {
                    console.error('Login failed:', error);
                    if (error && error.contesto) { avisarServidorConError(); return; }
                    seguirSinServidor();
                });
            });

            // La red con tope: con el wifi levantado y sin salida (la señal que va y viene) un
            // fetch no falla, se queda colgado minutos con el spinner encima. Pasado el tope
            // cuenta como sin servidor (el catch de intentarLogin, arriba).
            // `leer` saca el cuerpo DENTRO del tope (devuelve { r, v }): con la señal que va y viene
            // el cuerpo podía no llegar nunca después de las cabeceras y dejaba el spinner pegado con
            // _loginEnCurso puesto (los clics siguientes no hacían nada). El tope se quita al leerlo.
            function fetchConTope(url, opciones, ms, leer) {
                const corta = new AbortController();
                const tope = setTimeout(function () { corta.abort(); }, ms);
                return fetch(url, Object.assign({ signal: corta.signal }, opciones))
                    .then(function (r) { return Promise.resolve(leer(r)).then(function (v) { return { r: r, v: v }; }); })
                    .finally(function () { clearTimeout(tope); });
            }

            // Handshake + POST, con UN reintento automático si el primer intento da 419.
            // Antes ese 419 hacía reload() silencioso: el usuario veía "presioné Entrar
            // y no pasó nada" y tenía que darle Entrar otra vez. Ahora el segundo intento
            // (con cookie de sesión y token frescos de /refresh-csrf) sale solo.
            function intentarLogin(esReintento) {
                // 1. Handshake: pedir un token CSRF fresco.
                //    cache:'no-store' es OBLIGATORIO: el HTML del login se sirve desde la
                //    caché del Service Worker (token viejo); forzamos red para el token actual.
                return fetchConTope('/refresh-csrf', { cache: 'no-store', credentials: 'same-origin' }, 10000, function (response) {
                        if (!response.ok) throw Object.assign(new Error('HTTP ' + response.status), { contesto: true });
                        return response.text();
                    })
                    .then(function (x) {
                        const newToken = x.v;
                        // 2. Inyectar el token nuevo (mismo punto único que el precalentamiento).
                        aplicarTokenCsrf(newToken);
                        // 3. Enviar por FETCH (no navegación nativa): así un bajón de red en el
                        //    POST se atrapa en el .catch de abajo y NO dispara la página de
                        //    error del navegador — te quedas en el login para reintentar.
                        return fetchConTope(loginForm.action, {
                            method: 'POST',
                            body: new FormData(loginForm),
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                            credentials: 'same-origin',
                        }, 20000, function (resp) {
                            if (resp.status === 419) return null;
                            // Una respuesta que no es JSON (página 502/504 del proxy, portal del
                            // wifi) llega como null: antes recargaba sin decir nada. Un cuerpo CORTADO
                            // por el tope de una respuesta OK no es eso: el servidor ya abrió la sesión.
                            return resp.json().catch(function (e) {
                                return (resp.ok && e && e.name === 'AbortError') ? { cortado: true } : null;
                            });
                        }).then(function (x) {
                            const resp = x.r, data = x.v;
                            if (resp.status === 419) {
                                // CSRF expiró pese al handshake (sesión recién recreada).
                                if (!esReintento) return intentarLogin(true);
                                window.location.reload(); // segundo 419 seguido: último recurso
                                return;
                            }
                            // Aceptado pero el cuerpo no terminó de llegar: la cookie de la sesión ya está
                            // puesta. Al menú: si la sesión no quedó, el servidor lo devuelve aquí.
                            if (data && data.cortado) { window.irDesdeLogin(@json(route('menu'))); return; }
                            return Promise.resolve(data).then(function (data) {
                                if (resp.ok && data && data.success && data.redirect) {
                                    window.marcarLoginReciente();          // solo en éxito confirmado
                                    // El servidor validó ESTAS credenciales: recién ahora se
                                    // guardan como verificador de acceso sin conexión. Salvo
                                    // si toca cambiar la clave, que las invalidaría enseguida.
                                    // Si guardarlo falla se entra igual: la sesión ya está abierta.
                                    const off = window.OfflineAuth;
                                    if (!off) { window.location.href = data.redirect; return; }
                                    if (data.redirect === RUTA_CAMBIO_CLAVE) off.descartar();
                                    return off.sincronizar(data.clave_v, data.usuario).catch(function () {}).then(function () {
                                        window.location.href = data.redirect;  // → menú
                                    });
                                }
                                // Credenciales/negocio (422): el verificador a medio hacer se
                                // tira (no se guarda una clave que el servidor rechazó) y se
                                // muestra el mensaje, quedándose en el login.
                                if (window.OfflineAuth) window.OfflineAuth.descartar();
                                if (!data) { avisarServidorConError(); return; }
                                mostrarMsgLogin(data.message || 'Usuario o clave incorrecta.');
                            });
                        });
                    });
            }

        });
    }
</script>
<script>
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' }).catch(function(){});
}
</script>
{{-- Overlay "Actualizando…": si hay un SW nuevo bajándose (tras un despliegue), avisa hasta
     que termina (no recarga). Solo en ese caso; en login normal no aparece. --}}
<script src="{{ asset('js/pwa-update-overlay.js') }}?v={{ @filemtime(public_path('js/pwa-update-overlay.js')) }}" defer></script>
{{-- La llave de lo guardado en el equipo: se prepara con la clave y se cierra aquí. --}}
<script src="{{ asset('js/offline/llave-local.js') }}?v={{ @filemtime(public_path('js/offline/llave-local.js')) }}" defer></script>
{{-- El pase de reingreso: quien entró sin conexión y llega aquí con F5 al volver la red
     recupera la sesión sin escribir la clave (offline-auth.js · reanudarEnElLogin). --}}
<script src="{{ asset('js/offline/reingreso.js') }}?v={{ @filemtime(public_path('js/offline/reingreso.js')) }}" defer></script>
{{-- Login OFFLINE: sin servidor, «Iniciar sesión» verifica contra el hash local. --}}
<script src="{{ asset('js/offline/offline-auth.js') }}?v={{ @filemtime(public_path('js/offline/offline-auth.js')) }}" defer></script>
{{-- Helpers DOM compartidos (window.getCsrf / escapeHtml / escapeAttrJs / apiFetch).
     Esta pantalla NO extiende layouts.estructura_base, así que hay que cargarlos aquí:
     webauthn.js (abajo) usa window.getCsrf y corre tanto en el login como dentro de
     la app. SIN defer y ANTES que webauthn.js, para que ya exista cuando este evalúe
     su alias. --}}
<script src="{{ asset('js/maquinaria/dom_helpers.js') }}?v={{ @filemtime(public_path('js/maquinaria/dom_helpers.js')) }}"></script>
{{-- WebAuthn: login biométrico (huella/rostro) sin contraseña. --}}
<script src="{{ asset('js/webauthn.js') }}?v={{ @filemtime(public_path('js/webauthn.js')) }}" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var btnBio = document.getElementById('btnBiometricLogin');
    if (!btnBio) return;
    if (typeof VidalsaWebAuthn === 'undefined' || !VidalsaWebAuthn.soportado() || !VidalsaWebAuthn.tieneCredenciales()) return;

    VidalsaWebAuthn.plataformaDisponible().then(function(ok) {
        // Quien PINTA el ícono es refrescarAccesos() en offline-auth.js (dueño único de qué
        // acceso se ofrece): sin conexión solo sale si la huella abre lo guardado en el
        // equipo. Aquí solo se avisa de que el dispositivo puede usarla.
        if (!ok || !window.OfflineAuth) return;
        window.OfflineAuth.habilitarHuella();
        // Arranca el ciclo de precarga del challenge (prefetch + refresh
        // periódico + eventos online/visible): al tocar el botón el lector
        // de huella se abre de inmediato, sin esperar la red.
        // Detrás del token Y del canje del pase (si lo hay): su respuesta trae otra cookie de
        // invitado y, llegando después del canje, pisaba la sesión recuperada.
        primerToken.then(function () { return window.__reanudando; }).catch(function () {}).then(VidalsaWebAuthn.iniciarPrecarga);
    });

    var bioLabel = document.getElementById('bioLabel');

    btnBio.addEventListener('click', function() {
        if (window.__yendoAlMenu) return; // ya va al menú (mismo motivo que el submit)
        window._loginEnCurso = true; // el guard de 4s no debe quitar el spinner a mitad del intento
        cortarPrecalentar();
        btnBio.style.pointerEvents = 'none';
        btnBio.style.opacity = '0.6';
        if (bioLabel) bioLabel.textContent = 'Verificando...';
        window.spinnerLogin(true);

        // Tras un intento que no acabó en redirección (éxito sin redirect o error).
        function restaurarBio() {
            window._loginEnCurso = false;
            window.spinnerLogin(false);
            restaurarBotonHuella();
        }

        // El re-primado del challenge tras cada intento lo maneja el propio
        // módulo VidalsaWebAuthn (dueño único del precache). Sin servidor, la huella se
        // comprueba en el equipo (abre lo guardado con su llave, como la clave sin red).
        // Igual que «Iniciar sesión»: si la pantalla cree que no hay servidor, o el sondeo de
        // la carga no contestó todavía, se pregunta (conServidor, como mucho 4 s).
        var off = window.OfflineAuth;
        (off ? off.conServidor() : Promise.resolve(true))
            .then(function (hay) { return hay ? VidalsaWebAuthn.autenticar() : VidalsaWebAuthn.autenticarSinServidor(); })
            .then(function(data) {
                if (data && data.sinServidor) {
                    // No entra si lo guardado es de otro usuario (ya mostró el aviso): el botón
                    // de la huella vuelve a quedar listo.
                    return window.OfflineAuth.adentroSinServidor().then(function (entro) {
                        if (!entro) restaurarBotonHuella();
                    });
                }
                if (data && data.success && data.redirect) {
                    window.marcarLoginReciente(); // solo en éxito confirmado
                    // Mismo punto que el login con contraseña. Aquí no hay verificador que
                    // guardar (nadie escribió una clave), así que lo que hace es tirar el
                    // candado de acceso sin internet si se hizo con una clave que ya cambió.
                    return window.OfflineAuth.sincronizar(data.clave_v, data.usuario).then(function () {
                        window.location.href = data.redirect;
                    });
                }
                restaurarBio();
            })
            .catch(function(err) {
                restaurarBio();
                if (err.message === 'USER_CANCELLED') return;
                if (err.message === 'NO_CREDENTIALS') return;
                if (err.message === 'HUELLA_DE_OTRO_TELEFONO') {
                    // La huella guardada era de otro teléfono (webauthn.js ya la descartó):
                    // se quita el ícono y, al entrar con la clave, se ofrece vincular este.
                    if (window.OfflineAuth && window.OfflineAuth.deshabilitarHuella) window.OfflineAuth.deshabilitarHuella();
                    mostrarMsgLogin('Este teléfono no tiene la huella vinculada.\nEntre con su clave y podrá activarla.');
                    return;
                }
                if (err.message === 'HUELLA_NO_ABRE') {
                    mostrarMsgLogin('Sin conexión, y la huella no abrió los datos guardados en este equipo.\nEntra con tu clave.', true);
                    return;
                }
                if (err.message === 'SIN_CONEXION') {
                    // No llegó al servidor y la huella no pudo abrir lo guardado (nunca entró
                    // con ella y con internet aquí, o el teléfono no tiene PRF): la clave sí
                    // entra con lo guardado. Se espera a que la escriba.
                    if (window.OfflineAuth) window.OfflineAuth.noContesto();
                    avisarSinConexion();
                    return;
                }
                // Mismo canal de mensajes que el resto de la pantalla (antes escribía el
                // <div> a mano, saltándose el apagado del spinner y del botón).
                mostrarMsgLogin(err.message || 'Error de autenticación biométrica');
            });
    });
});
</script>
</html>

