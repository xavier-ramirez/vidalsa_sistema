/**
 * movilizaciones_index.js
 * Historial de movilizaciones (/admin/movilizaciones): filtros, búsqueda, paginación y filas.
 *
 * Todo sale de la COPIA LOCAL (window.CopiaLocal, dominio 'movilizaciones'): la misma
 * lógica con y sin internet, y sin esperar al servidor en cada filtro. El servidor ya no
 * filtra; el Excel se pide con los ids que dejaron estos filtros.
 * Compatible con SPA (navegacion.js): se inicializa en cada carga de contenido.
 */

// ─── Filtros compartidos ─────────────────────────────────────────────────────
// Filtros ACTUALES de la pantalla, leídos de sus propios controles.
//
// Punto ÚNICO: los usan la tabla (loadMovilizaciones), la URL de la pantalla y la
// exportación a Excel (_exportarHistorial).
window._mvFiltrosActuales = function () {
    // Scopear inputs al contenedor principal para evitar conflictos SPA
    const mvCard = document.querySelector('.movilizaciones-main-card');

    const getHiddenVal = (name, container) => {
        const el = (container || document).querySelector(`input[name="${name}"][data-filter-value]`);
        return el ? el.value.trim() : '';
    };

    const params = new URLSearchParams();

    // Búsqueda de texto libre
    const searchEl = document.getElementById('searchInput');
    if (searchEl && searchEl.value.trim()) {
        params.append('search', searchEl.value.trim());
    }

    // Filtro Frente
    const frenteVal = getHiddenVal('id_frente', mvCard);
    if (frenteVal && frenteVal !== 'all') {
        params.append('id_frente', frenteVal);
    }

    // Filtro Tipo
    const tipoVal = getHiddenVal('id_tipo', mvCard);
    if (tipoVal && tipoVal !== 'all') {
        params.append('id_tipo', tipoVal);
    }

    // Rango de fechas
    const fechaDesde = document.getElementById('filterFechaDesde');
    if (fechaDesde && fechaDesde.value) params.append('fecha_desde', fechaDesde.value);

    const fechaHasta = document.getElementById('filterFechaHasta');
    if (fechaHasta && fechaHasta.value) params.append('fecha_hasta', fechaHasta.value);

    // Dirección del frente
    const direccion = document.getElementById('filterDireccionFrente');
    if (direccion && direccion.value) params.append('direccion_frente', direccion.value);

    return params;
};

// ─── Filtrar la copia local ──────────────────────────────────────────────────
// Las reglas de siempre del historial: MV-123 busca el N° de control, DD-MM-AAAA el código
// de patio, #123 la etiqueta, y cualquier otro texto el serial, la placa o el código del
// equipo, o el serial, la marca o el modelo del auxiliar.
const MV_POR_PAGINA = 16;

function _mvContiene(valor, texto) {
    return valor != null && String(valor).toUpperCase().indexOf(texto) !== -1;
}

function _mvCoincideBusqueda(m, search) {
    const S = search.toUpperCase();
    const e = m.equipo, a = m.aux;
    if (/^MV-?\d+/i.test(search)) {
        // «MV-0» o «MV-000» dejan el número vacío: buscar '' encontraba TODAS las filas con acta.
        // Sin número, solo cuenta lo escrito tal cual.
        const limpio = S.replace(/MV-?/, '').replace(/^0+/, '');
        return _mvContiene(m.codigo, S) || (limpio !== '' && _mvContiene(m.codigo, limpio));
    }
    if (/\d{2}-\d{2}-\d{4}/.test(search)) return !!e && _mvContiene(e.codigo, S);
    if (search.charAt(0) === '#') return !!e && _mvContiene(e.etiqueta, S.slice(1));
    return (!!e && (_mvContiene(e.serial, S) || _mvContiene(e.codigo, S) || _mvContiene(e.placa, S)
            || _mvContiene(e.marca, S) || _mvContiene(e.modelo, S)))
        || (!!a && (_mvContiene(a.serial, S) || _mvContiene(a.marca, S) || _mvContiene(a.modelo, S)));
}

