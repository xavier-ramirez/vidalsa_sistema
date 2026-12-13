// equipos_index.js - Equipos Module Logic
// Version: 2.5 - IntersectionObserver Image Loader (Concurrency-Safe)

// Use window to ensure persistent state across SPA reloads if the script is re-executed
window.selectedEquipos = window.selectedEquipos || {};
window.equiposData     = window.equiposData     || {};

// ── CONTROLLED IMAGE LOADER ───────────────────────────────────────────────
// Usa IntersectionObserver para diferir la carga hasta que la imagen es visible,
// más un semáforo que limita a MAX_CONCURRENT peticiones simultáneas.
// Las fotos salen de /storage/google, o sea de PHP, y la primera vez PHP las pide a Drive
// (varios segundos cada una). El servidor atiende 12 peticiones a la vez para TODOS los
// usuarios (docker/php-fpm-pool.conf): sin este tope, unas búsquedas seguidas lo ocupaban
// entero y el PDF que se abría detrás esperaba en la fila.
(function () {
    const MAX_CONCURRENT = 6;
    let _active = 0;
    let _queue  = [];
    let _observer = null;

    function _doLoad(img) {
        _active++;
        const src = img.dataset.src;
        img.removeAttribute('data-src'); // impide doble-encola miento

        img.onload = function () {
            img.style.opacity = '1';
            _active--;
            _processQueue();
        };
        img.onerror = function () {
            const w = img.closest('.table-image-wrapper');
            if (w) {
                // Solo la imagen: el recuadro también lleva la etiqueta de venta.
                const icono = document.createElement('span');
                icono.className = 'material-icons';
                icono.style.cssText = 'color:#cbd5e0;font-size:24px;';
                icono.textContent = 'image_not_supported';
                img.replaceWith(icono);
                w.classList.add('placeholder');
            }
            _active--;
            _processQueue();
        };
        img.src = src;
    }

    function _processQueue() {
        while (_active < MAX_CONCURRENT && _queue.length > 0) {
            const img = _queue.shift();
            // Saltar si fue removido del DOM (filtro cambiado) o ya cargó
            if (img && document.contains(img) && img.dataset.src) {
                _doLoad(img);
            }
        }
    }

    function _getObserver() {
        if (!_observer) {
            _observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        var img = entry.target;
                        _observer.unobserve(img);
                        if (img.dataset.src) { // puede ya haber sido cargada
                            _queue.push(img);
                            _processQueue();
                        }
                    }
                });
            }, { rootMargin: '300px' });
        }
        return _observer;
    }

    // Registra las imágenes de un contenedor para observación.
    // Llamar después de insertar filas en el DOM.
    window._registerLazyImages = function (container) {
        var obs = _getObserver();
        container.querySelectorAll('img[data-src]').forEach(function (img) {
            obs.observe(img);
        });
    };

    // Limpia la cola al cambiar de filtro.
    // Las imágenes activas terminan normalmente (no cancelar mid-flight).
    window._resetImageLoader = function () {
        _queue = [];
        // Desconectar el observer y recrearlo en el siguiente registerLazyImages.
        // Esto evita que el observer antiguo observe nodos de la búsqueda anterior.
        if (_observer) {
            _observer.disconnect();
            _observer = null;
        }
    };
})();

// STATUS_CONFIG compartido (evita redeclaración duplicada)
const STATUS_CONFIG = {
    'OPERATIVO':        { color: '#16a34a', bg: '#f0fdf4', icon: 'check_circle',  label: 'Operativo' },
    'INOPERATIVO':      { color: '#dc2626', bg: '#fef2f2', icon: 'cancel',        label: 'Inoperativo' },
    'EN MANTENIMIENTO': { color: '#d97706', bg: '#fffbeb', icon: 'engineering',   label: 'Mantenimiento' },
    'DESINCORPORADO':   { color: '#475569', bg: '#f1f5f9', icon: 'archive',       label: 'Desincorp.' },
};

// ── SHARED STATUS MENU ──────────────────────────────────────────────────────
// Un único menú flotante reutilizado para todos los equipos.
// Elimina los 1,620+ nodos y 3,240+ event listeners que congelaban el navegador.
(function () {
    let _activeTrigger = null;

    function getOrCreateMenu() {
        let menu = document.getElementById('sharedStatusMenu');
        if (menu) return menu;

        menu = document.createElement('div');
        menu.id = 'sharedStatusMenu';
        // z-index 100001: por encima del modal de detalles (z-index 99999)
        // para que el menu sea visible cuando el modal esta abierto.
        menu.style.cssText = 'display:none; position:fixed; min-width:180px; max-width:300px; background:white; border-radius:8px; box-shadow:0 10px 15px -3px rgba(0,0,0,0.15); border:1px solid #e2e8f0; z-index:100001; overflow:hidden;';

        // Arriba de las opciones: el reporte de falla abierto del equipo (si tiene).
        const falla = document.createElement('div');
        falla.className = 'eq-falla-aviso eq-falla-aviso-menu';
        falla.hidden = true;
        menu.appendChild(falla);

        Object.entries(STATUS_CONFIG).forEach(([key, cfg]) => {
            const item = document.createElement('div');
            item.dataset.statusKey = key;
            item.style.cssText = 'display:flex; align-items:center; gap:8px; padding:5px 12px; cursor:pointer; border-bottom:1px solid #f8fafc;';
            item.innerHTML = `
                <div style="background:${cfg.bg}; padding:3px; border-radius:4px; display:flex;">
                    <i class="material-icons" style="font-size:16px; color:${cfg.color};">${cfg.icon}</i>
                </div>
                <span style="font-size:12px; font-weight:600; color:#334155;">${cfg.label}</span>
                <i class="material-icons check-icon" style="font-size:14px; color:${cfg.color}; margin-left:auto; display:none;">check</i>
            `;
            item.addEventListener('mouseover', () => item.style.background = '#f8fafc');
            item.addEventListener('mouseout',  () => item.style.background = 'white');
            item.addEventListener('click', (e) => {
                e.stopPropagation();
                if (!_activeTrigger) return;
                // Capturar trigger ANTES de closeSharedMenu(), porque este resetea
                // _activeTrigger a null y changeStatusLite recibiria un null.
                const trigger = _activeTrigger;
                const id  = trigger.dataset.equipoId;
                const url = trigger.dataset.statusUrl;
                closeSharedMenu();
                window.changeStatusLite(id, key, url, trigger);
            });
            menu.appendChild(item);
        });

        document.body.appendChild(menu);
        return menu;
    }

    function closeSharedMenu() {
        const menu = document.getElementById('sharedStatusMenu');
        if (menu) menu.style.display = 'none';
        _activeTrigger = null;
    }
    // Lo llaman "Acciones" y "Filtros avanzados": sus botones cortan la propagación del clic,
    // así que el cierre por clic afuera no llega (un desplegable a la vez).
    window.closeSharedStatusMenu = closeSharedMenu;

    window.openSharedStatusMenu = function (trigger) {
        if (window.CAN_CHANGE_STATUS === false || window.CAN_CHANGE_STATUS === 'false') {
            if (window.showModal) window.showModal({ type: 'error', title: 'Acceso Denegado', message: 'No tienes permisos para cambiar el estatus.', confirmText: 'Entendido', hideCancel: true });
            return;
        }

        const menu = getOrCreateMenu();
        const currentStatus = trigger.dataset.status;

        // Toggle: cerrar si ya está abierto para este trigger
        if (_activeTrigger === trigger && menu.style.display !== 'none') {
            closeSharedMenu(); return;
        }

        // Un desplegable a la vez: el estado corta la propagación del clic (para no cerrarse
        // solo), así que aquí se cierran los demás — "Acciones", "Filtros avanzados" y las
        // listas de filtros (custom-dropdown).
        const acciones = document.getElementById('splitDropdownMenu');
        if (acciones) acciones.style.display = 'none';
        const avanzados = document.getElementById('advancedFilterPanel');
        if (avanzados) avanzados.style.display = 'none';
        if (typeof window.closeAllDropdowns === 'function') window.closeAllDropdowns();

        // El reporte abierto (si lo hay) va arriba: en el teléfono no hay "pasar el mouse".
        pintarFallaAviso(menu.querySelector('.eq-falla-aviso-menu'), trigger.closest('[data-falla-desc]'));
        hideFallaTip();

        // Marcar el item activo con un check
        menu.querySelectorAll('[data-status-key]').forEach(item => {
            item.querySelector('.check-icon').style.display = (item.dataset.statusKey === currentStatus) ? 'inline' : 'none';
        });

        // Posicionar el menú justo debajo del trigger.
        // Con position:fixed, las coordenadas son relativas al viewport, por lo
        // que NO sumamos window.scrollY (antes lo hacia y el menu aparecia fuera
        // de pantalla cuando habia scroll). Tambien clamp left para que no se
        // salga del viewport a la derecha (critico en mobile).
        const rect = trigger.getBoundingClientRect();
        menu.style.display = 'block';
        const menuH = menu.offsetHeight;
        const menuW = menu.offsetWidth;
        const spaceBelow = window.innerHeight - rect.bottom;
        const top = spaceBelow >= menuH ? rect.bottom + 4 : rect.top - menuH - 4;

        // Clamp horizontal: no salir por la derecha ni por la izquierda del viewport.
        let left = rect.left;
        const maxLeft = window.innerWidth - menuW - 8; // 8px de margen del borde
        if (left > maxLeft) left = maxLeft;
        if (left < 8) left = 8;

        menu.style.top  = top + 'px';
        menu.style.left = left + 'px';

        _activeTrigger = trigger;
    };

    // Pinta el reporte de falla abierto (data-falla-desc / data-falla-resumen de la celda del
    // estado) en una caja: el aviso al pasar el mouse o la cabecera del menú de estado. Sin
    // reporte, la caja se oculta. Con textContent: la descripción la escribe un usuario.
    function pintarFallaAviso(caja, fuente) {
        if (!caja) return;
        const desc = fuente ? (fuente.dataset.fallaDesc || '').trim() : '';
        caja.hidden = !desc;
        if (!desc) return;
        caja.textContent = '';
        const titulo = document.createElement('div');
        titulo.className = 'eq-falla-aviso-titulo';
        titulo.textContent = 'Reporte de falla abierto';
        const resumen = document.createElement('div');
        resumen.className = 'eq-falla-aviso-resumen';
        resumen.textContent = fuente.dataset.fallaResumen || '';
        const texto = document.createElement('div');
        texto.className = 'eq-falla-aviso-texto';
        texto.textContent = desc;
        caja.append(titulo, resumen, texto);
        caja.title = desc;   // en el menú, el texto entero si pasa de 5 líneas
    }

    // ── Aviso del reporte de falla al pasar el mouse por la fila ──
    // Sale con la fila entera, igual que la burbuja del detalle de ubicación (tr:hover), y se
    // pinta junto al estado. Solo en pantallas con mouse: en las táctiles el toque abre el
    // menú, que ya lo trae.
    let _tipCelda = null;   // la celda cuyo aviso está a la vista
    function getFallaTip() {
        let tip = document.getElementById('eqFallaTip');
        if (!tip) {
            tip = document.createElement('div');
            tip.id = 'eqFallaTip';
            tip.className = 'eq-falla-aviso eq-falla-tip';
            tip.hidden = true;
            document.body.appendChild(tip);
        }
        return tip;
    }
    function hideFallaTip() {
        _tipCelda = null;
        const tip = document.getElementById('eqFallaTip');
        if (tip) tip.hidden = true;
    }
    function showFallaTip(celda) {
        if (celda === _tipCelda) return;   // ya está puesto: moverse dentro del estado no lo repinta
        const tip = getFallaTip();
        pintarFallaAviso(tip, celda);
        if (tip.hidden) return;
        _tipCelda = celda;
        // Junto al estado: debajo, o encima si no cabe; sin salirse por los lados. La tabla
        // tiene scroll horizontal: si la columna del estado quedó fuera de vista, el aviso se
        // pega al borde visible de la tabla, a la altura de la fila.
        const ancla = (celda.querySelector('.status-trigger-lite, .eq-status-fijo') || celda).getBoundingClientRect();
        const marco = celda.closest('.custom-scrollbar-container');
        const derecha = marco ? Math.min(ancla.right, marco.getBoundingClientRect().right) : ancla.right;
        const alto = tip.offsetHeight, ancho = tip.offsetWidth;
        const top = (window.innerHeight - ancla.bottom >= alto + 8) ? ancla.bottom + 6 : ancla.top - alto - 6;
        const left = Math.max(8, Math.min(derecha - ancho, window.innerWidth - ancho - 8));
        tip.style.top = Math.max(8, top) + 'px';
        tip.style.left = left + 'px';
    }

    // Estos listeners son globales — registrar UNA sola vez aunque el script
    // se re-ejecute en cada navegación SPA
    if (!window._sharedMenuListenersReady) {
        window._sharedMenuListenersReady = true;
        // Cerrar al hacer click fuera
        document.addEventListener('click', (e) => {
            const menu = document.getElementById('sharedStatusMenu');
            if (menu && !menu.contains(e.target)) closeSharedMenu();
        });
        // Cerrar al hacer scroll
        document.addEventListener('scroll', closeSharedMenu, true);
        document.addEventListener('scroll', hideFallaTip, true);
        if (window.matchMedia && window.matchMedia('(hover: hover)').matches) {
            // Sobre cualquier otra cosa se quita: así no queda pegado si la tabla se repinta
            // debajo del mouse (esa celda ya no existe y nunca daría su mouseout).
            document.addEventListener('mouseover', (e) => {
                const fila = e.target.closest && e.target.closest('tr');
                const celda = fila && fila.querySelector('.eq-td-estatus[data-falla-desc]');
                const menu = document.getElementById('sharedStatusMenu');
                if (celda && !(menu && menu.style.display !== 'none')) showFallaTip(celda);
                else if (_tipCelda) hideFallaTip();
            });
            // Al salir de la ventana no hay mouseover que lo quite.
            document.addEventListener('mouseout', (e) => { if (!e.relatedTarget && _tipCelda) hideFallaTip(); });
        }
    }
})();

// Aplica el estado al trigger (icono/label/dataset). Reutilizado por el cambio
// normal y por el "reporte creado" (que deja el equipo INOPERATIVO).
function _applyStatusVisual(triggerEl, status) {
    const cfg = STATUS_CONFIG[status] ?? STATUS_CONFIG['DESINCORPORADO'];
    const iconEl = triggerEl.querySelector('.material-icons');
    const spanEl = triggerEl.querySelector('span');
    if (iconEl) { iconEl.textContent = cfg.icon; iconEl.style.color = cfg.color; }
    if (spanEl) spanEl.textContent = cfg.label;
    triggerEl.dataset.status = status;
}

// El reporte ABIERTO que trae la fila (data-falla-*, mismos datos que el 409:
// Falla::datosActivo), listo para flAbrirCierre. Con y sin conexión; `activo` es la fila
// que pinta el cierre si se guarda en la bandeja (la red puede caerse con el modal abierto).
function _fallaDeFila(triggerEl, id) {
    return {
        activo:  { id: Number(id), label: triggerEl.dataset.label || ('Equipo #' + id) },
        id:      triggerEl.dataset.fallaId,
        codigo:  triggerEl.dataset.fallaCodigo || '',
        tipo:    triggerEl.dataset.fallaTipo || '',
        equipo:  triggerEl.dataset.fallaEquipo || '',
        detalle: triggerEl.dataset.fallaDetalle || '',
    };
}

// Manejador de cambio de estatus para el menú compartido
window.changeStatusLite = function (id, newStatus, url, triggerEl) {
    // Usa STATUS_CONFIG del ámbito de módulo (definido al inicio del archivo)
    const oldStatus = triggerEl.dataset.status;
    if (oldStatus === newStatus) return;

    // ── Sin conexión: los MISMOS modales que con internet (reporte de falla / cierre);
    // lo que guardan va a la bandeja (falla_create_modal.js) y la tabla lo muestra al
    // instante. El resto de los cambios, directo a la bandeja (equipos_local.js · eqOffSetEstado). ──
    if (window.EquiposLocal.sinConexion()) {
        const label = triggerEl.dataset.label || ('Equipo #' + id);
        // Con reporte ABIERTO, cualquier cambio pasa por cerrarlo (el servidor responde 409).
        if (oldStatus === 'INOPERATIVO' || oldStatus === 'EN MANTENIMIENTO') {
            if (!triggerEl.dataset.fallaId) {
                window.toast('El reporte de falla de este equipo todavía no subió: ciérralo al volver internet.', 'error');
                return;
            }
            window.flAbrirCierre(_fallaDeFila(triggerEl, id));
            return;
        }
        if (newStatus === 'INOPERATIVO' || newStatus === 'EN MANTENIMIENTO') {
            window.flOpenForActivo('equipo', id, label, null, newStatus);
            return;
        }
        window.eqOffSetEstado(Number(id), newStatus, label);
        return;
    }

    // Poner un equipo (SIN reporte) en INOPERATIVO o EN MANTENIMIENTO se hace
    // CREANDO un reporte de falla (el backend deja el equipo en ese estado
    // destino). Abrimos el modal "Nuevo Reporte" pre-seleccionado; si se cancela,
    // no cambia nada; al crear, handleFallaCreatedEquipo marca el estado destino.
    // Guard oldStatus: si ya viene de INOPERATIVO/EN MANTENIMIENTO tiene un reporte
    // ABIERTO, así que NO se abre uno nuevo — eso lo gestiona el cierre de abajo.
    if ((newStatus === 'INOPERATIVO' || newStatus === 'EN MANTENIMIENTO')
        && oldStatus !== 'INOPERATIVO' && oldStatus !== 'EN MANTENIMIENTO'
        && typeof window.flOpenForActivo === 'function') {
        window._fallaStatusCtx = { triggerEl: triggerEl, oldStatus: oldStatus, targetStatus: newStatus };
        window.flOpenForActivo('equipo', id, triggerEl.dataset.label || ('Equipo #' + id),
            function () { window._fallaStatusCtx = null; }, newStatus);
        return;
    }

    // Atajo: un equipo INOPERATIVO o EN MANTENIMIENTO tiene un reporte ABIERTO, así
    // que cambiarle el estado responde 409. Si la fila ya trae los datos del reporte
    // (data-falla-*, eager-loaded), abrimos el modal de cierre AL INSTANTE sin el
    // round-trip al PATCH (ni el parpadeo de optimistic UI + revert).
    if ((oldStatus === 'INOPERATIVO' || oldStatus === 'EN MANTENIMIENTO') && triggerEl.dataset.fallaId && typeof window.flAbrirCierre === 'function') {
        window.flAbrirCierre(_fallaDeFila(triggerEl, id));
        return;
    }

    const revert = function () { _applyStatusVisual(triggerEl, oldStatus); };

    // Actualizar visualmente el trigger de inmediato (optimistic UI)
    _applyStatusVisual(triggerEl, newStatus);

    window.apiFetch(url, {
        method: 'PATCH',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({ status: newStatus })
    })
    .then(r => r.json().then(body => ({ status: r.status, body })))
    .then(({ status, body }) => {
        if (status === 200 && body && body.success) {
            // Hasta que la copia lo traiga, un repintado (el reloj de 15 s) no lo devuelve al de antes.
            // Ese repintado también recalcula el Consolidado (con el modo documento incluido): sumar
            // aquí a mano (updateLocalStats) se pisaba al instante y en modo documento contaba mal.
            window.eqAplicarYa('estado', { id_equipo: Number(id), status: newStatus });
            window.toast('Estatus actualizado correctamente.', 'success');
            return;
        }
        // El equipo tiene un reporte ABIERTO: revertir y abrir el modal de cierre.
        if (body && body.falla_abierta) {
            revert();
            if (typeof window.flAbrirCierre === 'function') window.flAbrirCierre(body.falla_abierta);
            return;
        }
        throw new Error((body && body.message) ?? 'Error desconocido');
    })
    .catch(err => {
        revert();
        window.toast('Error al cambiar el estatus: ' + err.message, 'error');
    });
};

// ── Confirmación de presencia en sitio (CONFIRMADO_EN_SITIO) ──────────────────
// Toggle desde el chip de la lista (celda del frente); el modal de detalles ya no lo
// lleva (09-12-2026: sale en la tabla). Update OPTIMISTA de los chips del mismo
// equipo + PATCH. Mismo patrón que changeStatusLite.
function _pintarConfirmSitio(id, confirmado) {
    document.querySelectorAll('.confirm-sitio-chip[data-equipo-id="' + id + '"]').forEach(function (el) {
        el.dataset.confirmado = confirmado ? '1' : '0';
        el.classList.toggle('eq-cfd', !!confirmado);   // la que pinta el verde en el teléfono
        el.style.color = confirmado ? '#16a34a' : '#cbd5e0';
        el.textContent = confirmado ? 'check_circle' : 'radio_button_unchecked';
        el.title = confirmado ? 'Confirmado en sitio (click para quitar)' : 'Sin confirmar (click para confirmar)';
    });
}

window.toggleConfirmacionSitio = function (el) {
    var id = (el && el.dataset) ? el.dataset.equipoId : null;
    if (!id) return;
    var actual = el.dataset.confirmado === '1';
    var nuevo = !actual;
    _pintarConfirmSitio(id, nuevo); // optimista

    window.apiFetch('/admin/equipos/' + id + '/confirmar-sitio', {
        method: 'PATCH',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({ confirmado: nuevo ? 1 : 0 })
    })
    .then(function (r) { return r.json().then(function (b) { return { status: r.status, body: b }; }); })
    .then(function (res) {
        if (res.status === 200 && res.body && res.body.success) {
            _pintarConfirmSitio(id, res.body.confirmado === 1);
            window.toast(res.body.confirmado === 1 ? 'Confirmado en sitio.' : 'Marcado como sin confirmar.', 'success');
            return;
        }
        throw new Error((res.body && res.body.message) || 'Error desconocido');
    })
    .catch(function (err) {
        _pintarConfirmSitio(id, actual); // revertir
        window.toast('No se pudo actualizar la confirmación: ' + err.message, 'error');
    });
};

// Tras crear un reporte desde el desplegable de estado: marca el equipo en el
// estado destino (INOPERATIVO o EN MANTENIMIENTO, según la opción presionada).
window.handleFallaCreatedEquipo = function (falla) {
    const ctx = window._fallaStatusCtx;
    window._fallaStatusCtx = null;
    if (!ctx || !ctx.triggerEl) return;
    const target = ctx.targetStatus || 'INOPERATIVO';
    _applyStatusVisual(ctx.triggerEl, target);
    // La fila toma el reporte recién creado (aviso al pasar el mouse y su cierre) sin esperar a la
    // copia, igual que sin red. Con la forma de la copia (DominioEquipos::filasEquipos). Ese
    // repintado recalcula el Consolidado; sin el reporte, se ajusta a mano.
    if (falla) window.eqAplicarYa('estado', { id_equipo: Number(ctx.triggerEl.dataset.equipoId), status: target, falla: {
        id: falla.ID_FALLA, codigo: falla.CODIGO_REPORTE, tipo: falla.TIPO_REPORTE, desc: falla.DESCRIPCION_AVERIA, resumen: falla.resumen,
    } });
    else if (window.updateLocalStats) window.updateLocalStats(ctx.oldStatus, target);
};

// Barra flotante de selección: UNA sola para equipos y auxiliares (antes cada uno tenía
// la suya y, con los dos marcados, salían dos barras una encima de otra). Cuenta los
// equipos (window.selectedEquipos) más los auxiliares (window._auxSelectedMap, de
// maquinaria_listado.js, que llama aquí tras cada cambio).
function updateSelectionUI() {
    const ids = Object.keys(window.selectedEquipos);
    const count = ids.length + Object.keys(window._auxSelectedMap || {}).length;
    const bar = document.getElementById("bulkFloatingBar");
    const text = document.getElementById("bulkCountText");

    if (bar && text) {
        if (count > 0) {
            text.innerText = count;
            bar.classList.add("active");

            const isValidId = (val) => val && val !== "null" && val !== "";

            // Los botones Anclar/Desanclar reflejan el ÚLTIMO equipo seleccionado.
            // Si ese ID ya no está en la selección (fue deseleccionado), fallback al
            // primer equipo con rol de anclaje (Object.keys ordena numéricamente,
            // no por inserción; usar fallback semántico evita IDs arbitrarios).
            let lastId = window.lastSelectedEquipoId;
            if (!lastId || !window.selectedEquipos[lastId]) {
                const withRole = Object.values(window.selectedEquipos)
                    .find(s => s.rolAnclaje === 'REMOLCADOR' || s.rolAnclaje === 'REMOLCABLE');
                lastId = withRole ? String(withRole.id) : ids[0];
            }
            // Sin equipos elegidos (solo auxiliares) no hay nada que anclar: lastSel queda vacío.
            const lastSel    = lastId ? window.selectedEquipos[lastId] : null;
            const lastHasRole  = lastSel && (lastSel.rolAnclaje === 'REMOLCADOR' || lastSel.rolAnclaje === 'REMOLCABLE');
            const lastAnchored = lastSel && isValidId(lastSel.anchorId);

            const anchorBtn = document.getElementById('btnAnclar');
            if (anchorBtn) {
                anchorBtn.style.display = (lastHasRole && !lastAnchored) ? 'flex' : 'none';
            }

            const unanchorBtn = document.getElementById('btnUnanchor');
            if (unanchorBtn) {
                unanchorBtn.style.display = (lastHasRole && lastAnchored) ? 'flex' : 'none';
            }

        } else {
            // Resetear botones de anclaje a estado neutro antes de ocultar la barra.
            // Sin esto, al limpiar y volver a seleccionar pueden aparecer con el
            // display del ciclo anterior (incorrecto).
            const anchorBtn   = document.getElementById('btnAnclar');
            const unanchorBtn = document.getElementById('btnUnanchor');
            if (anchorBtn)   anchorBtn.style.display   = 'none';
            if (unanchorBtn) unanchorBtn.style.display = 'none';
            bar.classList.remove("active");

            // Si estaba "ver solo seleccionados" y ya no queda nada seleccionado,
            // apagamos el modo y recargamos para volver a mostrar todo.
            if (window._equiposSoloSel) {
                window._equiposSoloSel = false;
                window._auxSoloSel = false;
                const counter = bar.querySelector('.selection-counter');
                if (counter) counter.classList.remove('is-filtering');
                if (typeof window.loadEquipos === 'function') window.loadEquipos();
            }
        }
    }
}
window.updateSelectionUI = updateSelectionUI;

