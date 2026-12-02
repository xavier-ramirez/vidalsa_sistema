// usuarios_index.js - Usuarios Module Logic with Filters
// Version: 4.0 - Equipos-Style Filter Architecture

// X del buscador: vacía el texto y recarga la tabla. Frente y Rol se limpian con su propia X
// (clearDropdownFilter + loadUsuarios en la vista).
window.clearUsuariosFilter = function () {
    const input = document.getElementById('searchInput');
    if (input) input.value = '';
    const clearBtn = document.getElementById('btn_clear_search');
    if (clearBtn) clearBtn.style.display = 'none';
    // Cerrar la lista de sugerencias si quedó abierta con resultados previos.
    hideSearchSuggest();
    window.loadUsuarios();
};

// Filtra la tabla por un usuario concreto (clic en el panel "Usuarios Activos").
// Reutiliza el buscador: mete el CORREO (único) como término; un correo completo el
// servidor lo busca EXACTO (UserController::index), así sale solo esa fila. No añade una
// vía de filtrado nueva: es el mismo camino que escribir en el buscador.
window.filtrarUsuarioActivo = function (correo) {
    const input = document.getElementById('searchInput');
    if (!input) return;
    input.value = correo || '';
    const clearBtn = document.getElementById('btn_clear_search');
    if (clearBtn) clearBtn.style.display = correo ? 'block' : 'none';
    if (typeof hideSearchSuggest === 'function') hideSearchSuggest();
    window.usrCerrarPanel();   // teléfono: el panel de activos estaba abierto como ventana
    window.loadUsuarios();
    // Llevar la vista a la tabla (en pantallas medianas el panel queda debajo de ella).
    const table = document.getElementById('usuariosTableBody');
    if (table && table.scrollIntoView) table.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
};

// Cuerpo JSON de una respuesta, o {} si el servidor mandó una página de error (419, 500):
// así el aviso dice algo entendible en vez de «Unexpected token '<'».
function usrLeerJson(r) {
    return r.json().catch(function () { return {}; });
}

// Turno de la última carga pedida: si el usuario cambia de filtro antes de que llegue la
// respuesta anterior, esa respuesta vieja no pinta la tabla ni cambia la URL.
var usrTurnoCarga = 0;