// Lo que viajó anclado a su camión (m.host = la movilización del camión) va DENTRO de la
// tarjeta del camión, no como tarjeta aparte: se le cuelga al camión en «_hijos». Si el
// registro del camión no está en la copia (no visible), sale suelto como siempre.
function _mvAgrupar(filas) {
    const porId = {};
    filas.forEach(function (m) { porId[m.id] = m; });
    const sueltas = [];
    filas.forEach(function (m) { m._hijos = []; });
    filas.forEach(function (m) {
        const camion = m.host ? porId[m.host] : null;
        if (camion && camion !== m) camion._hijos.push(m); else sueltas.push(m);
    });
    return sueltas;
}
window._mvAgrupar = _mvAgrupar;

window._mvFiltrar = function (filas, p) {
    filas = _mvAgrupar(filas);
    const search = p.get('search') || '';
    const frente = p.get('id_frente') ? Number(p.get('id_frente')) : null;
    const direccion = p.get('direccion_frente') || '';
    const tipo = p.get('id_tipo') || '';
    const desde = p.get('fecha_desde') || '';
    const hasta = p.get('fecha_hasta') || '';

    return filas.filter(function (m) {
        if (search && !_mvCoincideBusqueda(m, search)
            && !m._hijos.some(function (x) { return _mvCoincideBusqueda(x, search); })) return false;
        if (frente !== null) {
            const entra = m.idDestino === frente, sale = m.idOrigen === frente;
            if (direccion === 'entrada' ? !entra : direccion === 'salida' ? !sale : !(entra || sale)) return false;
        }
        if (tipo.indexOf('tipo_aux:') === 0) {
            const t = tipo.slice(9);
            if (!(m.aux && m.aux.tipo === t) && !m._hijos.some(function (x) { return x.aux && x.aux.tipo === t; })) return false;
        } else if (tipo) {
            const idTipo = Number(tipo.indexOf('tipo_eq:') === 0 ? tipo.slice(8) : tipo);
            if (!m.equipo || m.equipo.idTipo !== idTipo) return false;
        }
        const dia = (m.fecha || '').slice(0, 10);
        if (desde && dia < desde) return false;
        if (hasta && dia > hasta) return false;
        return true;
    }).sort(function (x, y) {
        return x.fecha === y.fecha ? y.id - x.id : (x.fecha < y.fecha ? 1 : -1);
    });
};

// Descarga el historial FILTRADO en XLSX: un POST con los ids que se están viendo, sacados de
// la copia puesta al día en este momento (exportarDesdeCopia), y los filtros, que solo ponen
// el subtítulo. El Excel lo arma el servidor: sin conexión no se intenta.
window._exportarHistorial = function () {
    if (!navigator.onLine) {
        window.toast('Para exportar a Excel hace falta conexión a internet.', 'error');
        return;
    }
    const params = window._mvFiltrosActuales();
    window.exportarDesdeCopia('movilizaciones', function (vista) {
        const fd = new FormData();
        params.forEach(function (v, k) { fd.append(k, v); });
        const ids = [];
        window._mvFiltrar(vista.filas('movilizaciones'), params).forEach(function (m) {
            ids.push(m.id);
            (m._hijos || []).forEach(function (x) { ids.push(x.id); });
        });
        fd.append('ids', ids.join(','));
        return window.descargarArchivo('/admin/movilizaciones/export', fd, 'Historial_Movilizaciones.xlsx', 'No se pudo generar el Excel.');
    });
};

// ─── Filas ───────────────────────────────────────────────────────────────────
function _mvFoto(fotoId) {
    return fotoId
        ? '<div class="table-image-wrapper"><img src="/storage/google/' + encodeURIComponent(fotoId) + '?sz=w120" alt="Foto"></div>'
        : '<div class="table-image-wrapper placeholder"><span class="material-icons">image_not_supported</span></div>';
}