// "Ver solo seleccionados": al tocar el contador de la barra filtra la tabla
// mostrando ÚNICAMENTE lo seleccionado, equipos y auxiliares. Tiene dos capas:
//   1. Filtro cliente-side INMEDIATO: oculta filas no seleccionadas al instante.
//   2. Recarga AJAX con ids_in (whitelist server-side de equipos) para paginación
//      correcta; las filas de auxiliares las vuelve a filtrar auxRestoreSelection.
// Volver a tocar deshace el filtro. Mismo patrón que almToggleSoloSel.
window.toggleEquiposSoloSel = function (e) {
    if (e) { e.preventDefault(); e.stopPropagation(); }
    const ids = Object.keys(window.selectedEquipos || {});
    const nAux = Object.keys(window._auxSelectedMap || {}).length;
    if (!ids.length && !nAux) {
        if (typeof window.showToast === 'function') {
            window.showToast('No hay nada seleccionado todavía.', 'error');
        }
        return;
    }
    window._equiposSoloSel = !window._equiposSoloSel;
    window._auxSoloSel = window._equiposSoloSel;
    const counter = document.querySelector('#bulkFloatingBar .selection-counter');
    if (counter) counter.classList.toggle('is-filtering', window._equiposSoloSel);
    if (typeof window.auxRestoreSelection === 'function') window.auxRestoreSelection();

    // Capa 1: ocultar las filas ya pintadas en el mismo frame del clic.
    const tbody = document.getElementById('equiposTableBody');
    if (tbody) {
        tbody.querySelectorAll('tr').forEach(tr => {
            if (tr.dataset.auxId) return; // filas aux: las maneja auxToggleRow
            const btn = tr.querySelector('.btn-details-mini');
            if (!btn) return;
            const rowId = String(btn.dataset.equipoId);
            tr.style.display = window._equiposSoloSel
                ? (window.selectedEquipos.hasOwnProperty(rowId) ? '' : 'none')
                : '';
        });
    }

    // Capa 2: consulta con ids_in para que la paginación y las cifras sigan al filtro
    // (especialmente si hay más de una página).
    // Con solo auxiliares elegidos basta la capa 1 (no hay equipos que pedir).
    if (ids.length) window.loadEquipos(null, false, { offset: 0 });
    if (window._equiposSoloSel && tbody) {
        tbody.scrollIntoView({ block: 'start' });
    }
};

// Re-apply blue highlight to all rows that are in selectedEquipos.
// También sincroniza anchorId desde el DOM recién renderizado para que
// los botones Anclar/Desanclar reflejen el estado real tras un reload.
// Called after every table render to keep visual state in sync.
function reApplySelections() {
    if (
        !window.selectedEquipos ||
        Object.keys(window.selectedEquipos).length === 0
    )
        return;

    const tableBody = document.getElementById("equiposTableBody");
    if (!tableBody) return;

    tableBody.querySelectorAll("tr").forEach((row) => {
        if (row.dataset.auxId) return; // filas aux: su highlight lo maneja auxRestoreSelection
        const btn = row.querySelector(".btn-details-mini");
        if (!btn) return;
        const id = String(btn.dataset.equipoId);
        if (window.selectedEquipos.hasOwnProperty(id)) {
            row.classList.add("selected-row-maquinaria");
            // Sync anchorId desde datos frescos del servidor (p.ej. tras anclar/desanclar)
            window.selectedEquipos[id].anchorId = btn.dataset.anchorId || '';
        }
    });
    updateSelectionUI();
}

// Global Selection Action
window.clearSelection = function (event) {
    // Prevent event bubbling to avoid conflicts
    if (event) {
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
    }

    // Limpia la selección de equipos y la de auxiliares (la barra es una sola).
    // Antes quitaba el resaltado de TODAS las filas pero dejaba los auxiliares
    // seleccionados por dentro.
    window.selectedEquipos = {};
    document.querySelectorAll("#equiposTableBody tr:not([data-aux-id]).selected-row-maquinaria").forEach((row) => {
        row.classList.remove("selected-row-maquinaria");
    });
    if (typeof window.auxClearSelection === 'function') window.auxClearSelection();
    updateSelectionUI();
};

// Row Click Logic (Delegated)
function handleRowClick(e) {
    // Look for target row in the equipos table
    const row = e.target.closest("#equiposTableBody tr");
    if (!row) return;

    // Modo aux: las filas de auxiliares viven en #equiposTableBody pero NO son equipos
    // (tienen data-aux-id, no data-equipo-id). Su seleccion la maneja la maquinaria aux
    // (auxToggleRow); aqui se ignoran para no meter basura en selectedEquipos ni
    // doble-seleccionar la fila.
    if (row.dataset.auxId) return;

    // Ignore if clicking interactive elements
    if (
        e.target.closest("button") ||
        e.target.closest(".custom-dropdown") ||
        e.target.closest(".material-icons") ||
        e.target.closest("a") ||
        e.target.closest("input")
    )
        return;

    const btnDetails = row.querySelector(".btn-details-mini");
    if (!btnDetails) return;

    const id = btnDetails.dataset.equipoId;
    const code = btnDetails.dataset.codigo;
    const placa = btnDetails.dataset.placa;   // PLACA del documento
    const chasis = btnDetails.dataset.chasis; // SERIAL_CHASIS
    const tipo = btnDetails.dataset.tipo || 'SIN TIPO'; // Nombre del tipo de equipo
    const frenteId = btnDetails.dataset.frenteId;
    const rolAnclaje = btnDetails.dataset.rolAnclaje;
    let anchorId = btnDetails.dataset.anchorId;
    if (anchorId === "null" || anchorId === "") {
        anchorId = null;
    }

    const isSelecting = !(id in window.selectedEquipos);

    const toggleSelection = (
        targetId,
        targetCode,
        targetPlaca,
        targetChasis,
        targetTipo,
        targetFrente,
        targetRol,
        targetAnchorId,
        targetRow,
        isPrimary = false,
    ) => {
        if (isSelecting) {
            window.selectedEquipos[targetId] = {
                id: targetId,
                code: targetCode,
                placa: targetPlaca,
                chasis: targetChasis,
                tipo: targetTipo,       // Nombre del tipo: EXCAVADORA, CAMIÓN VOLTEO, etc.
                frenteId: targetFrente,
                rolAnclaje: targetRol,
                anchorId: targetAnchorId,
            };
            // Solo el equipo que el usuario CLICÓ actualiza lastSelectedEquipoId.
            // El partner auto-añadido NO lo sobreescribe para que los botones
            // Anclar/Desanclar reflejen el equipo real que se acaba de seleccionar.
            if (isPrimary) window.lastSelectedEquipoId = targetId;
            if (targetRow) targetRow.classList.add("selected-row-maquinaria");
        } else {
            delete window.selectedEquipos[targetId];
            if (targetRow)
                targetRow.classList.remove("selected-row-maquinaria");
        }
    };

    // Toggle main equipment — isPrimary=true: actualiza lastSelectedEquipoId
    toggleSelection(id, code, placa, chasis, tipo, frenteId, rolAnclaje, anchorId, row, true);

    // Toggle anchored partner if exists. Si está en un frente que el usuario no tiene
    // asignado (data-anchor-otro-frente), no se arrastra: no lo ve ni tiene sus datos.
    if (anchorId && anchorId !== "" && anchorId !== "null" && btnDetails.dataset.anchorOtroFrente !== "1") {
        const partnerCode = btnDetails.dataset.anchorCode;
        const partnerPlaca = btnDetails.dataset.anchorPlaca;
        const partnerSerial = btnDetails.dataset.anchorSerial;
        const partnerRol = btnDetails.dataset.anchorRol;

        // Try to find partner row in DOM for visual feedback
        const partnerBtn = document.querySelector(
            `.btn-details-mini[data-equipo-id="${anchorId}"]`,
        );
        const partnerRow = partnerBtn ? partnerBtn.closest("tr") : null;

        // Tipo del partner: leído desde el DOM si está visible, o desde
        // data-anchor-tipo-nombre del botón principal como fallback.
        const partnerTipoName = partnerBtn
            ? (partnerBtn.dataset.tipo || 'SIN TIPO')
            : (btnDetails.dataset.anchorTipoNombre || 'SIN TIPO');

        toggleSelection(
            anchorId,
            partnerCode || (partnerBtn ? partnerBtn.dataset.codigo : ""),
            partnerPlaca || (partnerBtn ? partnerBtn.dataset.placa : ""),
            partnerSerial || (partnerBtn ? partnerBtn.dataset.chasis : ""),
            partnerTipoName,
            frenteId,
            partnerRol || (partnerBtn ? partnerBtn.dataset.rolAnclaje : ""),
            partnerBtn ? partnerBtn.dataset.anchorId : id,
            partnerRow,
        );

        // Selection Feedback (Toast)
        if (window.showToast) {
            // Priority: Partner in DOM > Clicked row dataset
            const partnerTipo = partnerBtn
                ? (partnerBtn.dataset.tipo || 'Equipo')
                : (btnDetails.dataset.anchorTipoNombre || 'Equipo');
            const toastSerial = partnerBtn
                ? partnerBtn.dataset.chasis
                : btnDetails.dataset.anchorSerial;
            const toastPlaca = partnerBtn
                ? partnerBtn.dataset.placa
                : btnDetails.dataset.anchorPlaca;

            // Identificador: TIPO · SERIAL > PLACA > SERIAL solo > CÓDIGO > ID
            const identLabel = toastSerial
                ? `${partnerTipo} · ${toastSerial}`
                : (toastPlaca && toastPlaca !== 'N/A' && toastPlaca !== ''
                    ? toastPlaca
                    : (partnerCode || anchorId));

            if (isSelecting) {
                window.showToast(`El equipo seleccionado está anclado a: ${identLabel}`, 'info');
            }
        }
    }

    updateSelectionUI();
}

// Global Event Listeners — registrar UNA sola vez aunque el script se re-ejecute
// en cada navegación SPA. Sin este guard, cada visita a /equipos acumula un
// listener adicional, causando procesamiento exponencial en clicks.
if (!window._equiposClickListenersReady) {
    window._equiposClickListenersReady = true;

    document.addEventListener("click", handleRowClick);
}

// ─── DESANCLAR EQUIPOS (NUEVA LÓGICA DESDE CERO) ──────────────────────────────
window.unanchorEquipos = async function (e) {
    if (e) { e.preventDefault(); e.stopPropagation(); }

    const selections = Object.values(window.selectedEquipos || {});
    
    // 1. Validar que hay un elemento seleccionado
    if (selections.length === 0) {
        if (window.showModal) window.showModal({ type: 'warning', title: 'Sin Selección', message: 'Selecciona al menos un equipo para desanclar.', confirmText: 'Ok', hideCancel: true });
        return;
    }

    // 2. Extraer equipos que tengan anclaje (ignorar los que no)
    const equiposConAnclaje = selections.filter(item => item.anchorId && item.anchorId !== 'null' && String(item.anchorId).trim() !== '');

    if (equiposConAnclaje.length === 0) {
        if (window.showModal) window.showModal({ type: 'warning', title: 'Atención', message: 'Los equipos seleccionados no están anclados a nada.', confirmText: 'Ok', hideCancel: true });
        return;
    }

    // 3. Recopilar IDs únicos (el propio equipo anclado y el destino del anclaje)
    const idsToClear = new Set();
    equiposConAnclaje.forEach(eq => {
        if(eq.id) idsToClear.add(String(eq.id));
        if(eq.anchorId) idsToClear.add(String(eq.anchorId));
    });

    const idsArray = Array.from(idsToClear);

    // 4. Función de ejecución
    const executeUnanchor = async () => {
        if (window.showPreloader) window.showPreloader();
        try {
            const token = window.getCsrf();
            const baseUrl = document.querySelector('meta[name="base-url"]')?.content || '';
            const url = `${baseUrl}/admin/equipos/clear-anchor`;

            const resp = await window.apiFetch(url, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({ ids: idsArray })
            });

            let data = {};
            try { data = await resp.json(); } catch(jsonError) {}

            // Los 401/419 no llegan hasta aquí: los ataja el interceptor global de fetch
            // (fetch_interceptor.js), que manda al login con su motivo. Lo que había aquí no
            // podía ejecutarse.

            if (resp.ok && data.success) {
                // Igual que Movilización: se espera a que la copia traiga el cambio y solo se
                // repintan las filas distintas (no se recarga la tabla entera ni sus fotos).
                // reApplySelections() (dentro de loadEquipos) mantiene la selección activa.
                await window.CopiaLocal.alDia('equipos');
                await window.eqRepintarDesdeCopia().catch((err) => console.error('[Desanclaje] repintado', err));

                window.toast('Desanclaje completado con éxito', 'success');
            } else {
                throw new Error(data.message || data.error || 'Ocurrió un error en el servidor al intentar desanclar.');
            }
        } catch (error) {
            console.error('[Desanclaje Error]:', error);
            if (window.showModal) window.showModal({ type: 'error', title: 'Fallo al desanclar', message: error.message, confirmText: 'Ok', hideCancel: true });
        } finally {
            if (window.hidePreloader) window.hidePreloader();
        }
    };

    // 5. Confirmación con el UI que esté disponible
    if (window.showModal) {
        window.showModal({
            type: 'warning',
            title: 'Confirmar Acción',
            message: '¿Estás seguro que deseas desanclar<br>los equipos seleccionados?',
            confirmText: 'Desanclar',
            cancelText: 'Cancelar',
            onConfirm: executeUnanchor
        });
    } else {
        if (confirm('¿Estás seguro que deseas desanclar\nlos equipos seleccionados?')) {
            executeUnanchor();
        }
    }
};



window.toggleDocFilter = function (type) {
    // Al cambiar qué documentos están tildados volvemos al lado "Con" (default
    // histórico: tildar un doc muestra los que lo tienen). El usuario elige
    // "Sin" o "Todos" clicando los bloques del Consolidado después.
    window.__equiposDocPresence = 'con';
    window.loadEquipos();
};

// Resalta el bloque activo del Consolidado (Con / Sin / Total) según
// __equiposDocPresence cuando estamos en modo documento. Fuera de ese modo no
// resalta nada (los bloques filtran por estado y conservan su estilo normal).
window.__updateDocPresenceUI = function () {
    const docMode  = !!window.__equiposDocMode;
    const presence = window.__equiposDocPresence || 'con';
    // Cada lado cubre su bloque de escritorio (#id) y el de móvil (.eq-block-*),
    // para que el resaltado del lado activo sea coherente en ambas vistas.
    [
        { sel: '#block_total, .eq-block-total, #aux_block_total, #aux_mobile_block_total', key: 'all' },
        { sel: '#block_oper,  .eq-block-oper,  #aux_block_oper,  #aux_mobile_block_oper',  key: 'con' },
        { sel: '#block_inop,  .eq-block-inop,  #aux_block_inop,  #aux_mobile_block_inop',  key: 'sin' },
    ].forEach(({ sel, key }) => {
        const active = docMode && presence === key;
        document.querySelectorAll(sel).forEach((el) => {
            el.style.outline = active ? '2px solid #ffffff' : 'none';
            el.style.outlineOffset = active ? '-2px' : '0';
        });
    });
};

// ¿La URL actual está en modo auxiliar (categoria=AUXILIARES)? Punto ÚNICO de verdad para
// no repetir el parseo en filterByStatus / filterAuxByStatus.
function eqEnModoAuxURL() {
    return (new URLSearchParams(window.location.search).get('categoria') || '').toUpperCase() === 'AUXILIARES';
}

// ─── Card de Distribución: UNA sola lista con todas las secciones ─────────────
// La card muestra TODAS las vistas disponibles apiladas en una sola lista, separadas por
// sección: EQUIPOS (siempre), DETALLES (DETALLE_UBICACION_ACTUAL, solo en frentes fuera de la
// flota; arranca recogida, ver eqToggleDetalles) y AUXILIARES (cuando hay distribución de
// auxiliares). El clic en la card (fuera de una fila) NO intercambia el contenido: hace SCROLL
// rápido a la siguiente sección. Los clics sobre una fila (li) conservan su acción de filtrar.
// Cada vista guarda su HTML en su variable.
window.__distribHtml = null;                               // HTML de EQUIPOS (vista por defecto)
window.__eqDetallesAbierto = false;                        // DETALLES desplegada (sobrevive a los repintados AJAX)
window.__distribUbiHtml = window.__distribUbiHtml || '';   // HTML de DETALLES (lo fija el Blade / AJAX)
window.__distribAuxHtml = window.__distribAuxHtml || '';   // HTML de AUXILIARES (lo fija el Blade / AJAX)
window.__distSecIdx = 0;                                   // última sección a la que saltó el botón
let _eqScrollRAF = null;                                    // id de la animación de scroll en curso
// Cancela la animación de scroll en curso (si la hay). Se llama al arrancar una nueva y también
// al repintar la lista (_eqRenderDistribucion), para que una animación vieja no siga escribiendo
// scrollTop sobre el contenedor recién reseteado.
function _eqCancelScroll() {
    if (_eqScrollRAF !== null) { cancelAnimationFrame(_eqScrollRAF); _eqScrollRAF = null; }
}

function _eqHayDistribAux() {
    return !!(window.__distribAuxHtml && String(window.__distribAuxHtml).trim());
}
function _eqHayDistribUbi() {
    return !!(window.__distribUbiHtml && String(window.__distribUbiHtml).trim());
}
// Secciones disponibles en orden: "equipos" siempre; "aux" cuando hay distribución de
// auxiliares; "detalles" (solo en frentes fuera de la flota) AL FINAL, después de los dos
// gráficos (pedido del cliente).
function _eqVistasDistrib() {
    const v = ['equipos'];
    if (_eqHayDistribAux()) v.push('aux');
    if (_eqHayDistribUbi()) v.push('detalles');
    return v;
}
const _EQ_VISTA_LABEL = { equipos: 'Equipos y Maquinaria', detalles: 'Detalles', aux: 'Auxiliares' };
function _eqActualizarDistribHint() {
    const card = document.getElementById('distribucionCard');
    if (!card) return;
    const vistas = _eqVistasDistrib();
    if (vistas.length <= 1) { card.style.cursor = 'default'; card.title = ''; return; }
    const nombres = vistas.map(function (v) { return _EQ_VISTA_LABEL[v] || v; });
    card.style.cursor = 'pointer';
    card.title = 'Clic para saltar entre secciones: ' + nombres.join(' · ');
}
// Pinta TODAS las secciones disponibles apiladas en el contenedor, cada una envuelta en un
// bloque con ancla (.eq-distrib-sec[data-vista]) para poder saltar a ella con el botón.
function _eqRenderDistribucion() {
    const cont = document.getElementById('distributionStatsContainer');
    if (!cont) { _eqActualizarDistribHint(); return; }
    const htmlPorVista = {
        equipos:  window.__distribHtml,
        detalles: window.__distribUbiHtml,
        aux:      window.__distribAuxHtml
    };
    const html = _eqVistasDistrib().map(function (v) {
        const h = htmlPorVista[v];
        return (h && String(h).trim())
            ? '<div class="eq-distrib-sec" data-vista="' + v + '">' + h + '</div>'
            : '';
    }).join('');
    if (html) cont.innerHTML = html;
    // Si el usuario ya desplegó DETALLES (p. ej. tocó una fila para filtrar), el repintado no la recoge.
    const detalles = window.__eqDetallesAbierto ? cont.querySelector('.eq-detalles') : null;
    if (detalles) _eqPonerDetalles(detalles, true);
    window.__distSecIdx = 0;
    _eqCancelScroll();       // que una animación en curso no arrastre el contenedor recién reseteado
    cont.scrollTop = 0;
    _eqActualizarDistribHint();
}
// Sincroniza tras un render del BLADE (carga dura o navegación SPA): el contenedor acaba de
// pintar SOLO la distribución de EQUIPOS. La capturamos como su HTML base (salvo que ya esté
// unificado, para no recapturar las secciones apiladas) y renderizamos la lista unificada.
window.eqSyncDistribToggle = function () {
    const cont = document.getElementById('distributionStatsContainer');
    if (cont && !cont.querySelector('.eq-distrib-sec')) window.__distribHtml = cont.innerHTML;
    _eqRenderDistribucion();
};
// Scroll suave propio (rAF): el nativo scrollTo({behavior:'smooth'}) no anima en este
// contenedor, así que lo hacemos a mano con easeInOutQuad. `now` viene del rAF (sin depender
// de performance.now/Date). Fija el scrollTop cada frame; el navegador lo acota al máximo.
function _eqScrollSuave(cont, destino, dur) {
    dur = dur || 350;
    // Cancelar SIEMPRE la animación previa primero (aun si delta=0, para que un clic que ya está
    // en su destino detenga una animación anterior en vez de dejarla correr): el último clic manda.
    _eqCancelScroll();
    const ini = cont.scrollTop, delta = destino - ini;
    if (!delta) return;
    // Con la pestaña oculta rAF no dispara → salto instantáneo (sin animación).
    if (document.hidden) { cont.scrollTop = destino; return; }
    let t0 = null;
    function paso(now) {
        if (t0 === null) t0 = now;                     // 1er frame fija el origen de tiempo
        const p = Math.min(1, (now - t0) / dur);
        const e = p < 0.5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2; // easeInOutQuad
        cont.scrollTop = ini + delta * e;
        _eqScrollRAF = p < 1 ? requestAnimationFrame(paso) : null;
    }
    _eqScrollRAF = requestAnimationFrame(paso);
}
// Despliega / recoge la sección "Detalles" (partials/ubicaciones_stats arranca recogida). Se
// llama desde el encabezado de la sección (clic o Enter/Espacio). El estado se recuerda en
// __eqDetallesAbierto para que los repintados AJAX (_eqRenderDistribucion) lo respeten.
function _eqPonerDetalles(sec, abierta) {
    sec.classList.toggle('is-recogido', !abierta);
    const encabezado = sec.querySelector('.eq-detalles-toggle');
    if (encabezado) encabezado.setAttribute('aria-expanded', abierta ? 'true' : 'false');
}
window.eqToggleDetalles = function (encabezado) {
    const sec = encabezado.closest('.eq-detalles');
    if (!sec) return;
    window.__eqDetallesAbierto = sec.classList.contains('is-recogido');
    _eqPonerDetalles(sec, window.__eqDetallesAbierto);
};
window.onDistribucionCardClick = function (e) {
    // Clic en una fila de datos (li) → respetar su filtro (selectOption/loadEquipos), no navegar.
    // Clic en el encabezado de "Detalles" → solo despliega/recoge esa sección (eqToggleDetalles).
    if (e.target.closest('li, .eq-detalles-toggle')) return;
    const cont = document.getElementById('distributionStatsContainer');
    if (!cont) return;
    const secs = Array.prototype.slice.call(cont.querySelectorAll('.eq-distrib-sec'));
    if (secs.length <= 1) return;              // una sola sección → nada que navegar
    // Saltar a la siguiente sección (cíclico) desplazando el contenedor hasta su tope.
    window.__distSecIdx = ((window.__distSecIdx || 0) + 1) % secs.length;
    const target = secs[window.__distSecIdx];
    const dy = target.getBoundingClientRect().top - cont.getBoundingClientRect().top;
    const maxTop = cont.scrollHeight - cont.clientHeight;
    _eqScrollSuave(cont, Math.max(0, Math.min(cont.scrollTop + dy, maxTop)), 350);
};
document.addEventListener('DOMContentLoaded', window.eqSyncDistribToggle);

// La card de distribución (#distribucionCard) tiene scroll interno acotado (#distributionStatsContainer:
// max-height:62vh; overflow-y:auto; overscroll-behavior:contain). La RUEDA del mouse sobre la card
// desplaza SOLO el Consolidado; al llegar a su tope NO encadena a la página (overscroll-behavior:contain).
// Fuera de la card, la rueda mueve el scroll vertical de la página con normalidad.
// NOTA: antes un handler global de wheel redirigía el scroll de la card a window.scrollBy — se eliminó
// a pedido para que la rueda quede "atrapada" dentro del Consolidado. El scroll lo maneja el CSS nativo.

// Acordeón de las cards de stats en MÓVIL (Equipos y Maquinaria ↔ Auxiliares): solo una
// desplegada a la vez. Al expandir una, recoge la otra. (En escritorio estas cards están
// ocultas — el sidebar las muestra aparte, sin acordeón.)
window.toggleMobileStatsCard = function (cardId) {
    var clicked = document.getElementById(cardId);
    if (!clicked) return;
    var seExpande = clicked.classList.contains('mobstat-collapsed');
    clicked.classList.toggle('mobstat-collapsed');
    if (seExpande) { // quedó desplegada → recoger las demás
        ['equiposConsolidadoCardMobile', 'auxConsolidadoCardMobile'].forEach(function (id) {
            if (id !== cardId) {
                var otra = document.getElementById(id);
                if (otra) otra.classList.add('mobstat-collapsed');
            }
        });
    }
};