// Main load function - Equipos-style architecture
window.loadUsuarios = function (url = null) {
    const tableBody = document.getElementById('usuariosTableBody');
    if (!tableBody) return;

    let baseUrl = url || window.location.pathname;
    const searchInput = document.getElementById('searchInput');
    const frenteInput = document.querySelector('input[name="id_frente"]');
    const rolInput = document.querySelector('input[name="id_rol"]');
    const nivelInput = document.querySelector('input[name="nivel"]');

    // Unified Filter Object (Single Source of Truth)
    const filters = {
        search: searchInput?.value,
        id_frente: frenteInput?.value,
        id_rol: rolInput?.value,
        nivel: nivelInput?.value
    };

    const params = new URLSearchParams();

    // Solo valores reales: vacío o 'all' («TODOS LOS FRENTES/ROLES») = sin filtro, y así
    // tampoco queda ?id_frente=all en la URL (que pintaba el filtro como activo al volver).
    Object.entries(filters).forEach(([key, value]) => {
        if (value && typeof value === 'string' && value.trim() !== '' && value !== 'all') {
            params.append(key, value.trim());
        }
    });

    // Handle pagination URL
    if (url && url.includes('page=')) {
        try {
            const urlObj = new URL(url, window.location.origin);
            const page = urlObj.searchParams.get('page');
            if (page) params.append('page', page);
            baseUrl = urlObj.pathname;
        } catch (e) {
            console.error('URL parsing error:', e);
        }
    }

    // Sin filtros = mostrar TODOS los usuarios (el backend pagina sin exigir filtro).
    // Antes aquí se cortaba y se pintaba "SELECCIONE UN FILTRO", dejando la tabla en blanco
    // al borrar el buscador — inconsistente con la carga inicial (que SÍ muestra todos).
    // Ahora la tabla siempre se llena: buscador vacío → todos; con texto → filtrado.
    const query = params.toString();
    const finalUrl = query ? baseUrl + '?' + query : baseUrl;
    tableBody.style.opacity = '0.5';
    if (window.showPreloader) window.showPreloader();
    const turno = ++usrTurnoCarga;

    window.apiFetch(finalUrl, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(response => {
            if (!response.ok) throw new Error('Network response was not ok');
            return response.json();
        })
        .then(data => {
            if (turno !== usrTurnoCarga) {
                if (window.hidePreloader) window.hidePreloader();
                return;
            }
            tableBody.innerHTML = data.html;
            tableBody.style.opacity = '1';

            const paginationContainer = document.getElementById('usuariosPagination');
            if (paginationContainer && data.pagination !== undefined) {
                paginationContainer.innerHTML = data.pagination;
            }

            if (data.count !== undefined) {
                const badgeText = document.getElementById('user-count-text');
                if (badgeText) {
                    badgeText.innerText = data.count;
                } else {
                    const badge = document.getElementById('user-count-badge');
                    if (badge) badge.innerText = data.count;
                }
            }

            window.history.pushState(null, '', finalUrl);
            if (window.hidePreloader) window.hidePreloader();
        })
        .catch(error => {
            console.error('Error loading usuarios:', error);
            if (turno === usrTurnoCarga) tableBody.style.opacity = '1';
            if (window.hidePreloader) window.hidePreloader();
        });
};

// Eliminar un usuario (papelera de la fila). Por AJAX: la tabla se recarga en la MISMA URL
// (filtros y página) en vez de recargar la página entera y volver al listado sin filtros.
// Si era el último de la página, el servidor devuelve la última página que exista.
window.usrEliminar = function (id, nombre) {
    window.showModal({
        type: 'danger',
        title: '¿Eliminar usuario?',
        message: '¿Estás seguro de que deseas eliminar a "<strong>' + window.escapeHtml(nombre) + '</strong>"?<br>Esta acción no se puede deshacer.',
        confirmText: 'Eliminar',
        cancelText: 'Cancelar',
        onConfirm: function () {
            if (window.showPreloader) window.showPreloader();
            window.apiFetch('/admin/usuarios/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (r) { return usrLeerJson(r).then(function (body) { return { ok: r.ok, body: body }; }); })
                .then(function (res) {
                    if (window.hidePreloader) window.hidePreloader();
                    if (!res.ok || !res.body.success) throw new Error(res.body.message || 'No se pudo eliminar el usuario.');
                    window.showToast(res.body.message || 'Usuario eliminado correctamente.', 'success');
                    // Los filtros los lee loadUsuarios de los campos; aquí solo se le pasa la página.
                    const pagina = new URLSearchParams(window.location.search).get('page');
                    window.loadUsuarios(pagina ? window.location.pathname + '?page=' + pagina : null);
                })
                .catch(function (e) {
                    if (window.hidePreloader) window.hidePreloader();
                    window.showToast(e.message || 'No se pudo eliminar el usuario.', 'error');
                });
        }
    });
};

// Listeners de documento UNA sola vez: tras un despliegue la SPA vuelve a ejecutar este
// archivo (cambia su ?v=) en una pestaña abierta, y sin la guarda cada clic de paginación
// pedía la tabla dos veces y la burbuja del móvil se abría y cerraba sola.
if (!window.__usuariosListenersBound) {
    window.__usuariosListenersBound = true;

    // Pagination click handler. En fase de CAPTURA: este archivo se carga con su vista, asi que
    // al entrar por la SPA se registra DESPUES del clic de navegacion.js; en captura corre antes y
    // su preventDefault le dice a la navegacion que el clic ya esta atendido.
    document.addEventListener('click', function (e) {
        const link = e.target.closest('#usuariosPagination a');
        if (link) {
            e.preventDefault();
            window.loadUsuarios(link.getAttribute('href'));
        }
    }, true);

    // Móvil: tocar una tarjeta de usuario muestra su detalle (fecha de creación + frentes) en
    // una burbuja flotante por encima (en escritorio sale al pasar el mouse). Solo en el layout
    // de tarjeta (≤768px). Una sola burbuja abierta a la vez; se cierra al tocar fuera o en un
    // botón de acción. Listener único a nivel documento (SPA-safe: sobrevive al re-render).
    document.addEventListener('click', function (e) {
        if (!window.matchMedia || !window.matchMedia('(max-width: 768px)').matches) return;
        const body = document.getElementById('usuariosTableBody');
        if (!body) return;
        const fila = e.target.closest('.table-usuarios-mobile tbody tr');
        const enAccion = e.target.closest('a, button, .btn-action-maquinaria');
        const abiertas = body.querySelectorAll('tr.tip-abierto');
        // Tocar fuera de una tarjeta (o en un botón de acción) → cerrar lo que hubiera abierto.
        if (!fila || !body.contains(fila) || enAccion) {
            abiertas.forEach(function (t) { t.classList.remove('tip-abierto'); });
            return;
        }
        const yaAbierta = fila.classList.contains('tip-abierto');
        abiertas.forEach(function (t) { t.classList.remove('tip-abierto'); }); // solo una a la vez
        if (!yaAbierta) fila.classList.add('tip-abierto');
    });
}

// ── Autocompletado del buscador (nombre / correo) ───────────────────────────
// La lista completa de usuarios (nombre + correo) viene embebida como JSON en el
// DOM (#usuariosSugerenciasData). Filtramos en el cliente al escribir y mostramos
// las coincidencias en #searchSuggest. Al elegir una, se rellena el input y se
// dispara loadUsuarios() de inmediato.
function usuariosNorm(s) {
    return s ? String(s).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase() : '';
}

// Delegado al helper central (dom_helpers.js).
function escHtmlUsuarios(s) { return window.escapeHtml(s); }

// Cache: parseamos el JSON y PRE-NORMALIZAMOS nombre+correo UNA sola vez. Antes se
// re-parseaba y re-normalizaba la lista COMPLETA de usuarios en CADA tecla → esa era
// la lentitud. Se reconstruye solo si el nodo de datos cambia (recarga que lo reemplace).
var _usuariosSugCache = null;
var _usuariosSugNode = null;
function getUsuariosSugerencias() {
    const node = document.getElementById('usuariosSugerenciasData');
    if (!node) return [];
    if (_usuariosSugCache && _usuariosSugNode === node) return _usuariosSugCache;
    try {
        const list = JSON.parse(node.dataset.list || '[]');
        const arr = Array.isArray(list) ? list : [];
        // _n = nombre+correo ya normalizados → el filtro por tecla es solo un indexOf
        // (sin volver a llamar normalize() por cada usuario en cada pulsación).
        _usuariosSugCache = arr.map(function (u) {
            return { nombre: u.nombre, correo: u.correo, _n: usuariosNorm(u.nombre) + ' ' + usuariosNorm(u.correo) };
        });
        _usuariosSugNode = node;
        return _usuariosSugCache;
    } catch (e) {
        return [];
    }
}

function hideSearchSuggest() {
    const box = document.getElementById('searchSuggest');
    if (box) { box.style.display = 'none'; box.innerHTML = ''; }
}

function renderSearchSuggest(term, browseIfEmpty) {
    const box = document.getElementById('searchSuggest');
    if (!box) return;
    const t = usuariosNorm((term || '').trim());
    const all = getUsuariosSugerencias();
    let matches;
    if (t.length < 1) {
        // Vacío: si se pidió "browse" (al enfocar/click en el filtro), mostramos los primeros
        // usuarios para poder elegir SIN escribir; si no (p.ej. al borrar), ocultamos la lista.
        if (!browseIfEmpty) { hideSearchSuggest(); return; }
        matches = all.slice(0, 8);
    } else {
        // Desde la PRIMERA letra: filtra nombre+correo (ya normalizados → indexOf por tecla).
        matches = all.filter(function (u) { return u._n.indexOf(t) > -1; }).slice(0, 8);
    }

    if (!matches.length) {
        box.innerHTML = '<div style="padding:10px 15px; font-size:13px; color:#94a3b8;">Sin coincidencias</div>';
        box.style.display = 'block';
        window.ajustarListaAbajo(box);
        return;
    }

    box.innerHTML = matches.map(function (u) {
        return '<div class="usuarios-suggest-item" data-value="' + escHtmlUsuarios(u.nombre) + '" ' +
            'style="padding:9px 14px; border-radius:8px; cursor:pointer; display:flex; flex-direction:column; gap:2px;" ' +
            'onmouseover="this.style.background=\'#f0f4f8\'" onmouseout="this.style.background=\'transparent\'">' +
            '<span style="font-size:14px; font-weight:600; color:#1e3a5f;">' + escHtmlUsuarios(u.nombre) + '</span>' +
            '<span style="font-size:12px; color:#64748b;">' + escHtmlUsuarios(u.correo) + '</span>' +
            '</div>';
    }).join('');
    box.style.display = 'block';
    window.ajustarListaAbajo(box);   // uicomponents.js: hacia abajo y entera, también con el teclado
}

// ── Menú Acciones (Nuevo usuario / Limpiar roles inactivos) ──────────────────
window.usrCerrarAcciones = function () {
    const m = document.getElementById('usrAccionesMenu');
    if (m) m.style.display = 'none';
};
window.usrToggleAcciones = function () {
    const m = document.getElementById('usrAccionesMenu');
    if (!m) return;
    m.style.display = (m.style.display === 'none' || !m.style.display) ? 'block' : 'none';
};

// ── Teléfono: las tarjetas del panel lateral (bloqueos, usuarios activos) como ventana ──
// Ahí el panel no se ve; se abren desde Acciones. La MISMA tarjeta flota (CSS .abierto en
// lista.blade.php), así desbloquear, filtrar y tocar un activo siguen funcionando igual.
window.usrAbrirPanel = function (id) {
    const panel = document.getElementById(id);
    const fondo = document.getElementById('usrPanelFondo');
    if (!panel || !fondo) return;
    // Desbloquear el último equipo oculta la tarjeta (historial_documentos_index.js).
    if (panel.style.display === 'none') { window.toast('Nada bloqueado.', 'info'); return; }
    window.usrCerrarPanel();
    panel.classList.add('abierto');
    fondo.classList.add('abierto');
};
window.usrCerrarPanel = function () {
    document.querySelectorAll('.usr-panel.abierto, #usrPanelFondo.abierto').forEach((el) => el.classList.remove('abierto'));
};
// Se desbloqueó el último equipo (unlockIp, historial_documentos_index.js): la opción de
// Acciones pasa al ícono verde que tendría al cargar la página sin bloqueos.
window.usrSinBloqueos = function () {
    window.usrCerrarPanel();
    const fondo = document.getElementById('usrBloqueosIconoFondo');
    const icono = document.getElementById('usrBloqueosIcono');
    if (fondo) fondo.style.background = '#dcfce7';
    if (icono) { icono.style.color = '#16a34a'; icono.textContent = 'verified_user'; }
};

// ── Limpiar roles inactivos (roles sin ningún usuario) ───────────────────────
// Los desplegables de la pantalla solo listan roles CON usuarios, así que borrar los
// huérfanos no cambia nada de lo que se ve: no hace falta recargar.
window.checkUnusedRoles = function () {
    const modal = document.getElementById('modalLimpiarRoles');
    const body = document.getElementById('modalLimpiarRolesBody');
    if (!modal || !body) return;
    modal.style.display = 'flex';
    body.innerHTML = '<div style="padding: 24px; text-align: center; color: #94a3b8;"><i class="material-icons" style="animation: spin 1s linear infinite; font-size: 22px;">sync</i></div>';

    window.apiFetch('/admin/usuarios/roles/unused')
        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
        .then(function (roles) {
            if (!roles.length) {
                body.innerHTML =
                    '<div style="padding: 40px 20px; text-align: center;">' +
                    '<i class="material-icons" style="font-size: 48px; color: #10b981; margin-bottom: 10px;">check_circle_outline</i>' +
                    '<p style="color: #059669; font-size: 16px; font-weight: bold; margin: 0;">¡Sistema Limpio!</p>' +
                    '<p style="color: #475569; font-size: 13px; margin-top: 5px;">Todos los roles tienen usuarios asignados.</p></div>';
                return;
            }
            const uno = roles.length === 1;
            body.innerHTML =
                '<div style="padding: 10px 16px; font-size: 12px; color: #64748b; background: white; border-bottom: 1px solid #e2e8f0; text-align: center;">Se ' +
                (uno ? 'encontró' : 'encontraron') + ' <strong style="color:#c2410c;">' + roles.length + '</strong> ' + (uno ? 'rol' : 'roles') +
                ' sin usuarios que se pueden eliminar:</div>' +
                '<div style="overflow-y: auto; background: #f8fafc; padding: 10px; flex: 1; min-height: 160px; max-height: 400px;">' +
                roles.map(function (rol) {
                    return '<div style="display: flex; align-items: center; gap: 8px; padding: 8px 10px; background: white; border-radius: 8px; border: 1px solid #e2e8f0; margin-bottom: 5px;">' +
                        '<div style="width: 42px; height: 42px; border-radius: 6px; background: #fff7ed; color: #c2410c; display: flex; align-items: center; justify-content: center; flex-shrink: 0; border: 1px solid #e2e8f0;"><i class="material-icons" style="font-size: 20px;">badge</i></div>' +
                        '<div style="flex: 1; min-width: 0;"><div style="font-weight: 700; color: #1e293b; font-size: 12px; text-transform: uppercase; line-height: 1.2;">' + window.escapeHtml(rol.NOMBRE_ROL) + '</div>' +
                        '<div style="font-size: 10px; color: #94a3b8; margin-top: 2px;">SIN USUARIOS ASIGNADOS</div></div></div>';
                }).join('') +
                '</div>' +
                '<div style="padding: 12px 16px; background: white; border-top: 1px solid #e2e8f0; display: flex; justify-content: center;">' +
                '<button type="button" onclick="window.deleteUnusedRoles()" class="btn-primary-maquinaria" style="background:#ef4444;padding:8px 16px;border-radius:8px;font-size:13px;height:auto;gap:6px;cursor:pointer;">' +
                '<i class="material-icons" style="font-size: 18px;">delete_outline</i> Confirmar Eliminación</button></div>';
        })
        .catch(function () {
            body.innerHTML = '<div style="padding: 24px; text-align: center; color: #ef4444;">Error al consultar los roles.</div>';
        });
};

window.deleteUnusedRoles = function () {
    window.apiFetch('/admin/usuarios/roles/unused', { method: 'DELETE', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return usrLeerJson(r).then(function (body) { return { ok: r.ok, body: body }; }); })
        .then(function (res) {
            if (!res.ok || !res.body.success) throw new Error(res.body.message);
            document.getElementById('modalLimpiarRoles').style.display = 'none';
            window.showToast(res.body.message, 'success');
        })
        .catch(function (e) {
            window.showToast((e && e.message) || 'No se pudieron eliminar los roles.', 'error');
        });
};

// ── Filtros avanzados (Nivel de acceso) ──────────────────────────────────────
// Sin stopPropagation: el clic sigue hasta document, donde se cierran Acciones, las
// sugerencias y Frente/Rol (un desplegable a la vez). El panel se cierra en el bloque de abajo.
window.usrCerrarAvanzado = function () {
    const p = document.getElementById('usrAdvPanel');
    if (p) p.style.display = 'none';
};
window.usrToggleAvanzado = function () {
    const p = document.getElementById('usrAdvPanel');
    if (!p) return;
    p.style.display = p.style.display === 'block' ? 'none' : 'block';
};
// Tras elegir un nivel (o quitarlo con la X): botón en rojo si quedó uno puesto y recarga.
window.usrAvanzadoCambio = function () {
    const btn = document.getElementById('usrAdvBtn');
    const nivel = document.querySelector('input[name="nivel"]');
    if (btn) btn.classList.toggle('activo', !!(nivel && nivel.value));
    window.loadUsuarios();
};
// "Limpiar Todo": sin nada puesto no recarga (la tabla parpadeaba por nada).
window.usrLimpiarAvanzado = function () {
    const btn = document.getElementById('usrAdvBtn');
    if (!btn || !btn.classList.contains('activo')) return;
    window.selectOption('usrNivelSelect', '', 'TODOS');
    window.usrAvanzadoCambio();
};

// ── Desplegables del módulo: solo uno abierto a la vez ───────────────────────
// Sugerencias del buscador, Frente, Rol, Acciones y Filtros avanzados. Con CLIC se cierran
// entre sí porque todos escuchan en document (Frente/Rol en uicomponents.js); por eso el botón Acciones
// NO hace stopPropagation. Con FOCO sin clic (Tab, o "siguiente" en el teclado del
// teléfono) no hay clic: focusin hace el mismo cierre. Frente/Rol ya se cierran entre
// ellos al enfocarse (focusin de uicomponents.js). Listeners una sola vez (SPA-safe).
if (!window.__usuariosDesplegablesBound) {
    window.__usuariosDesplegablesBound = true;

    // Ventana de una tarjeta del panel (teléfono): Escape la cierra, y también pasar al
    // diseño de PC (girar la tableta, agrandar la ventana), donde el panel se ve en su sitio.
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') window.usrCerrarPanel();
    });
    window.matchMedia('(max-width: 768px)').addEventListener('change', function () { window.usrCerrarPanel(); });

    document.addEventListener('click', function (e) {
        if (!e.target.closest) return;
        if (!e.target.closest('.usuarios-action-btns')) window.usrCerrarAcciones();
        if (!e.target.closest('#usrAdvPanel') && !e.target.closest('#usrAdvBtn')) window.usrCerrarAvanzado();

        const item = e.target.closest('#searchSuggest .usuarios-suggest-item');
        if (item) {
            const input = document.getElementById('searchInput');
            if (input) {
                input.value = item.getAttribute('data-value') || '';
                const clearBtn = document.getElementById('btn_clear_search');
                if (clearBtn) clearBtn.style.display = input.value.length > 0 ? 'block' : 'none';
            }
            hideSearchSuggest();
            if (window.loadUsuarios) window.loadUsuarios();
            return;
        }
        // Clic fuera del buscador → cerrar sugerencias.
        if (!e.target.closest('#search-form') && !e.target.closest('#searchSuggest')) {
            hideSearchSuggest();
        }
    });

    document.addEventListener('focusin', function (e) {
        if (!e.target.closest || !document.getElementById('usuariosTableBody')) return;
        if (!e.target.closest('.usuarios-action-btns')) window.usrCerrarAcciones();
        if (!e.target.closest('#usrAdvPanel') && !e.target.closest('#usrAdvBtn')) window.usrCerrarAvanzado();
        if (e.target.closest('#search-form')) {
            window.closeAllDropdowns(null);          // buscador enfocado → cerrar Frente/Rol
        } else if (!e.target.closest('#searchSuggest')) {
            hideSearchSuggest();                     // foco en otro sitio → cerrar sugerencias
        }
    });
}

