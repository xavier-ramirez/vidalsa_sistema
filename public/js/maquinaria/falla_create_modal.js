/* falla_create_modal.js — Modal "Nuevo Reporte de Falla" COMPARTIDO.
 *
 * Lo usan 2 páginas: /admin/fallas y /admin/equipos (equipos y auxiliares juntos).
 * Cada página define window.FALLA_MODAL_CFG antes de cargar este script:
 *   {
 *     urlSearch: ruta de búsqueda de activos (solo se usa en modo buscador),
 *     urlStore:  ruta POST de creación de reporte,
 *     urlBase:   base de /admin/fallas (preview del acta: urlBase + '/preview'),
 *     onCreated: function(falla) — callback tras crear (recargar lista / marcar fila),
 *     onClosed:  function(activo) — callback tras cerrar un reporte desde la tabla (repintar);
 *                activo = { id, label } si se cerró desde la fila de un equipo (o null); si
 *                devuelve una promesa, el spinner sigue hasta que se cumple,
 *   }
 *
 * Crear: el reporte EXTENSO pasa por una VISTA PREVIA del acta (Editar/Confirmar)
 * antes de guardar (flPreviewActa); el CORTO se guarda directo. Para abrir el modal
 * con el equipo YA elegido (desde equipos/auxiliares):
 *   window.flOpenForActivo(tipo, id, label, onCancel, estadoDestino)
 *   - oculta el buscador y pre-selecciona el activo.
 *   - onCancel() se dispara si se cierra SIN crear (para revertir el estado).
 *   - estadoDestino: estado del activo al crear ('INOPERATIVO' por defecto o
 *     'EN MANTENIMIENTO'); se envía como estado_destino al backend.
 */