// ── En TELÉFONO la card de Distribución vive dentro del Dashboard de Flota ──
// En móvil el sidebar completo se oculta (estilos_globales.css) y con él desaparecía la
// lista de "Ubicación por Frente" / "Equipos y Maquinaria". En vez de duplicar el HTML
// (dos nodos que habría que repintar en cada AJAX y que acaban desincronizados), se MUDA
// el mismo nodo al hueco #fdmDistribucionSlot del modal: _eqRenderDistribucion() lo busca
// por id, así que sigue pintándose igual esté colgado donde esté.
// Al volver a pantalla ancha se devuelve junto a su ancla #eqDistribHome, en el sidebar.
// El breakpoint 768px es el mismo con el que estilos_globales.css oculta el sidebar: si
// allá cambia, aquí también, o la card se quedaría en tierra de nadie.
window.colocarDistribucionMovil = function () {
    var card = document.getElementById('distribucionCard');
    var slot = document.getElementById('fdmDistribucionSlot');
    var home = document.getElementById('eqDistribHome');
    if (!card || !slot || !home) return;
    if (window.matchMedia('(max-width: 768px)').matches) {
        if (card.parentElement !== slot) slot.appendChild(card);
    } else if (card.previousElementSibling !== home) {
        home.parentElement.insertBefore(card, home.nextSibling);
    }
};
// Guard SPA: los listeners se registran UNA sola vez aunque el script se re-ejecute.
// Se re-coloca también en spa:contentLoaded porque al navegar a equipos el DOM es nuevo
// (card, slot y ancla son otros nodos) y DOMContentLoaded ya no vuelve a dispararse.
if (!window._eqDistribMovilReady) {
    window._eqDistribMovilReady = true;
    document.addEventListener('DOMContentLoaded', window.colocarDistribucionMovil);
    window.addEventListener('spa:contentLoaded', window.colocarDistribucionMovil);
    window.matchMedia('(max-width: 768px)').addEventListener('change', window.colocarDistribucionMovil);

    // Tocar un frente/tipo de esa lista DENTRO del Dashboard CIERRA el modal. El filtro sí
    // se aplicaba, pero sobre la tabla que queda DETRÁS: con el modal encima parecía que el
    // toque no hacía nada. Y el Dashboard no recarga sus cifras al filtrar, así que se
    // quedaba mostrando un total que ya no correspondía al filtro recién puesto.
    // Delegado en document y no en cada <li>: las filas las repinta _eqRenderDistribucion()
    // en cada AJAX y sus onclick viven en los partials de Blade (distribution_stats,
    // ubicaciones_stats y la variante de auxiliares) — así el cierre se resuelve en UN solo
    // sitio en vez de repetirlo en cada plantilla. Corre DESPUÉS del onclick de la fila
    // (burbujeo), de modo que primero filtra y luego cierra.
    document.addEventListener('click', function (e) {
        if (!e.target.closest) return;
        if (!e.target.closest('#fdmDistribucionSlot')) return;  // solo dentro del Dashboard
        if (!e.target.closest('li')) return;                    // fuera de una fila no filtra
        if (window.closeFleetDashboard) window.closeFleetDashboard();
    });
}

// Scroll sincronizado: mueve el sidebar proporcionalmente al scroll de la página
// para que la card de distribución (última del sidebar) quede visible al bajar.
// max-height/overflow se aplican inline solo cuando pageMax > 0; si la página
// no hace scroll se eliminan para no clipar el sidebar (almacén corto, etc.).
// Guard de página: solo actúa cuando equiposTableBody está en el DOM (evita
// modificar el sidebar de almacén y otras páginas que comparten .counter-sidebar).
// Guard SPA: el listener se registra una sola vez aunque el script se re-ejecute.
function _syncSidebarScroll() {
    // Solo en la página de equipos — otras páginas tienen su propio .counter-sidebar.
    if (!document.getElementById('equiposTableBody')) return;
    const sidebar = document.querySelector('.counter-sidebar');
    if (!sidebar) return;
    const pageMax = document.documentElement.scrollHeight - window.innerHeight;
    if (pageMax <= 0) {
        // Página sin scroll: retirar max-height para que el sidebar no quede clipado.
        if (sidebar._scrollSyncActive) {
            sidebar._scrollSyncActive = false;
            sidebar.style.maxHeight  = '';
            sidebar.style.overflowY  = '';
        }
        return;
    }
    // Primera vez que la página tiene scroll: activar max-height + scrollbar oculto.
    // También se llama en DOMContentLoaded y spa:contentLoaded para evitar CLS
    // (sin esto el sidebar se expandía a altura natural hasta el primer scroll).
    if (!sidebar._scrollSyncActive) {
        sidebar._scrollSyncActive = true;
        sidebar.style.maxHeight      = 'calc(100vh - 40px)';
        sidebar.style.overflowY      = 'auto';
        sidebar.style.scrollbarWidth = 'none';
        // webkit: inyectar <style> una sola vez vía clase auxiliar.
        if (!document.getElementById('_sidebarScrollbarStyle')) {
            const s = document.createElement('style');
            s.id = '_sidebarScrollbarStyle';
            s.textContent = '.counter-sidebar._scroll-sync::-webkit-scrollbar{display:none}';
            document.head.appendChild(s);
        }
        sidebar.classList.add('_scroll-sync');
    }
    const overflow = sidebar.scrollHeight - sidebar.clientHeight;
    if (overflow <= 0) return;
    sidebar.scrollTop = (window.scrollY / pageMax) * overflow;
}
if (!window._sidebarScrollListenerReady) {
    window._sidebarScrollListenerReady = true;
    // Aplicar en carga inicial y navegación SPA para evitar CLS antes del primer scroll.
    document.addEventListener('DOMContentLoaded', _syncSidebarScroll);
    window.addEventListener('spa:contentLoaded', _syncSidebarScroll);
    window.addEventListener('scroll', _syncSidebarScroll, { passive: true });
}

window.filterByStatus = function (status) {
    // En modo AUXILIAR (card de arriba = "Equipos Auxiliares") los bloques controlan los
    // AUXILIARES, no los equipos. Se delega a filterAuxByStatus, que además permite REGRESAR
    // a la vista del frente con un segundo clic en el bloque ya activo.
    if (eqEnModoAuxURL()) {
        window.filterAuxByStatus(status);
        return;
    }

    // En modo "Con / Sin documento" los bloques NO filtran por estado: filtran la
    // LISTA por presencia del documento. Verde = Con · Rojo = Sin · TOTAL = ambos.
    if (window.__equiposDocMode) {
        let presence = null;
        if (status === "OPERATIVO")        presence = "con";
        else if (status === "INOPERATIVO") presence = "sin";
        else if (status === "")            presence = "all";
        if (presence) {
            window.__equiposDocPresence = presence;
            window.__updateDocPresenceUI();
            window.loadEquipos();
            return;
        }
    }

    const dropdown = document.getElementById("estadoAdvFilter");
    if (!dropdown) return;

    if (status === "") {
        window.clearDropdownFilter("estadoAdvFilter");
    } else {
        // Obtenemos el input oculto para verificar si ya está seleccionado (toggle)
        const hiddenInput = dropdown.querySelector('input[name="estado"]');
        if (hiddenInput && hiddenInput.value === status) {
            window.clearDropdownFilter("estadoAdvFilter");
        } else {
            window.selectOption("estadoAdvFilter", status, status);
        }
    }

    // El sistema selectOption despacha un evento, pero llamamos manualmente para asegurar inmediatez
    window.loadEquipos();
};

// Filtra desde la card "Equipos Auxiliares" (TOTAL / Operativo / Inoperativo), igual
// que filterByStatus lo hace para la card de equipos. Como auxiliares y equipos son
// tablas distintas, entrar a "ver auxiliares" = modo auxiliar (categoria=AUXILIARES,
// todos los tipos) conservando el FRENTE activo y aplicando el estado elegido.
//  status === ''           -> todos los auxiliares del frente
//  status === 'OPERATIVO'  -> solo operativos
//  status === 'INOPERATIVO'-> solo inoperativos
window.filterAuxByStatus = function (status) {
    status = status || '';

    // En modo DOCUMENTO (filtro por un doc compartido propiedad/certificado) los bloques de la
    // card aux filtran por PRESENCIA del documento (Con/Sin/Todos) — igual que la card de
    // equipos — no por estado ni entrando a modo auxiliar. Verde=Con · Rojo=Sin · TOTAL=ambos.
    if (window.__equiposDocMode) {
        const presence = status === 'OPERATIVO' ? 'con' : (status === 'INOPERATIVO' ? 'sin' : 'all');
        window.__equiposDocPresence = presence;
        window.__updateDocPresenceUI();
        window.loadEquipos();
        return;
    }

    const cur = new URLSearchParams(window.location.search);
    const enAux = eqEnModoAuxURL();
    const estadoActual = cur.get('estado') || '';

    // Conserva el contexto del frente y de la búsqueda al entrar/salir.
    const params = new URLSearchParams();
    const frente = cur.get('id_frente');
    if (frente) params.set('id_frente', frente);
    const search = cur.get('search_query');
    if (search) params.set('search_query', search);

    // TOGGLE para REGRESAR rápido: si ya estamos viendo auxiliares con EXACTAMENTE este
    // estado, un segundo clic en el mismo bloque SALE del modo auxiliar y vuelve a la vista
    // del frente (reaparecen las dos cards y la tabla de equipos). En cualquier otro caso,
    // entra/cambia al modo auxiliar con el estado elegido.
    if (!(enAux && estadoActual === status)) {
        params.set('categoria', 'AUXILIARES'); // activa modo auxiliar (todos los tipos)
        if (status) params.set('estado', status);
    }

    const qs = params.toString();
    const url = '/admin/equipos' + (qs ? '?' + qs : '');
    if (typeof window.navigateTo === 'function') window.navigateTo(url);
    else window.location.href = url;
};

