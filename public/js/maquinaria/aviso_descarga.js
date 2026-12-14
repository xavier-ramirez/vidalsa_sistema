/**
 * Aviso de descarga con la marca VIDALSA (solo en TELÉFONO).
 *
 * En Android la descarga la anuncia Chrome con SU ícono y solo se ve si la persona baja la
 * barra de notificaciones; eso no se puede cambiar desde la página. Lo que sí hacemos:
 *   1) Una tarjeta dentro de la app, en el centro de la pantalla, con el logo, el nombre del archivo y «Abrir»
 *      (abre el menú del teléfono para verlo con el lector de PDF / Excel).
 *   2) Una notificación del sistema de la propia app (logo de VIDALSA y, en la barra de
 *      estado, el «VC» blanco), si la persona dio permiso. El permiso se pide UNA vez, en la
 *      primera descarga; si dice que no, queda solo la tarjeta.
 * En la PC no sale nada: el navegador ya muestra su globo de descargas.
 *
 * La llama descargarEnlace (dom_helpers.js), por donde pasan TODAS las descargas de la app.
 */
(function () {
    'use strict';

    var ICONO = '/img/app-iconos/icon-192.png';
    var INSIGNIA = '/img/app-iconos/badge-96.png';
    var YA_PIDIO = 'vidalsa_permiso_aviso_descarga';
    var actual = null;
    // Íconos dibujados aquí (no la letra Material Icons): si esa letra no ha cargado —sin
    // señal— saldría la palabra «check_circle» en vez del ícono.
    var SVG_OK = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="11" fill="#16a34a"/>'
        + '<path d="M7 12.5l3.2 3.2L17 9" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    var SVG_CERRAR = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor"'
        + ' stroke-width="2.2" stroke-linecap="round"/></svg>';

    function esTelefono() {
        try {
            return window.matchMedia('(pointer: coarse)').matches
                && /Android|iPhone|iPad|Mobile/i.test(navigator.userAgent);
        } catch (e) { return false; }
    }

    // «rotc_original.pdf» → { titulo: 'Rotc original', tipo: 'PDF' }
    function describir(nombre) {
        var n = String(nombre || 'documento');
        var m = n.match(/\.([a-z0-9]{2,5})$/i);
        var ext = m ? m[1].toLowerCase() : '';
        var base = (m ? n.slice(0, -m[0].length) : n).replace(/[_]+/g, ' ').replace(/\s+/g, ' ').trim();
        base = base ? base.charAt(0).toUpperCase() + base.slice(1) : 'Documento';
        // Las siglas de los documentos, en mayúsculas («rotc.pdf» → «ROTC»).
        base = base.replace(/\b(rotc|racda|rif|gps|ne|odc|rq|sada|insai)\b/gi, function (w) { return w.toUpperCase(); });
        var tipos = { pdf: 'PDF', xlsx: 'Excel', xls: 'Excel', csv: 'CSV', webp: 'Imagen', png: 'Imagen', jpg: 'Imagen', pptx: 'PowerPoint', docx: 'Word', zip: 'ZIP' };
        return { titulo: base, tipo: tipos[ext] || (ext ? ext.toUpperCase() : 'Archivo') };
    }

    function estilos() {
        if (document.getElementById('avisoDescargaCss')) return;
        var css = document.createElement('style');
        css.id = 'avisoDescargaCss';
        css.textContent =
            '.aviso-descarga{position:fixed;left:50%;top:50%;width:calc(100% - 32px);max-width:360px;box-sizing:border-box;overflow:hidden;z-index:2147483000;' +
            'display:flex;align-items:center;gap:12px;padding:12px 12px 12px 14px;background:#fff;border-radius:16px;' +
            'box-shadow:0 12px 32px rgba(15,23,42,.18),0 2px 6px rgba(15,23,42,.08);border:1px solid #e8edf3;' +
            'font-family:inherit;transform:translate(-50%,-50%) scale(.9);opacity:0;transition:transform .3s cubic-bezier(.2,.9,.3,1.15),opacity .2s;}' +
            '.aviso-descarga.visible{transform:translate(-50%,-50%) scale(1);opacity:1;}' +
            '.aviso-descarga::before{content:"";position:absolute;left:0;top:14px;bottom:14px;width:4px;border-radius:0 4px 4px 0;background:#1F55A8;}' +
            '.aviso-descarga__logo{width:44px;height:44px;border-radius:11px;flex:0 0 44px;object-fit:cover;box-shadow:0 0 0 1px #e8edf3;}' +
            '.aviso-descarga__texto{flex:1;min-width:0;line-height:1.25;}' +
            '.aviso-descarga__cab{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#1F55A8;}' +
            '.aviso-descarga__cab svg{width:14px;height:14px;flex:0 0 14px;}' +
            '.aviso-descarga__nombre{margin-top:3px;font-size:14px;font-weight:600;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}' +
            '.aviso-descarga__sub{margin-top:2px;font-size:12px;color:#64748b;}' +
            '.aviso-descarga__abrir{flex:0 0 auto;border:0;border-radius:10px;background:#1F55A8;color:#fff;font-weight:600;font-size:13px;padding:9px 14px;font-family:inherit;}' +
            '.aviso-descarga__abrir:active{background:#17437f;}' +
            '.aviso-descarga__cerrar{flex:0 0 auto;border:0;background:transparent;color:#94a3b8;padding:4px;display:flex;}' +
            '.aviso-descarga__cerrar svg{width:20px;height:20px;}';
        document.head.appendChild(css);
    }

    function quitar(el) {
        if (!el) return;
        el.classList.remove('visible');
        setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 350);
        if (actual === el) actual = null;
    }

    function tarjeta(info, blob, nombre) {
        estilos();
        quitar(actual);
        var el = document.createElement('div');
        el.className = 'aviso-descarga';
        el.setAttribute('role', 'status');

        var logo = document.createElement('img');
        logo.className = 'aviso-descarga__logo'; logo.src = ICONO; logo.alt = 'VIDALSA';

        var texto = document.createElement('div');
        texto.className = 'aviso-descarga__texto';
        var cab = document.createElement('div');
        cab.className = 'aviso-descarga__cab';
        cab.insertAdjacentHTML('beforeend', SVG_OK);
        cab.appendChild(document.createTextNode('Descarga lista'));
        var nom = document.createElement('div');
        nom.className = 'aviso-descarga__nombre'; nom.textContent = info.titulo;   // textContent: el nombre viene de datos
        var sub = document.createElement('div');
        sub.className = 'aviso-descarga__sub'; sub.textContent = info.tipo + ' · Guardado en Descargas';
        texto.append(cab, nom, sub);
        el.append(logo, texto);

        // «Abrir»: el menú del teléfono para abrirlo con el lector que tenga (solo si tenemos el
        // archivo en la mano y el navegador deja compartir archivos).
        var archivo = null;
        try {
            if (blob && navigator.canShare) {
                archivo = new File([blob], nombre || 'documento', { type: blob.type || 'application/octet-stream' });
                if (!navigator.canShare({ files: [archivo] })) archivo = null;
            }
        } catch (e) { archivo = null; }
        if (archivo) {
            var abrir = document.createElement('button');
            abrir.type = 'button'; abrir.className = 'aviso-descarga__abrir'; abrir.textContent = 'Abrir';
            abrir.addEventListener('click', function () {
                navigator.share({ files: [archivo], title: info.titulo }).catch(function () {});
                quitar(el);
            });
            el.appendChild(abrir);
        }

        var cerrar = document.createElement('button');
        cerrar.type = 'button'; cerrar.className = 'aviso-descarga__cerrar'; cerrar.setAttribute('aria-label', 'Cerrar');
        cerrar.insertAdjacentHTML('beforeend', SVG_CERRAR);
        cerrar.addEventListener('click', function () { quitar(el); });
        el.appendChild(cerrar);

        // Deslizarla hacia cualquier lado la cierra.
        var t0 = null;
        el.addEventListener('touchstart', function (e) { t0 = { x: e.touches[0].clientX, y: e.touches[0].clientY }; }, { passive: true });
        el.addEventListener('touchmove', function (e) {
            if (t0 && Math.hypot(e.touches[0].clientX - t0.x, e.touches[0].clientY - t0.y) > 40) { t0 = null; quitar(el); }
        }, { passive: true });

        (window.raizVisible ? window.raizVisible() : document.body).appendChild(el);
        actual = el;
        requestAnimationFrame(function () { requestAnimationFrame(function () { el.classList.add('visible'); }); });
        setTimeout(function () { quitar(el); }, archivo ? 7000 : 5000);
    }

    function notificar(info) {
        if (!('Notification' in window) || !navigator.serviceWorker) return;
        var mostrar = function () {
            navigator.serviceWorker.getRegistration('/').then(function (reg) {
                if (!reg || !reg.showNotification) return;
                return reg.showNotification('Descarga lista · VIDALSA', {
                    body: info.titulo + '\n' + info.tipo + ' · Guardado en Descargas',
                    icon: ICONO,
                    badge: INSIGNIA,
                    tag: 'vidalsa-descarga',
                    renotify: true,
                    silent: true,   // Chrome ya suena con la suya
                    data: { tipo: 'descarga' },
                });
            }).catch(function () {});
        };
        if (Notification.permission === 'granted') { mostrar(); return; }
        if (Notification.permission !== 'default') return;
        try { if (localStorage.getItem(YA_PIDIO)) return; localStorage.setItem(YA_PIDIO, '1'); } catch (e) { return; }
        try {
            Notification.requestPermission().then(function (r) { if (r === 'granted') mostrar(); }).catch(function () {});
        } catch (e) {}
    }

    window.avisoDescarga = function (nombre, blob) {
        if (!esTelefono()) return;
        var info = describir(nombre);
        try { tarjeta(info, blob, nombre); } catch (e) {}
        notificar(info);
    };
})();
