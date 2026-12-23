/**
 * Vidalsa PWA — Overlay "Actualizando…" (al abrir la app)
 *
 * Problema: al desplegar muchos cambios, el service worker nuevo descarga los assets
 * frescos. Con internet flojo eso compite con el login → tarda o falla, y el usuario no
 * sabe si está roto o cargando.
 *
 * Este script muestra "Actualizando aplicación…" mientras un SW NUEVO se está instalando
 * (una actualización: ya había un SW controlando). Se oculta en cuanto el SW nuevo tiene lo
 * imprescindible (mensaje 'actualizacion-lista', sw.js · install) o al activarse, y el
 * usuario inicia sesión normal — la navegación natural del login a /menu ya sirve los assets
 * frescos del SW nuevo, así que NO hace falta recargar a la fuerza.
 *
 * Va en el login y en el layout interno. Con la sesión abierta, el login guardado salta al
 * menú en ~1 s y el SW nuevo se descubre DESPUÉS, ya en el menú: si viviera solo en el login,
 * el aviso no salía nunca. En las páginas internas solo cuenta una instalación que empieza
 * en los primeros VENTANA_MS tras cargar la página (la app recién abierta): más tarde la
 * persona ya puede estar llenando algo y no se le tapa la pantalla.
 *
 * El botón "Actualizar" del aviso de versión nueva (navegacion.js) lo pide con
 * window.pwaMostrarActualizando(): sale en el acto y se queda hasta que esa página recarga.
 *
 * A PROPÓSITO no recarga la página: en una página interna (formulario a medias) perdería
 * el trabajo del usuario. Única excepción: el LOGIN sin nada escrito (el correo que pone el
 * propio login no cuenta) y sin un aviso a la vista («Tu sesión expiró»…, que no se
 * repetiría: la URL ya se limpió). Ahí no se pierde nada y es la copia guardada: sin
 * recargar se quedaba el diseño anterior hasta la próxima vez. Se recarga en dos casos: se
 * activó un SW nuevo, o el SW avisa 'login-nuevo' (el login que bajó por detrás no es el que
 * enseñó: hubo un despliegue). Como mucho una vez por minuto, por si algún día el HTML
 * trajera algo distinto en cada petición.
 * Un login que se queda abierto mucho rato busca SW nuevo al volver a la pestaña.
 * No re-registra el SW (el login ya lo registra): solo se engancha a la registración
 * existente para vigilar la instalación. Timeout de seguridad para no dejar al usuario
 * atrapado bajo el overlay si el internet no permite terminar (el SW viejo sigue sirviendo
 * lo cacheado y puede iniciar sesión, incluso offline).
 */