// Inyecta un frente RECIÉN CREADO (por una movilización a destino nuevo) en el
// filtro de Frente (#frenteFilterSelect) y en el datalist (#dynamicFrentesList),
// sin recargar la página. Idempotente: si el frente ya está en el DOM no hace nada.
// Antes, un frente creado al movilizar solo aparecía en las sugerencias tras F5.
window.eqRegisterNuevoFrente = function (frente) {
    if (!frente || !frente.id || !frente.nombre) return;
    const fid    = String(frente.id);
    const nombre = String(frente.nombre).trim();
    if (!nombre) return;

    // 1) Datalist — es la fuente desde la que el modal de movilización reconstruye
    //    frentesData en cada apertura, así que al reabrirlo ya sugerirá este frente.
    const dl = document.querySelector('#dynamicFrentesList');
    if (dl && !dl.querySelector(`option[data-id="${fid}"]`)) {
        const opt = document.createElement('option');
        opt.value = nombre;
        opt.setAttribute('data-id', fid);
        opt.setAttribute('data-ubicacion', (frente.ubicacion || '').toString().toUpperCase());
        dl.appendChild(opt);
    }

    // 2) Dropdown del filtro de Frente — inserta el item alfabéticamente (deja arriba
    //    los centinelas 'all'/'none'). El onclick espeja el de los items server-render.
    const list = document.querySelector('#frenteFilterSelect .dropdown-item-list');
    if (list && !list.querySelector(`.dropdown-item[data-value="${fid}"]`)) {
        const item = document.createElement('div');
        item.className = 'dropdown-item';
        item.setAttribute('data-value', fid);
        const safeNombre = nombre.replace(/\\/g, '\\\\').replace(/'/g, "\\'");
        item.setAttribute('onclick',
            `selectOption('frenteFilterSelect', '${fid}', '${safeNombre}'); loadEquipos();`);
        // Misma forma que los del servidor: el nombre en .frente-nombre (sin el estado de venta).
        const span = document.createElement('span');
        span.className = 'frente-nombre';
        span.textContent = nombre;
        item.appendChild(span);
        const ref = Array.from(list.querySelectorAll('.dropdown-item')).find((el) => {
            const v = el.getAttribute('data-value');
            const n = (el.querySelector('.frente-nombre') || el).textContent.trim();
            return v && v !== 'all' && v !== 'none' && n.toUpperCase() > nombre.toUpperCase();
        });
        if (ref) list.insertBefore(item, ref);
        else list.appendChild(item);
    }
};

// Filtros activos de la pantalla, leídos de los inputs. FUENTE ÚNICA: la usan la tabla
// (loadEquipos) y la exportación a Excel (exportEquipos), que tienen que traer exactamente
// lo mismo. Cuando el export releía los inputs por su cuenta se le quedaron fuera ejes
// enteros —GPS, doc_presence— y el Excel salía con más equipos de los que se veían.
// Valor null = ese filtro no está puesto.
window.eqFiltrosActivos = function () {
    const advancedPanel = document.getElementById("advancedFilterPanel");

    // Helper robusto para obtener valores de inputs
    const getVal = (selector, parent = document) => {
        const el = parent.querySelector(selector);
        if (!el) return null;
        return el.value && el.value.trim() !== "" ? el.value.trim() : null;
    };

    return {
        search_query: getVal("#searchInput"),
        id_frente: getVal('input[name="id_frente"]'),
        id_tipo: getVal('input[name="id_tipo"]'),
        modelo: getVal('input[name="modelo"]', advancedPanel || document),
        marca: getVal('input[name="marca"]', advancedPanel || document),
        detalle_ubicacion: getVal('input[name="detalle_ubicacion"]', advancedPanel || document),
        anio: getVal('input[name="anio"]', advancedPanel || document),
        categoria: getVal('input[name="categoria"]', advancedPanel || document),
        estado: getVal('input[name="estado"]', advancedPanel || document),
        gps: getVal('input[name="gps"]', advancedPanel || document),
        color: getVal('input[name="color"]', advancedPanel || document),
        combustible: getVal('input[name="combustible"]', advancedPanel || document),
        detalle: getVal('input[name="detalle"]', advancedPanel || document),
        titular: getVal('input[name="titular"]', advancedPanel || document),
        aseguradora: getVal('input[name="aseguradora"]', advancedPanel || document),
        certificadora: getVal('input[name="certificadora"]', advancedPanel || document),
        confirmado: getVal('input[name="confirmado"]', advancedPanel || document),
        filter_propiedad: document.getElementById("chk_propiedad")?.checked
            ? "true"
            : null,
        filter_poliza: document.getElementById("chk_poliza")?.checked
            ? "true"
            : null,
        filter_rotc: document.getElementById("chk_rotc")?.checked
            ? "true"
            : null,
        filter_racda: document.getElementById("chk_racda")?.checked
            ? "true"
            : null,
        filter_adicional: document.getElementById("chk_adicional")?.checked
            ? "true"
            : null,
        filter_adicional_2: document.getElementById("chk_adicional_2")?.checked
            ? "true"
            : null,
        // Dirección del filtro de documento (bloques clicables del Consolidado).
        // Solo se envía si NO es el default 'con', para no ensuciar la URL.
        doc_presence: (window.__equiposDocPresence && window.__equiposDocPresence !== "con")
            ? window.__equiposDocPresence
            : null,
    };
};

// Filtros de TEXTO CON LISTA: «Detalle» del panel (#detalleAdvFilter) y los de las ventanas que abren
// las lupas de «Documentación Cargada» (#titularAdvFilter, #aseguradoraAdvFilter;
// partials/ventana_filtro_lista). Se escribe para buscar en la lista de lo ya escrito y el filtro se
// aplica SOLO al elegir uno de la lista (clic o Enter = el primero visible). El valor aplicado vive
// en el input oculto del desplegable (name="detalle" / "titular" / "aseguradora", el que leen
// loadEquipos y equipos_local.js).
//   · Detalle: la casilla muestra lo aplicado y, al salir de ella sin elegir, vuelve a mostrarlo.
//   · Ventanas (casilla con data-placeholder): como el filtro Frente, la casilla queda VACÍA y lo
//     aplicado va de texto de fondo, para escribir encima sin borrar nada.
function _eqTextoMarcar(dd, valor) {
    const inp = dd && dd.querySelector('input[type="text"]');
    const oculto = dd && dd.querySelector('input[type="hidden"]');
    if (!inp || !oculto) return null;
    oculto.value = valor;
    if (inp.dataset.placeholder !== undefined) {
        inp.value = '';
        inp.placeholder = valor || inp.dataset.placeholder;
    } else {
        inp.value = valor;
    }
    dd.classList.remove('active');
    const caja = inp.closest('.adv-trigger');
    if (caja) {
        caja.classList.toggle('filter-active', valor !== '');
        const x = caja.querySelector('[data-clear-btn]');
        if (x) x.style.display = valor !== '' ? 'block' : 'none';
    }
    // Lo que se marca mientras el filtro esté puesto: su lupa, el «Quitar filtro» de su ventana y,
    // en el panel, el nombre aplicado con su X.
    document.querySelectorAll('[data-filtro-de="' + dd.id + '"]').forEach(b => {
        b.classList.toggle('activo', valor !== '');
        const texto = b.querySelector('[data-filtro-texto]');
        if (texto) { texto.textContent = valor; texto.title = valor; }
    });
    return inp;
}
// Sugerencias: se abren al entrar en la casilla y se filtran con lo que se escribe
// (filterDropdownOptions, el mismo filtro que la lista de Color).
window.eqTextoSugerir = function (inp) {
    const lista = inp.closest('.custom-dropdown');
    if (!lista) return;
    window.closeAllDropdowns(lista);
    window.filterDropdownOptions(inp);
    lista.classList.add('active');
    window.ajustarListaDropdown(lista);   // uicomponents.js: que quepa (está en la última fila del panel)
};
window.eqTextoElegir = function (item) {
    if (!_eqTextoMarcar(item.closest('.custom-dropdown'), item.dataset.value)) return;
    const ventana = item.closest('.eq-ventana-filtro');
    if (ventana) window.eqVentanaCerrar(ventana.id);   // elegir en una ventana la cierra
    window.loadEquipos();
};
window.eqTextoEnter = function (inp) {
    const primero = Array.from(inp.closest('.custom-dropdown').querySelectorAll('.dropdown-item'))
        .find(it => it.style.display !== 'none');
    if (primero) window.eqTextoElegir(primero);
};
// Detalle: al salir sin elegir, lo escrito no filtra y la casilla vuelve a lo aplicado. Con espera
// para que el clic en una sugerencia (que llega después del blur) se procese antes.
window.eqTextoRestaurar = function (inp) {
    setTimeout(function () {
        const oculto = inp.closest('.custom-dropdown')?.querySelector('input[type="hidden"]');
        if (oculto && document.activeElement !== inp) inp.value = oculto.value;
    }, 200);
};
// recargar=false: quien llama ya recarga la tabla (Limpiar, cambio a modo aux).
window.eqTextoLimpiar = function (id, recargar) {
    if (_eqTextoMarcar(document.getElementById(id), '') && recargar) window.loadEquipos();
};
// Todos a la vez: lo usan «Limpiar» y el paso a modo auxiliar. soloDeEquipos: solo los que no
// aplican a auxiliares (el paso a modo aux); la certificadora es del certificado, que también tienen
// los auxiliares, y se queda.
window.eqTextosLimpiar = function (soloDeEquipos) {
    const ids = ['detalleAdvFilter', 'titularAdvFilter', 'aseguradoraAdvFilter'];
    if (!soloDeEquipos) ids.push('certificadoraAdvFilter');
    ids.forEach(id => window.eqTextoLimpiar(id, false));
};
// Las lupas de «Documentación Cargada» abren su ventana en el centro de la pantalla con la lista ya
// desplegada; el panel se esconde mientras tanto (el CSS con :has, admin_equipos_index.css). Se
// cierra con su X, Esc, un clic fuera o al elegir, y el panel vuelve. Cerrarla NO quita el filtro
// (lo quita «Quitar filtro» o «Limpiar»). El onclick de las lupas corta la propagación: el clic
// global de uicomponents cierra los desplegables y cerraba la lista recién abierta por el focus.
// Al abrir arma la lista con los filtros de ese momento (EquiposLocal.opcionesDocumento): solo los
// nombres que existen con ellos, para que el filtro se combine con los demás.
window.eqVentanaAbrir = function (id) {
    const ventana = document.getElementById(id);
    const inp = ventana?.querySelector('input[type="text"]');
    if (!inp) return;
    ventana.hidden = false;
    inp.value = '';
    inp.focus();

    const lista = ventana.querySelector('.dropdown-item-list');
    if (!lista || !window._eqVista) return;
    // Cada nombre con cuántos equipos (o auxiliares) lo tienen con los filtros de ahora; el aplicado,
    // marcado. Si no hay ninguno, un aviso en lugar de la lista vacía.
    const aplicado = (ventana.querySelector('input[type="hidden"]')?.value || '').toUpperCase();
    const nombres = window.EquiposLocal.opcionesDocumento(window._eqVista, window.eqFiltrosActivos(), ventana.dataset.campo, true);
    lista.replaceChildren(...nombres.map(o => {
        const item = document.createElement('div');
        item.className = 'dropdown-item' + (o.nombre.toUpperCase() === aplicado ? ' eq-ventana-elegido' : '');
        item.dataset.value = o.nombre;
        item.title = o.nombre;
        const nombre = document.createElement('span');
        nombre.className = 'eq-ventana-nombre';
        nombre.textContent = o.nombre;
        const n = document.createElement('span');
        n.className = 'eq-ventana-n';
        n.textContent = o.n;
        item.append(n, nombre);   // la cifra primero: flota a la derecha (la lista pone display:block a los items)
        item.onclick = function () { window.eqTextoElegir(this); };
        return item;
    }));
    const total = ventana.querySelector('[data-ventana-total]');
    if (total) total.textContent = nombres.length === 1 ? '1 opción' : nombres.length + ' opciones';
    const vacio = ventana.querySelector('[data-ventana-vacio]');
    if (vacio) vacio.hidden = nombres.length > 0;
};
window.eqVentanaCerrar = function (id) {
    const ventana = document.getElementById(id);
    if (!ventana) return;
    ventana.hidden = true;
    ventana.querySelector('.custom-dropdown')?.classList.remove('active');
    const inp = ventana.querySelector('input[type="text"]');
    if (inp) inp.value = '';
};

// Botón de Filtros Avanzados en ROJO (.activo, el componente .btn-filtro-avanzado de
// estilos_globales.css) si hay algún filtro del panel activo. Lo llama loadEquipos; mismo criterio
// que $hasAnyAdv del Blade, que pone la clase al cargar la página.
window.eqPintarBotonFiltros = function (filters) {
    const btnAdv = document.getElementById('btnAdvancedFilter');
    if (!btnAdv) return;
    const f = filters || window.eqFiltrosActivos();
    btnAdv.classList.toggle('activo', !!(f.modelo || f.marca || f.anio || f.categoria || f.estado || f.gps || f.color || f.combustible || f.detalle || f.titular || f.aseguradora || f.certificadora || f.confirmado || f.filter_propiedad || f.filter_poliza || f.filter_rotc || f.filter_racda || f.filter_adicional || f.filter_adicional_2));
};

// Repintado sin rehacer la tabla (window.repintarFilas, dom_helpers.js): solo se crean las filas
// que cambiaron; las demás conservan su foto ya cargada y su selección.
function eqRepintarFilas(tableBody, filas) {
    const nuevas = window.repintarFilas(tableBody, filas);
    if (window._registerLazyImages) nuevas.forEach((tr) => window._registerLazyImages(tr));
    tableBody.style.opacity = '1';
}

// Scroll infinito: al acercarse a la última fila se pide el lote siguiente (offset = nextOffset).
// Un solo vigilante por tabla: cada pintado reemplaza al anterior.
function eqSeguirConScroll(tableBody, data, vigente) {
    if (tableBody._eqMas) { tableBody._eqMas.disconnect(); tableBody._eqMas = null; }
    const ultima = tableBody.lastElementChild;
    if (!data.hasMore || typeof data.nextOffset !== 'number' || !ultima) return;
    const obs = tableBody._eqMas = new IntersectionObserver((entries) => {
        if (!entries[0] || !entries[0].isIntersecting) return;
        obs.disconnect();
        if (tableBody._eqMas === obs) tableBody._eqMas = null;
        if (vigente()) window.loadEquipos(null, true, { offset: data.nextOffset, append: true });
    }, { root: null, rootMargin: '400px', threshold: 0 });
    obs.observe(ultima);
}

window.loadEquipos = function (url = null, silent = false, opts = {}) {
    // Defensa: si el primer argumento es boolean (caller antiguo que usaba loadEquipos(true)),
    // interpretarlo como el flag silent para no romper con "baseUrl.includes is not a function".
    if (typeof url === 'boolean') { silent = url; url = null; }
    if (url !== null && typeof url !== 'string') { url = null; }
    const offset = Math.max(0, parseInt(opts.offset, 10) || 0);
    const append = !!opts.append;
    const tableBody = document.getElementById("equiposTableBody");
    if (!tableBody) return Promise.resolve();

    // El filtro Tipo depende del Frente: eqSyncTiposFrente() marca con 'eq-tipo-oculto' los
    // tipos que NO existen en el frente elegido, y el buscador del dropdown respeta esa clase
    // (uicomponents.js). Se sincroniza AQUI, en el punto por el que pasan TODOS los cambios de
    // filtro, y no en cada onclick: antes cada sitio tenia que acordarse de llamarla y las
    // cards de Distribucion ("Ubicacion por Frente" y la de auxiliares) no lo hacian, asi que
    // al cambiar de frente desde una card el dropdown de Tipo se quedaba con las marcas del
    // frente ANTERIOR y dejaba de sugerir tipos que si estaban en el nuevo.
    // En `append` (scroll infinito) NO se toca: ahi no cambio ningun filtro, solo se piden
    // mas filas, y eqSyncTiposFrente puede resetear el Tipo a "TODOS" si deja de pertenecer
    // al frente — algo que no debe pasar en mitad de una paginacion.
    // Marca y Modelo dependen del TIPO por el mismo motivo, y se sincronizan en el mismo
    // punto: si se llamaran desde cada onclick volveria el problema de arriba.
    if (!append) {
        if (typeof window.eqSyncTiposFrente === 'function') window.eqSyncTiposFrente();
        if (typeof window.eqSyncMarcaModeloTipo === 'function') window.eqSyncMarcaModeloTipo();
    }

    // Una consulta más nueva deja obsoleta a esta (si la copia aún no abrió, terminan en desorden).
    const turno = window._eqTurno = (window._eqTurno || 0) + 1;
    const vigente = () => turno === window._eqTurno;

    // Repintado porque llegó la copia nueva (opts.cuantos): solo se cambian las filas distintas
    // (eqRepintarFilas), así que las fotos de las demás siguen su carga y la tabla no se atenúa.
    const repintado = !!opts.cuantos && !append;

    // Limpiar la cola de imágenes: los nodos viejos serán reemplazados por los nuevos.
    if (!repintado && window._resetImageLoader) window._resetImageLoader();

    let baseUrl = url || window.location.pathname;

    // Al cambiar de modo aux → equipo (o viceversa), los inputs de modelo/marca/anio
    // pueden tener valores del modo anterior que no aplican en la nueva tabla.
    // Se limpian antes de leer los filtros para evitar 0 resultados por valores cruzados.
    // Excepción: _skipModoClear=true cuando el propio click de modelo/marca provoca el cambio
    // (el valor recién elegido DEBE preservarse, no borrarse).
    const _tipoInputEl = document.querySelector('#tipoFilterSelect input[name="id_tipo"]');
    {
        const newIsAux = _tipoInputEl && (_tipoInputEl.value || '').startsWith('tipo_aux:');
        const wasAux = document.body.classList.contains('eq-aux-mode');
        if (newIsAux !== wasAux && !window._skipModoClear && typeof window.clearDropdownFilter === 'function') {
            // También los que el modo aux OCULTA (.adv-filter-eq-only): si quedaran con valor,
            // el botón seguiría rojo sin nada visible que limpiar y, al volver a equipos, se
            // aplicarían sin que el usuario los viera.
            ['modeloAdvFilter', 'marcaAdvFilter', 'anioAdvFilter', 'categoriaAdvFilter', 'gpsAdvFilter', 'colorAdvFilter', 'combustibleAdvFilter'].forEach(function(id) {
                window.clearDropdownFilter(id);
            });
            window.eqTextosLimpiar(true);
            ['chk_poliza', 'chk_rotc', 'chk_racda', 'chk_adicional_2'].forEach(function(id) {
                const chk = document.getElementById(id);
                if (chk) chk.checked = false;
            });
            // Sin esos documentos el lado Con/Sin del Consolidado vuelve al de siempre (igual que
            // clearAdvancedFilters y toggleDocFilter).
            window.__equiposDocPresence = 'con';
        }
        window._skipModoClear = false;
    }

    // Unified Filter Object
    const filters = window.eqFiltrosActivos();

    const params = new URLSearchParams();

    window.eqPintarBotonFiltros(filters);

    // Cleanly append only valid filter values (non-null, non-empty)
    Object.entries(filters).forEach(([key, value]) => {
        if (value && typeof value === "string" && value.trim() !== "") {
            params.append(key, value.trim());
        } else if (value && typeof value !== "string") {
            params.append(key, value);
        }
    });

    // NOTE: reApplySelections() is NOT called here because the table
    // shows a "no filters" message with no real rows to highlight.

    const paramStr = params.toString();
    const finalUrl = paramStr
        ? baseUrl + (baseUrl.includes('?') ? '&' : '?') + paramStr
        : baseUrl;

    // "Ver solo seleccionados": ids_in es estado EFÍMERO del contador. Filtra la consulta pero NO
    // va en finalUrl, que es lo que se empuja a la URL con pushState — así un refresh no deja
    // pegado un filtro de IDs que ya no están seleccionados (la selección es solo de cliente).
    if (window._equiposSoloSel) {
        const selIds = Object.keys(window.selectedEquipos || {});
        if (selIds.length) filters.ids_in = selIds;
        else window._equiposSoloSel = false; // sin selección → modo apagado
    }
    if (!repintado) tableBody.style.opacity = "0.5";

    // Al abrir y en CADA filtro (pedido del usuario 04-11): el spinner tapa mientras se arma la
    // tabla y se va tras el paint de la primera tanda (más abajo). Con la copia es local, así que
    // sale y se va enseguida. No en los silenciosos (repintados, scroll). La llamada que lo abre
    // es la que lo cierra.
    const _didShowPreloader = !silent && !append && !!window.showPreloader;
    if (_didShowPreloader) window.showPreloader();

    // Permisos de quien mira (los pone el Blade en el <tbody>): botones de las filas.
    const puede = {
        editar: tableBody.dataset.editar === '1',
        subirPdf: tableBody.dataset.subirPdf === '1',
    };

    // Tras un guardado (movilizar, cambiar estado…) se espera a que la copia lo traiga (alDia),
    // como en Almacén: si no, la tabla se repinta un instante con el frente de antes.
    // Solo si es la misma consulta que está a la vista: con el servidor lento esa espera dura hasta
    // 10 s y dejaba la X y los filtros sin efecto. Si el usuario cambió de filtro, se pinta ya con
    // lo que hay y lo guardado llega con el evento 'copia-local'. opts.yaMismo (eqAplicarYa): lo
    // guardado ya va encima de la copia, así que se pinta sin esperar.
    const esperaGuardado = !append && !opts.yaMismo && paramStr === window._eqConsultaPintada;
    return window.CopiaLocal.usar('equipos', tableBody)
        .then((vista) => (esperaGuardado ? window.CopiaLocal.alDia('equipos') : Promise.resolve()).then(() => vista))
        .then((vista) => {
            window._eqVista = vista;
            if (!vigente() || !document.contains(tableBody)) return null;
            // Al repintar porque llegó la copia nueva se consulta todo lo ya cargado (opts.cuantos);
            // de eso solo se cambian en la tabla las filas distintas (eqRepintarFilas).
            return window.EquiposLocal.consultar(vista, filters, offset, puede, opts.cuantos);
        })
        .then((data) => {
            if (!data) return;
            window._eqConsultaPintada = paramStr;
            window._eqHasta = data.nextOffset;   // filas cargadas: las que vuelve a consultar un repintado
            // Ya estaba toda la lista: el repintado la trae entera aunque haya crecido. Si pidiera
            // las mismas filas que había, un equipo que entra (de otro frente) dejaba fuera la
            // última fila y los auxiliares del final hasta volver a bajar.
            window._eqCompleto = !data.hasMore;

            // Cargar datos en memoria ANTES de tocar el DOM
            if (data.equiposData) {
                // Object.assign muta en sitio (copia SOLO las claves nuevas). El spread
                // { ...window.equiposData, ... } creaba un objeto nuevo copiando TODO el mapa
                // acumulado (cientos de equipos) en cada búsqueda — trabajo que crece con el uso.
                window.equiposData = window.equiposData || {};
                Object.assign(window.equiposData, data.equiposData);
            }

            // Mapa de detalles de auxiliares: aplica tanto en modo aux (tabla 100% aux) como
            // en el MERGE (filas aux anexadas a la tabla de equipos al filtrar por frente). En
            // ambos la consulta trae data.auxData; lo fusionamos para que el modal del ojo
            // (openAuxDetailsModal) abra instant sin fetch.
            if (data.auxData) {
                window.auxDetailsMap = Object.assign(window.auxDetailsMap || {}, data.auxData);
            }

            // eq-aux-mode: solo cuando tipo_aux: está activo en el dropdown de Tipo.
            // No se activa por categoria=AUXILIARES, para no alterar el panel de filtros.
            document.body.classList.toggle('eq-aux-mode',
                !!(_tipoInputEl && (_tipoInputEl.value || '').startsWith('tipo_aux:')));

            // Stats / distribución / URL: solo en la primera página (offset=0).
            // En lotes subsiguientes (append) los totales ya están correctos y no se tocan.
            if (!append) {
                const hasActiveFilters = !!paramStr;
                const displayStat = (val) => hasActiveFilters ? val : '--';
                // Solo escribe si el valor REALMENTE cambió: si el número/etiqueta es el mismo
                // que ya está en pantalla, no se toca el DOM (evita repintar lo que no cambia).
                const setEl = (id, val) => { const el = document.getElementById(id); if (el && el.textContent !== String(val)) el.textContent = val; };

                // Titulo de la tarjeta segun el modo (Equipos vs Auxiliares). El server-render
                // pone el inicial; aqui se actualiza al cambiar de modo via AJAX.
                document.querySelectorAll('.consolidado-scope').forEach(function (el) {
                    el.textContent = (data.mode === 'aux') ? 'Equipos Auxiliares' : 'Equipos y Maquinaria';
                });

                // Consolidado: modo "Con / Sin documento". La lista sigue filtrada
                // por documento como siempre; aquí solo cambia el Consolidado:
                // los bloques verde/rojo muestran cuántos equipos tienen el doc y
                // cuántos no, y el TOTAL pasa a ser el universo del frente sin el
                // recorte de doc (doc_total). Misma lógica que el render en Blade.
                const docMode = !!(data.stats && data.stats.doc_mode);
                window.__equiposDocMode = docMode;
                const docLabel  = (data.stats && data.stats.doc_label) || '';
                const totalVal  = docMode ? data.stats.doc_total : data.stats.total;
                const operVal   = docMode ? data.stats.doc_con   : data.stats.activos;
                const inopVal   = docMode ? data.stats.doc_sin   : data.stats.inactivos;

                setEl('stats_total',            displayStat(totalVal));
                setEl('stats_activos',          displayStat(operVal));
                setEl('stats_inactivos',        displayStat(inopVal));
                setEl('mobile_stats_total',     displayStat(totalVal));
                setEl('mobile_stats_activos',   displayStat(operVal));
                setEl('mobile_stats_inactivos', displayStat(inopVal));

                // Desglose del TOTAL (cuentan / no cuentan en la flota): solo filtrando por un
                // tipo de equipo y nada más; si no, equipos_local.js deja flotaHtml vacío.
                const flotaHtml = data.flotaHtml || '';
                ['eqFlota', 'eqFlotaMobile'].forEach(function (id) {
                    const el = document.getElementById(id);
                    if (!el) return;
                    if (el.innerHTML !== flotaHtml) el.innerHTML = flotaHtml;
                    el.hidden = !flotaHtml;
                });

                // ── Consolidado de Equipos Auxiliares (panel propio, debajo del de equipos) ──
                // Refleja el filtro de FRENTE (mismas reglas de display: '--' sin filtro).
                // Se oculta en modo aux: ahí el consolidado principal de arriba ya es de
                // auxiliares, así no se duplica.
                const auxCons = data.auxConsolidado || null;
                if (auxCons) {
                    // Modo documento de la card AUX (espejo de equipos): con un doc compartido
                    // activo, TOTAL=doc_total y verde/rojo = Con/Sin [doc]; si no, estado.
                    const auxDoc      = !!auxCons.doc_mode;
                    const auxTotalVal = auxDoc ? auxCons.doc_total : auxCons.total;
                    const auxOperVal  = auxDoc ? auxCons.doc_con   : auxCons.activos;
                    const auxInopVal  = auxDoc ? auxCons.doc_sin   : auxCons.inactivos;
                    setEl('aux_stats_total',            displayStat(auxTotalVal));
                    setEl('aux_stats_activos',          displayStat(auxOperVal));
                    setEl('aux_stats_inactivos',        displayStat(auxInopVal));
                    setEl('aux_mobile_stats_total',     displayStat(auxTotalVal));
                    setEl('aux_mobile_stats_activos',   displayStat(auxOperVal));
                    setEl('aux_mobile_stats_inactivos', displayStat(auxInopVal));
                    // Etiquetas de los bloques verde/rojo de la card aux (escritorio + móvil).
                    setEl('aux_oper_label', auxDoc ? 'Con ' + (auxCons.doc_label || '') : 'Operativo');
                    setEl('aux_inop_label', auxDoc ? 'Sin ' + (auxCons.doc_label || '') : 'Inoperativo');
                    setEl('aux_mobile_oper_label', auxDoc ? 'CON' : 'OPER.');
                    setEl('aux_mobile_inop_label', auxDoc ? 'SIN' : 'INOP.');
                    ['aux_oper_label', 'aux_inop_label'].forEach(function (id) {
                        const el = document.getElementById(id);
                        if (el) el.classList.toggle('is-doc', auxDoc);
                    });
                }
                // Mostrar la card de auxiliares solo cuando NO se filtra por un tipo
                // concreto (frente o sin filtro → los dos; tipo equipo → solo equipos;
                // tipo aux → solo auxiliares).
                const showAux = !!data.showAuxConsolidado;
                ['auxConsolidadoCard', 'auxConsolidadoCardMobile'].forEach(function (id) {
                    const el = document.getElementById(id);
                    if (el) el.style.display = showAux ? '' : 'none';
                });

                // Etiquetas dinámicas de los dos bloques.
                setEl('stats_oper_label',  docMode ? 'Con ' + docLabel  : 'Operativo');
                setEl('stats_inop_label',  docMode ? 'Sin ' + docLabel  : 'Inoperativo');
                setEl('mobile_oper_label', docMode ? 'CON' : 'OPER.');
                setEl('mobile_inop_label', docMode ? 'SIN' : 'INOP.');

                // En modo documento el label es más largo: .is-doc lo achica y lo
                // mantiene en una sola línea (ver CSS .consolidado-stat-label.is-doc).
                ['stats_oper_label', 'stats_inop_label'].forEach((id) => {
                    const el = document.getElementById(id);
                    if (el) el.classList.toggle('is-doc', docMode);
                });

                // En modo documento los bloques verde/rojo/total filtran la LISTA por
                // presencia (Con/Sin/Todos), no por estado. Cursor pointer + tooltips
                // acordes, y resaltar el lado activo (__updateDocPresenceUI).
                const blkOper  = document.getElementById('block_oper');
                const blkInop  = document.getElementById('block_inop');
                const blkTotal = document.getElementById('block_total');
                if (blkOper) {
                    blkOper.style.cursor = 'pointer';
                    blkOper.title = docMode ? ('Ver solo los que tienen ' + docLabel) : 'Filtrar: Operativos';
                }
                if (blkInop) {
                    blkInop.style.cursor = 'pointer';
                    blkInop.title = docMode ? ('Ver solo los que NO tienen ' + docLabel) : 'Filtrar: Inoperativos';
                }
                if (blkTotal) {
                    blkTotal.title = docMode ? 'Ver todos (con + sin)' : 'Ver todos los equipos';
                }
                // Fuera de docMode, resetear la dirección para la próxima vez.
                if (!docMode) window.__equiposDocPresence = 'con';
                window.__updateDocPresenceUI();

                // Distribución: las 3 secciones de la lista unificada (equipos, detalles, aux).
                // "detalles" (DETALLE_UBICACION_ACTUAL) solo viene en frentes fuera de la flota (ESPECIAL, VENDIDO o TRÁMITE DE VENTA).
                // Cada filtro repinta la lista unificada con las secciones nuevas; el reset del
                // scroll a la primera sección lo hace _eqRenderDistribucion.
                const showUbi = !!(data && data.showUbicaciones);
                const ubiHtml = (showUbi && data.ubicaciones) ? data.ubicaciones : '';
                // En un repintado, si no cambió nada, no se reescribe ni se lleva al inicio.
                const distribIgual = repintado && window.__distribHtml === data.distribution
                    && window.__distribAuxHtml === (data.auxDistribution || '') && window.__distribUbiHtml === ubiHtml;
                window.__distribHtml    = data.distribution;
                window.__distribAuxHtml = data.auxDistribution || '';
                window.__distribUbiHtml = ubiHtml;
                if (!distribIgual) _eqRenderDistribucion();

                // Aviso de frente VENDIDO / EN TRÁMITE DE VENTA: solo dentro de un frente de esos.
                const avisoVenta = document.getElementById('eqAvisoVenta');
                if (avisoVenta) {
                    const v = data.frenteVenta;
                    avisoVenta.hidden = !v;
                    if (v) {
                        avisoVenta.className = 'aviso-venta aviso-venta--' + v.clase;
                        avisoVenta.querySelector('[data-titulo]').textContent = v.titulo;
                        avisoVenta.querySelector('[data-nombre]').textContent = v.nombre;
                        avisoVenta.querySelector('[data-texto]').textContent = v.texto;
                        avisoVenta.querySelector('[data-completo]').title = v.titulo + ': ' + v.nombre + '. ' + v.texto;
                    }
                }

                // Al salir de un frente fuera de la flota, limpiar el detalle para que no quede colgado.
                const detalleUbicEl = document.getElementById('detalleUbicacionFilter');
                if (!showUbi && detalleUbicEl && detalleUbicEl.value !== '') {
                    detalleUbicEl.value = '';
                }

                if (!opts.sinHistorial) window.history.pushState(null, '', finalUrl);
            }

            // ── RENDERIZADO PROGRESIVO ───────────────────────────────────────
            // Parseamos el HTML en un contenedor temporal FUERA del DOM
            // (sin esto el navegador no calcula layout → no bloquea)
            if (repintado && data.filas) {
                eqRepintarFilas(tableBody, data.filas);
                reApplySelections();
                if (typeof window.auxRestoreSelection === 'function') window.auxRestoreSelection();
                eqSeguirConScroll(tableBody, data, vigente);
                return;
            }

            const temp = document.createElement('tbody');
            temp.innerHTML = data.html;
            const allRows = Array.from(temp.children);
            // Cada fila recuerda el HTML con que se pintó: el repintado compara contra eso.
            if (data.filas && allRows.length === data.filas.length) allRows.forEach((tr, i) => { tr._filaHtml = data.filas[i]; });

            if (!append) {
                tableBody.innerHTML = '';
            }
            tableBody.style.opacity = '1';

            const CHUNK_SIZE = 30;
            let index = 0;
            let scrollObserver = null;
            let pausedResumeHandler = null;

            function renderNextChunk(entries, observer) {
                // Si es invocado por el IntersectionObserver, asegurar que está intersectando
                if (entries && entries[0] && !entries[0].isIntersecting) return;

                // Desconectar el observador viejo para evitar fugas de memoria
                if (observer) observer.disconnect();

                // Guard #1: una consulta más nueva reemplazó a esta → no insertar filas obsoletas
                if (!vigente()) return;
                // Guard #2: tabla quitada del DOM (nav SPA) → cancelar loop
                if (!document.contains(tableBody)) return;

                // Guard #3: tab oculto → pausar rendering y reanudar cuando vuelva visible.
                // Evita que al volver al navegador el main thread procese N chunks colapsados
                // en un solo frame (síntoma: pantalla "congelada" tras alt-tab).
                if (document.hidden) {
                    if (!pausedResumeHandler) {
                        pausedResumeHandler = () => {
                            if (!document.hidden) {
                                document.removeEventListener('visibilitychange', pausedResumeHandler);
                                pausedResumeHandler = null;
                                renderNextChunk();
                            }
                        };
                        document.addEventListener('visibilitychange', pausedResumeHandler);
                    }
                    return;
                }

                const chunk = allRows.slice(index, index + CHUNK_SIZE);
                if (chunk.length === 0) {
                    reApplySelections();
                    // Restaurar el highlight de seleccion de las filas aux (su set de seleccion
                    // lo mantiene la maquinaria aux embebida, no reApplySelections). Aplica en
                    // modo aux Y en el merge (filas aux anexadas a la tabla de equipos).
                    const hayFilasAux = data.mode === 'aux'
                        || (data.auxData && Object.keys(data.auxData).length > 0);
                    if (hayFilasAux && typeof window.auxRestoreSelection === 'function') {
                        window.auxRestoreSelection();
                    }
                    eqSeguirConScroll(tableBody, data, vigente);
                    return;
                }

                const fragment = document.createDocumentFragment();
                chunk.forEach(node => fragment.appendChild(node));
                tableBody.appendChild(fragment);

                // La selección (resaltado y "ver solo seleccionados") se aplica en CADA lote: al
                // final solo llegaba cuando el usuario bajaba hasta el último, y mientras tanto
                // lo elegido salía sin marcar y las filas no elegidas seguían a la vista.
                reApplySelections();
                if ((window._auxSoloSel || Object.keys(window._auxSelectedMap || {}).length)
                    && typeof window.auxRestoreSelection === 'function') {
                    window.auxRestoreSelection();
                }

                // Registrar SOLO las imágenes de las filas de ESTE lote (no re-escanear todo el
                // tableBody en cada lote: eso era O(n²) — cada lote re-recorría toda la tabla
                // creciente). Las filas del chunk ya están insertadas, así que se consultan
                // directas.
                if (window._registerLazyImages) chunk.forEach(row => window._registerLazyImages(row));

                index += CHUNK_SIZE;

                // Crear un sensor en la antepenúltima fila del chunk para cargar el siguiente
                if (index < allRows.length) {
                    const triggerIndex = Math.max(0, chunk.length - 5);
                    const triggerRow = chunk[triggerIndex];

                    if (triggerRow) {
                        scrollObserver = new IntersectionObserver((obsEntries, obs) => {
                            renderNextChunk(obsEntries, obs);
                        }, {
                            root: null,
                            rootMargin: "300px", // Detectar 300px antes de llegar a la fila
                            threshold: 0
                        });
                        scrollObserver.observe(triggerRow);
                    }
                } else {
                    // Terminamos de inyectar todo: si hay más, el lote siguiente al llegar abajo.
                    reApplySelections();
                    eqSeguirConScroll(tableBody, data, vigente);
                }
            }

            // Nota: ya no mostramos toast de truncado — ahora hay infinite scroll real.

            // Iniciar la inyección del primer chunk
            renderNextChunk();
        })
        .catch((err) => {
            // Sin esto, un fallo de la copia local (IndexedDB bloqueada o llena, una fila rara)
            // dejaba la tabla gris al 50% con los resultados VIEJOS, como si el filtro se
            // hubiese aplicado, y sin ningún aviso.
            console.error('[Equipos] no se pudo armar la tabla', err);
            if (!vigente() || !document.contains(tableBody)) return;
            tableBody.style.opacity = '1';
            if (!silent && typeof window.toast === 'function') {
                window.toast('No se pudo cargar la lista de equipos. Recarga la página.', 'error');
            }
        })
        .finally(() => {
            if (_didShowPreloader && window.hidePreloader) {
                // Doble rAF: el spinner se va DESPUÉS del paint que ya tiene la primera fila.
                requestAnimationFrame(() => requestAnimationFrame(() => window.hidePreloader()));
            }
        });
};

// Repinta lo que se ve desde la copia, con las mismas filas cargadas: solo cambian las distintas.
// yaMismo: sin esperar a que la copia traiga lo guardado (ver loadEquipos).
window.eqRepintarDesdeCopia = function (yaMismo) {
    return window.loadEquipos(null, true, { sinHistorial: true, yaMismo: yaMismo === true, cuantos: window._eqCompleto ? Infinity : Math.max(150, window._eqHasta || 0) });
};

/**
 * Modal de asignacion masiva de DETALLE_UBICACION_ACTUAL.
 * Todos los equipos seleccionados deben estar en el MISMO frente
 * (la ubicacion especifica es relativa al frente donde estan).
 */
window.openUbicacionBulkModal = function (event) {
    if (event) { event.preventDefault(); event.stopPropagation(); }

    // Permiso: asignar ubicacion especifica es parte del flujo de asignacion
    // (mismo que movilizar). Backend valida can('equipos.assign') igual.
    if (window.CAN_ASSIGN_EQUIPOS === false || window.CAN_ASSIGN_EQUIPOS === 'false') {
        if (typeof window.showToast === 'function') {
            window.showToast('No tienes permisos para actualizar detalles.', 'error');
        }
        return;
    }

    // Equipos y auxiliares en el mismo modal (antes cada uno tenía el suyo).
    const selections = Object.values(window.selectedEquipos || {});
    const auxSel = Object.values(window._auxSelectedMap || {});
    if (selections.length === 0 && auxSel.length === 0) {
        window.toast('Selecciona al menos un equipo o auxiliar.', 'error');
        return;
    }

    // Validar mismo frente: la ubicacion especifica solo tiene sentido dentro
    // de un frente concreto. Si hay mezcla → toast moderno (sin modal bloqueante).
    const frentesUnicos = [...new Set(selections.map(s => String(s.frenteId || '')).concat(auxSel.map(a => String(a.frenteId || ''))))];
    if (frentesUnicos.length > 1 || frentesUnicos[0] === '') {
        window.toast('Todo lo seleccionado debe estar en el MISMO frente. Revisa tu selección.', 'error');
        return;
    }

    // ── Leer valor actual de DETALLE_UBICACION_ACTUAL (equiposData / auxDetailsMap) ──
    // Si todos tienen el MISMO valor → pre-cargar.
    // Si difieren (o no hay datos en cache) → dejar vacío para evitar sobreescritura accidental.
    const ids = selections.map(s => s.id);
    const auxIds = auxSel.map(a => a.id);
    const valoresActuales = ids.map(id => {
        const eq = (window.equiposData && window.equiposData[id]) ? window.equiposData[id] : null;
        return eq ? (eq.detalleUbicacion || '') : null;
    }).concat(auxIds.map(id => {
        const aux = (window.auxDetailsMap && window.auxDetailsMap[id]) ? window.auxDetailsMap[id] : null;
        return aux ? (aux.detalle_ubicacion || '') : null;
    }));
    // Si algún equipo no está en cache (null), el valor previo es desconocido → no pre-cargar
    const todosEnCache = valoresActuales.every(v => v !== null);
    const valoresUnicos = todosEnCache ? [...new Set(valoresActuales)] : [];
    // Valor previo común (solo si todos coinciden exactamente)
    const valorPrevioComun = (todosEnCache && valoresUnicos.length === 1) ? valoresUnicos[0] : '';
    // Para el hint informativo: si hay valores distintos, resumirlos
    const hayValoresMixtos = todosEnCache && valoresUnicos.length > 1;

    // Construir modal
    const overlay = document.createElement('div');
    overlay.id = 'ubicacionBulkOverlay';
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);backdrop-filter:blur(3px);z-index:10001;display:flex;align-items:center;justify-content:center;padding:20px;';

    // Agrupar por tipo y contar (mismo resumen limpio que el modal de Movilización):
    // muestra el total por tipo en vez de la placa/serial individual de cada equipo.
    const ubTipoCount = {};
    selections.concat(auxSel).forEach(s => {
        const tipoNombre = (s.tipo && s.tipo.trim() !== '') ? s.tipo.trim().toUpperCase() : 'SIN TIPO';
        ubTipoCount[tipoNombre] = (ubTipoCount[tipoNombre] || 0) + 1;
    });
    const chipsHtml = Object.entries(ubTipoCount)
        .sort((a, b) => b[1] - a[1])
        .map(([tipoNombre, cant]) => {
            // Mismo chip que el modal de Movilización: círculo (cantidad) + nombre,
            // sin caja; el grid exterior alinea las columnas entre todas las filas.
            return `<div style="display:flex;align-items:center;gap:7px;">
                <div style="width:20px;height:20px;background:#1e293b;color:white;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;flex-shrink:0;">${cant}</div>
                <span style="font-size:10px;font-weight:700;color:#1e293b;text-transform:uppercase;letter-spacing:0.1px;">${tipoNombre}</span>
            </div>`;
        }).join('');

    overlay.innerHTML = `
        <div style="background:white;width:100%;max-width:440px;border-radius:16px;box-shadow:0 25px 50px -12px rgba(0,0,0,0.25);overflow:hidden;animation:ubBulkIn 0.22s cubic-bezier(0.16,1,0.3,1);">
            <!-- Header mismo patron que modal de Anclaje: fondo #1e293b + titulo centrado con icono de acento -->
            <div style="background:#1e293b;padding:18px;color:white;display:flex;justify-content:center;align-items:center;position:relative;">
                <div style="display:flex;align-items:center;gap:10px;">
                    <i class="material-icons" style="color:#0284c7;font-size:20px;">description</i>
                    <h2 style="margin:0;font-size:16px;font-weight:700;">Detalle a resaltar</h2>
                </div>
                <button type="button" id="ub-close" aria-label="Cerrar" style="position:absolute;right:15px;background:transparent;border:none;color:white;cursor:pointer;opacity:0.7;" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.7'">
                    <i class="material-icons">close</i>
                </button>
            </div>
            <div style="padding:20px;display:flex;flex-direction:column;gap:14px;">
                <div>
                    <p style="margin:0 0 8px;font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;">${selections.length + auxSel.length} seleccionado${selections.length + auxSel.length !== 1 ? 's' : ''}</p>
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:5px 14px;max-height:110px;overflow-y:auto;">
                        ${chipsHtml}
                    </div>
                </div>
                <div>
                    <div id="ub-inputbox" style="display:flex;align-items:center;border:1.5px solid ${valorPrevioComun ? '#0284c7' : '#e2e8f0'};border-radius:10px;background:white;overflow:hidden;transition:border-color 0.2s;">
                        <i class="material-icons" style="padding:0 10px;color:#94a3b8;font-size:18px;flex-shrink:0;">location_on</i>
                        <input type="text" id="ub-input" maxlength="150" autocomplete="off"
                            value="${valorPrevioComun}"
                            placeholder="Aspecto a resaltar"
                            style="flex:1;border:none;outline:none;padding:10px 6px;font-size:13px;background:transparent;text-transform:uppercase;letter-spacing:0.3px;">
                    </div>
                    ${(valorPrevioComun || hayValoresMixtos) ? ('<small style="display:block;margin-top:6px;font-size:11px;line-height:1.4;">' + (valorPrevioComun ? '<span style="color:#0284c7;font-weight:600;">Deja el campo en blanco y guarda para borrar el detalle actual.</span>' : '<span style="color:#d97706;font-weight:600;">Lo seleccionado tiene detalles distintos.</span>') + '</small>') : ''}
                </div>
                <div id="ub-feedback" style="display:none;padding:10px 12px;border-radius:8px;font-size:12.5px;font-weight:600;"></div>
                <button type="button" id="ub-submit" style="width:100%;height:46px;border-radius:12px;font-weight:700;font-size:14px;background:#1e293b;color:white;border:none;display:flex;align-items:center;justify-content:center;gap:8px;cursor:pointer;transition:all 0.2s;">
                    <i class="material-icons">check_circle</i> Aplicar Detalle
                </button>
            </div>
        </div>
    `;

    // Keyframe propio del modal (ubBulkIn), inyectado una sola vez.
    if (!document.getElementById('ub-keyframes')) {
        const st = document.createElement('style');
        st.id = 'ub-keyframes';
        st.textContent = '@keyframes ubBulkIn { from { opacity:0; transform:translateY(10px); } to { opacity:1; transform:translateY(0); } } #ub-inputbox:focus-within { border-color:#0284c7; box-shadow:0 0 0 3px rgba(2,132,199,0.15); }';
        document.head.appendChild(st);
    }

    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';

    const closeModal = () => { overlay.remove(); document.body.style.overflow = ''; };
    const input = overlay.querySelector('#ub-input');
    const box   = overlay.querySelector('#ub-inputbox');
    const fb    = overlay.querySelector('#ub-feedback');
    const submitBtn = overlay.querySelector('#ub-submit');
    setTimeout(() => input.focus(), 80);

    // Solo se cierra con la X (pedido 01-10-2026): un clic fuera por descuido perdia lo escrito.
    overlay.querySelector('#ub-close').onclick  = closeModal;
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); doSubmit(); } });

    function showFb(type, msg) {
        const c = {
            info:    { bg:'#e0f2fe', border:'#bae6fd', color:'#075985' },
            error:   { bg:'#fee2e2', border:'#fecaca', color:'#b91c1c' },
            success: { bg:'#dcfce7', border:'#bbf7d0', color:'#15803d' },
        }[type] || { bg:'#e0f2fe', border:'#bae6fd', color:'#075985' };
        fb.style.cssText = 'display:block;padding:10px 12px;border-radius:8px;font-size:12.5px;font-weight:600;background:' + c.bg + ';border:1px solid ' + c.border + ';color:' + c.color + ';';
        fb.textContent = msg;
    }

    async function doSubmit() {
        const valor = (input.value || '').trim();

        // Caso 1: campo vacío + había valor previo → borrado directo sin
        // confirmación (pedido del cliente: el modal extra estorbaba la
        // operación). Si el usuario manda submit con el input vacío y
        // el equipo tenía detalle previo, asumimos que QUIERE borrarlo.
        if (!valor && valorPrevioComun) {
            _enviarUbicacion('');
            return;
        }

        // Caso 2: campo vacío + sin valor previo → nada que guardar, informar y cerrar
        if (!valor && !valorPrevioComun) {
            if (typeof window.showToast === 'function') {
                window.showToast('Escribe un detalle o cierra el modal sin cambios.', 'info');
            }
            input.focus();
            return;
        }

        // Caso 3: hay texto → guardar normalmente
        _enviarUbicacion(valor);
    }

    async function _enviarUbicacion(valorFinal) {
        submitBtn.disabled = true;
        // Spinner GLOBAL tradicional (fondo blanco sobre toda la pagina) en vez
        // del micro-spinner inline dentro del boton.
        if (typeof window.showPreloader === 'function') window.showPreloader();
        try {
            // Equipos y auxiliares viven en tablas distintas: cada uno a su endpoint.
            const enviar = async (url, lista) => {
                const res = await window.apiFetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ ids: lista.map(Number), detalle_ubicacion: valorFinal })
                });
                if (!res.ok) {
                    const err = await res.json().catch(() => ({}));
                    throw new Error(err.message || ('Error ' + res.status));
                }
                return (await res.json()).count || lista.length;
            };
            let total = 0;
            if (ids.length)    total += await enviar('/admin/equipos/bulk-ubicacion', ids);
            if (auxIds.length) total += await enviar('/admin/equipos-auxiliares/bulk-ubicacion', auxIds);

            // ── Actualizar cache local INMEDIATAMENTE ──────────────────────────
            // loadEquipos puede paginar y no devolver este equipo en la ventana
            // actual, dejando equiposData con el valor viejo. Actualizamos aquí
            // de forma directa para que el próximo openUbicacionBulkModal lea
            // el valor correcto sin depender del refresh de tabla.
            const nuevoDetalle = valorFinal ? valorFinal.toUpperCase() : '';
            if (window.equiposData) {
                ids.forEach(id => {
                    if (window.equiposData[id]) {
                        window.equiposData[id].detalleUbicacion = nuevoDetalle;
                    }
                });
            }
            if (window.auxDetailsMap) {
                auxIds.forEach(id => {
                    if (window.auxDetailsMap[id]) window.auxDetailsMap[id].detalle_ubicacion = nuevoDetalle;
                });
            }

            if (typeof window.clearSelection === 'function') window.clearSelection();
            closeModal();
            // Igual que Movilización: se espera a que la copia traiga el detalle y solo se
            // repintan las filas distintas, antes de apagar el preloader. Recargar la tabla
            // entera (loadEquipos sin `cuantos`) la devolvía a las primeras filas y volvía a
            // pedir todas las fotos.
            await window.CopiaLocal.alDia('equipos');
            await window.eqRepintarDesdeCopia().catch((err) => console.error('[Ubicacion bulk] repintado', err));
            const toastMsg = valorFinal
                ? 'Detalle actualizado en ' + total + (total === 1 ? ' registro.' : ' registros.')
                : 'Detalle borrado en ' + total + (total === 1 ? ' registro.' : ' registros.');
            window.toast(toastMsg, 'success');
        } catch (err) {
            console.error('[Ubicacion bulk]', err);
            showFb('error', err.message || 'No se pudo actualizar.');
            submitBtn.disabled = false;
        } finally {
            if (typeof window.hidePreloader === 'function') window.hidePreloader();
        }
    }
    overlay.querySelector('#ub-submit').onclick = doSubmit;
};