// «+ Máquina de Soldar (2): 2025070024 · 2025070026»: lo que viajó anclado con el camión.
function _mvConSuCamion(hijos) {
    if (!hijos || !hijos.length) return '';
    const h = window.escapeHtml;
    const grupos = {};
    hijos.forEach(function (x) {
        const t = (x.aux && (x.aux.tipoLabel || x.aux.tipo)) || 'Auxiliar';
        (grupos[t] = grupos[t] || []).push((x.aux && x.aux.serial) || 'S/S');
    });
    return Object.keys(grupos).map(function (t) {
        return '<div class="mv-con-camion" style="color: #3730a3; font-size: 12.5px; margin-top: 3px;">'
            + '<strong>+ ' + h(t) + (grupos[t].length > 1 ? ' (' + grupos[t].length + ')' : '') + ':</strong> ' + h(grupos[t].join(' · ')) + '</div>';
    }).join('');
}

function _mvFila(m, superAdmin) {
    const h = window.escapeHtml;
    const e = m.equipo, a = m.aux;
    const fecha = m.fecha ? new Date(m.fecha.replace(' ', 'T')) : null;
    const dd = function (n) { return String(n).padStart(2, '0'); };
    const dia = fecha ? dd(fecha.getDate()) + '/' + dd(fecha.getMonth() + 1) + '/' + fecha.getFullYear() : '--';
    const hora = fecha ? dd(fecha.getHours() % 12 || 12) + ':' + dd(fecha.getMinutes()) + ' ' + (fecha.getHours() < 12 ? 'AM' : 'PM') : '';
    // Tipo y, justo debajo, marca y modelo (sin ninguno de los dos, ese renglón no va); luego
    // las líneas propias de equipo o auxiliar.
    const datos = function (tipo, marca, modelo, lineas) {
        const marcaModelo = [marca, modelo].filter(Boolean).join(' ');
        return '<div style="display: flex; flex-direction: column; flex: 1; min-width: 0; word-break: break-word; overflow-wrap: break-word;">'
            + '<span style="font-size: 13px; color: #718096; font-weight: 700; text-transform: uppercase;">' + h(tipo) + '</span>'
            + (marcaModelo ? '<div style="color: #475569; font-size: 12.5px; text-transform: uppercase;">' + h(marcaModelo) + '</div>' : '')
            + lineas + '</div>';
    };

    const equipo = a
        ? _mvFoto(a.fotoId) + datos(a.tipoLabel || 'AUXILIAR', a.marca, a.modelo,
            '<div style="color: #4a5568; font-size: 13px;"><strong>S:</strong> ' + h(a.serial || '—') + '</div>')
        : _mvFoto(e && e.fotoId) + datos((e && e.tipo) || 'N/A', e && e.marca, e && e.modelo,
            '<div style="color: #4a5568; font-size: 13px;"><strong>S:</strong> ' + h((e && e.serial) || 'S/S') + '</div>'
            + '<div style="color: var(--maquinaria-blue); font-size: 13px;"><strong>P:</strong> ' + h((e && e.placa) || 'S/P') + '</div>'
            + _mvConSuCamion(m._hijos));

    const tramo = function (etiqueta, color, nombre, peso, colorNombre) {
        return '<div class="mv-trayecto-item" style="display: flex; flex-direction: column; align-items: center; max-width: 160px; text-align: center;">'
            + '<span class="mv-trayecto-label" style="font-size: 11px; color: ' + color + '; font-weight: 800; text-transform: uppercase;">' + etiqueta + '</span>'
            + '<span class="mv-frente-nombre" style="font-weight: ' + peso + '; color: ' + colorNombre + '; font-size: 13px; line-height: 1.2;">' + h(nombre) + '</span></div>';
    };

    // Sin N° de control no hay acta (p. ej. una actualización de ubicación): ni icono ni hueco.
    const acta = m.mv
        ? '<a href="/admin/movilizaciones/' + m.id + '/acta-traslado" class="mv-acta" data-titulo="Acta de Traslado ' + h(m.mv) + '"'
          + ' data-no-spa="true" target="_blank" rel="noopener" title="Ver Acta de Traslado (PDF)"'
          + ' style="font-weight: 800; color: #0067b1; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;">'
          + '<i class="material-icons" style="font-size: 16px;">picture_as_pdf</i>' + h(m.mv) + '</a>'
        : '';
    // Deshacer: devuelve el equipo a su frente de ORIGEN y borra el registro. Solo super.admin.
    const deshacer = superAdmin
        ? '<button type="button" onclick="window.movDeshacer(' + m.id + ')" title="' + (m._hijos && m._hijos.length
              ? 'Deshacer: devolver el equipo y lo que viajó con él a su frente de origen'
              : 'Deshacer: devolver el equipo a su frente de origen') + '"'
          + ' aria-label="Deshacer movilización" class="mv-undo-btn"><i class="material-icons">undo</i><span class="mv-undo-text">Deshacer</span></button>'
        : '';
    const estado = (m.tipoMov === 'RECEPCION_DIRECTA' || m.tipoMov === 'ACT.')
        ? '<span style="color: #3730a3;">ACTUALIZACIÓN DE UBICACIÓN</span>'
        : '<i class="material-icons" style="font-size: 16px; color: #1e40af;">swap_horiz</i><span style="color: #1e40af;">MOVILIZACIÓN</span>';

    return '<tr class="mv-row-card mv-selectable-row" data-mv-id="' + m.id + '">'
        + '<td class="mv-td-equipo"><div style="display: flex; align-items: center; justify-content: flex-start; gap: 10px;">' + equipo + '</div></td>'
        + '<td class="mv-td-trayecto"><div class="mv-trayecto-container" style="display: flex; align-items: center; justify-content: center; gap: 12px; word-break: break-word; overflow-wrap: break-word;">'
        +   tramo('Origen', '#64748b', m.origen || 'Sin Origen', 600, '#4a5568')
        +   '<i class="material-icons mv-trayecto-arrow" style="font-size: 18px; color: #cbd5e0; flex-shrink: 0;">east</i>'
        +   tramo('Destino', '#0067b1', m.destino || 'Sin Destino', 700, 'var(--maquinaria-dark-blue)')
        + '</div></td>'
        + '<td class="mv-td-fechas"><div style="display: flex; flex-direction: column; align-items: center; line-height: 1.2; justify-content: center; height: 100%; gap: 4px;">'
        +   '<div class="mv-meta" style="display: flex; align-items: center; gap: 4px; background: #f1f5f9; padding: 4px 8px; border-radius: 6px; border: 1px solid #e2e8f0;">'
        +     '<i class="material-icons" style="font-size: 16px; color: #64748b;">event</i><span style="font-size: 13px; color: #334155; font-weight: 700;">' + dia + '</span></div>'
        +   (hora ? '<div class="mv-meta" style="font-size: 11px; color: #94a3b8; font-weight: 600; display: flex; align-items: center; gap: 3px;"><i class="material-icons" style="font-size: 12px;">schedule</i>' + hora + '</div>' : '')
        + '</div></td>'
        + '<td class="mv-col-op"><div style="display: flex; flex-direction: column; align-items: center; line-height: 1.2; gap: 2px;">'
        +   acta
        +   '<div class="mv-meta" style="display: flex; align-items: center; gap: 4px; color: #64748b; font-size: 13px; font-weight: 600;"><i class="material-icons" style="font-size: 15px;">person</i>' + h(m.usuario || '') + '</div>'
        +   deshacer
        + '</div></td>'
        + '<td class="mv-td-estado"><div style="display: flex; align-items: center; justify-content: center; gap: 5px; font-size: 11px; font-weight: 800;">' + estado + '</div></td>'
        + '</tr>';
}