(function () {
    if (!('serviceWorker' in navigator)) return;
    if (window._pwaUpdateOverlayReady) return; // guard anti-doble-ejecución
    window._pwaUpdateOverlayReady = true;

    var OVERLAY_ID = 'pwaUpdateOverlay';
    var MAX_MS = 15000; // tope: si tarda demasiado (mal internet) se quita el overlay
    var VENTANA_MS = 10000; // páginas internas: solo recién abierta la app (ver cabecera)
    var enLogin = !!document.getElementById('loginForm');
    var timer = null;
    // Pedido con el botón "Actualizar" (aviso de versión nueva, navegacion.js): el overlay se
    // queda hasta que esa página recarga; ni el tope ni la activación del SW lo quitan.
    var fijo = false;

    function showOverlay() {
        if (document.getElementById(OVERLAY_ID)) return;
        var d = document.createElement('div');
        d.id = OVERLAY_ID;
        d.setAttribute('role', 'status');
        d.setAttribute('aria-live', 'polite');
        d.style.cssText = 'position:fixed;inset:0;z-index:2147483647;display:flex;' +
            'flex-direction:column;align-items:center;justify-content:center;gap:16px;' +
            'background:linear-gradient(135deg,#00004d 0%,#0067b1 100%);color:#fff;' +
            'font-family:Nunito,"Segoe UI",system-ui,sans-serif;text-align:center;padding:24px;';
        d.innerHTML =
            '<div style="width:52px;height:52px;border:5px solid rgba(255,255,255,0.25);' +
                'border-top-color:#fff;border-radius:50%;animation:pwaUpdSpin 0.9s linear infinite;"></div>' +
            // Letra blanca fija en las dos líneas (pedido del usuario 22-12-2026): heredar el
            // #fff del contenedor no bastaba, las hojas de la página les ganaban con su color,
            // y el opacity de la segunda la dejaba gris.
            '<div style="font-size:22px;font-weight:800;color:#fff !important;">Actualizando aplicación…</div>' +
            '<div style="font-size:15px;color:#fff !important;max-width:320px;line-height:1.4;">' +
                'Descargando los últimos cambios. Esto pasa una sola vez tras una actualización.</div>';
        (document.body || document.documentElement).appendChild(d);
        if (!document.getElementById('pwaUpdSpinKeyframes')) {
            var st = document.createElement('style');
            st.id = 'pwaUpdSpinKeyframes';
            st.textContent = '@keyframes pwaUpdSpin{to{transform:rotate(360deg)}}';
            document.head.appendChild(st);
        }
        clearTimeout(timer);
        // Mal internet: no dejar al usuario atrapado bajo el overlay. Se quita y puede iniciar
        // sesión (el SW viejo sigue sirviendo lo cacheado / login offline). El SW nuevo termina
        // en segundo plano y se aplica en la próxima apertura, sin interrumpir nada.
        timer = setTimeout(hideOverlay, MAX_MS);
    }

    function hideOverlay() {
        if (fijo) return;
        clearTimeout(timer);
        var d = document.getElementById(OVERLAY_ID);
        if (d) d.remove();
    }

    // El botón "Actualizar" lo muestra en el acto, sin esperar a que el navegador descubra el SW nuevo.
    // anotarAviso: la página que recarga ese botón no repite el aviso por la misma instalación.
    window.pwaMostrarActualizando = function () { fijo = true; anotarAviso(); showOverlay(); };

    // Vigila un SW que está instalando. Solo es "actualización" si YA había un controller
    // (en primera instalación no molestamos). Overlay mientras instala; se quita al activarse
    // o si la instalación falla. Solo recarga el login sin nada escrito (ver cabecera).
    function loginVacio() {
        if (!enLogin || window._loginEnCurso) return false;
        var aviso = document.getElementById('offlineLoginMsg');
        if (aviso && aviso.style.display !== 'none') return false;
        // Alguien en el formulario (con el foco dentro) o la clave autocompletada por el navegador:
        // Chrome no deja leer ese valor hasta que se toca la página, así que parecía vacío y se
        // recargaba justo cuando la persona iba a pulsar «Iniciar sesión».
        var dentro = document.activeElement;
        if (dentro && dentro.closest && dentro.closest('#loginForm')) return false;
        var clave = document.getElementById('password');
        if (clave) {
            try { if (clave.matches(':autofill')) return false; } catch (e) { /* selector no soportado */ }
            try { if (clave.matches(':-webkit-autofill')) return false; } catch (e) { /* idem */ }
        }
        // El correo que puso el propio login (offline-auth.js: el de la última sesión) no es algo
        // escrito: sin esto, en todo equipo donde ya se entró una vez el login nunca contaba
        // como vacío y no se ponía al día solo.
        var puesto = window.OfflineAuth && window.OfflineAuth.tieneOffline() ? window.OfflineAuth.identidad() : null;
        var campos = document.querySelectorAll('#loginForm .custom-input');
        for (var i = 0; i < campos.length; i++) {
            var v = campos[i].value;
            if (v && !(campos[i].id === 'login_identifier' && v === puesto)) return false;
        }
        return true;
    }
    function recargarLoginVacio() {
        if (!loginVacio() || window.__yendoAlMenu) return false;
        try {
            if (Date.now() - Number(sessionStorage.getItem('login_recargado') || 0) < 60000) return false;
            sessionStorage.setItem('login_recargado', String(Date.now()));
        } catch (e) { return false; }
        window.location.reload();
        return true;
    }
    // UNA sola vez por actualización (13-12): la instalación baja el login, los archivos y las
    // páginas sin red (sw.js · install) y con internet lento sigue en curso mientras la persona
    // entra al menú y a un módulo (que además se recarga solo al ver la versión nueva,
    // navegacion.js). Cada página nueva veía la MISMA instalación y repetía el aviso: en el
    // login, en el menú y en Equipos. La marca vive en sessionStorage (esta ventana) y se borra
    // al terminar la instalación, así que un despliegue posterior sí vuelve a avisar. Con tope
    // de 10 min por si la marca quedó de una instalación que nunca se vio terminar.
    var MARCA = 'pwa_actualizando_visto';
    function yaAvisado() {
        try { var t = Number(sessionStorage.getItem(MARCA) || 0); return t > 0 && Date.now() - t < 600000; } catch (e) { return false; }
    }
    function anotarAviso() { try { sessionStorage.setItem(MARCA, String(Date.now())); } catch (e) { /* sin sessionStorage: avisa como antes */ } }
    function olvidarAviso() { try { sessionStorage.removeItem(MARCA); } catch (e) { /* idem */ } }
    function watchInstalling(sw) {
        if (!sw || !navigator.serviceWorker.controller) return;
        var avisa = (enLogin || performance.now() <= VENTANA_MS) && !yaAvisado();
        if (avisa) { anotarAviso(); showOverlay(); }
        sw.addEventListener('statechange', function () {
            if (sw.state === 'activated' || sw.state === 'redundant') olvidarAviso();
            // El login vacío se pone al día al activarse AUNQUE el aviso ya hubiera salido en otra
            // página: la marca solo decide si se tapa la pantalla, no si se recarga.
            if (sw.state === 'activated' && recargarLoginVacio()) return;
            if (avisa && (sw.state === 'activated' || sw.state === 'redundant')) hideOverlay();
        });
    }

    // El SW nuevo ya bajó lo imprescindible (sw.js · install): el aviso se quita sin esperar a
    // que termine de guardar las páginas sin red, que siguen bajando por detrás.
    navigator.serviceWorker.addEventListener('message', function (e) {
        if (!e.data) return;
        if (e.data.tipo === 'actualizacion-lista') hideOverlay();
        if (e.data.tipo === 'login-nuevo' && enLogin) recargarLoginVacio();
    });
    navigator.serviceWorker.startMessages();
    if (enLogin) {
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState !== 'visible') return;
            navigator.serviceWorker.getRegistration().then(function (reg) { if (reg) reg.update(); }).catch(function () {});
        });
    }

    // Engancharse a la registración YA existente (no re-registrar). Dos vías por si una corre
    // antes de que register() resuelva; el flag __pwaOverlayBound evita doble-enganche.
    function bind(reg) {
        if (!reg || reg.__pwaOverlayBound) return;
        reg.__pwaOverlayBound = true;
        if (reg.installing) watchInstalling(reg.installing);
        reg.addEventListener('updatefound', function () { watchInstalling(reg.installing); });
    }
    navigator.serviceWorker.getRegistration().then(function (reg) { if (reg) bind(reg); }).catch(function () {});
    navigator.serviceWorker.ready.then(bind).catch(function () {});
})();