// ── Refresco de frentes de los modales de movilización ─────────────────────────
// La lista de frentes del modal (datalist #dynamicFrentesList) viene server-render: si se
// crea un frente DESPUÉS de cargar la página (otra pestaña, otro usuario, o una
// copia servida por el Service Worker), el modal no lo tiene hasta recargar.
// Al ABRIR cada modal se pide la lista fresca (?activos=1 = mismo universo que el
// server-render: ACTIVO + scope del usuario) y se AÑADEN los que falten, en orden
// alfabético. Fire-and-forget: si la red falla queda la lista embebida.
// onNuevos(nuevos[]) permite al modal de equipos sumar los frentes a su copia en
// memoria (frentesData) sin re-abrir.
window.refrescarFrentesMovilizacion = function (onNuevos) {
    window.apiFetch('/admin/frentes/buscar?activos=1', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then((r) => (r.ok && (r.headers.get('content-type') || '').includes('json')) ? r.json() : null)
        .then((frentes) => {
            if (!Array.isArray(frentes) || !frentes.length) return;
            const nuevos = [];

            const dl = document.getElementById('dynamicFrentesList');
            if (dl) {
                const ids = new Set(Array.from(dl.querySelectorAll('option')).map((o) => String(o.dataset.id)));
                frentes.forEach((f) => {
                    if (ids.has(String(f.ID_FRENTE))) return;
                    const o = document.createElement('option');
                    o.value = f.NOMBRE_FRENTE;
                    o.dataset.id = f.ID_FRENTE;
                    o.dataset.ubicacion = (f.UBICACION || '').trim();
                    dl.appendChild(o); // el datalist no se muestra: el orden no importa
                    nuevos.push({ nombre: f.NOMBRE_FRENTE, id: String(f.ID_FRENTE), ubicacion: (f.UBICACION || '').trim() });
                });
            }

            if (nuevos.length && typeof onNuevos === 'function') onNuevos(nuevos);
        })
        .catch(() => {});
};

window.openBulkModal = function (event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
    }

    // PERMISSION CHECK (Specific to Assignment/Mobilization)
    if (window.CAN_ASSIGN_EQUIPOS === false || window.CAN_ASSIGN_EQUIPOS === 'false') {
        if (typeof window.showToast === 'function') {
            window.showToast('Acceso Denegado: No tienes permisos para movilizar equipos.', 'error');
        } else {
            alert("Acceso Denegado: No tienes permisos.");
        }
        return;
    }

    // 1. Validation: equipos y/o auxiliares (se movilizan juntos, con una sola acta).
    const auxSel = Object.values(window._auxSelectedMap || {});
    if (Object.keys(window.selectedEquipos || {}).length === 0 && auxSel.length === 0) {
        window.toast('Selecciona al menos un equipo o auxiliar.', 'error');
        return;
    }

    // ── Sin conexión: el MISMO modal. Lo que necesita al servidor (frente nuevo, acta PDF)
    // no se ofrece; la movilización va a la bandeja y se registra al volver internet.
    const sinRed = window.EquiposLocal.sinConexion();
    if (sinRed && auxSel.length) {
        window.toast('Los auxiliares se movilizan con conexión. Quítalos de la selección para seguir sin internet.', 'error');
        return;
    }

    // 2. Si ya había uno abierto (doble toque en Movilizar), se cierra con SU cierre: quitar
    // solo el overlay dejaba su lista de frentes suelta en el body y su oyente del teclado.
    document.querySelectorAll(".dynamic-bulk-modal").forEach((el) => el._cerrar());

    // 3. Lo seleccionado: equipos y auxiliares (los dos traen `tipo` para el resumen).
    const selectedList = Object.values(window.selectedEquipos).concat(auxSel);

    // 4. Collect frentes from datalist in DOM. data-ubicacion permite saber
    // si el frente registrado tiene ubicacion en BD: si esta vacia, el modal
    // tambien pide ubicacion (escenario "frente registrado sin ubicacion").
    const frentesData = [];
    const dl = document.querySelector("#dynamicFrentesList");
    if (dl) {
        dl.querySelectorAll("option").forEach((opt) => {
            const nombre = opt.getAttribute("value") || "";
            const id = opt.getAttribute("data-id") || "";
            const ubicacion = (opt.getAttribute("data-ubicacion") || "").trim();
            if (nombre) frentesData.push({ nombre, id, ubicacion });
        });
    }
    // Refresco async: si hay frentes creados DESPUÉS de cargar la página, se suman
    // al datalist y a frentesData en cuanto respondan (sin red, de la copia local) — la
    // lista del buscador se repinta sola en el próximo input/focus del usuario.
    if (sinRed) {
        window.CopiaLocal.usar('equipos').then(function (vista) {
            const ids = new Set(frentesData.map((f) => String(f.id)));
            vista.catalogo('frentes').forEach(function (fr) {
                if (fr.estatus === 'ACTIVO' && !ids.has(String(fr.id))) frentesData.push({ nombre: fr.nombre, id: String(fr.id), ubicacion: '' });
            });
        });
    } else {
        window.refrescarFrentesMovilizacion(function (nuevos) {
            nuevos.forEach(function (f) { frentesData.push(f); });
        });
    }

    // 5. Create Overlay
    const overlay = document.createElement("div");
    overlay.className = "dynamic-bulk-modal";
    // z-index 10001 (no 2500): por encima de la barra flotante de selección
    // (.selection-floating-bar = 9999), para que ésta quede ATRÁS y atenuada por
    // el backdrop — mismo comportamiento que el modal "Asignar Detalle".
    overlay.style.cssText = "position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(0,0,0,0.55);z-index:10001;display:flex;justify-content:center;align-items:center;backdrop-filter:blur(3px);";

    // 6. Create Content Box
    const content = document.createElement("div");
    content.style.cssText = "background:white;border-radius:16px;width:90%;max-width:440px;max-height:92vh;overflow:hidden;box-shadow:0 25px 50px -12px rgba(0,0,0,0.30);animation:slideDown 0.2s ease-out;display:flex;flex-direction:column;";

    // 7. Header — mismo patron que Anclaje/Ubicacion: fondo #1e293b solido,
    // titulo centrado con su icono en blanco (pedido 23-11-2026). La X, absoluta arriba-derecha,
    // va en circulo como la del detalle del equipo (equipment_details_modal), no como la de Anclaje/Ubicacion.
    const header = document.createElement("div");
    header.style.cssText = "background:#1e293b;padding:18px;color:white;display:flex;justify-content:center;align-items:center;position:relative;";
    header.innerHTML = `
        <div style="display:flex;align-items:center;gap:10px;">
            <i class="material-icons" style="color:white;font-size:20px;">local_shipping</i>
            <h2 style="margin:0;font-size:16px;font-weight:700;">Movilización</h2>
        </div>
        <button type="button" id="btnCloseDynamic" aria-label="Cerrar" style="position:absolute;right:15px;background:rgba(255,255,255,0.1);border:none;color:white;cursor:default;border-radius:50%;width:30px;height:30px;display:flex;align-items:center;justify-content:center;transition:0.2s;" onmouseover="this.style.background='rgba(255,255,255,0.2)'" onmouseout="this.style.background='rgba(255,255,255,0.1)'">
            <i class="material-icons" style="font-size:18px;">close</i>
        </button>
    `;

    // 8. Body
    const body = document.createElement("div");
    body.style.cssText = "padding:22px 24px;display:flex;flex-direction:column;gap:18px;overflow-y:auto;flex:1;";

    // Agrupar lo seleccionado por tipo y contar cuántos hay de cada uno.
    // Esto reemplaza mostrar el serial/placa individual de cada equipo por un resumen
    // limpio: "3 × EXCAVADORA HIDRÁULICA", "2 × CAMIÓN VOLTEO", etc.
    const tipoCount = {};
    selectedList.forEach(item => {
        const tipoNombre = (item.tipo && item.tipo.trim() !== '') ? item.tipo.trim().toUpperCase() : 'SIN TIPO';
        tipoCount[tipoNombre] = (tipoCount[tipoNombre] || 0) + 1;
    });

    // Ordenar por cantidad descendente para mostrar los más numerosos primero
    const tipoChipsHtml = Object.entries(tipoCount)
        .sort((a, b) => b[1] - a[1])
        .map(([tipoNombre, cant]) => {
            // Sin contenedor gris: solo el círculo (cantidad) + el nombre. El grid
            // exterior alinea ambas columnas (círculo y nombre) entre todas las filas.
            return `<div style="display:flex;align-items:center;gap:7px;">
                <div style="width:20px;height:20px;background:#1e293b;color:white;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:800;flex-shrink:0;">${cant}</div>
                <span style="font-size:10px;font-weight:700;color:#1e293b;text-transform:uppercase;letter-spacing:0.1px;">${tipoNombre}</span>
            </div>`;
        }).join("");

    body.innerHTML = `
        <div>
            <p style="margin:0 0 8px;font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;">A movilizar</p>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:5px 14px;">
                ${tipoChipsHtml}
            </div>
        </div>
        <div>
            <label style="display:block;font-size:13px;font-weight:700;color:#475569;margin-bottom:8px;">
                <i class="material-icons" style="font-size:14px;vertical-align:middle;margin-right:4px;">place</i>
                Frente de Destino <span style="color:#ef4444;">*</span>
            </label>
            <div style="position:relative;" id="bm-frente-wrapper">
                <div style="display:flex;align-items:center;border:2px solid #e2e8f0;border-radius:10px;background:white;overflow:hidden;transition:border-color 0.2s;" id="bm-input-box">
                    <i class="material-icons" style="padding:0 10px;color:#94a3b8;font-size:20px;flex-shrink:0;">search</i>
                    <input type="text" id="bm-frente-search"
                        placeholder="Buscar frente de destino..."
                        autocomplete="off"
                        style="flex:1;border:none;outline:none;padding:11px 6px;font-size:14px;font-family:inherit;background:transparent;">
                    <i class="material-icons" id="bm-frente-clear" style="padding:0 10px;color:#94a3b8;font-size:18px;cursor:pointer;display:none;">close</i>
                </div>
                <input type="hidden" id="bm-frente-value">
            </div>
            <div style="margin-top: 15px; display: flex; align-items: center; gap: 8px; padding: 10px; background: #f8fafc; border-radius: 8px; border: 1px solid #e2e8f0;">
                <input type="checkbox" id="bm-generar-pdf" ${sinRed ? 'disabled' : ''} style="width: 16px; height: 16px; cursor: ${sinRed ? 'not-allowed' : 'pointer'}; accent-color: #1e293b;">
                <label for="bm-generar-pdf" style="font-size: 13px; font-weight: 600; color: ${sinRed ? '#94a3b8' : '#475569'}; cursor: ${sinRed ? 'not-allowed' : 'pointer'}; user-select: none; margin: 0;">
                    Acta de Traslado en formato PDF${sinRed ? ' (requiere conexión)' : ''}
                </label>
            </div>
        </div>
        <button type="button" id="bm-submit-btn" style="width:100%;height:38px;border-radius:8px;font-weight:700;font-size:13.5px;font-family:inherit;background:#1e293b;color:white;border:none;display:flex;align-items:center;justify-content:center;gap:6px;cursor:pointer;transition:background 0.2s;">
            <i class="material-icons" style="font-size:17px;">send</i> Confirmar Movilización
        </button>
    `;

    // 9. Assemble
    content.appendChild(header);
    content.appendChild(body);
    overlay.appendChild(content);

    document.body.appendChild(overlay);

    // ── Dropdown portal: renderizado en document.body para escapar del overflow modal ──
    const listBox = document.createElement('div');
    listBox.id = 'bm-frente-list-portal';
    // z-index por encima del overlay del modal de Movilización (10001) para que la
    // lista de sugerencias de frente NO quede oculta detrás del formulario.
    listBox.style.cssText = 'display:none;position:fixed;background:white;border:1px solid #e2e8f0;border-radius:10px;box-shadow:0 10px 25px -5px rgba(0,0,0,0.15);z-index:100020;max-height:240px;overflow-y:auto;';
    document.body.appendChild(listBox);

    // Reposiciona el portal justo debajo del input y, si está abierto, que quepa en la
    // pantalla: con el teclado del teléfono sus 240 px se metían debajo de él y no se veían
    // los últimos frentes (uicomponents.js · ajustarListaAbajo; al ser fixed, solo se acorta).
    function positionListBox() {
        const rect = inputBox.getBoundingClientRect();
        listBox.style.top = (rect.bottom + 4) + 'px';
        listBox.style.left = rect.left + 'px';
        listBox.style.width = rect.width + 'px';
        if (listBox.style.display !== 'none') window.ajustarListaAbajo(listBox, inputBox);
    }
    // El teclado aparece DESPUÉS del foco (ya con la lista pintada) y puede mover el campo:
    // se vuelve a colocar. Se quita al cerrar el modal (removePortal).
    const vv = window.visualViewport;
    if (vv) vv.addEventListener('resize', positionListBox);

    function renderFrenteList(filter) {
        listBox.innerHTML = '';
        // Las palabras en cualquier orden, sin acentos y con una letra de margen si nada sale
        // exacto (fuzzy_search.js · filtrar, la misma regla que el filtro Frente de la
        // pantalla). Antes era el texto tal cual: «tramo veladero» o «logistica» no salían.
        const filtered = window.FuzzySearch.filtrar(frentesData, filter, f => f.nombre);
        if (filtered.length === 0) {
            // Sin resultados: contraer el dropdown en vez de mostrar mensaje.
            listBox.style.display = 'none';
            return;
        } else {
            filtered.forEach(f => {
                const item = document.createElement('div');
                item.style.cssText = 'padding:11px 16px;cursor:pointer;font-size:14px;color:#1e293b;border-bottom:1px solid #f8fafc;transition:background 0.15s;';
                item.textContent = f.nombre;
                item.onmouseover = () => item.style.background = '#eff6ff';
                item.onmouseout = () => item.style.background = 'white';
                item.onmousedown = (e) => {
                    e.preventDefault();
                    searchInput.value = f.nombre;
                    hiddenInput.value = f.nombre;
                    clearBtn.style.display = 'flex';
                    listBox.style.display = 'none';
                    inputBox.style.borderColor = '#0067b1';
                };
                listBox.appendChild(item);
            });
        }
        listBox.style.display = 'block';
        positionListBox();
    }

    // Limpiar el portal cuando se cierre el modal
    function removePortal() {
        if (vv) vv.removeEventListener('resize', positionListBox);
        listBox.remove();
    }

    const searchInput = overlay.querySelector('#bm-frente-search');
    const hiddenInput = overlay.querySelector('#bm-frente-value');
    const clearBtn = overlay.querySelector('#bm-frente-clear');
    const inputBox = overlay.querySelector('#bm-input-box');

    searchInput.addEventListener('focus', () => {
        inputBox.style.borderColor = '#0067b1';
        renderFrenteList(searchInput.value);
    });
    searchInput.addEventListener('input', () => {
        hiddenInput.value = searchInput.value.trim();
        clearBtn.style.display = searchInput.value ? 'flex' : 'none';
        renderFrenteList(searchInput.value);
    });
    searchInput.addEventListener('blur', () => {
        setTimeout(() => { listBox.style.display = 'none'; inputBox.style.borderColor = '#e2e8f0'; }, 150);
    });
    clearBtn.addEventListener('click', () => {
        searchInput.value = '';
        hiddenInput.value = '';
        clearBtn.style.display = 'none';
        searchInput.focus();
    });

    // ── Close handlers ──
    // El modal cuelga del body, fuera del módulo: al cambiar de pantalla (menú o botón Atrás
    // del teléfono) se quedaba encima de la nueva. Se cierra al llegar otra pantalla.
    const _closeModal = () => {
        window.removeEventListener('spa:contentLoaded', _closeModal);
        removePortal();
        overlay.remove();
    };
    overlay._cerrar = _closeModal;
    window.addEventListener('spa:contentLoaded', _closeModal);
    // Solo se cierra con la X (pedido 01-10-2026): un clic fuera por descuido perdia lo escrito.
    overlay.querySelector('#btnCloseDynamic').onclick = _closeModal;

    // ── Submit ──
    // ¿Es el mismo frente? Sin tildes, mayúsculas ni espacios repetidos. Antes era el texto
    // exacto: «LOGISTICA DIVISION CARABOBO» (sin tilde) se tomaba por frente NUEVO —pedía
    // ubicación— aunque el servidor (collation _ci) usaba el que ya existe, y «ESTACION DE
    // VALVULAS» con un espacio (el registrado lleva dos) creaba un frente duplicado.
    const claveFrente = (t) => window.FuzzySearch.norm(t).replace(/\s+/g, ' ').trim();
    const frenteLlamado = (nombre) => frentesData.find(f => claveFrente(f.nombre) === claveFrente(nombre));
    // Texto ya avisado como frente nuevo (ver abajo): confirmar otra vez con él sí lo crea.
    let avisadoNuevo = '';
    overlay.querySelector("#bm-submit-btn").onclick = async function () {
        let dest = (hiddenInput.value || searchInput.value).trim();
        const generarPdfBox = overlay.querySelector("#bm-generar-pdf");
        const generarPdf = generarPdfBox ? generarPdfBox.checked : true;

        if (!dest) {
            inputBox.style.borderColor = "#ef4444";
            searchInput.focus();
            return;
        }

        const matchedFrente = frenteLlamado(dest);
        // Se manda el nombre tal como está registrado: el servidor lo busca por igualdad.
        if (matchedFrente) dest = matchedFrente.nombre;
        const destUpper = dest.toUpperCase();
        const isNewFrente = !matchedFrente;
        const needsUbicacion = isNewFrente || !matchedFrente.ubicacion;

        // SIN acta: escribir «tramo veladero» y confirmar sin elegirlo de la lista creaba en
        // silencio un frente NUEVO con ese nombre y movía ahí los equipos. Si lo escrito se
        // parece a frentes que ya existen, primero se avisa; confirmar otra vez con el mismo
        // texto sí lo crea. CON acta no se avisa: el frente nuevo abre directo el formulario
        // del acta (ubicación del destino, firmas), que ya es la confirmación.
        // Sin red no se avisa: no se pueden crear frentes y lo dice el bloque de abajo.
        if (!generarPdf && isNewFrente && avisadoNuevo !== destUpper && !window.EquiposLocal.sinConexion()
            && window.FuzzySearch.filtrar(frentesData, dest, f => f.nombre).length) {
            avisadoNuevo = destUpper;
            searchInput.focus();   // su onfocus abre la lista con lo escrito
            inputBox.style.borderColor = "#ef4444";
            window.toast('«' + dest + '» no es un frente registrado. Elige uno de la lista, o pulsa Confirmar otra vez para crearlo como frente nuevo.', 'error');
            return;
        }
        // Lo que se pinta como movido: sin los que ya están en ese frente (el servidor los omite;
        // pintarlos les quitaba la confirmación en sitio hasta que llegaba la copia).
        const noEstanEn = (ids, idFrente) => ids.filter((id) => String((window.selectedEquipos[id] || {}).frenteId) !== String(idFrente));

        // Sin red: solo a un frente que ya existe (crearlo lo hace el servidor), sin acta.
        // Va a la bandeja con el mismo endpoint y la tabla lo muestra al instante.
        if (window.EquiposLocal.sinConexion()) {
            if (auxSel.length) {
                window.toast('Se cortó la conexión: los auxiliares se movilizan con internet. Quítalos de la selección para seguir.', 'error');
                return;
            }
            if (isNewFrente || !matchedFrente.id) {
                inputBox.style.borderColor = "#ef4444";
                window.toast('Sin conexión solo se puede movilizar a un frente ya registrado. Elígelo de la lista.', 'error');
                return;
            }
            const idsOff = noEstanEn(Object.keys(window.selectedEquipos), matchedFrente.id).map(Number);
            if (!idsOff.length) {
                window.toast('Lo seleccionado ya está en ' + matchedFrente.nombre + '.', 'error');
                return;
            }
            window.eqGuardarSinRed('/admin/equipos/bulk-mobilize', {
                method: 'POST', body: { ids: idsOff, destination: matchedFrente.nombre, generar_pdf: false },
            }, {
                titulo: 'Movilizar ' + idsOff.length + ' equipo(s) → ' + matchedFrente.nombre,
                tipo: 'movilizar', datos: { ids: idsOff, id_frente_destino: Number(matchedFrente.id) },
            });
            _closeModal();
            window.clearSelection();
            window.toast('Movilización guardada. Se registra al volver internet.', 'success');
            return;
        }

        // Si el frente es nuevo o no tiene ubicación registrada, su ubicación se captura
        // en el formulario del Acta (ed-destubic) — pero SOLO cuando se genera el PDF (la
        // imprime en su encabezado). Sin PDF se moviliza directo y el frente queda sin
        // ubicación hasta que se emita un acta para él (el backend lo permite).
        const destUbicacion = needsUbicacion ? '' : (matchedFrente.ubicacion || '');

        const btn = this;
        const ids = Object.keys(window.selectedEquipos);
        const auxIds = auxSel.map(a => a.id);

        // Estado EDITABLE del acta. Arranca con lo del modal; la vista previa puede
        // mutarlo (quitar equipos → ids; re-rutear destino; override cosmético de
        // origen/zona/firmas para el PDF). ejecutarCommit y la vista previa leen de aquí.
        //   - ids / aux_ids / destination → afectan el REGISTRO real.
        //   - destination_ubicacion → se imprime SIEMPRE en el acta (previa y final), pero
        //     solo se guarda en el frente si éste aún no tenía UBICACION (bulkStore): un
        //     acta no pisa el dato maestro de un frente que ya la tiene.
        //   - origin / origin_zona / firmas → SOLO el documento impreso (override).
        const actaState = {
            ids: ids.slice(),
            aux_ids: auxIds.slice(),
            destination: dest,
            destination_ubicacion: destUbicacion,
            origin: '',
            origin_zona: '',
            firmas: null // null = firmas por defecto del frente de origen
        };

        // Registro real (bulk-mobilize) + post-proceso (cerrar modal, refrescar
        // tabla, descargar acta final). Se llama directo si NO se genera acta, o
        // desde el botón "Confirmar" de la VISTA PREVIA cuando sí se genera.
        const ejecutarCommit = async function () {
        btn.innerHTML = '<i class="material-icons" style="font-size:17px;animation:spin 1s linear infinite;">sync</i> Procesando...';
        btn.disabled = true;
        btn.style.opacity = "0.7";
        if (window.showPreloader) window.showPreloader();

        try {
            const res = await window.apiFetch("/admin/equipos/bulk-mobilize", {
                method: "POST",
                headers: { 'Accept': "application/json", 
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    ids: actaState.ids,
                    aux_ids: actaState.aux_ids,
                    destination: actaState.destination,
                    destination_ubicacion: actaState.destination_ubicacion, // requerido si el frente es nuevo O si existe pero sin UBICACION
                    generar_pdf: generarPdf,
                    // Datos del acta (origen/zona/firmas editados en la vista previa) para
                    // que la movilización quede registrada en auditoría con esos valores.
                    origin: actaState.origin || '',
                    origin_zona: actaState.origin_zona || '',
                    firmas: actaState.firmas // null si no se editaron firmas
                })
            });

            // Los 401/419 no llegan hasta aquí: los ataja el interceptor global de fetch
            // (fetch_interceptor.js), que manda al login con su motivo. Lo que había aquí no
            // podía ejecutarse.

            // Cualquier otro error HTTP: leer el body para mostrar el mensaje real
            if (!res.ok) {
                let errMsg = `Error del servidor (${res.status})`;
                try {
                    const errData = await res.json();
                    errMsg = errData?.message || errData?.error || errMsg;
                } catch (_) { /* ignorar si el body no es JSON */ }
                throw new Error(errMsg);
            }

            const data = await res.json();

            // Destino que ya existía (la vista previa puede haberlo cambiado) y sin auxiliares:
            // las filas se pintan YA, igual que sin red (eqAplicarYa), y el spinner no espera a la
            // copia. Frente nuevo o con auxiliares: se espera a la copia (más abajo), que es la
            // única que los conoce.
            const frenteFinal = frenteLlamado(actaState.destination || '');
            const pintarYa = !!(frenteFinal && frenteFinal.id) && !actaState.aux_ids.length;
            const idsPintar = pintarYa ? noEstanEn(actaState.ids, frenteFinal.id) : [];

            // Cerrar modal y limpiar selección.
            _closeModal();
            window.clearSelection();
            if (pintarYa && idsPintar.length) window.eqAplicarYa('movilizar', { ids: idsPintar, id_frente_destino: Number(frenteFinal.id) });

            // ── Actualizar el frente en memoria (frentesData) si se guardó una
            // ubicación nueva para él. Sin esto, al reabrir el modal en la misma
            // sesión el campo de ubicación volvería a aparecer aunque ya fue guardado.
            if (actaState.destination_ubicacion) {
                const fr = frenteLlamado(actaState.destination || '');
                if (fr) fr.ubicacion = actaState.destination_ubicacion.toUpperCase();
                // También actualizar el datalist del DOM para que futuras
                // instancias del modal lean el valor correcto desde el HTML.
                const dl = document.querySelector('#dynamicFrentesList');
                if (dl) {
                    const opt = Array.from(dl.querySelectorAll('option')).find(o =>
                        claveFrente(o.getAttribute('value') || '') === claveFrente(actaState.destination || '')
                    );
                    if (opt) opt.setAttribute('data-ubicacion', actaState.destination_ubicacion.toUpperCase());
                }
            }

            // Si el destino era un frente NUEVO (recién creado por esta movilización),
            // inyectarlo en el filtro de Frente y el datalist para que aparezca de
            // inmediato en las sugerencias, sin necesidad de recargar la página.
            if (data.frente && data.frente.es_nuevo) {
                window.eqRegisterNuevoFrente(data.frente);
            }

            // Descarga del acta si aplica. Se pide YA, en paralelo con la puesta al día de
            // la tabla (abajo): el spinner espera solo a la que tarde más, no a las dos seguidas.
            // Antes usabamos un <a href> + click(): el navegador inicia la
            // descarga en background y nuestro preloader se apagaba ANTES de
            // que el PDF estuviera listo. Ahora hacemos fetch->blob: el
            // preloader queda visible mientras el servidor genera el PDF
            // (TCPDF puede tardar varios segundos con muchos equipos), y solo
            // se apaga cuando el blob llega listo para guardar.
            if (data.generar_pdf) {
                const firstId =
                    data.movilizacion_ids && data.movilizacion_ids.length > 0
                        ? data.movilizacion_ids[0]
                        : null;

                if (firstId) {
                    if (typeof window.showPreloader === 'function') window.showPreloader();
                    // Si el usuario editó origen/firmas en la vista previa → POST con esos
                    // overrides (cosméticos) para que el acta FINAL salga igual a la previa.
                    // Sin ediciones → GET normal (acta directo del frente).
                    const tieneOverride = (actaState.origin && actaState.origin.trim() !== '')
                        || (actaState.destination_ubicacion && actaState.destination_ubicacion.trim() !== '')
                        || actaState.firmas !== null;
                    const actaReq = tieneOverride
                        ? {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/pdf',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': window.getCsrf()
                            },
                            credentials: 'same-origin',
                            body: JSON.stringify({
                                override_origin: actaState.origin || '',
                                override_origin_zona: actaState.origin_zona || '',
                                // El frente puede existir con otra UBICACION (o ninguna) en BD:
                                // el acta final imprime la que se validó en la vista previa.
                                override_destino_ubicacion: actaState.destination_ubicacion || '',
                                override_firmas: actaState.firmas // null o array
                            })
                        }
                        : { headers: { 'Accept': 'application/pdf' }, credentials: 'same-origin' };
                    window.apiFetch(`/admin/movilizaciones/${firstId}/acta-traslado`, actaReq)
                        .then(r => {
                            if (!r.ok) throw new Error('HTTP ' + r.status);
                            return r.blob();
                        })
                        .then(blob => window.descargarBlob(blob, `Acta_Traslado_${firstId}.pdf`))   // dom_helpers.js
                        .catch(err => {
                            console.error('[Acta PDF Error]:', err);
                            if (typeof window.showToast === 'function') {
                                window.showToast('No se pudo descargar el acta de traslado.', 'error');
                            }
                        })
                        .finally(() => {
                            if (typeof window.hidePreloader === 'function') window.hidePreloader();
                        });
                }
            }

            // Sin pintarYa la tabla se repinta ANTES de quitar el spinner y avisar: si no, el aviso
            // sale y la fila cambia un segundo después. El repintado va tras alDia porque el
            // evento 'copia-local' también repinta y dejaría obsoleta una consulta anterior.
            // Lo guardado ya está en el servidor: un fallo aquí no es error de la movilización.
            if (!pintarYa) {
                await window.CopiaLocal.alDia('equipos');
                await window.eqRepintarDesdeCopia().catch((err) => console.error('[Movilización] repintado', err));
            }

            // Balance del showPreloader() del inicio de ejecutarCommit. Va tras abrir el del
            // acta, que mantiene el spinner hasta que llega el PDF.
            if (window.hidePreloader) window.hidePreloader();

            // Toast de éxito. Si algún equipo ya estaba en el frente destino, el backend
            // lo omite (no se movilizó) y lo informa en data.omitidos.
            if (typeof window.showToast === 'function') {
                const omit = data.omitidos > 0
                    ? ` (${data.omitidos} ya ${data.omitidos === 1 ? 'estaba' : 'estaban'} en el frente, omitido${data.omitidos === 1 ? '' : 's'})`
                    : '';
                if (data.generar_pdf) {
                    window.showToast(`¡Movilización exitosa! Descargando acta de ${data.count} traslado(s)...${omit}`, 'success');
                } else {
                    window.showToast(`Actualización de ubicación exitosa${omit}`, 'success');
                }
            }

            if (document.activeElement) document.activeElement.blur();
            document
                .querySelectorAll(".custom-dropdown.active")
                .forEach((el) => el.classList.remove("active"));

        } catch (err) {
            console.error('[Movilización Error]:', err);

            if (window.hidePreloader) window.hidePreloader();

            // Restaurar el botón solo si el overlay aún existe
            if (document.body.contains(overlay)) {
                btn.innerHTML = '<i class="material-icons" style="font-size:17px;">send</i> Confirmar Movilización';
                btn.disabled = false;
                btn.style.opacity = "1";
                btn.style.cursor = "pointer";
            }

            if (typeof window.showModal === 'function') {
                window.showModal({
                    type: "error",
                    title: "Error en Movilización",
                    message: err.message || "Hubo un error al procesar la movilización. Por favor intente nuevamente.",
                    confirmText: "Entendido",
                    hideCancel: true,
                });
            } else {
                alert('Error: ' + (err.message || 'Error al procesar la movilización.'));
            }
        }
        }; // ── fin ejecutarCommit ──

        // Sin Acta PDF → movilizar directo, sin pedir nada más (el backend permite
        // crear/mover a un frente sin ubicación cuando no se genera el acta).
        // generarPdf=true → Vista Previa del Acta: frente nuevo/sin ubicación abre el
        // editor de una (captura ubicación + firmas); frente completo muestra la previa.
        if (generarPdf) {
            // needsUbicacion (no isNewFrente): un frente que YA existe pero sin UBICACION
            // en BD también necesita capturarla, o el commit lo rechaza con 422.
            window._mostrarVistaPreviaActa(actaState, ejecutarCommit, { editarDirecto: needsUbicacion });
            return;
        }
        ejecutarCommit();
    };
};