function _mvMensaje(texto) {
    return '<tr><td colspan="5" style="padding: 60px 20px; border: none; background: transparent;">'
        + '<div style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px; color: #94a3b8; border: 1px dashed #cbd5e0; border-radius: 12px; padding: 60px 20px;">'
        + '<i class="material-icons" style="font-size: 48px; opacity: 0.3;">local_shipping</i>'
        + '<p style="font-weight: 600; font-size: 14px; margin: 0;">' + texto + '</p></div></td></tr>';
}

// ─── Pintar ──────────────────────────────────────────────────────────────────
window._mvPagina = 1;

window.loadMovilizaciones = function (pagina) {
    const tableBody = document.getElementById('movilizacionesTableBody');
    if (!tableBody) return; // No estamos en la sección de movilizaciones

    const vista = window._mvVista;
    const params = window._mvFiltrosActuales();
    window._mvAvanzadoUI();
    const pag = document.getElementById('movilizacionesPagination');
    const totalEl = document.getElementById('totalTransitoCount');

    if (!vista || !vista.estado.listo) {
        tableBody.innerHTML = _mvMensaje(vista && !vista.estado.conectado
            ? 'Sin conexión: este equipo todavía no tiene el historial guardado.'
            : 'Cargando historial…');
        if (pag) pag.innerHTML = '';
        if (totalEl) totalEl.innerText = '—';
        return;
    }

    const filas = window._mvFiltrar(vista.filas('movilizaciones'), params);
    const ultima = Math.max(1, Math.ceil(filas.length / MV_POR_PAGINA));
    window._mvPagina = Math.min(Math.max(1, Number(pagina) || 1), ultima);
    const desde = (window._mvPagina - 1) * MV_POR_PAGINA;
    const superAdmin = tableBody.dataset.superAdmin === '1';

    // Solo cambian las filas distintas (window.repintarFilas): no se rehace la página entera.
    window.repintarFilas(tableBody, filas.length
        ? filas.slice(desde, desde + MV_POR_PAGINA).map(function (m) { return _mvFila(m, superAdmin); }).join('')
        : _mvMensaje('No se encontraron movilizaciones registradas.'));
    if (pag) pag.innerHTML = window.paginadorHtml(window._mvPagina, ultima);
    if (totalEl) totalEl.innerText = filas.length;

    // La URL refleja los filtros y la página (F5 o compartir el enlace vuelven aquí).
    if (window._mvPagina > 1) params.set('page', window._mvPagina);
    if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '/admin/movilizaciones' + (params.toString() ? '?' + params.toString() : ''));
    }
    window.reapplyStylesMv();
};