// Initialize on page load
function initUsuarios() {
    if (!document.getElementById('usuariosTableBody')) return;

    const searchInput = document.getElementById('searchInput');
    // Guard: only attach listener once per DOM instance
    if (searchInput && !searchInput.dataset.usuariosInitialized) {
        searchInput.dataset.usuariosInitialized = 'true';
        // Sugerencias en el evento `input` (NO `keyup`): `input` dispara en CADA cambio de
        // valor — tipeo, pegar, autofill, IME, tipeo rapido — asi las sugerencias salen
        // SIEMPRE y consistentes. Con `keyup` a veces no aparecian (paste/autofill/teclas
        // que no liberan keyup). Al ESCRIBIR solo se muestran sugerencias; la tabla NO se
        // filtra por tecla (el filtro se aplica al ELEGIR una sugerencia o con Enter).
        searchInput.addEventListener('input', function () {
            const val = this.value;
            const clearBtn = document.getElementById('btn_clear_search');
            if (clearBtn) clearBtn.style.display = (val.length > 0) ? 'block' : 'none';

            renderSearchSuggest(val);

            // Si el campo queda vacío, recargar para limpiar el filtro.
            if (val.length === 0) {
                clearTimeout(window.searchTimeout);
                window.searchTimeout = setTimeout(() => window.loadUsuarios(), 300);
            }
        });
        // Escape cierra las sugerencias (Enter aplica el filtro vía submit del form, más abajo).
        searchInput.addEventListener('keydown', function (e) {
            if (e && e.key === 'Escape') hideSearchSuggest();
        });
        // Al enfocar, si ya hay texto, reabrir las sugerencias.
        searchInput.addEventListener('focus', function () {
            // Al hacer click/enfocar el filtro: mostrar sugerencias SIEMPRE (browse) — con
            // texto filtra, vacío muestra los primeros usuarios para elegir sin escribir.
            renderSearchSuggest(this.value, true);
        });
    }

    const form = document.getElementById('search-form');
    if (form) {
        form.onsubmit = function (e) {
            e.preventDefault();
            // Enter en el buscador: cerrar sugerencias y filtrar con el texto escrito.
            if (typeof hideSearchSuggest === 'function') hideSearchSuggest();
            window.loadUsuarios();
            return false;
        };
    }
}


// Register with Module Manager for SPA compatibility
if (typeof ModuleManager !== 'undefined') {
    ModuleManager.register('usuarios',
        () => document.getElementById('usuariosTableBody') !== null,
        initUsuarios
    );
}

// Direct init fallback (ModuleManager may init before modules register)
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initUsuarios);
} else {
    initUsuarios();
}

// SPA navigation listener (una sola vez, por lo mismo que los de arriba).
if (!window.__usuariosSpaBound) {
    window.__usuariosSpaBound = true;
    window.addEventListener('spa:contentLoaded', function () {
        if (document.getElementById('usuariosTableBody')) {
            initUsuarios();
        }
    });
}