// Vista previa del Acta de Traslado ANTES de oficializar: pide el PDF al backend
// (POST /admin/movilizaciones/preview-acta, sin commitear ni consumir N°) y lo
// muestra en un modal. "Editar" abre un formulario para ajustar (SOLO para este
// acta) frente de origen/destino y firmas (nombre/cargo/cédula); "Aceptar" re-genera
// el PDF con esos cambios; "Confirmar" ejecuta el commit real
// (onConfirm = ejecutarCommit) usando el estado editado (actaState).
window._mostrarVistaPreviaActa = async function (actaState, onConfirm, opts) {
    var csrf = window.getCsrf; // helper central (dom_helpers.js)
    // editarDirecto = abrir el FORMULARIO del acta de una (frente nuevo/sin ubicación),
    // sin mostrar primero la vista previa del PDF. previewMostrada controla a dónde
    // vuelve el botón "Cancelar" del editor: si nunca se mostró la previa (editarDirecto),
    // "Cancelar" cierra el acta y regresa al modal de Movilización (que sigue detrás).
    var editarDirecto = !!(opts && opts.editarDirecto);
    var previewMostrada = false;
    var escA = window.escapeHtml; // helper central (dom_helpers.js)

    // N° de firmas efectivas del último PDF (header X-Acta-Firmas). 0 = el frente de
    // origen no tiene responsables → pediremos esos datos en el formulario.
    var ultimaFirmasCount = null;
    var sinResponsablesOrigen = false;
    // Blob del último PDF generado: en teléfono el PDF se dibuja con PDF.js sobre
    // <canvas> a partir de su arrayBuffer (el iframe no renderiza PDF en móvil).
    var pdfBlob = null;

    // Pide el PDF al backend con los overrides actuales del estado → blob URL.
    async function pedirPreview() {
        var res = await window.apiFetch('/admin/movilizaciones/preview-acta', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/pdf' },
            body: JSON.stringify({
                ids: actaState.ids,
                aux_ids: actaState.aux_ids || [],
                destination: actaState.destination,
                destination_ubicacion: actaState.destination_ubicacion,
                origin: actaState.origin || '',
                origin_zona: actaState.origin_zona || '',
                firmas: actaState.firmas
            })
        });
        if (!res.ok) {
            var msg = 'No se pudo generar la vista previa.';
            try { var j = await res.json(); msg = j.message || msg; } catch (_) {}
            throw new Error(msg);
        }
        var hf = res.headers.get('X-Acta-Firmas');
        ultimaFirmasCount = (hf === null || hf === '') ? null : parseInt(hf, 10);
        pdfBlob = await res.blob();
        return URL.createObjectURL(pdfBlob);
    }

    if (window.showPreloader) window.showPreloader();
    var pdfUrl = null;
    try { pdfUrl = await pedirPreview(); }
    catch (e) {
        if (window.hidePreloader) window.hidePreloader();
        window.toast(e.message || 'No se pudo generar la vista previa.', 'error');
        return;
    }
    if (window.hidePreloader) window.hidePreloader();

    // Estilos responsive (una sola vez): en teléfono el modal pasa a pantalla
    // completa, la grid del editor a 1 columna, las filas de firma a 2 columnas
    // y el footer envuelve sus botones. Usa !important porque el markup lleva
    // estilos inline que de otro modo ganarían a la media query.
    if (!document.getElementById('mov-prev-responsive-styles')) {
        var st = document.createElement('style');
        st.id = 'mov-prev-responsive-styles';
        st.textContent =
            '@media (max-width:640px){' +
                '#movPreviewOverlay{padding:0 !important;}' +
                '#mov-prev-card{max-width:100% !important;width:100% !important;height:100dvh !important;max-height:100dvh !important;border-radius:0 !important;}' +
                '#mov-prev-card .mov-ed-grid{grid-template-columns:1fr !important;}' +
                '#mov-prev-card .ed-firma-row{grid-template-columns:1fr auto !important;}' +
                '#mov-prev-card .ed-firma-row .ed-f-label{grid-column:1;grid-row:1;}' +
                '#mov-prev-card .ed-firma-row .ed-firma-del{grid-column:2;grid-row:1;}' +
                '#mov-prev-card .ed-firma-row .ed-f-car,#mov-prev-card .ed-firma-row .ed-f-nom,#mov-prev-card .ed-firma-row .ed-f-ced{grid-column:1 / -1;}' +
                '#mov-prev-foot{flex-wrap:wrap !important;}' +
                '#mov-prev-foot button{flex:1 1 140px;justify-content:center;}' +
            '}';
        document.head.appendChild(st);
    }

    // Una previa anterior que siguiera abierta se cierra con SU cierre (lleva su oyente).
    var previa = document.getElementById('movPreviewOverlay');
    if (previa) previa._cerrar();

    var ov = document.createElement('div');
    ov.id = 'movPreviewOverlay';
    ov.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:100050;display:flex;align-items:center;justify-content:center;padding:16px;';
    ov.innerHTML =
        '<div id="mov-prev-card" style="background:white;width:100%;max-width:1100px;max-height:96vh;border-radius:14px;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);transition:max-width 0.2s ease;">' +
            '<div style="background:#f1f5f9;padding:10px 16px;color:#1e293b;display:flex;align-items:center;justify-content:center;position:relative;border-bottom:1px solid #e2e8f0;">' +
                '<div style="display:flex;align-items:center;gap:8px;"><i class="material-icons" style="font-size:20px;color:#0284c7;">visibility</i><h2 style="margin:0;font-size:15px;font-weight:800;">Vista previa del Acta de Traslado</h2></div>' +
                '<button type="button" id="mov-prev-x" title="Cerrar" style="position:absolute;right:12px;background:#e2e8f0;border:none;color:#475569;width:28px;height:28px;border-radius:8px;cursor:pointer;display:flex;align-items:center;justify-content:center;"><i class="material-icons" style="font-size:16px;">close</i></button>' +
            '</div>' +
            '<div id="mov-prev-body" style="flex:1;min-height:0;overflow:auto;background:#475569;"></div>' +
            '<div id="mov-prev-foot" style="padding:10px 16px;display:flex;gap:10px;justify-content:center;border-top:1px solid #e2e8f0;background:white;"></div>' +
        '</div>';
    document.body.appendChild(ov);

    var cardEl = ov.querySelector('#mov-prev-card');
    var bodyEl = ov.querySelector('#mov-prev-body');
    var footEl = ov.querySelector('#mov-prev-foot');

    function revoke() { try { URL.revokeObjectURL(pdfUrl); } catch (_) {} }
    // Cuelga del body como el modal de Movilización: al cambiar de pantalla (menú o Atrás) se
    // quedaba encima de la nueva. Se cierra al llegar otra pantalla.
    function cerrar() {
        window.removeEventListener('spa:contentLoaded', cerrar);
        revoke();
        ov.remove();
    }
    ov._cerrar = cerrar;
    window.addEventListener('spa:contentLoaded', cerrar);

    // Solo se cierra con la X (pedido 01-10-2026), como los demas modales de Equipos.
    ov.querySelector('#mov-prev-x').onclick = cerrar;

    // ── Vista de PREVIEW: iframe (escritorio) / canvas (móvil) + [Editar | Confirmar] ──
    function renderPreview() {
        previewMostrada = true; // ya hubo previa → el "Cancelar" del editor vuelve aquí
        if (cardEl) cardEl.style.maxWidth = '1100px'; // PDF: ancho para leerlo cómodo
        bodyEl.style.background = '#475569';
        if (window.pdfEsMovil()) {
            // TELÉFONO/TABLET: el iframe no muestra PDF → lo dibujamos en <canvas> con PDF.js.
            bodyEl.innerHTML = '<div id="mov-prev-canvas" style="width:100%;min-height:520px;padding:10px;box-sizing:border-box;"></div>';
            window.pintarPdfEnCanvas(bodyEl.querySelector('#mov-prev-canvas'), pdfBlob);   // dom_helpers.js
        } else {
            // ESCRITORIO: visor PDF nativo del navegador en el iframe. Mantenemos un
            // indicador "Cargando…" ENCIMA del iframe hasta que dispare 'load' (el
            // navegador ya renderizó el PDF). Antes el spinner global se quitaba al
            // llegar el blob y el visor quedaba en blanco unos instantes con PDFs
            // pesados ("se quita el spinner y aún no se ve"). Fallback a 8s por si
            // algún visor no dispara onload.
            bodyEl.style.position = 'relative';
            bodyEl.innerHTML =
                '<iframe src="' + pdfUrl + '#toolbar=0&navpanes=0&scrollbar=0&view=FitH" style="width:100%;height:72vh;min-height:520px;border:none;background:#fff;" title="Vista previa Acta de Traslado"></iframe>' +
                '<div id="mov-prev-loading" style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;background:#475569;color:#cbd5e0;z-index:2;">' +
                    '<i class="material-icons" style="font-size:34px;animation:spin 1s linear infinite;">sync</i>' +
                    '<span style="font-size:13px;">Cargando vista previa…</span>' +
                '</div>';
            var ifr = bodyEl.querySelector('iframe');
            var loadingEl = bodyEl.querySelector('#mov-prev-loading');
            var quitarLoader = function () { if (loadingEl) { loadingEl.remove(); loadingEl = null; } };
            if (ifr) ifr.onload = quitarLoader;
            setTimeout(quitarLoader, 8000);
        }
        footEl.innerHTML =
            '<button type="button" id="mov-prev-edit" style="padding:9px 16px;border-radius:10px;border:1px solid #e2e8f0;background:#e2e8f0;color:#475569;font-size:13px;font-weight:700;cursor:pointer;"><i class="material-icons" style="font-size:16px;vertical-align:-3px;margin-right:3px;">edit</i>Editar</button>' +
            '<button type="button" id="mov-prev-ok" style="padding:9px 18px;border-radius:10px;border:none;background:#0284c7;color:white;font-size:13px;font-weight:800;cursor:pointer;"><i class="material-icons" style="font-size:16px;vertical-align:-3px;margin-right:3px;">check_circle</i>Confirmar</button>';
        footEl.querySelector('#mov-prev-edit').onclick = abrirEditor;
        footEl.querySelector('#mov-prev-ok').onclick = function () {
            // Firmas siempre obligatorias: al menos un firmante completo (cargo+nombre+cédula).
            if (!firmasCompletas()) {
                window.toast('Indica quién revisa y quién aprueba (cargo, nombre y cédula) antes de registrar.', 'error');
                abrirEditor();
                return;
            }
            cerrar();
            if (typeof onConfirm === 'function') onConfirm();
        };
    }

    // input con icono para el editor
    // listId (opcional): asocia el input a un <datalist> → muestra sugerencias de los frentes
    // existentes pero deja escribir uno nuevo. Lo usan origen/destino.
    // Los campos SIN listId (zona de origen, ubicación del destino) son texto libre: se
    // desactiva el historial de formularios del navegador para que NO sugieran lo tecleado
    // en actas anteriores (autocomplete + autofill + corrección automática).
    function grpInput(id, label, value, icon, placeholder, listId) {
        var listAttr = listId ? ' list="' + listId + '"' : '';
        var offAttrs = ' autocomplete="off" autocorrect="off" autocapitalize="characters" spellcheck="false" data-lpignore="true" data-form-type="other"';
        return '<div>' +
            '<label for="' + id + '" style="display:block;font-size:10.5px;font-weight:700;color:#64748b;margin-bottom:4px;text-transform:uppercase;letter-spacing:0.3px;">' + label + '</label>' +
            '<div style="display:flex;align-items:center;border:1px solid #e2e8f0;border-radius:8px;background:#fbfcfd;overflow:hidden;">' +
                '<i class="material-icons" style="padding:0 6px;color:#94a3b8;font-size:16px;">' + icon + '</i>' +
                '<input id="' + id + '"' + listAttr + offAttrs + ' value="' + escA(value) + '" placeholder="' + escA(placeholder || '') + '" style="flex:1;border:none;outline:none;padding:11px 8px;font-size:12.5px;background:transparent;text-transform:uppercase;">' +
            '</div>' +
        '</div>';
    }

    // Roles válidos del acta: el rol (ELABORADO/REVISADO/APROBADO/RECIBIDO) es un SELECT
    // cerrado, NO texto libre — antes la gente podía escribir cualquier cosa en "quién
    // elabora / quién aprueba". Cargo · Nombre · Cédula sí quedan libres (varían por persona).
    var ROLES_ACTA = ['ELABORADO:', 'REVISADO:', 'APROBADO:', 'RECIBIDO:'];

    function firmasRowsHtml() {
        var fs = actaState.firmas || [];
        if (!fs.length) {
            return '<p style="margin:0;font-size:12px;color:#94a3b8;font-style:italic;">Sin firmantes. Usa el botón "Firma" para añadir uno.</p>';
        }
        return fs.map(function (f, i) {
            var cur = (f.label || '').trim();
            // Preserva un rol heredado que no esté en la lista estándar (no perder datos viejos),
            // pero a partir de ahora solo se elige de las opciones del select.
            var roleOpts = ROLES_ACTA.slice();
            if (cur && roleOpts.indexOf(cur) === -1) roleOpts.unshift(cur);
            var labelSelect = '<select class="ed-f-label" style="padding:10px 7px;border:1px solid #e2e8f0;border-radius:6px;font-size:11.5px;min-width:0;background:white;cursor:pointer;">' +
                roleOpts.map(function (o) { return '<option value="' + escA(o) + '"' + (o === cur ? ' selected' : '') + '>' + escA(o) + '</option>'; }).join('') +
                '</select>';
            return '<div class="ed-firma-row" data-i="' + i + '" style="display:grid;grid-template-columns:0.7fr 1.7fr 1.3fr 1fr 26px;gap:5px;align-items:center;margin-bottom:7px;">' +
                labelSelect +
                '<input class="ed-f-car" value="' + escA(f.car) + '" placeholder="Cargo" style="padding:10px 7px;border:1px solid #e2e8f0;border-radius:6px;font-size:11.5px;min-width:0;">' +
                '<input class="ed-f-nom" value="' + escA(f.nom) + '" placeholder="Nombre y apellido" style="padding:10px 7px;border:1px solid #e2e8f0;border-radius:6px;font-size:11.5px;min-width:0;">' +
                '<input class="ed-f-ced" value="' + escA(f.ced) + '" placeholder="Cédula" style="padding:10px 7px;border:1px solid #e2e8f0;border-radius:6px;font-size:11.5px;min-width:0;">' +
                '<button type="button" class="ed-firma-del" title="Quitar firma" style="background:#fee2e2;border:none;color:#b91c1c;width:26px;height:26px;border-radius:6px;cursor:pointer;display:flex;align-items:center;justify-content:center;"><i class="material-icons" style="font-size:15px;">close</i></button>' +
            '</div>';
        }).join('');
    }

    // Lee los inputs de firmas del DOM hacia actaState (no perder lo tecleado al
    // re-renderizar tras agregar/quitar una fila).
    function syncFirmasFromDOM() {
        var arr = [];
        bodyEl.querySelectorAll('.ed-firma-row').forEach(function (row) {
            arr.push({
                label: row.querySelector('.ed-f-label').value.trim(),
                car: row.querySelector('.ed-f-car').value.trim(),
                nom: row.querySelector('.ed-f-nom').value.trim(),
                ced: row.querySelector('.ed-f-ced').value.trim()
            });
        });
        actaState.firmas = arr;
    }

    // ¿Las firmas están completas? Siempre obligatorio: al menos un firmante con
    // cargo, nombre y cédula rellenos para poder generar el acta.
    function firmasCompletas() {
        var fs = actaState.firmas || [];
        return fs.length > 0 && fs.every(function (f) {
            return (f.car || '').trim() && (f.nom || '').trim() && (f.ced || '').trim();
        });
    }

    var metaCargada = false;

    // ── Vista de EDICIÓN: formulario + [Cancelar | Aceptar] ──
    async function abrirEditor() {
        // Primera apertura: precargar origen/zona/firmas por defecto desde el backend.
        if (!metaCargada) {
            metaCargada = true;
            try {
                if (window.showPreloader) window.showPreloader();
                var r = await window.apiFetch('/admin/movilizaciones/preview-acta-meta', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json',  'Content-Type': 'application/json'},
                    body: JSON.stringify({ ids: actaState.ids, aux_ids: actaState.aux_ids || [] })
                });
                if (r.ok) {
                    var m = await r.json();
                    if (!actaState.origin) actaState.origin = m.origin || '';
                    if (!actaState.origin_zona) actaState.origin_zona = m.origin_zona || '';
                    if (actaState.firmas === null) {
                        actaState.firmas = Array.isArray(m.firmas) ? m.firmas.map(function (f) {
                            return { label: f.label || '', car: f.car || '', nom: f.nom || '', ced: f.ced || '' };
                        }) : [];
                    }
                }
            } catch (_) { }
            finally { if (window.hidePreloader) window.hidePreloader(); }
        }
        if (actaState.firmas === null) actaState.firmas = [];

        // Frente de origen SIN responsables → sembramos las filas que el acta necesita
        // para firmar (REVISADO / APROBADO) con los campos vacíos, para que el usuario
        // solo complete nombre · cargo · cédula.
        if (sinResponsablesOrigen && actaState.firmas.length === 0) {
            actaState.firmas = [
                { label: 'REVISADO:', car: '', nom: '', ced: '' },
                { label: 'APROBADO:', car: '', nom: '', ced: '' }
            ];
        }

        // Aviso en ROJO cuando el frente no tiene responsables.
        var avisoSinResp = sinResponsablesOrigen
            ? '<div style="display:flex;gap:7px;align-items:flex-start;background:#fee2e2;border:1px solid #fca5a5;color:#991b1b;border-radius:9px;padding:7px 10px;font-size:11.5px;font-weight:600;line-height:1.35;">' +
                '<i class="material-icons" style="font-size:16px;flex-shrink:0;">error_outline</i>' +
                '<span>Este frente no tiene responsables. Indica quién <b>revisa</b> y quién <b>aprueba</b> para la firma del acta.</span>' +
              '</div>'
            : '';

        if (cardEl) cardEl.style.maxWidth = '720px'; // formulario: modal más angosto/compacto
        bodyEl.style.background = '#fff';
        bodyEl.innerHTML =
            '<div style="padding:15px 16px;display:flex;flex-direction:column;gap:13px;">' +
                avisoSinResp +
                '<div class="mov-ed-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:12px 10px;">' +
                    grpInput('ed-origin', 'Frente de origen', actaState.origin, 'place', '', 'dynamicFrentesList') +
                    grpInput('ed-zona', 'Lugar / zona de origen (ciudad)', actaState.origin_zona, 'location_city', 'Ej: MATURÍN') +
                    grpInput('ed-dest', 'Frente de destino', actaState.destination, 'flag', '', 'dynamicFrentesList') +
                    grpInput('ed-destubic', 'Ubicación del destino', actaState.destination_ubicacion, 'location_on', 'Ej: CALLE / SECTOR') +
                '</div>' +
                '<div>' +
                    '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">' +
                        '<label style="font-size:11.5px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.4px;">Firmas (nombre · cargo · cédula)</label>' +
                        '<button type="button" id="ed-firma-add" style="background:#0284c7;border:none;color:white;font-size:11.5px;font-weight:700;padding:4px 9px;border-radius:6px;cursor:pointer;display:inline-flex;align-items:center;gap:4px;"><i class="material-icons" style="font-size:14px;">add</i>Firma</button>' +
                    '</div>' +
                    '<div id="ed-firmas">' + firmasRowsHtml() + '</div>' +
                '</div>' +
            '</div>';

        footEl.innerHTML =
            '<button type="button" id="mov-ed-cancel" style="padding:9px 16px;border-radius:10px;border:1px solid #e2e8f0;background:#e2e8f0;color:#475569;font-size:13px;font-weight:700;cursor:pointer;">Cancelar</button>' +
            '<button type="button" id="mov-ed-apply" style="padding:9px 18px;border-radius:10px;border:none;background:#0284c7;color:white;font-size:13px;font-weight:800;cursor:pointer;"><i class="material-icons" style="font-size:16px;vertical-align:-3px;margin-right:3px;">check</i>Aceptar</button>';

        // "Cancelar": si ya se mostró la vista previa del PDF, vuelve a ella; si el editor
        // se abrió directo (frente nuevo, sin previa), cierra el acta y regresa al modal de
        // Movilización (que sigue detrás). NUNCA registra ni genera PDF.
        footEl.querySelector('#mov-ed-cancel').onclick = function () {
            if (previewMostrada) renderPreview();
            else cerrar();
        };
        footEl.querySelector('#mov-ed-apply').onclick = aplicarEdicion;

        // Agregar / quitar firma (delegación sobre #ed-firmas, que persiste).
        bodyEl.querySelector('#ed-firma-add').onclick = function () {
            syncFirmasFromDOM();
            actaState.firmas.push({ label: 'APROBADO:', car: '', nom: '', ced: '' }); // rol por defecto válido (el select lo restringe)
            var el = bodyEl.querySelector('#ed-firmas');
            el.innerHTML = firmasRowsHtml();
            el.style.outline = ''; // limpiar resaltado rojo al añadir la primera firma
        };
        bodyEl.querySelector('#ed-firmas').addEventListener('click', function (ev) {
            var del = ev.target.closest('.ed-firma-del');
            if (!del) return;
            var idx = parseInt(del.closest('.ed-firma-row').getAttribute('data-i'), 10);
            syncFirmasFromDOM();
            actaState.firmas.splice(idx, 1);
            bodyEl.querySelector('#ed-firmas').innerHTML = firmasRowsHtml();
        });
    }

    async function aplicarEdicion() {
        actaState.origin = bodyEl.querySelector('#ed-origin').value.trim();
        actaState.origin_zona = bodyEl.querySelector('#ed-zona').value.trim();
        actaState.destination = bodyEl.querySelector('#ed-dest').value.trim();
        actaState.destination_ubicacion = bodyEl.querySelector('#ed-destubic').value.trim();
        syncFirmasFromDOM();

        if (!actaState.destination) { window.toast('El frente de destino no puede quedar vacío.', 'error'); return; }
        if (!actaState.ids.length && !(actaState.aux_ids || []).length) { window.toast('Debe quedar al menos un equipo o auxiliar.', 'error'); return; }

        // Frente de origen, Lugar/zona de origen y Ubicación del destino son OBLIGATORIOS: el
        // acta los imprime en el encabezado y junto al frente de destino. El origen se exige
        // para que equipos "Sin Asignar" no salgan con origen vacío/"OFICINA PRINCIPAL" — el
        // usuario debe elegir/escribir un frente (lista de sugerencias). Se resalta en rojo el
        // contenedor del primer campo vacío (el borde vive en el wrapper, no en el input).
        var reqCampos = [
            { sel: '#ed-origin',  vacio: !actaState.origin,                msg: 'El frente de origen es obligatorio (elige uno de la lista o escribe uno).' },
            { sel: '#ed-zona',    vacio: !actaState.origin_zona,          msg: 'El lugar / zona de origen (ciudad) es obligatorio.' },
            { sel: '#ed-destubic', vacio: !actaState.destination_ubicacion, msg: 'La ubicación del destino es obligatoria.' }
        ];
        var faltante = null;
        reqCampos.forEach(function (c) {
            var inp = bodyEl.querySelector(c.sel);
            if (inp && inp.parentElement) inp.parentElement.style.borderColor = c.vacio ? '#ef4444' : '#e2e8f0';
            if (c.vacio && !faltante) faltante = c;
        });
        if (faltante) {
            window.toast(faltante.msg, 'error');
            var fInp = bodyEl.querySelector(faltante.sel);
            if (fInp) fInp.focus();
            return;
        }

        // Firmas SIEMPRE obligatorias: al menos un firmante, cada uno con cargo,
        // nombre y cédula. Se resalta en rojo el contenedor o el primer campo vacío.
        var firmasEl = bodyEl.querySelector('#ed-firmas');
        var filas = bodyEl.querySelectorAll('.ed-firma-row');
        if (filas.length === 0) {
            if (firmasEl) firmasEl.style.outline = '2px solid #ef4444';
            window.toast('Agrega al menos un firmante (quién revisa y quién aprueba).', 'error');
            return;
        }
        if (firmasEl) firmasEl.style.outline = '';
        var primerVacio = null;
        filas.forEach(function (row) {
            ['.ed-f-car', '.ed-f-nom', '.ed-f-ced'].forEach(function (sel) {
                var inp = row.querySelector(sel);
                if (!inp) return;
                var vacio = inp.value.trim() === '';
                inp.style.borderColor = vacio ? '#ef4444' : '#e2e8f0';
                if (vacio && !primerVacio) primerVacio = inp;
            });
        });
        if (primerVacio) {
            window.toast('Completa cargo, nombre y cédula de cada firma.', 'error');
            primerVacio.focus();
            return;
        }

        if (window.showPreloader) window.showPreloader();
        try {
            revoke();
            pdfUrl = await pedirPreview();
            renderPreview();
        } catch (e) {
            window.toast(e.message || 'No se pudo actualizar la vista previa.', 'error');
        } finally {
            if (window.hidePreloader) window.hidePreloader();
        }
    }

    if (editarDirecto || ultimaFirmasCount === 0) {
        // Abrir el FORMULARIO de una (sin previa primero) cuando:
        //  - el frente destino es nuevo/sin ubicación (editarDirecto), o
        //  - el frente de ORIGEN no tiene responsables (0 firmas) — incluye equipos
        //    "Sin Asignar": así el usuario fija el frente de origen + firmas ANTES de
        //    ver/generar el acta, evitando un PDF con origen vacío/"OFICINA PRINCIPAL".
        if (ultimaFirmasCount === 0) sinResponsablesOrigen = true;
        abrirEditor();
    } else {
        renderPreview();
    }
};