// ─── Paginación y acta (delegación de eventos, una sola vez) ─────────────────
// stopImmediatePropagation() es CRÍTICO: evita que navegacion.js (SPA) también
// capture el click y haga una navegación completa.
if (!window._mvPaginationRegistered) {
    window._mvPaginationRegistered = true;
    document.addEventListener('click', function (e) {
        const link = e.target.closest('#movilizacionesPagination a.page-link');
        if (link) {
            e.preventDefault();
            e.stopImmediatePropagation(); // Impide que el SPA capture este click
            window.loadMovilizaciones(link.dataset.page);
            return;
        }
        // El acta se abre en el visor de PDF global; el controlador la responde inline.
        const acta = e.target.closest('#movilizacionesTableBody a.mv-acta');
        if (acta && typeof window.openPdfPreview === 'function') {
            e.preventDefault();
            e.stopImmediatePropagation();
            window.openPdfPreview(acta.href, 'acta_traslado', acta.dataset.titulo, 0, '', true, 'movilizaciones');
        }
    });
}

// La copia se puso al día: se repinta la página en la que se está.
if (!window._mvCopiaRegistered) {
    window._mvCopiaRegistered = true;
    window.addEventListener('copia-local', function (e) {
        if (e.detail.dominio !== 'movilizaciones' || !document.getElementById('movilizacionesTableBody')) return;
        if (e.detail.cambio) window.loadMovilizaciones(window._mvPagina);
    });
}