(function () {
    if (window._fallaCreateModalReady) return;
    window._fallaCreateModalReady = true;

    const CFG  = () => window.FALLA_MODAL_CFG || {};
    const csrf = window.getCsrf; // helper central (dom_helpers.js)

    // Callback de cancelación pendiente (solo cuando se abre pre-seleccionado).
    let _pendingCancel = null;
    // Nombre del activo elegido: el título de lo que queda en la bandeja sin red.
    let _activoNombre = '';

    // Sin conexión los modales son los mismos: crear y cerrar van a la bandeja
    // (window.Bandeja, mismo endpoint) y suben al volver internet. El acta PDF del
    // reporte extenso se genera en el servidor: sin red no hay vista previa.
    const sinRed = () => !!(window.Bandeja && window.Bandeja.sinConexion());

    // ─── Abrir / cerrar ───
    window.openNuevoReporteModal = function () {
        _pendingCancel = null;            // apertura normal (botón "Reporte"): sin revertir
        _resetModal();
        // Modo buscador: el bloque de búsqueda visible.
        const block = document.getElementById('fl_search_block');
        if (block) block.style.display = '';
        document.getElementById('nuevoReporteOverlay').classList.add('active');
    };

    // Abrir con el activo ya elegido (desde el desplegable de estado de equipos/aux).
    // estadoDestino: estado en que queda el activo al crear el reporte —
    // 'INOPERATIVO' (default) o 'EN MANTENIMIENTO' (opción "Mantenimiento").
    window.flOpenForActivo = function (tipo, id, label, onCancel, estadoDestino) {
        _resetModal();
        _pendingCancel = (typeof onCancel === 'function') ? onCancel : null;
        // Fija el estado destino DESPUÉS de _resetModal (que hace form.reset()).
        const ed = document.getElementById('fl_estado_destino');
        if (ed) ed.value = (estadoDestino === 'EN MANTENIMIENTO') ? 'EN MANTENIMIENTO' : 'INOPERATIVO';
        // Oculta el buscador y fija el activo.
        const block = document.getElementById('fl_search_block');
        if (block) block.style.display = 'none';
        window.flSelectActivo('fl', tipo, id, label || '', '');
        document.getElementById('nuevoReporteOverlay').classList.add('active');
    };

    window.closeNuevoReporteModal = function () {
        document.getElementById('nuevoReporteOverlay').classList.remove('active');
        // Si se abrió pre-seleccionado y se cierra SIN crear, revertir (estado previo).
        const cancel = _pendingCancel;
        _pendingCancel = null;
        if (cancel) cancel();
    };

    function _resetModal() {
        _activoNombre = '';
        const searchInput = document.getElementById('fl_search_activo');
        if (searchInput) { searchInput.value = ''; searchInput.placeholder = 'Ej: ABC123 / 1HGCM82...'; }
        const resBox = document.getElementById('fl_search_results');
        if (resBox) { resBox.innerHTML = ''; resBox.style.display = 'none'; }
        const selBox = document.getElementById('fl_activo_seleccionado');
        if (selBox) { selBox.innerHTML = ''; selBox.style.display = 'none'; }
        const spinner = document.getElementById('fl_search_spinner');
        if (spinner) spinner.style.display = 'none';
        document.getElementById('fl_activo_tipo').value = '';
        document.getElementById('fl_activo_id').value = '';
        document.getElementById('nuevoReporteForm').reset();
        // Dropdown custom de Tipo de Mantenimiento (form.reset() no toca el label custom).
        const mantHidden = document.getElementById('fl_tipo_mantenimiento');
        const mantLabel  = document.getElementById('fl_tipo_mantenimiento_label');
        if (mantHidden) mantHidden.value = '';
        if (mantLabel) { mantLabel.innerText = 'Seleccionar...'; mantLabel.style.color = '#94a3b8'; }
        document.querySelectorAll('#flMantenimientoDD .dropdown-item').forEach((item, i) => {
            item.classList.toggle('selected', i === 0);
        });
        window.flSetTipo('corto');
    }

    window.flSetTipo = function (tipo) {
        document.getElementById('fl_tipo_reporte').value = tipo;
        document.querySelectorAll('#nuevoReporteForm .fl-toggle-btn').forEach(b => {
            b.classList.toggle('active', b.dataset.tipo === tipo);
        });
        const showExt = tipo === 'extenso' ? 'flex' : 'none';
        document.getElementById('fl_fields_extenso').style.display = showExt;
        const tallerBlock = document.getElementById('fl_fields_extenso_taller');
        if (tallerBlock) tallerBlock.style.display = showExt;
        // El equipo queda en el estado destino (INOPERATIVO o EN MANTENIMIENTO)
        // al crear el reporte; lo decide fl_estado_destino (ver flOpenForActivo).
    };

    // ─── Buscador de activos ───
    let _timer = null;
    window.flSearchActivos = function (q) {
        clearTimeout(_timer);
        const spinner = document.getElementById('fl_search_spinner');
        if (spinner) spinner.style.display = 'block';
        _timer = setTimeout(() => {
            const resBox = document.getElementById('fl_search_results');
            if (!q || q.length < 2) {
                resBox.style.display = 'none';
                if (spinner) spinner.style.display = 'none';
                return;
            }
            window.apiFetch(CFG().urlSearch + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(data => {
                if (spinner) spinner.style.display = 'none';
                if (!data.results || !data.results.length) {
                    resBox.innerHTML = '<div style="padding:14px; text-align:center; color:#94a3b8; font-size:13px;">Sin resultados</div>';
                    resBox.style.display = 'block';
                    return;
                }
                // Serial, placa, frente... vienen de la base: se pintan escapados, y lo que va
                // al onclick con escapeAttrJs (comillas dentro de un atributo).
                const esc = window.escapeHtml, js = window.escapeAttrJs;
                resBox.innerHTML = data.results.map(r => {
                    const rawFoto = r.foto ? r.foto.replace(/\\/g, '/') : '';
                    const fotoSrc = rawFoto ? (rawFoto.startsWith('http') || rawFoto.startsWith('/') ? rawFoto : '/' + rawFoto) : '';
                    const fotoHtml = fotoSrc
                        ? `<img src="${esc(fotoSrc)}" alt="" style="width:88px;height:72px;object-fit:contain;border-radius:8px;background:#f8fafc;flex-shrink:0;">`
                        : `<div style="width:88px;height:72px;border-radius:8px;background:#f1f5f9;display:flex;align-items:center;justify-content:center;color:#cbd5e0;flex-shrink:0;"><i class="material-icons" style="font-size:34px;">image_not_supported</i></div>`;
                    const tipoNom = r.tipo_nombre || (r.tipo === 'equipo' ? 'VEHÍCULO' : 'AUX');
                    const icon = (name, txt) =>
                        txt ? `<span style="display:inline-flex;align-items:center;gap:2px;white-space:nowrap;"><i class="material-icons" style="font-size:12px;color:#94a3b8;">${name}</i> ${esc(txt)}</span>` : '';
                    const chips = [
                        icon('fingerprint', r.serial),
                        icon('settings', r.serial_motor),
                        icon('featured_play_list', r.placa),
                        icon('tag', r.codigo),
                    ].filter(Boolean).join('');
                    const frenteHtml = r.frente
                        ? `<div style="margin-top:5px;font-size:11.5px;font-weight:600;color:#3b82f6;">${esc(r.frente)}</div>`
                        : `<div style="margin-top:5px;font-size:11px;color:#cbd5e1;font-style:italic;">Sin ubicación asignada</div>`;
                    const displayInfo = r.placa || r.serial || r.codigo || '';
                    // La tarjeta sugerida identifica por serial/placa/código + frente
                    // (sin el tipo/modelo del equipo). tipoNom solo se pasa para la
                    // tarjeta de "seleccionado".
                    return `
                        <div class="fl-search-result"
                             onclick="window.flSelectActivo('fl', '${js(r.tipo)}', ${Number(r.id)}, '${js(tipoNom)}', '${js(displayInfo)}')">
                            ${fotoHtml}
                            <div style="flex:1;min-width:0;margin-left:10px;">
                                ${chips ? `<div style="display:flex;flex-wrap:wrap;gap:4px 10px;font-size:11.5px;color:#64748b;">${chips}</div>` : ''}
                                ${frenteHtml}
                            </div>
                        </div>`;
                }).join('');
                resBox.style.display = 'block';
            }).catch(() => { if (spinner) spinner.style.display = 'none'; });
        }, 300);
    };

    window.flSelectActivo = function (prefix, tipo, id, tipoNom, info) {
        _activoNombre = [tipoNom, info].filter(Boolean).join(' ');
        document.getElementById(prefix + '_activo_tipo').value = tipo;
        document.getElementById(prefix + '_activo_id').value = id;
        const box = document.getElementById(prefix + '_activo_seleccionado');
        box.innerHTML = `
            <div style="display:flex; align-items:center; gap:8px;">
                <i class="material-icons" style="font-size:18px;color:#059669;flex-shrink:0;">check_circle</i>
                <div style="display:flex; flex-direction:column; flex:1; min-width:0;">
                    <strong style="color:#1e293b; font-size:13px; line-height:1.2;">${window.escapeHtml(tipoNom)}</strong>
                    <span style="color:#64748b; font-size:12px;">${window.escapeHtml(info)}</span>
                </div>
            </div>`;
        box.style.display = 'block';
        box.style.padding = '8px 12px';
        box.style.background = '#f0fdf4';
        box.style.border = '1px solid #bbf7d0';
        box.style.borderRadius = '8px';
        const res = document.getElementById(prefix + '_search_results');
        if (res) res.style.display = 'none';
        const inp = document.getElementById(prefix + '_search_activo');
        if (inp) { inp.value = ''; inp.placeholder = 'Equipo seleccionado'; }
    };

    // ════════════════════════════════════════════════════════════════════
    //  Modal de CIERRE de reporte (lean) — compartido por equipos/auxiliares.
    //  Se abre cuando se intenta cambiar el estado de un equipo que tiene un
    //  reporte ABIERTO (el backend responde 409 con falla_abierta). Cierra el
    //  reporte (POST a urlBase/{id}/close) y el activo vuelve a OPERATIVO.
    //  La página define FALLA_MODAL_CFG.onClosed() para recargar su listado.
    // ════════════════════════════════════════════════════════════════════
    // Encabezado de los DOS modales de cierre (este y el del módulo de Fallas): bajo el
    // título, "[código del acta ·] TIPO · MARCA MODELO · IDENTIFICADOR". Antes el cuerpo
    // repetía "Cerrando reporte X" justo debajo de "Cerrar Reporte de Falla".
    // falla = { id, tipo, codigo, equipo, detalle } (equipo/detalle: Falla::datosActivo).
    // Con textContent, no innerHTML: placa, marca... vienen de la base.
    window.flEncabezadoCierre = function (el, falla) {
        if (!el) return;
        const partes = [];
        if (falla.tipo === 'extenso' && falla.codigo) partes.push(falla.codigo);   // solo las actas llevan código
        if (falla.detalle) partes.push(falla.detalle);
        el.textContent = partes.length ? partes.join(' · ') + ' · ' : '';
        const ident = document.createElement('strong');
        ident.textContent = falla.equipo || ('Reporte #' + falla.id);
        el.appendChild(ident);
    };

    let _cierreId = null;
    let _cierreActivo = null;   // { id, label }: el equipo de la fila (lo manda equipos_index.js)
    window.flAbrirCierre = function (falla) {
        _cierreId = falla.id;
        _cierreActivo = falla.activo || null;
        window.flEncabezadoCierre(document.getElementById('flCierreEquipo'), falla);
        const obs = document.getElementById('flCierreObs');
        if (obs) obs.value = '';
        document.getElementById('flCierreOverlay').classList.add('active');
    };
    window.flCerrarCierreModal = function () {
        document.getElementById('flCierreOverlay').classList.remove('active');
        _cierreId = null;
        _cierreActivo = null;
    };
    // Un envio en curso (vista previa, crear o cerrar un reporte): Escape no toca los modales mientras tanto.
    // Si no, la vista previa volvia al formulario lleno (y se podia mandar dos veces) o el
    // cierre perdia el equipo que tenia que repintar.
    let _enviando = false;

    window.flConfirmarCierre = function () {
        if (!_cierreId) return;
        const btn = document.getElementById('flBtnConfirmarCierre');
        const fd = new FormData();
        fd.append('_method', 'PATCH');
        const obs = document.getElementById('flCierreObs');
        fd.append('observaciones_cierre', obs ? obs.value : '');
        // Sin red se guarda si el modal vino de la fila de un equipo (changeStatusLite manda activo).
        if (sinRed() && _cierreActivo) {
            const act = _cierreActivo;
            window.eqGuardarSinRed(CFG().urlBase + '/' + _cierreId + '/close', { method: 'POST', body: fd }, {
                titulo: 'Cerrar reporte · ' + act.label + ' → OPERATIVO',
                tipo: 'estado', datos: { id_equipo: act.id, status: 'OPERATIVO', falla: 'cerrada' },
            });
            window.flCerrarCierreModal();
            window.toast('Cierre guardado. Se registra al volver internet.', 'success');
            return;
        }
        if (btn) btn.disabled = true;
        _enviando = true;
        if (window.showPreloader) window.showPreloader();
        window.apiFetch(CFG().urlBase + '/' + _cierreId + '/close', { headers: { 'Accept': 'application/json' },
            method: 'POST',
            body: fd
        })
        .then(r => r.json())
        .then(body => {
            if (body.success) {
                const activo = _cierreActivo;   // flCerrarCierreModal lo borra
                window.flCerrarCierreModal();
                // El spinner sigue hasta que la página se redibuja (onClosed devuelve la promesa
                // del repintado): si se quitaba antes, la fila seguía con el estado viejo unos
                // segundos sin ninguna señal de que algo pasaba. El aviso sale con la fila ya al día.
                const cb = CFG().onClosed;
                return Promise.resolve(typeof cb === 'function' ? cb(activo) : null)
                    .catch(err => console.error('[Cierre de falla] repintado', err))
                    .then(() => window.toast(body.message || 'Reporte cerrado. El equipo vuelve a OPERATIVO.', 'success'));
            } else {
                window.toast(body.message || 'No se pudo cerrar el reporte.', 'error');
            }
        })
        .catch(() => { window.toast('Error de red al cerrar el reporte.', 'error'); })
        .finally(() => { _enviando = false; if (btn) btn.disabled = false; if (window.hidePreloader) window.hidePreloader(); });
    };

    // Guarda el reporte (POST store). opts.onSuccess(falla) corre tras crear.
    window.submitNuevoReporte = function (opts) {
        opts = opts || {};
        const form = document.getElementById('nuevoReporteForm');
        const fd = new FormData(form);
        if (!fd.get('activo_id')) {
            window.toast('Selecciona un equipo primero.', 'error');
            return;
        }
        if (sinRed()) {
            // Sin red solo equipos: es lo que la tabla sabe pintar encima de la copia.
            if (fd.get('activo_tipo') !== 'equipo') {
                window.toast('Los reportes de auxiliares se registran con conexión.', 'error');
                return;
            }
            const destino = fd.get('estado_destino') || 'INOPERATIVO';
            window.eqGuardarSinRed(CFG().urlStore, { method: 'POST', body: fd }, {
                titulo: 'Reporte de falla · ' + (_activoNombre || ('#' + fd.get('activo_id'))) + ' → ' + destino,
                tipo: 'estado', datos: { id_equipo: Number(fd.get('activo_id')), status: destino,
                    falla: { desc: fd.get('descripcion') || '', resumen: 'Sin subir todavía' } },
            });
            _pendingCancel = null;           // guardado: NO revertir el estado
            window.closeNuevoReporteModal();
            window.toast(fd.get('tipo_reporte') === 'extenso'
                ? 'Reporte guardado. Se registra al volver internet; el acta se descarga desde Fallas.'
                : 'Reporte guardado. Se registra al volver internet.', 'success');
            return;
        }
        _enviando = true;
        if (window.showPreloader) window.showPreloader();
        window.apiFetch(CFG().urlStore, { headers: { 'Accept': 'application/json' },
            method: 'POST',
            body: fd
        })
        .then(r => r.json().then(b => ({ status: r.status, body: b })))
        .then(({ status, body }) => {
            if (status === 200 && body.success) {
                window.toast(body.message, 'success');
                _pendingCancel = null;           // creado: NO revertir el estado
                window.closeNuevoReporteModal();
                const cb = CFG().onCreated;
                if (typeof cb === 'function') cb(body.falla);
                if (typeof opts.onSuccess === 'function') opts.onSuccess(body.falla);
            } else {
                window.toast(body.message || 'No se pudo crear el reporte', 'error');
            }
        })
        .catch(e => { console.error(e); window.toast('Error de red', 'error'); })
        .finally(() => { _enviando = false; if (window.hidePreloader) window.hidePreloader(); });
    };

    // ════════════════════════════════════════════════════════════════════
    //  Crear: el reporte EXTENSO pasa por una VISTA PREVIA (Editar/Confirmar)
    //  antes de guardar (igual que el acta de movilización); el reporte CORTO
    //  no tiene acta, así que se guarda directo.
    // ════════════════════════════════════════════════════════════════════
    let _previewBlobUrl = null;
    let _previewBlob = null;   // el mismo PDF, para bajarlo al Confirmar (descargarBlob)
    function _revokePreview() {
        if (_previewBlobUrl) { try { URL.revokeObjectURL(_previewBlobUrl); } catch (_) {} _previewBlobUrl = null; }
        _previewBlob = null;
    }

    window.flCrearReporte = function () {
        const form = document.getElementById('nuevoReporteForm');
        if (!document.getElementById('fl_activo_id').value) {
            window.toast('Selecciona un equipo primero.', 'error');
            return;
        }
        if (!form.checkValidity()) { form.reportValidity(); return; }   // exige descripción
        if (document.getElementById('fl_tipo_reporte').value === 'extenso' && !sinRed()) {
            window.flPreviewActa();        // acta: previsualizar antes de guardar
        } else {
            window.submitNuevoReporte();   // corto: sin acta, guarda directo
        }
    };

    // Pide el PDF de PREVIEW al backend (SIN guardar) y lo muestra en el visor.
    window.flPreviewActa = function () {
        const fd = new FormData(document.getElementById('nuevoReporteForm'));
        _enviando = true;
        if (window.showPreloader) window.showPreloader();
        window.apiFetch(CFG().urlBase + '/preview', {
            method: 'POST',
            headers: { 'Accept': 'application/pdf' },
            body: fd
        })
        .then(r => {
            if (!r.ok) return r.json().then(j => { throw new Error(j.message || 'No se pudo generar la vista previa.'); });
            return r.blob();
        })
        .then(blob => {
            _revokePreview();
            _previewBlobUrl = URL.createObjectURL(blob);
            _previewBlob = blob;
            const frame = document.getElementById('flActaPreviewFrame');
            // #toolbar=0... oculta la barra nativa del visor PDF del navegador (incluido
            // su botón de descarga), igual que la vista previa del acta de movilización.
            // El blob "limpio" (_previewBlobUrl) se conserva para la descarga al Confirmar.
            if (frame) frame.src = _previewBlobUrl + '#toolbar=0&navpanes=0&scrollbar=0&view=FitH';
            document.getElementById('nuevoReporteOverlay').classList.remove('active');   // oculta el form
            document.getElementById('flActaPreviewOverlay').classList.add('active');
        })
        .catch(e => { window.toast(e.message || 'Error al generar la vista previa.', 'error'); })
        .finally(() => { _enviando = false; if (window.hidePreloader) window.hidePreloader(); });
    };

    // "Editar": vuelve al formulario (los datos siguen cargados).
    window.flEditarPreviewActa = function () {
        document.getElementById('flActaPreviewOverlay').classList.remove('active');
        _revokePreview();
        document.getElementById('nuevoReporteOverlay').classList.add('active');
    };

    // "Cerrar" (X): cancela todo (NO guarda) y revierte el estado si venía del desplegable.
    window.flCerrarPreviewActa = function () {
        document.getElementById('flActaPreviewOverlay').classList.remove('active');
        _revokePreview();
        const cancel = _pendingCancel; _pendingCancel = null;
        if (cancel) cancel();
    };

    // "Confirmar": guarda el reporte y descarga el acta que se previsualizó.
    window.flConfirmarPreviewActa = function () {
        // El Blob, no la URL de la vista previa: _revokePreview la suelta enseguida y, si el
        // navegador preguntaba «Guardar como», la descarga se perdía.
        const blob = _previewBlob;
        window.submitNuevoReporte({
            onSuccess: function (falla) {
                if (blob) window.descargarBlob(blob, 'Reporte_Falla_' + ((falla && falla.CODIGO_REPORTE) || '') + '.pdf');   // dom_helpers.js
                document.getElementById('flActaPreviewOverlay').classList.remove('active');
                _revokePreview();
            }
        });
    };

    // Escape cierra el modal de Fallas de ARRIBA, como su X. La vista previa del acta vuelve al
    // formulario (Editar): nada de lo escrito se pierde. Si encima está una confirmación
    // (standardModal), esa la atiende layout_ui.js y este no hace nada.
    if (!window.__escFallas) {
        window.__escFallas = true;
        const CIERRES = [   // de arriba hacia abajo
            ['flActaPreviewOverlay', 'flEditarPreviewActa'],
            ['flCierreOverlay', 'flCerrarCierreModal'],
            ['cierreReporteOverlay', 'closeCierreModal'],
            ['nuevoReporteOverlay', 'closeNuevoReporteModal'],
        ];
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || e.defaultPrevented || _enviando) return;
            const conf = document.getElementById('standardModal');
            if (conf && conf.classList.contains('active')) return;
            // Con una lista desplegada en el formulario (tipo de mantenimiento, resultados de la
            // búsqueda del equipo), Escape solo la recoge: cerrar el formulario lo perdería todo.
            const form = document.getElementById('nuevoReporteOverlay');
            if (form && form.classList.contains('active')) {
                const listas = [document.querySelector('#flMantenimientoDD .dropdown-content'), document.getElementById('fl_search_results')];
                const abierta = listas.find((l) => l && l.style.display === 'block');
                if (abierta) { e.stopPropagation(); e.preventDefault(); abierta.style.display = 'none'; return; }
            }
            for (const [id, fn] of CIERRES) {
                const el = document.getElementById(id);
                if (el && el.classList.contains('active') && typeof window[fn] === 'function') {
                    e.stopPropagation();
                    e.preventDefault();
                    window[fn]();
                    return;
                }
            }
        }, true);
    }
})();