window.openAnchorModal = async function (event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }

    // Permiso: anclar/desanclar es parte del flujo de asignacion. El backend
    // (routes/web.php) valida lo mismo con middleware can:equipos.assign;
    // este guard solo evita que el usuario vea un modal inutil.
    if (window.CAN_ASSIGN_EQUIPOS === false || window.CAN_ASSIGN_EQUIPOS === 'false') {
        if (typeof window.showToast === 'function') {
            window.showToast('No tienes permiso para anclar equipos.', 'error');
        } else if (typeof window.showModal === 'function') {
            window.showModal({ type: 'error', title: 'Acceso Denegado', message: 'No tienes permiso para anclar equipos.', confirmText: 'Entendido', hideCancel: true });
        }
        return;
    }

    const selections = Object.entries(window.selectedEquipos);
    if (selections.length === 0) return;

    // Tomar el último seleccionado, o fallback al primero válido
    let sourceId = window.lastSelectedEquipoId;
    let sourceData = window.selectedEquipos[sourceId];

    if (!sourceData || (sourceData.rolAnclaje !== 'REMOLCADOR' && sourceData.rolAnclaje !== 'REMOLCABLE')) {
        const valid = selections.find(([id, data]) => data.rolAnclaje === 'REMOLCADOR' || data.rolAnclaje === 'REMOLCABLE');
        if (valid) {
            sourceId = valid[0];
            sourceData = valid[1];
        } else {
            return;
        }
    }
    const firstFrenteId = sourceData.frenteId;
    const sourceRole = sourceData.rolAnclaje;

    if (!firstFrenteId || firstFrenteId === "null") {
        window.showModal({
            type: "warning",
            title: "Frente no Asignado",
            message: "Los equipos seleccionados no tienen un frente asignado.",
            confirmText: "Entendido",
            hideCancel: true,
        });
        return;
    }

    // Modal Construction
    const oldModals = document.querySelectorAll(".dynamic-anchor-modal");
    oldModals.forEach((el) => el.remove());

    const overlay = document.createElement("div");
    overlay.className = "dynamic-anchor-modal";
    overlay.style.cssText =
        "position:fixed; top:0; left:0; width:100vw; height:100vh; background:rgba(0,0,0,0.5); z-index:10001; display:flex; justify-content:center; align-items:center; backdrop-filter:blur(2px);";

    const content = document.createElement("div");
    content.style.cssText =
        "background:white; border-radius:16px; width:90%; max-width:440px; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.25);";

    content.innerHTML = `
        <div style="background:#1e293b; padding:18px; color:white; display:flex; justify-content:center; align-items:center; position:relative;">
            <div style="display:flex; align-items:center; gap:10px;">
                <i class="material-icons" style="color:#10b981; font-size:20px;">anchor</i>
                <h2 style="margin:0; font-size:16px; font-weight:700;">Anclaje de Equipos</h2>
            </div>
            <button type="button" id="btnCloseAnchor" style="position:absolute; right:15px; background:transparent; border:none; color:white; cursor:pointer; opacity:0.7;" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.7'">
                <i class="material-icons">close</i>
            </button>
        </div>
        <div style="padding:20px;">
            <!-- Buscador -->
            <div style="display:flex; align-items:center; border:1.5px solid #e2e8f0; border-radius:10px; background:white; overflow:hidden; margin-bottom:12px; transition:border-color 0.2s;" id="anchor-search-box">
                <i class="material-icons" style="padding:0 10px; color:#94a3b8; font-size:18px; flex-shrink:0;">search</i>
                <input type="text" id="anchorSearchInput"
                    placeholder="Buscar por tipo, marca, serial..."
                    autocomplete="off"
                    style="flex:1; border:none; outline:none; padding:9px 6px; font-size:13px; background:transparent;">
                <i class="material-icons" id="anchorSearchClear" style="padding:0 10px; color:#94a3b8; font-size:16px; cursor:pointer; display:none;">close</i>
            </div>
            <div id="anchorEquiposList" style="max-height:360px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:12px; margin-bottom:20px; background:#f8fafc; padding:8px;">
                <div style="padding:20px; text-align:center;"><i class="material-icons spin">sync</i> Cargando equipos...</div>
            </div>
            <button id="btnConfirmAnchor" disabled style="width:100%; height:46px; border-radius:12px; font-weight:700; font-size:14px; background:#10b981; color:white; border:none; display:flex; align-items:center; justify-content:center; gap:8px; opacity:0.5; cursor:not-allowed; transition:all 0.2s;">
                <i class="material-icons">check_circle</i> Confirmar Anclaje
            </button>
        </div>
    `;

    overlay.appendChild(content);
    document.body.appendChild(overlay);

    overlay.querySelector("#btnCloseAnchor").onclick = () => overlay.remove();

    // Fetch Equipos del frente actual (carga inicial)
    const baseUrl = `/admin/equipos/get-equipos-by-frente?id_frente=${firstFrenteId}&source_role=${sourceRole}`;

    const listContainer = content.querySelector('#anchorEquiposList');
    const anchorSearchInput = content.querySelector('#anchorSearchInput');
    const anchorSearchClear = content.querySelector('#anchorSearchClear');
    const anchorSearchBox = content.querySelector('#anchor-search-box');
    const selectedIds = selections.map((s) => String(s[0]));

    // ── Render POR LOTES (chunked) ──────────────────────────────────────────
    // Abrir el modal ya NO pinta los 150+ equipos de una: eso bloqueaba el hilo
    // con 150 innerHTML complejos y el modal tardaba en aparecer. Ahora se pinta
    // un primer lote inmediato (rápido) y el resto se agrega al hacer scroll cerca
    // del fondo. Las fotos siguen siendo loading="lazy", así que solo se descargan
    // las visibles del lote actual.
    const ANCHOR_CHUNK = 25;
    let _anchorItems = [];      // dataset actual (frente o resultado de búsqueda)
    let _anchorRendered = 0;    // cuántos items ya se pintaron
    let _anchorScrollBound = false;

    // Construye UNA tarjeta de equipo (extraído del forEach para reutilizar por lote).
    function buildAnchorItem(eq) {
        const isSelected = selectedIds.includes(String(eq.ID_EQUIPO));
        const item = document.createElement('div');
        item.className = 'anchor-option-item';
        item.style.cssText = `padding:10px; border-radius:8px; background:white; border:1px solid #e2e8f0; margin-bottom:6px; cursor:${isSelected ? 'not-allowed' : 'pointer'}; opacity:${isSelected ? '0.6' : '1'}; display:flex; align-items:center; gap:12px; transition:all 0.2s; position:relative;`;

        if (!isSelected) {
            item.onmouseover = () => { if (!item.dataset.selected) item.style.borderColor = '#10b981'; item.style.boxShadow = '0 4px 6px -1px rgba(0,0,0,0.05)'; };
            item.onmouseout = () => { if (!item.dataset.selected) item.style.borderColor = '#e2e8f0'; item.style.boxShadow = 'none'; };
            item.onclick = () => {
                content.querySelectorAll('.anchor-option-item').forEach((el) => {
                    el.style.borderColor = '#e2e8f0';
                    el.style.background = 'white';
                    el.dataset.selected = '';
                    el.querySelector('.check-mark').style.display = 'none';
                });
                item.style.borderColor = '#10b981';
                item.style.background = '#f0fdf4';
                item.dataset.selected = 'true';
                item.querySelector('.check-mark').style.display = 'block';
                window.selectedMasterId = eq.ID_EQUIPO;
                const btn = content.querySelector('#btnConfirmAnchor');
                btn.disabled = false;
                btn.style.opacity = '1';
                btn.style.cursor = 'pointer';
            };
        }

        // Marca, tipo, serial, placa, frente y el id de la foto son texto LIBRE de
        // la ficha del equipo y acaban dentro de innerHTML: van escapados. Sin
        // esto, una placa escrita como `<img src=x onerror=...>` se ejecutaba al
        // abrir este modal.
        const esc = window.escapeHtml;

        // Foto
        let fotoHtml = '';
        if (eq.FOTO) {
            const driveId = eq.FOTO.replace(/^.*\/storage\/google\//, '').split('?')[0];
            // contain (no cover): el equipo se ve completo, sin recorte horizontal.
            fotoHtml = `<img src="/storage/google/${esc(driveId)}" loading="lazy" style="width:100%; height:100%; object-fit:contain;">`;
        } else {
            fotoHtml = `<i class="material-icons" style="font-size:24px; color:#cbd5e0;">image_not_supported</i>`;
        }

        // Badge de frente distinto (solo aparece en búsqueda global)
        const frenteBadge = eq.ES_FRENTE_DISTINTO && eq.FRENTE_NOMBRE
            ? `<div style="font-size:10px; color:#f97316; font-weight:700; display:flex; align-items:center; gap:2px; margin-top:2px;"><i class="material-icons" style="font-size:10px;">location_on</i>${esc(eq.FRENTE_NOMBRE)}</div>`
            : '';

        item.innerHTML = `
            <div style="width:104px; height:64px; background:#f1f5f9; border-radius:6px; overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">${fotoHtml}</div>
            <div style="flex:1; min-width:0; display:flex; flex-direction:column; gap:2px;">
                <span style="font-weight:800; font-size:13px; color:#1e293b; text-transform:uppercase; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${esc(eq.TIPO_NOMBRE || 'S/TIPO')}</span>
                <div style="font-size:11px; color:#475569; font-weight:600;">${esc(eq.MARCA)}</div>
                <div style="display:flex; align-items:center; gap:8px; margin-top:1px;">
                    <span style="font-size:10px; color:#64748b; display:flex; align-items:center; gap:2px;"><i class="material-icons" style="font-size:10px;">fingerprint</i>${esc(eq.SERIAL_CHASIS || 'S/S')}</span>
                    ${eq.PLACA ? `<span style="font-size:10px; color:#0067b1; font-weight:700; display:flex; align-items:center; gap:2px;"><i class="material-icons" style="font-size:10px;">featured_play_list</i>${esc(eq.PLACA)}</span>` : ''}
                </div>
                ${frenteBadge}
            </div>
            <div class="check-mark" style="display:none; color:#10b981;"><i class="material-icons" style="font-size:20px;">check_circle</i></div>
            ${isSelected ? `<i class="material-icons" style="color:#cbd5e0; font-size:20px; margin-left:auto;">lock</i>` : ''}
        `;
        return item;
    }

    // Pinta el siguiente lote (fragment = un solo reflow por lote).
    function renderAnchorChunk() {
        const slice = _anchorItems.slice(_anchorRendered, _anchorRendered + ANCHOR_CHUNK);
        if (!slice.length) return;
        const frag = document.createDocumentFragment();
        slice.forEach((eq) => frag.appendChild(buildAnchorItem(eq)));
        listContainer.appendChild(frag);
        _anchorRendered += slice.length;
    }

    // ── Helper: (re)inicia la lista con un dataset y pinta el primer lote ──
    function renderAnchorItems(equipos) {
        _anchorItems = equipos || [];
        _anchorRendered = 0;
        listContainer.scrollTop = 0;
        listContainer.innerHTML = '';
        if (_anchorItems.length === 0) {
            listContainer.innerHTML = '<div style="padding:40px 20px; text-align:center; color:#94a3b8;"><i class="material-icons" style="font-size:32px; display:block; margin: 0 auto 10px;">search_off</i>Sin resultados</div>';
            return;
        }
        renderAnchorChunk(); // primer lote, inmediato

        // Cargar más lotes al acercarse al fondo (infinite scroll). Se engancha una
        // sola vez; usa _anchorItems/_anchorRendered, que cambian con cada dataset.
        if (!_anchorScrollBound) {
            _anchorScrollBound = true;
            listContainer.addEventListener('scroll', () => {
                if (_anchorRendered >= _anchorItems.length) return;
                if (listContainer.scrollTop + listContainer.clientHeight >= listContainer.scrollHeight - 80) {
                    renderAnchorChunk();
                }
            });
        }
    }

    // ── Carga inicial: equipos del mismo frente ──
    try {
        const response = await window.apiFetch(baseUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const equipos = await response.json();

        if (equipos.length === 0) {
            listContainer.innerHTML = '<div style="padding:40px 20px; text-align:center; color:#94a3b8;"><i class="material-icons" style="font-size:32px; display:block; margin: 0 auto 10px;">assignment_late</i>No existe equipos disponibles en este frente</div>';
        } else {
            renderAnchorItems(equipos);
        }

        // ── Búsqueda server-side con debounce ──
        let searchTimer = null;
        anchorSearchInput.addEventListener('input', () => {
            const val = anchorSearchInput.value.trim();
            anchorSearchClear.style.display = val ? 'block' : 'none';
            anchorSearchBox.style.borderColor = val ? '#10b981' : '#e2e8f0';
            clearTimeout(searchTimer);

            if (!val) {
                // Sin búsqueda: restaurar lista del frente
                renderAnchorItems(equipos);
                return;
            }

            // Mostrar spinner mientras busca
            listContainer.innerHTML = '<div style="padding:20px; text-align:center; color:#94a3b8;"><i class="material-icons" style="animation:spin 1s linear infinite; font-size:24px;">sync</i></div>';

            searchTimer = setTimeout(async () => {
                try {
                    const url = `${baseUrl}&search=${encodeURIComponent(val)}`;
                    const res = await window.apiFetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                    const result = await res.json();
                    renderAnchorItems(result);
                } catch (e) {
                    listContainer.innerHTML = '<div style="padding:20px; text-align:center; color:#ef4444; font-size:13px;">Error buscando equipos</div>';
                }
            }, 400);
        });

        anchorSearchClear.addEventListener('click', () => {
            anchorSearchInput.value = '';
            anchorSearchClear.style.display = 'none';
            anchorSearchBox.style.borderColor = '#e2e8f0';
            renderAnchorItems(equipos);
            anchorSearchInput.focus();
        });


    } catch (error) {
        console.error(error);
        overlay.remove();
    }

    content.querySelector("#btnConfirmAnchor").onclick = async function () {
        const btn = this;
        btn.disabled = true;
        btn.innerHTML = '<i class="material-icons spin">sync</i> Procesando...';

        try {
            const response = await window.apiFetch("/admin/equipos/bulk-anchor", {
                method: "POST",
                headers: { 'Accept': "application/json", 'X-Requested-With': 'XMLHttpRequest', 
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    ids: selections.map((s) => s[0]),
                    master_id: window.selectedMasterId
                })
            });

            // 403 permiso denegado: cerramos modal y mostramos toast.
            // Sin este guard, response.json() explotaba con "Unexpected token '<'"
            // cuando el servidor devolvia HTML de Symfony en lugar de JSON.
            if (response.status === 403) {
                let msg = 'No tienes permiso para anclar equipos.';
                try { const body = await response.json(); if (body && body.message) msg = body.message; } catch (_) {}
                overlay.remove();
                if (typeof window.showToast === 'function') window.showToast(msg, 'error');
                else if (typeof window.showModal === 'function') window.showModal({ type: 'error', title: 'Acceso Denegado', message: msg, confirmText: 'Entendido', hideCancel: true });
                return;
            }

            // Cualquier otro error HTTP: leer body o mostrar mensaje genérico
            if (!response.ok) {
                let msg = 'Error del servidor (' + response.status + ').';
                try { const body = await response.json(); if (body && (body.message || body.error)) msg = body.message || body.error; } catch (_) {}
                if (typeof window.showModal === 'function') window.showModal({ type: 'error', title: 'Error', message: msg, confirmText: 'Cerrar', hideCancel: true });
                return;
            }

            const data = await response.json();
            if (data.success) {
                overlay.remove();
                // Igual que el desanclaje: se espera a la copia y solo se repintan las filas
                // distintas. Awaited: reApplySelections (dentro del repintado) sincroniza
                // anchorId y los botones antes del toast, evitando que btnAnclar quede
                // visible con estado obsoleto (permitiría doble-POST).
                await window.CopiaLocal.alDia('equipos');
                await window.eqRepintarDesdeCopia().catch((err) => console.error('[Anclaje] repintado', err));
                if (typeof window.showToast === 'function') {
                    window.showToast(data.message || 'Equipos anclados mutuamente con éxito', 'success');
                }
            } else {
                window.showModal({ type: 'error', title: 'Error', message: data.error || 'Error al anclar equipos.', confirmText: 'Cerrar', hideCancel: true });
            }
        } catch (error) {
            console.error('[bulkAnchor]', error);
            window.toast('Error de red al anclar equipos.', 'error');
        } finally {
            btn.disabled = false;
            btn.innerHTML =
                '<i class="material-icons">save</i> Confirmar Anclaje';
        }
    };
};