// ─── Dropdowns: Frente y Tipo (delegación de eventos, una sola vez) ──────────
// selectOption() en uicomponents.js dispara 'dropdown-selection' al cambiar valor.
if (!window._mvDropdownSelectionRegistered) {
    window._mvDropdownSelectionRegistered = true;
    window.addEventListener('dropdown-selection', function (e) {
        if (!document.getElementById('movilizacionesTableBody')) return;
        if (e.detail.dropdownId === 'frenteFilterSelect' || e.detail.dropdownId === 'tipoFilterSelect') {
            window.loadMovilizaciones();
        }
    });
}

// ─── Inicialización (carga directa o via SPA) ────────────────────────────────
function _mvInit() {
    const tbody = document.getElementById('movilizacionesTableBody');
    if (!tbody) return;

    // Sincronizar estado del panel de filtros avanzados con el DOM
    const panel = document.getElementById('advancedFilterPanel');
    if (panel) window.advancedFilterOpen = panel.style.display === 'block';

    const pagina = new URLSearchParams(window.location.search).get('page');
    // Tras movilizar, se espera a que la copia traiga ese movimiento (alDia), como en Equipos y
    // Almacén: si no, salía la lista de antes y un instante después aparecía el nuevo. Mientras
    // tanto, "Cargando…" (la primera vez) o la tabla vacía.
    if (!window._mvVista) window.loadMovilizaciones(pagina);
    window.CopiaLocal.usar('movilizaciones', tbody)
        .then(function (vista) { return window.CopiaLocal.alDia('movilizaciones').then(function () { return vista; }); })
        .then(function (vista) {
            window._mvVista = vista;
            if (document.getElementById('movilizacionesTableBody') === tbody) window.loadMovilizaciones(pagina);
        });
}

// Carga directa (F5 o URL directa)
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', _mvInit);
} else {
    _mvInit();
}

// Navegación interna vía SPA
window.addEventListener('spa:contentLoaded', _mvInit);


// ═══════════════════════════════════════════════════════════════════════════════
// FILTROS AVANZADOS (Fechas y Dirección)
// ═══════════════════════════════════════════════════════════════════════════════

window.advancedFilterOpen = false;

// Estado del botón «Filtros avanzados»: azul con el panel abierto o con algún filtro suyo
// (fechas, dirección) puesto. UN solo sitio: antes lo pintaban el toggle, el clic fuera y
// setDireccionFilter cada uno con su regla, y al cerrar el panel (o tocar «Todas») quedaba
// blanco con las fechas todavía filtrando; cambiar una fecha ni lo tocaba.
window._mvAvanzadoUI = function () {
    const btn = document.getElementById('btnAdvancedFilter');
    if (!btn) return;
    const f = window._mvFiltrosActuales();
    const activo = window.advancedFilterOpen || f.has('fecha_desde') || f.has('fecha_hasta') || f.has('direccion_frente');
    btn.style.background = activo ? '#e1effa' : 'white';
    btn.style.borderColor = activo ? '#0067b1' : '#cbd5e0';
    btn.style.color = activo ? '#0067b1' : '#64748b';
};

window.toggleAdvancedFilter = function (e) {
    if (e) e.stopPropagation();
    const panel = document.getElementById('advancedFilterPanel');
    const btn = document.getElementById('btnAdvancedFilter');
    const accionesMenu = document.getElementById('splitDropdownMenuMov');
    if (!panel) return;

    if (accionesMenu && accionesMenu.style.display === 'block') {
        accionesMenu.style.display = 'none';
    }

    window.advancedFilterOpen = !window.advancedFilterOpen;
    panel.style.display = window.advancedFilterOpen ? 'block' : 'none';
    window._mvAvanzadoUI();
};