window.updateLocalStats = function (oldStatus, newStatus) {
    // El Consolidado muestra: Total · Operativo · Inoperativo. Ajustamos en caliente
    // Operativo/Inoperativo tanto en la vista de escritorio (stats_*) como en las pills
    // móviles (mobile_stats_*), con la misma regla que equipos_local.js (Inoperativo =
    // solo INOPERATIVO). El Total y el desglose no cambian con un cambio de estatus;
    // se recalculan cuando la copia local trae el cambio y la vista se repinta.
    const elOper = document.getElementById("stats_activos");
    const elInop = document.getElementById("stats_inactivos");

    const adjust = (el, amount) => {
        if (el) {
            let val = parseInt(el.textContent.replace(/\D/g, "")) || 0;
            val += amount;
            el.textContent = val < 0 ? 0 : val;
        }
    };
    const adjustMirror = (mobileId, amount) => adjust(document.getElementById(mobileId), amount);

    // Restar del estatus anterior
    if (oldStatus === "OPERATIVO") { adjust(elOper, -1); adjustMirror("mobile_stats_activos", -1); }
    if (oldStatus === "INOPERATIVO") { adjust(elInop, -1); adjustMirror("mobile_stats_inactivos", -1); }

    // Sumar al nuevo estatus
    if (newStatus === "OPERATIVO") { adjust(elOper, 1); adjustMirror("mobile_stats_activos", 1); }
    if (newStatus === "INOPERATIVO") { adjust(elInop, 1); adjustMirror("mobile_stats_inactivos", 1); }
};

window.exportEquipos = function () {
    const filtros = window.eqFiltrosActivos();
    if (!window._eqVista || !window.EquiposLocal.hayFiltro(filtros)) {
        window.avisoBreve({ titulo: "Filtro requerido", texto: "Aplica un filtro para exportar." });
        return;
    }
    if (!navigator.onLine || !window._eqVista.estado.conectado) {
        window.toast('El Excel se genera en el servidor: hace falta conexión.', 'error');
        return;
    }

    // El Excel trae lo que lista la tabla (todas las filas, no solo el lote pintado) más los frentes
    // fuera de la flota que la tabla esconde con «todos los frentes», en su orden: los ids salen
    // de la MISMA consulta (EquiposLocal.idsExportar), sobre la copia puesta
    // al día en este momento (CopiaLocal.fresca). El servidor arma el archivo con los datos de la
    // base y vuelve a comprobar que el usuario puede verlos.
    window.exportarDesdeCopia('equipos', function (vista) {
        const ids = window.EquiposLocal.idsExportar(vista, filtros);
        const cuerpo = new FormData();
        cuerpo.append('ids', ids.equipos.join(','));
        cuerpo.append('aux_ids', ids.auxiliares.join(','));
        if (ids.modoAux) cuerpo.append('modo_aux', '1');
        if (filtros.id_frente) cuerpo.append('id_frente', filtros.id_frente);   // título de la hoja
        return window.descargarArchivo('/admin/equipos/export', cuerpo, 'Listado_Maquinarias_Equipos.xlsx', 'No se pudo generar el Excel.');
    });
};

// Resalte azul de "filtro activo" de la barra de búsqueda, según su valor ACTUAL.
// El servidor pinta el azul (borde/fondo) al cargar con ?search_query, pero al limpiar
// por AJAX (la X del buscador o borrar el texto) el azul quedaba pegado con el campo
// VACÍO — y al escribir sin recargar no se ponía. Fuente única en cliente: la llaman el
// keyup, la X del buscador e initEquipos. Sincroniza también la visibilidad del botón X.
window.syncSearchHighlight = function () {
    const si = document.getElementById('searchInput');
    if (!si) return;
    const activo = si.value.trim() !== '';
    const wrap = si.closest('.search-wrapper');
    if (wrap) {
        wrap.style.borderColor = activo ? '#0067b1' : '#cbd5e0';
        wrap.style.background  = activo ? '#e1effa' : '#fff';
    }
    const x = document.getElementById('btn_clear_search');
    if (x) x.style.display = activo ? 'block' : 'none';
};

function initEquipos() {
    if (!document.getElementById("equiposTableBody")) return;

    // En movil, al disparar la busqueda hay que cerrar el teclado virtual:
    // el browser solo lo oculta cuando el input pierde el foco. Ejecutamos
    // blur() solo en viewports angostos para no romper el flujo en desktop.
    const _hideMobileKeyboard = (el) => {
        if (!el) return;
        if (window.matchMedia && window.matchMedia('(max-width: 768px)').matches) {
            el.blur();
        }
    };

    const searchInput = document.getElementById("searchInput");
    // Guard: only attach listener once per DOM instance
    if (searchInput && !searchInput.dataset.equiposInitialized) {
        searchInput.dataset.equiposInitialized = 'true';
        searchInput.addEventListener("keyup", function (e) {
            const val = this.value;
            // Sincroniza el resalte azul + el botón X según el valor actual (antes el azul
            // solo lo ponía el servidor al cargar y no se quitaba al borrar el texto).
            window.syncSearchHighlight();

            clearTimeout(window.searchTimeout);
            // Solo busca con 4+ caracteres. Al BORRAR el campo hasta dejarlo vacío ya NO se
            // dispara una "búsqueda vacía" (antes val.length===0 recargaba y mostraba todo /
            // estado en blanco). Para limpiar la búsqueda está su botón X, que quita SOLO la
            // búsqueda y respeta los demás filtros activos (antes reseteaba todos).
            // Auto-búsqueda por debounce SOLO con 4+ chars y SOLO al escribir (NO en Enter):
            // el Enter lo dispara el submit del form como FUENTE ÚNICA. Antes el keyup TAMBIÉN
            // llamaba loadEquipos() en Enter → doble búsqueda (keyup + submit), request abortado
            // y preloader mostrado dos veces. El clearTimeout de arriba ya cancela el debounce
            // pendiente al pulsar Enter, y aquí NO se re-arma (e.key !== 'Enter').
            if (val.length >= 4 && e.key !== 'Enter') {
                const self = this;
                // Debounce 400ms: la búsqueda arranca poco después de dejar de escribir.
                window.searchTimeout = setTimeout(() => {
                    window.loadEquipos();
                    _hideMobileKeyboard(self);
                }, 400);
            }
            // Enter: solo cierra el teclado móvil; la búsqueda la dispara el submit del form.
            if (e.key === 'Enter') {
                _hideMobileKeyboard(this);
            }
        });
    }

    const form = document.getElementById("search-form");
    if (form) {
        form.onsubmit = function (e) {
            e.preventDefault();
            // FUENTE ÚNICA del Enter: dispara la MISMA búsqueda que la automática (loadEquipos),
            // pero de forma INMEDIATA y desde 2 caracteres. La automática arranca sola con 4+;
            // Enter permite forzar búsquedas más cortas (2-3 chars) sin esperar el debounce.
            // Con 1 char no busca (demasiado amplio). Cancela el debounce pendiente para no duplicar.
            clearTimeout(window.searchTimeout);
            const si = document.getElementById("searchInput");
            const q = si ? si.value.trim() : '';
            if (q.length >= 2) {
                window.loadEquipos();
            } else if (q.length === 1 && window.showToast) {
                window.showToast('Escribe al menos 2 caracteres para buscar.', 'info');
            }
            _hideMobileKeyboard(si);
            return false;
        };
    }

    // Al inicializar (carga / navegación SPA): asegura que el resalte azul coincida con el
    // valor real del buscador (evita "azul con el campo vacío" si algo quedó desincronizado).
    window.syncSearchHighlight();

    // Primera consulta, con los filtros de la URL (el Blade los deja puestos en los inputs).
    window.loadEquipos(null, false, { sinHistorial: true });

    updateSelectionUI();
}

// window-level listeners — UNA sola vez aunque el script se re-ejecute en SPA
if (!window._equiposWindowListenersReady) {
    window._equiposWindowListenersReady = true;

    // La copia local se puso al día: se repinta lo que se ve, con las mismas filas cargadas
    // (solo cambian las filas distintas).
    window.addEventListener('copia-local', function (e) {
        if (e.detail.dominio !== 'equipos' || !e.detail.cambio || !document.getElementById('equiposTableBody')) return;
        window.eqRepintarDesdeCopia();
    });

    // Reinicializar módulo al navegar A equipos, limpiar al salir
    window.addEventListener("spa:contentLoaded", function () {
        const isOnEquiposPage = document.getElementById("equiposTableBody") !== null;
        if (isOnEquiposPage) {
            initEquipos();
        } else if (window.selectedEquipos && Object.keys(window.selectedEquipos).length > 0) {
            window.selectedEquipos = {};
            updateSelectionUI();
        }
    });

    // Cerrar custom-dropdowns y el menú de Acciones al hacer clic fuera
    document.addEventListener("click", function(e) {
        // 1. Cerrar custom dropdowns (Filtros Avanzados)
        if (!e.target.closest('.custom-dropdown')) {
            document.querySelectorAll('.custom-dropdown.active').forEach(function(dd) {
                dd.classList.remove('active');
            });
        }

        // 2. Manejar splitDropdownMenu
        const splitMenu = document.getElementById('splitDropdownMenu');

        if (splitMenu) {
            if (!e.target.closest('#splitDropdownMenu') && !e.target.closest('#btnAcciones')) {
                // Clic fuera del menú lo cierra
                splitMenu.style.display = 'none';
            }
        }

        // 3. Manejar advancedFilterPanel
        const advPanel = document.getElementById('advancedFilterPanel');
        if (advPanel && advPanel.style.display === 'block') {
            if (!e.target.closest('#advancedFilterPanel') && !e.target.closest('#btnAdvancedFilter')) {
                advPanel.style.display = 'none';
            }
        }
    });
}

// ==========================================
// FLEET DASHBOARD LOGIC
// NOTE: openFleetDashboard / closeFleetDashboard / loadFleetDashboardData
// are defined in fleet_dashboard.js (authoritative source).
// ==========================================

// Permission Handler for Create Action
window.handleCreateCheck = function (event) {
    // 1. Check Permission
    if (
        typeof window.CAN_CREATE_EQUIPOS !== "undefined" &&
        window.CAN_CREATE_EQUIPOS === false
    ) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }

        // Notificacion moderna (toast) en lugar del modal bloqueante.
        // Patron consistente con el resto de validaciones de permiso del
        // modulo (/admin/equipos movilizar, anclar, ubicar, etc).
        if (typeof window.showToast === 'function') {
            window.showToast('No tienes permisos para crear nuevos equipos.', 'error');
        }
        return false;
    }

    // 2. SPA Navigation via navigateTo (spinner SPA)
    if (window.CREATE_URL) {
        if (typeof window.navigateTo === 'function') {
            if (event) { event.preventDefault(); event.stopPropagation(); }
            window.navigateTo(window.CREATE_URL);
        } else {
            // Fallback si el router SPA no está disponible aún
            window.location.href = window.CREATE_URL;
        }
    }
    return true;
};


// [End of dashboard cleanup]

// NOTA: NO registramos 'equipos' con ModuleManager.
// El módulo tiene su PROPIO listener 'spa:contentLoaded', protegido con
// _equiposWindowListenersReady (más arriba). Si además se registrara en
// ModuleManager (que también escucha spa:contentLoaded), initEquipos() se
// llamaría DOBLE en cada navegación SPA → doble fetch + doble updateSelectionUI.

// Direct init en carga inicial (hard-refresh).
// En SPA nav, el listener spa:contentLoaded (bloque _equiposWindowListenersReady) se encarga → no duplicar.
// Usamos _equiposSpaReady para distinguir: si ya se registró el listener SPA,
// significa que el script ya corrió una vez y esta re-ejecución es por SPA → omitir.
if (!window._equiposSpaReady) {
    // Primera ejecución real (hard-refresh o carga directa)
    window._equiposSpaReady = true;
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initEquipos);
    } else {
        initEquipos();
    }
}

// ── Acciones → "Tipo de frente" ─────────────────────────────────────────────
// Cambia el tipo de un frente (OPERACION, RESGUARDO, ESPECIAL, VENDIDO, TRÁMITE DE VENTA). Con el
// permiso "Actualizar Información" (user.edit): el botón y el modal solo existen para quien lo tiene
// y la ruta lo exige también. El frente se busca y elige en el propio modal (viene preelegido el del
// filtro si se está dentro de uno).
function _eqFrenteActual() {
    const v = ((document.querySelector('input[name="id_frente"]') || {}).value || '').trim();
    return /^\d+$/.test(v) ? v : null;   // 'all' / 'none' / vacío: no es un frente concreto
}

window.eqAbrirTipoFrente = function () {
    const modal = document.getElementById('tipoFrenteModal');
    if (!modal) return;
    const menu = document.getElementById('splitDropdownMenu');
    if (menu) menu.style.display = 'none';

    // Preelegido el frente del filtro (si se está dentro de uno); si no, a buscarlo.
    const actual = _eqFrenteActual();
    const item = actual && modal.querySelector('#tipoFrenteFrente .dropdown-item[data-value="' + actual + '"]');
    if (item) window.eqElegirFrenteTipo(actual, item.textContent.trim());
    else {
        window.selectOption('tipoFrenteFrente', '', 'Buscar frente...');
        window.eqElegirFrenteTipo('', '');
    }
    modal.classList.add('active');
};

// Elige el frente del modal y marca su tipo actual, que viene en el data-tipo de su opción (no se
// pide al servidor: /admin/frentes/{id}/edit es solo de super.admin y este modal no lo exige).
window.eqElegirFrenteTipo = function (id, nombre) {
    if (id) window.selectOption('tipoFrenteFrente', id, nombre);
    const it = id && document.querySelector('#tipoFrenteFrente .dropdown-item[data-value="' + id + '"]');
    const tipo = it ? it.dataset.tipo : '';
    const op = tipo && document.querySelector('#tipoFrenteTipo .dropdown-item[data-value="' + tipo + '"] b');
    window.selectOption('tipoFrenteTipo', tipo || '', op ? op.textContent : (id ? tipo : 'Elige primero un frente'));
};

// Cierra el modal y sus desplegables (si no, al reabrir aparecían ya desplegados).
window.eqCerrarTipoFrente = function () {
    const modal = document.getElementById('tipoFrenteModal');
    if (!modal) return;
    modal.querySelectorAll('.custom-dropdown.active').forEach((d) => d.classList.remove('active'));
    modal.classList.remove('active');
};

// Cerrar también con Esc o tocando fuera del cuadro. Un solo enlace aunque el módulo se remonte.
if (!window.__eqTipoFrenteCierreBound) {
    window.__eqTipoFrenteCierreBound = true;
    document.addEventListener('click', (e) => {
        if (e.target.id === 'tipoFrenteModal') window.eqCerrarTipoFrente();
    });
    document.addEventListener('keydown', (e) => {
        const modal = document.getElementById('tipoFrenteModal');
        if (e.key === 'Escape' && modal && modal.classList.contains('active')) window.eqCerrarTipoFrente();
    });
}

window.eqGuardarTipoFrente = function () {
    const id = (document.getElementById('tipoFrenteFrenteValor') || {}).value;
    const tipo = (document.getElementById('tipoFrenteTipoValor') || {}).value;
    if (!id) { window.toast('Elige un frente.', 'error'); return; }
    if (!tipo) { window.toast('Elige un tipo de frente.', 'error'); return; }
    const btn = document.getElementById('btnGuardarTipoFrente');
    if (btn) btn.disabled = true;

    window.apiFetch('/admin/frentes/' + id + '/tipo', {
        method: 'PATCH',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ TIPO_FRENTE: tipo }),
    })
        .then((r) => r.json().catch(() => ({})).then((body) => ({ ok: r.ok, body })))
        .then(({ ok, body }) => {
            if (btn) btn.disabled = false;
            if (!ok || !body.success) {
                window.toast((body.errors && body.errors.TIPO_FRENTE && body.errors.TIPO_FRENTE[0]) || body.message || 'No se pudo cambiar el tipo.', 'error');
                return;
            }
            window.eqCerrarTipoFrente();
            window.toast(body.message, 'success');
            // El tipo nuevo, para que al reabrir el modal salga ya marcado.
            const opModal = document.querySelector('#tipoFrenteFrente .dropdown-item[data-value="' + id + '"]');
            if (opModal) opModal.dataset.tipo = body.tipo;
            // La etiqueta VENDIDO / EN TRÁMITE DE VENTA del filtro de frentes, sin recargar la página:
            // el servidor la manda armada con la misma plantilla de la vista (vacía si no es de venta).
            const item = document.querySelector('#frenteFilterSelect .dropdown-item[data-value="' + id + '"]');
            // Se rehace el contenido (nombre + espacio + estado) en vez de quitar y añadir: así no se
            // juntan espacios sueltos al cambiar el tipo varias veces.
            const nombre = item && item.querySelector('.frente-nombre');
            if (nombre) {
                item.replaceChildren(nombre);
                if (body.etiqueta) item.insertAdjacentHTML('beforeend', ' ' + body.etiqueta);
            }
            // Tabla, aviso del frente y totales con el tipo nuevo.
            if (typeof window.loadEquipos === 'function') window.loadEquipos();
        })
        .catch(() => {
            if (btn) btn.disabled = false;
            window.toast('Error de red al cambiar el tipo.', 'error');
        });
};