window.toggleAccionesMov = function (e) {
    if (e) e.stopPropagation();
    const menu = document.getElementById('splitDropdownMenuMov');
    if (!menu) return;

    if (window.advancedFilterOpen) {
        window.toggleAdvancedFilter();
    }

    menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
};

// Cerrar panel al hacer click fuera
if (!window._mvPanelClickListenerRegistered) {
    window._mvPanelClickListenerRegistered = true;
    document.addEventListener('click', function (e) {
        const panel = document.getElementById('advancedFilterPanel');
        const btn = document.getElementById('btnAdvancedFilter');
        if (panel && window.advancedFilterOpen) {
            if (!panel.contains(e.target) && btn && !btn.contains(e.target)) {
                panel.style.display = 'none';
                window.advancedFilterOpen = false;
                window._mvAvanzadoUI();
            }
        }

        const accionesMenu = document.getElementById('splitDropdownMenuMov');
        const btnAcciones = document.getElementById('btnAccionesMov');
        if (accionesMenu && accionesMenu.style.display === 'block') {
            if (!accionesMenu.contains(e.target) && btnAcciones && !btnAcciones.contains(e.target)) {
                accionesMenu.style.display = 'none';
            }
        }
    });
}

window.clearDateFilters = function () {
    const desde = document.getElementById('filterFechaDesde');
    const hasta = document.getElementById('filterFechaHasta');
    if (desde) desde.value = '';
    if (hasta) hasta.value = '';
    window.setDireccionFilter('', false);
    window.loadMovilizaciones();
};

window.setDireccionFilter = function (value, reload = true) {
    const input = document.getElementById('filterDireccionFrente');
    if (input) input.value = value;

    const styles = {
        filterDireccionTodas: { active: !value, border: '#0067b1', bg: '#e1effa', color: '#0067b1' },
        filterDireccionEntrada: { active: value === 'entrada', border: '#16a34a', bg: '#dcfce7', color: '#16a34a' },
        filterDireccionSalida: { active: value === 'salida', border: '#dc2626', bg: '#fee2e2', color: '#dc2626' }
    };

    Object.entries(styles).forEach(([id, s]) => {
        const btn = document.getElementById(id);
        if (!btn) return;
        btn.style.border = `1px solid ${s.active ? s.border : '#e2e8f0'}`;
        btn.style.background = s.active ? s.bg : 'white';
        btn.style.color = s.active ? s.color : '#64748b';
    });

    if (reload) window.loadMovilizaciones();
    else window._mvAvanzadoUI();
};


// ═══════════════════════════════════════════════════════════════════════════════
// SELECCIÓN Y ELIMINACIÓN (SPA COMPATIBLE)
// ═══════════════════════════════════════════════════════════════════════════════

// Set global de IDs seleccionados — persiste entre cambios de página
if (!window._mvSelectedIds) {
    window._mvSelectedIds = new Set();
}

// (El cierre del dropdown de Acciones al clic fuera ya lo maneja el listener con
//  guard _mvPanelClickListenerRegistered de arriba — no se duplica aquí.)

// ── Aplica/quita el estilo de selección en una fila ──
window.applyRowStyleMv = function (tr, selected) {
    if (selected) {
        tr.classList.add('selected-row-maquinaria');
    } else {
        tr.classList.remove('selected-row-maquinaria');
    }
}

// ── Actualiza el chip contador ──
window.updateChipMv = function () {
    const chip = document.getElementById('mv-selection-chip');
    const count = document.getElementById('mv-selection-count');
    if (!chip || !count) return;

    const n = window._mvSelectedIds.size;
    count.textContent = n;
    if (n > 0) {
        chip.classList.add('active');
    } else {
        chip.classList.remove('active');
    }
}

// ── Re-aplica estilos a todas las filas visibles tras pintar la tabla ──
window.reapplyStylesMv = function () {
    // En móvil, selección ⟺ despliegue: una tarjeta seleccionada debe reabrir su
    // detalle tras repintar el tbody (paginación), no quedar azul y colapsada.
    const esMovil = window.innerWidth <= 1024;
    document.querySelectorAll('.mv-selectable-row').forEach(tr => {
        const id = tr.dataset.mvId;
        const sel = window._mvSelectedIds.has(id);
        window.applyRowStyleMv(tr, sel);
        if (esMovil) tr.classList.toggle('mv-expanded', sel);
    });
    window.updateChipMv();
}

// ── Delegación global de clicks (registrada UNA sola vez por sesión) ──
if (!window._mvRowClickRegistered) {
    window._mvRowClickRegistered = true;

    document.addEventListener('click', function (e) {
        // Ignorar cualquier botón, enlace o dropdown (no deben togglear nada).
        if (e.target.closest('.custom-dropdown') || e.target.closest('button') || e.target.closest('a')) return;

        const tr = e.target.closest('.mv-selectable-row');
        if (!tr) return;

        // ── Móvil (tarjeta): el tap SELECCIONA la tarjeta (azul, IGUAL que los
        // demás módulos: equipos, historial, etc.) y a la vez DESPLIEGA su detalle
        // (fecha/hora + PDF + usuario + deshacer). Selección y despliegue van
        // atados: seleccionada ⟺ desplegada, así el azul de selección es también
        // la señal de "abierta". Es multi-selección (para borrado en lote de
        // super.admin), por eso NO se cierran las demás. El layout de tarjeta se
        // activa a <=1024px (ver estilos_globales.css).
        if (window.innerWidth <= 1024) {
            const mRowId = tr.dataset.mvId;
            if (!mRowId) return;
            if (window._mvSelectedIds.has(mRowId)) {
                window._mvSelectedIds.delete(mRowId);
                window.applyRowStyleMv(tr, false);
                tr.classList.remove('mv-expanded');
            } else {
                window._mvSelectedIds.add(mRowId);
                window.applyRowStyleMv(tr, true);
                tr.classList.add('mv-expanded');
            }
            window.updateChipMv();
            return;
        }

        // ── Desktop (tabla): el click SELECCIONA la fila (para eliminar en lote) ──
        // Eliminar es solo de super.admin: a los demás (el historial ya lo abre cualquiera)
        // la selección no les sirve de nada y solo sacaba la barra flotante con «Limpiar».
        const tbody = document.getElementById('movilizacionesTableBody');
        if (!tbody || tbody.dataset.superAdmin !== '1') return;
        const rowId = tr.dataset.mvId;
        if (!rowId) return;

        if (window._mvSelectedIds.has(rowId)) {
            window._mvSelectedIds.delete(rowId);
            window.applyRowStyleMv(tr, false);
        } else {
            window._mvSelectedIds.add(rowId);
            window.applyRowStyleMv(tr, true);
        }
        window.updateChipMv();
    });
}

// ── Limpiar selección ──
window.mvClearSelection = function () {
    window._mvSelectedIds.clear();
    document.querySelectorAll('.selected-row-maquinaria').forEach(tr => tr.classList.remove('selected-row-maquinaria'));
    // Selección ⟺ despliegue en móvil: al limpiar la selección, colapsar el detalle.
    document.querySelectorAll('#movilizacionesTable tr.mv-row-card.mv-expanded').forEach(tr => tr.classList.remove('mv-expanded'));
    window.updateChipMv();
};

// ── Aplicar al cargar la página en SPA
window.addEventListener('spa:contentLoaded', function () {
    if (window._mvSelectedIds) {
        window._mvSelectedIds.clear();
    }
    window.reapplyStylesMv();
});
