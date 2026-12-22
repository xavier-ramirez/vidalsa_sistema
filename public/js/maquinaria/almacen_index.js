/*
 * Modulo ALMACEN (/admin/almacen) — todo su JavaScript.
 *
 * Vivia dentro de index.blade.php, y eran ~250 KB que viajaban y se parseaban en CADA
 * apertura del modulo aunque no se ejecutaran (el IIFE sale por su guard en la segunda
 * visita). Aqui se baja UNA vez y el navegador lo reutiliza; el HTML del modulo adelgaza
 * otro tanto.
 *
 * Lo que depende de la peticion —rutas, permisos del usuario y catalogos— NO esta aqui:
 * llega en window.ALM_CFG, que el Blade escribe justo antes de cargar este archivo.
 *
 * OJO con la navegacion SPA: un <script src> ya cargado NO se vuelve a ejecutar
 * (navegacion.js · executeScripts), asi que este cuerpo corre una sola vez en toda la
 * sesion. Al reabrir el modulo, el propio Blade llama a window.almResetOnRemount() para
 * poner el estado al dia con el DOM nuevo — que es lo que hacia el guard de aqui abajo
 * cuando el codigo viajaba dentro del HTML.
 */
(function () {
    'use strict';

    // Datos de ESTA apertura (rutas, permisos, catalogos). Los escribe el Blade.
    var CFG = window.ALM_CFG || {};
    if (!CFG.rutas) { console.error('almacen_index.js: falta window.ALM_CFG'); return; }
    // Guard: si el módulo se re-monta (navegación SPA) no re-bindear listeners
    // de documento; las funciones window.alm* del primer montaje siguen válidas.
    if (window.__almIndexInit) {
        // Re-montaje SPA: el cuerpo del IIFE NO vuelve a correr, así que las variables del
        // closure del montaje anterior siguen vivas (selección fantasma que infla el contador,
        // pick pegado, "ver todo" activo…). Reseteamos TODO el estado contra el DOM nuevo.
        if (typeof window.almResetOnRemount === 'function') window.almResetOnRemount();
        return;
    }
    window.__almIndexInit = true;
    // Aviso para el Blade: el cuerpo ACABA de correr en esta apertura, asi que no hace falta
    // que llame a almResetOnRemount() (el estado ya nace limpio). El propio Blade lo borra.
    window.__almIndexArrancoAhora = true;

    var ROUTE_INDEX = CFG.rutas.index;
    // ROUTE_LOTE cubre TODOS los movimientos: ENTRADA, SALIDA (consumo) y SALIDA hacia otro
    // proyecto (el backend crea internamente el Traspaso). El frontend solo conoce este endpoint.
    var ROUTE_LOTE  = CFG.rutas.lote;
    // ── Flags de permiso del usuario actual, leidos desde Blade ──
    // Cada funcion CRUD verifica el flag relevante antes de actuar; si falta, salta
    // toast en lugar de ejecutar. Antes los botones se ocultaban; el cliente pidio
    // "ver todo + notificacion" para que ningun acceso quede silencioso.
    var HAS_ALM_MANAGE = CFG.puedeAlmManage;
    var HAS_PRODUCTOS  = CFG.puedeProductos;
    var HAS_MOVER      = CFG.puedeMover;
    var HAS_NOTA_ELIMINAR = CFG.puedeEliminar;
    // Helper: chequea permiso y si falta, emite toast con la razon. Devuelve true
    // si el usuario PASA (puede proceder). Asi las funciones se leen como:
    //   if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para crear almacenes.')) return;
    function ensurePerm(flag, msg) {
        if (flag) return true;
        if (window.showToast) window.showToast(msg, 'error'); else alert(msg);
        return false;
    }
    // Endpoint del preview PDF (sin commit a BD) — se usa antes del registro real
    // para que el usuario vea como quedaria la Nota y pueda editar/confirmar.
    var ROUTE_PREVIEW_SALIDA = CFG.rutas.salidaPreview;
    var ROUTE_PROD  = CFG.rutas.productosStore;
    // La COPIA LOCAL del almacén (window.CopiaLocal, dominio 'almacen'): de ella salen la tabla,
    // el Consolidado, el panel lateral, el historial de un producto y el catálogo de los
    // buscadores (almacen_local.js), con o sin internet. Tras un guardado se espera a que la
    // copia lo traiga (alDia): el stock no se pinta con el dato de antes (con la red colgada,
    // a los 10 s se pinta lo que hay y se corrige solo al llegar).
    var POR_DEFECTO = CFG.almacenPorDefecto;
    function almVista() {
        return window.layoutListo()
            .then(function () { return window.CopiaLocal.usar('almacen', el('almTableBody')); })
            .then(function (v) { return window.CopiaLocal.alDia('almacen').then(function () { window._almVista = v; return v; }); });
    }
    // Catálogo de productos (CODIGO/NOMBRE/UM/PARTE) — lo usan el buscador FuzzySearch y los
    // selects de los modales. Sale de la copia y se rehace cada vez que ella cambia.
    window.almProductosLista = [];
    window.almProductosCargados = false;
    window.almCargarProductos = function () {
        return almVista().then(function (v) {
            if (!v.estado.listo) return;
            window.almProductosLista = window.AlmacenLocal.listaProductos(v);
            window.almProductosCargados = true;
        });
    };
    window.almCargarProductos();
    // Los catálogos de ESTA apertura se toman de window.ALM_CFG al arrancar, al reabrir el módulo
    // (este archivo corre una vez por pestaña) y cuando navegacion.js trae la pantalla al día
    // (abre guardada): un almacén, categoría o contrato nuevo de otro equipo, sin recargar.
    function almTomarDatos() {
        CFG = window.ALM_CFG || CFG;
        // Categorías ya registradas — alimentan la lista del campo "Categoría" del modal de producto.
        window.almCategoriasLista = CFG.categorias;
        // Unidades de medida distintas ya registradas — alimentan el autocomplete del campo "UM" del modal.
        window.almUnidadesMedida = CFG.unidadesMedida;
        // Mapa { ID_FRENTE: ["CTR-2026-0042", ...] }: el contrato que imprime la Nota sin internet.
        // Los contratos se gestionan en /admin/frentes (columna CONTRATOS JSON de frentes_trabajo).
        window.almFrenteContratos = CFG.frenteContratos;
        // Datos de los almacenes visibles (para el modal de edición): { id: {NOMBRE,TIPO,CODIGO,UBICACION,frentes:[ids]} }
        window.almAlmacenesData = CFG.almacenesData;
    }
    almTomarDatos();
    window.addEventListener('pantalla-al-dia', function (e) {
        if (!e.detail || e.detail.ruta !== '/admin/almacen') return;
        almTomarDatos();
        // La lista de frentes del modal de almacén pudo cambiar: su resumen de marcados y el
        // filtro de lo escrito se vuelven a aplicar.
        var buscar = el('almNvFrentesInput');
        if (!buscar || !window.almNvFrentesUpdate) return;
        window.almNvFrentesUpdate();
        if (buscar.value) window.almNvFrentesFilter(buscar);
    });
    function ROUTE_MIN(idAlm)   { return ROUTE_INDEX + '/almacenes/' + idAlm + '/minimo'; }
    var toast = window.toastOAlerta;   // dom_helpers.js
    function pre()  { if (typeof window.showPreloader === 'function') window.showPreloader(); }
    function unpre(){ if (typeof window.hidePreloader === 'function') window.hidePreloader(); }
    function el(id){ return document.getElementById(id); }
    function val(id){ var e = el(id); return e ? String(e.value).trim() : ''; }
    var escHtml = window.escapeHtml;   // helper central (dom_helpers.js)

    // ── estado de los filtros que no tienen control visible propio ──
    // Estos dos atajos del header (Con stock / Stock bajo) son SIEMPRE off al entrar al
    // modulo, sin importar lo que diga la URL. Es preferencia del cliente: "cuando entro
    // al modulo no debe estar nada activo" — ver feedback Stock-bajo-no-persist. Si la
    // URL trae los parametros (link viejo en historial, etc.) los limpiamos abajo via
    // replaceState para que no queden contaminando la barra de direcciones.
    var _almInitParams = (function () { try { return new URLSearchParams(window.location.search); } catch (e) { return new URLSearchParams(); } })();
    var soloConSaldo = false; // atajo "Con stock" — el usuario lo enciende explicitamente
    var soloBajo     = false; // atajo "Stock bajo" — el usuario lo enciende explicitamente
    // "Ver todo el stock" (acción explícita): sin filtros la tabla abre vacía, así que "Ver
    // todo" es la ÚNICA forma de pedir TODO el inventario, y manda ver_todo=1. Lo enciende
    // almVerTodo(); cualquier otra recarga (sin opts.verTodo) lo apaga; la auto-carga
    // (append) lo conserva.
    var almVerTodoActivo = false;
    (function () {
        if (!_almInitParams.has('solo_bajo') && !_almInitParams.has('solo_con_saldo')) return;
        try {
            var u = new URL(window.location.href);
            u.searchParams.delete('solo_bajo');
            u.searchParams.delete('solo_con_saldo');
            window.history.replaceState({}, '', u.toString());
        } catch (e) {}
    })();



    // Cuando el usuario hace clic en una sugerencia del filtro Descripción, guardamos
    // aquí el ID del producto elegido → el backend filtra por match exacto (`id_producto`).
    // Si el usuario edita el texto, presiona Enter o limpia el campo, se borra → vuelve
    // al comportamiento LIKE %term% (búsqueda por similitudes).
    // Init desde URL: si llegamos por link directo con ?id_producto=NNN, sincronizar el
    // estado JS para que la primera llamada AJAX SI mande id_producto (sin esto la
    // pagina dropearia el parametro y el sidebar cruzado nunca apareceria). Lee la URL
    // ACTUAL, no _almInitParams: almResetOnRemount la vuelve a leer al reabrir el módulo.
    function almPickDeUrl() {
        var v = new URLSearchParams(window.location.search).get('id_producto');
        if (!v) return null;
        var n = parseInt(v, 10);
        return isFinite(n) && n > 0 ? n : null;
    }
    var almBuscarPickedId = almPickDeUrl();
    // almBuscarPickedIds: CSV de IDs de presentaciones cuando se clickea una sugerencia
    // AGRUPADA (misma descripcion, varias UM). Manda id_producto_in → el backend devuelve
    // EXACTAMENTE esas presentaciones, no substrings (a diferencia del LIKE de `search`).
    var almBuscarPickedIds = null;
    // Auto-seleccion en el primer render: si llegamos por URL con ?id_producto=NNN,
    // marcamos la fila como si el usuario la hubiera clickeado (resaltado azul +
    // entrada en almSeleccion). Asi el usuario llega listo para escribir cantidad
    // y abrir la Nota de Entrega — sin el paso extra de "clic en la fila".
    // Solo dispara UNA VEZ: tras el primer almSelApplyToVisible se pone en false
    // para que clicks de deseleccion posteriores no se "deshagan" al recargar el tbody.
    var _almPendingAutoSelect = (almBuscarPickedId != null);

    // ID de producto cuyo input de cantidad debe recibir el foco tras la PRÓXIMA recarga del
    // tbody (lo consume almSelApplyToVisible una sola vez). Lo usa la Auditoría: al Guardar se
    // recarga la tabla, la fila sigue seleccionada, y así el teclado queda listo en el input
    // de cantidad sin tener que deseleccionar/reseleccionar. null = sin foco pendiente.
    var _almPendingFocusId = null;

    // Descarta el "pick" de producto (match EXACTO id_producto / id_producto_in de una
    // sugerencia). Punto ÚNICO de reset: lo llaman tanto los helpers del buscador (al
    // reteclear / limpiar) como los atajos del sidebar y los badges (categoría, "Con
    // stock", "Stock bajo", "Ver todo"). Sin esto el pick quedaba PEGADO y como el backend
    // prioriza id_producto(_in) sobre categoría/stock, esos atajos encendían el badge pero
    // NO cambiaban la tabla (seguía mostrando solo lo picado). Fuente única, sin duplicar.
    function almResetPick() {
        almBuscarPickedId = null;
        almBuscarPickedIds = null;
        // "Ver solo seleccionados" es OTRO filtro exclusivo: con él encendido, filtros()
        // manda id_producto_in y el backend hace whitelist por esos IDs IGNORANDO
        // búsqueda, categoría, UM y los badges de stock. Sin apagarlo aquí pasaba lo mismo
        // que con el pick pegado: pulsar "Stock bajo" encendía el badge y la tabla no
        // cambiaba. Se apaga la variable y su círculo ámbar a mano, sin llamar a
        // almAplicarSoloSel(false), que llama a esta función (sería recursión) y recargaría
        // la tabla por segunda vez — quien llama a almResetPick ya recarga.
        almSoloSel = false;
        var btnSoloSel = el('almBulkCounter');
        if (btnSoloSel) btnSoloSel.classList.remove('is-filtering');
    }

    // Criterio ÚNICO "es filtro" (categoría que CONTIENE 'FILTRO'): vive en el módulo compartido
    // window.ProductoSuggest, que es donde lo consultan también los autocompletes de Movimientos.
    // Lo usa el buscador para no agrupar filtros del mismo nombre.
    var esFiltroCat = window.ProductoSuggest.esFiltro;            // recibe el PRODUCTO
    // Llevan compatibilidad (nº de parte y equipos que lo usan) los FILTROS y los REPUESTOS; el
    // resto (señalización, papelería, EPP…) no la usa y ni su ficha ni "Editar producto" la piden.
    function almLlevaCompat(cat) {
        return window.ProductoSuggest.esCategoriaFiltro(cat) || String(cat || '').toUpperCase().indexOf('REPUESTO') !== -1;
    }
    // Resuelve el valor "real" de un filtro con patron placeholder-background:
    //   - Si el usuario tipeo algo → ese texto GANA y se promueve a data-active
    //     (clear el value y poner el typed como placeholder, asi sigue visible
    //     pero el input queda listo para reescribir sin borrar).
    //   - Si no tipeo nada → cae al data-active (filtro previo que se mantiene).
    // Mismo patron que /admin/equipos: el filtro activo se muestra como
    // background gris, no como texto editable que toca borrar.
    function valActive(id) {
        var e = el(id); if (!e) return '';
        var typed = String(e.value || '').trim();
        if (typed) {
            e.dataset.active = typed;
            e.value = '';
            e.placeholder = typed;
            return typed;
        }
        return String(e.dataset.active || '').trim();
    }

    // ¿Este campo de filtro tiene algo puesto? Patrón placeholder-background: texto recién
    // tecleado (value) o el filtro ya aplicado (data-active, que es lo que se ve en gris).
    // Criterio ÚNICO: lo usan la "x" de limpiar y el icono de escaneo (que comparten sitio
    // dentro del cuadro y nunca deben verse a la vez).
    function filtroPuesto(i) {
        if (!i) return false;
        return !!((i.value && i.value.trim()) || (i.dataset.active && i.dataset.active.trim()));
    }
    function buscarActivo() { return filtroPuesto(el('almFiltroBuscar')); }

    // ── filtros → params (única fuente de verdad de los filtros activos) ──
    function filtros() {
        var p = new URLSearchParams();
        var alm = val('almSelAlmacen'); if (alm) p.set('id_almacen', alm);
        var b   = valActive('almFiltroBuscar'); if (b) p.set('search', b);
        // id_producto se manda SOLO si vino de un clic en sugerencia (match exacto).
        // Se prioriza sobre `search` en el backend (que sigue yendo para que la UI
        // muestre el texto y la URL compartible mantenga el contexto).
        if (almBuscarPickedId) p.set('id_producto', String(almBuscarPickedId));
        // Clic en sugerencia AGRUPADA (varias presentaciones): mandamos los IDs exactos como
        // id_producto_in → el backend devuelve SOLO esas presentaciones (no substrings del LIKE).
        else if (almBuscarPickedIds) p.set('id_producto_in', almBuscarPickedIds);
        var cat = valActive('almFiltroCat'); if (cat) p.set('categoria', cat);
        var um  = val('almFiltroUm');         if (um)  p.set('um', um);
        if (soloBajo)                   p.set('solo_bajo', '1');
        if (soloConSaldo)               p.set('solo_con_saldo', '1');
        if (almVerTodoActivo)           p.set('ver_todo', '1'); // "Ver todo el stock" explícito
        // "Ver solo seleccionados" (bulk counter clickado): manda los IDs como CSV. El
        // backend hace whitelist por estos IDs e IGNORA search/categoria/solo_bajo —
        // asi el usuario ve TODOS sus seleccionados, incluso si los otros filtros los
        // habian excluido de la vista cuando seleccionaba. Solo se manda si hay algo
        // seleccionado (si no, el backend caeria al modo normal sin filtro).
        // (Si vino de un clic en sugerencia agrupada ya pusimos id_producto_in arriba; el
        // bulk "solo seleccionados" no debe pisarlo.)
        if (!almBuscarPickedIds && almSoloSel && typeof almSelCount === 'function' && almSelCount() > 0) {
            p.set('id_producto_in', Object.keys(almSeleccion).join(','));
        }
        // reflejar estado "active" en los wrappers
        var setActive = function (sel, on) { var w = sel && sel.closest('.alm-filter'); if (w) w.classList.toggle('active', !!on); };
        setActive(el('almFiltroBuscar'), b); setActive(el('almFiltroCat'), cat && cat !== 'all');
        // toggle de la "x" de limpiar — visible si hay typed value O data-active (filtroPuesto).
        var tx = function (inputId) {
            var i = el(inputId); if (!i) return;
            var x = i.parentElement.querySelector('.filter-clear'); if (!x) return;
            x.style.display = filtroPuesto(i) ? 'flex' : 'none';
        };
        tx('almFiltroBuscar'); tx('almFiltroCat');
        window.LectorBarras.iconToggle();   // escanear visible solo si el buscador quedó vacío
        return p;
    }

    // ── Tabla + sidebar desde la copia local — con SCROLL INFINITO PEREZOSO ──────────
    // almCargar(opts?) acepta { offset, append, gen, verTodo, mostrar, repintar }:
    //   • Sin args (o offset=0)    → reemplaza la tabla, refresca stats + distribución
    //                                y actualiza la URL para compartir.
    //   • { offset>0, append }     → pinta el siguiente lote y lo appendea al tbody.
    //   • { verTodo }              → enciende "Ver todo el stock" (cualquier otra recarga lo apaga).
    //   • { mostrar: idProducto }  → al terminar deja ese producto a la vista y resaltado
    //                                (ver almRecargarMostrando).
    //   • { repintar: true }       → la copia cambió: rehace lo que se ve con los MISMOS
    //                                filtros y las mismas filas cargadas (ver almRepintar).
    // El siguiente lote NO se auto-encadena: lo dispara un IntersectionObserver sobre la
    // última fila cuando el usuario se acerca (mismo patrón que /admin/equipos). El observer no
    // dispara con la pestaña oculta.
    //
    // Generación de carga: cada recarga completa (offset 0) la incrementa. Cada lote lleva
    // su generación; si el usuario filtra/recarga mientras tanto, los lotes viejos se descartan.
    var almLoadGen = 0;
    var almFiltrosVigentes = null; // filtros congelados de la carga fresca; los append y el repintado los reusan
    window.almCargar = function (opts) {
        if (typeof opts === 'string' || opts == null) opts = {};
        var offset = Math.max(0, parseInt(opts.offset || 0, 10));
        var append = !!opts.append && offset > 0;
        // ver_todo solo lo activa almVerTodo({verTodo:true}); cualquier otra recarga lo
        // apaga. En la auto-carga (append) y en el repintado NO se toca.
        if (!append && !opts.repintar) almVerTodoActivo = !!opts.verTodo;
        var body = el('almTableBody'); if (!body) return;
        var loadMore = el('almLoadingMore');

        var gen;
        if (!append) {
            gen = ++almLoadGen;
        } else {
            gen = (typeof opts.gen === 'number') ? opts.gen : almLoadGen;
            if (gen !== almLoadGen) return; // una recarga nueva ya reemplazó esta cadena
        }

        // En una carga fresca calculamos los filtros con filtros() —que TIENE efectos
        // secundarios (valActive vacía el input y lo promueve a data-active)— y los CONGELAMOS.
        // Los append del scroll y el repintado reusan los congelados: si no, un repintado que
        // llegara mientras el usuario teclea le borraría lo escrito.
        var f;
        if (!append && !opts.repintar) {
            f = filtros();
            almFiltrosVigentes = f.toString();
        } else {
            f = new URLSearchParams(almFiltrosVigentes || '');
        }
        if (append && loadMore) loadMore.style.display = 'block';
        var carga = almVista()
            .then(function (vista) {
                if (gen !== almLoadGen || !document.contains(body)) return;
                if (!vista.estado.listo) {
                    body.innerHTML = '<tr><td colspan="6" class="alm-vacio"><i class="material-icons">cloud_off</i>Sin conexión: este equipo todavía no tiene el inventario guardado.</td></tr>';
                    return;
                }
                var cuantos = opts.repintar ? body.querySelectorAll('tr.alm-row:not([data-fijada])').length : 0;
                var data = window.AlmacenLocal.inventario(vista, Object.fromEntries(f), offset, POR_DEFECTO, cuantos);
                if (append) {
                    var tmp = document.createElement('tbody');
                    tmp.innerHTML = data.html;
                    var _nuevasRows = [];
                    // La fila que almMostrarProducto fijó arriba (a lo sumo una) no se repite
                    // cuando llega su lote. Se busca UNA vez por lote, no por fila.
                    var _fijada = body.querySelector('tr.alm-row[data-fijada="1"]');
                    var _idFijada = _fijada ? _fijada.getAttribute('data-id-producto') : null;
                    while (tmp.firstElementChild) {
                        var _r = tmp.firstElementChild;
                        if (_idFijada && _r.getAttribute('data-id-producto') === _idFijada) {
                            _r.remove();
                            continue;
                        }
                        _r._filaHtml = _r.outerHTML;   // para que un repintado la reconozca
                        body.appendChild(_r);
                        if (_r.nodeType === 1 && _r.classList.contains('alm-row')) _nuevasRows.push(_r);
                    }
                    // SOLO las filas nuevas (no re-itera todo el tbody en cada lote → evita el freeze).
                    almSelApplyToRows(_nuevasRows);
                } else {
                    // Solo cambian las filas distintas (window.repintarFilas): al llegar un cambio
                    // de otro equipo no se rehace todo el inventario cargado.
                    window.repintarFilas(body, data.html);
                    almSelApplyToVisible();
                    if (opts.mostrar) almMostrarProducto(opts.mostrar);
                }
                // El aviso se repinta SOLO en la primera página: los lotes del scroll son de la
                // misma búsqueda.
                if (!append) {
                    almPintarAvisoNumeros(data.sinNumeros);
                    // Si esta búsqueda salió aproximada, los lotes siguientes van DIRECTOS al
                    // modo tolerante en vez de repetir la búsqueda exacta que ya se sabe vacía.
                    if (data.aproximada) {
                        var _fa = new URLSearchParams(almFiltrosVigentes || '');
                        _fa.set('aprox', '1');
                        almFiltrosVigentes = _fa.toString();
                    }
                    var num = function (id, v) {
                        var e = el(id); if (!e) return;
                        // KPIs (conteos): miles con punto (formato latino).
                        e.textContent = Number(v).toLocaleString('es-ES');
                    };
                    num('almStatsTotal',    data.stats.total);
                    num('almStatsConSaldo', data.stats.con_saldo);
                    num('almStatsBajo',     data.stats.stock_bajo);
                    // Al repintar, si el panel enseñaba un producto tocado se rehace ese producto.
                    if (opts.repintar && _almOtrosId) almPanelOtros(_almOtrosId);
                    else {
                        _almOtrosId = null;
                        var dc = el('almDistribucionContainer'); if (dc) dc.innerHTML = data.distribucionHtml;
                    }
                }
                // URL para compartir — solo en recarga completa (offset no va a la URL).
                // id_producto_in (selección efímera) y ver_todo (acción transitoria) NO van a la
                // URL: no se honran al recargar y solo confundirían.
                if (!append && !opts.repintar) {
                    try {
                        var cleanU = new URL(ROUTE_INDEX, window.location.origin);
                        f.forEach(function (v, k) {
                            if (k === 'id_producto_in' || k === 'ver_todo') return;
                            cleanU.searchParams.set(k, v);
                        });
                        window.history.replaceState({}, '', cleanU.toString());
                    } catch (e) {}
                }
                // Scroll infinito PEREZOSO: se observa la ÚLTIMA fila y el siguiente lote se pinta
                // SOLO cuando el usuario se acerca.
                // Lista nueva o repintada: la última fila pudo reusarse con el vigilante de la
                // carga anterior (que ya no hace nada): se le pone uno de esta.
                if (!append) body.querySelectorAll('tr[data-inf-observed]').forEach(function (r) { delete r.dataset.infObserved; });
                if (data.hasMore && typeof data.nextOffset === 'number') {
                    var _rows = body.querySelectorAll('tr.alm-row');
                    var lastRow = _rows.length ? _rows[_rows.length - 1] : null;
                    if (lastRow && !lastRow.dataset.infObserved) {
                        lastRow.dataset.infObserved = '1';
                        var _nextOffset = data.nextOffset, _gen = gen;
                        var infObs = new IntersectionObserver(function (entries, obs) {
                            if (!entries[0] || !entries[0].isIntersecting) return;
                            obs.disconnect();
                            if (_gen !== almLoadGen) return; // una recarga nueva ya reemplazó esta lista
                            window.almCargar({ offset: _nextOffset, append: true, gen: _gen });
                        }, { root: null, rootMargin: '1000px', threshold: 0 });
                        infObs.observe(lastRow);
                    }
                }
            })
            .finally(function () {
                if (append && loadMore) loadMore.style.display = 'none';
            });
        // En CADA filtro, como en Equipos: spinner mientras se arma la tabla; se va tras el
        // paint (preloader.js). No en el scroll ni en el repintado de fondo.
        // En una carga COMPLETA esto corre antes que preloader.js (va al final del layout).
        if (!append && !opts.repintar && window.preloaderMientras) window.preloaderMientras(carga);
    };

    // La copia se puso al día: se repinta lo que se ve (tabla, Consolidado, panel y catálogo de
    // los buscadores). Si el usuario está escribiendo una cantidad en la tabla se espera a que
    // salga del campo, para no quitarle el foco a media cifra.
    var _almRepintarPendiente = false;
    function almRepintar() {
        var body = el('almTableBody'); if (!body) return;
        if (body.contains(document.activeElement)) { _almRepintarPendiente = true; return; }
        _almRepintarPendiente = false;
        window.almCargarProductos();
        window.almCargar({ repintar: true });
    }
    window.addEventListener('copia-local', function (e) {
        if (e.detail.dominio !== 'almacen' || !el('almTableBody')) return;
        if (e.detail.cambio) almRepintar();
    });
    // Guardar, subir o descartar algo sin internet cambia el stock que se ve (va encima de la copia).
    window.addEventListener('bandeja', function () { if (el('almTableBody')) almRepintar(); });
    document.addEventListener('focusout', function (e) {
        if (!_almRepintarPendiente || !e.target.closest || !e.target.closest('#almTableBody')) return;
        setTimeout(function () { var b = el('almTableBody'); if (b && !b.contains(document.activeElement)) almRepintar(); }, 0);
    });

    // ── Tras operar sobre UN producto (Auditoría, Stock mínimo, Ubicación, Editar, Crear) ──
    // La tabla se recarga para confirmar con el dato fresco, pero SIN perder el contexto y
    // dejando ese producto a la vista y resaltado, para que se note el cambio:
    //  - "Ver todo el stock" se conserva: almCargar() a secas lo apaga (solo lo enciende
    //    almCargar({verTodo:true})) y la tabla quedaba vacía, sin el producto recién tocado.
    //  - Si los filtros ya no lo incluyen (se renombró o cambió de categoría, salió de
    //    "Stock bajo"/"Con stock", o estaba en un lote del scroll que aún no se recarga),
    //    se trae su fila sola y se fija arriba (data-fijada). El append del scroll no la
    //    repite al llegar su lote (ver almCargar).
    function almRecargarMostrando(idProducto) {
        almCargar({ verTodo: almVerTodoActivo, mostrar: idProducto ? String(idProducto) : null });
    }

    // Lo llama almCargar al terminar una recarga completa con opts.mostrar: si los filtros ya no
    // traen ese producto, su fila sola se fija arriba (data-fijada) y se resalta.
    function almMostrarProducto(idProducto) {
        var body = el('almTableBody'); if (!body || !window._almVista) return;
        var tr = body.querySelector('tr.alm-row[data-id-producto="' + idProducto + '"]');
        if (tr) { almResaltarFila(tr); return; }
        var tmp = document.createElement('tbody');
        tmp.innerHTML = window.AlmacenLocal.inventario(window._almVista,
            { id_almacen: val('almSelAlmacen'), id_producto: idProducto, solo_filas: '1' }, 0, POR_DEFECTO).html;
        var nueva = tmp.querySelector('tr.alm-row');
        if (!nueva) return;
        // Tabla en estado vacío ("usa los filtros" / "sin coincidencias"): se quita el aviso.
        if (!body.querySelector('tr.alm-row')) body.innerHTML = '';
        nueva.dataset.fijada = '1';
        body.insertBefore(nueva, body.firstChild);
        almSelApplyToRows([nueva]);
        almResaltarFila(nueva);
    }

    function almResaltarFila(tr) {
        tr.classList.remove('alm-row-recien');
        void tr.offsetWidth;                         // reinicia la animación si se repite
        tr.classList.add('alm-row-recien');
        tr.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        setTimeout(function () { tr.classList.remove('alm-row-recien'); }, 2600);
    }

    function formatNum(n) {
        n = parseFloat(n || 0);
        if (isNaN(n)) return '0';
        // Formato latino: miles con punto, decimal con coma, hasta 3 decimales sin ceros sobrantes.
        return n.toLocaleString('es-ES', { maximumFractionDigits: 3 });
    }

    // ── helpers desde el sidebar / distribución ──
    // Limpia buscar + categoría (mismo bloque que antes vivía inline solo en almVerTodo).
    // Punto ÚNICO: lo reutilizan almVerTodo y los badges "Con stock"/"Stock bajo" al
    // ENCENDERSE — encender un atajo global es una acción explícita para ver ESA vista,
    // igual que "Ver todo", así que no debe quedar intersectada en silencio con una
    // búsqueda/categoría que hubiera quedado activa de antes (misma causa que arregló
    // almResetBadges, pero en la dirección inversa: aquí el atajo es la acción nueva y
    // la búsqueda es la que quedaba pegada).
    function almLimpiarBusquedaYCategoria() {
        var bi = el('almFiltroBuscar');
        if (bi) { bi.value = ''; bi.dataset.active = ''; bi.placeholder = bi.dataset.placeholderEmpty || 'Buscar por código o descripción…'; }
        var ci = el('almFiltroCat');
        if (ci) { ci.value = ''; ci.dataset.active = ''; ci.placeholder = ci.dataset.placeholderEmpty || 'Filtrar por categoría…'; }
        almSuggestHide(); almCatSuggestHide();
    }
    // Suelta la unidad de medida del panel avanzado. La llaman "Limpiar Todo", "Ver todo" y
    // los que piden UN producto puntual (sugerencia, escaneo, "En otros almacenes"): con otra
    // unidad puesta, ese producto quedaba escondido y la tabla salía vacía.
    // Con la MISMA llamada que su X (selectOption), para que el desplegable quede también sin
    // filtro a la vista. La bandera evita la recarga doble: quien suelta la unidad recarga
    // por su cuenta. Vive en window: el listener de 'dropdown-selection' se registra una vez.
    function almSoltarUm() {
        if (!el('almFiltroUmDropdown')) return;
        window.__almUmSilencio = true;
        try { window.selectOption('almFiltroUmDropdown', '', 'Todas'); } finally { window.__almUmSilencio = false; }
    }
    window.almVerTodo = function () {
        almLimpiarBusquedaYCategoria();
        almSoltarUm();
        soloBajo = false; soloConSaldo = false;
        almPintarBadges();
        almResetPick(); // descartar match exacto (id_producto/_in) si quedó pegado de un clic previo
        almCargar({ verTodo: true }); // acción explícita: mostrar TODO el inventario del almacén
    };
    // Los dos badges del header son TOGGLES: clic con el mismo filtro activo lo apaga.
    // Clic en uno mientras el otro estaba encendido los hace mutuamente exclusivos.
    // En cualquier caso, almPintarBadges() refleja el estado para que el usuario VEA
    // cual filtro esta limitando la tabla (anillo blanco + fondo saturado en .is-on).
    // `force`=true la ENCIENDE siempre (no togglea): lo usa la sugerencia "VER TODO
    // EL STOCK" del buscador, que debe mostrar SOLO los productos con existencias (>0).
    window.almFiltrarConSaldo = function (force) {
        soloConSaldo = force ? true : !soloConSaldo;
        if (soloConSaldo) { soloBajo = false; almLimpiarBusquedaYCategoria(); }
        almResetPick(); // un badge global no debe quedar anulado por un pick exacto pegado
        almPintarBadges(); almCargar();
    };
    window.almFiltrarBajo = function () {
        soloBajo = !soloBajo;
        if (soloBajo) { soloConSaldo = false; almLimpiarBusquedaYCategoria(); }
        almResetPick(); // un badge global no debe quedar anulado por un pick exacto pegado
        almPintarBadges(); almCargar();
    };
    function almPintarBadges() {
        var bcs = el('almBadgeConSaldo'); if (bcs) bcs.classList.toggle('is-on', !!soloConSaldo);
        var bb  = el('almBadgeBajo');     if (bb)  bb.classList.toggle('is-on',  !!soloBajo);
        almPintarAvanzado();
    }
    // Botón "Filtros avanzados" en rojo si hay algo puesto dentro (la unidad de medida). Pasa
    // por almPintarBadges: así lo pintan también el arranque y el re-montaje de la vista.
    function almPintarAvanzado() {
        var btn = el('almAdvBtn');
        if (btn) btn.classList.toggle('activo', !!val('almFiltroUm'));
    }
    // Sin stopPropagation: el clic sigue hasta document, donde los cierres de siempre bajan
    // Acciones, las sugerencias y los desplegables (almacén…) — un desplegable a la vez.
    window.almToggleAvanzado = function () {
        var p = el('almAdvPanel'); if (!p) return;
        p.style.display = (p.style.display === 'block') ? 'none' : 'block';
    };
    window.almAvanzadoUm = function () {
        almResetPick();
        almPintarAvanzado();
        almCargar();
    };
    // "Limpiar Todo" limpia lo del panel; las tarjetas Con stock / Stock bajo van aparte.
    // Sin nada puesto no hace nada: antes recargaba la tabla igual y parpadeaba por nada.
    window.almAvanzadoLimpiar = function () {
        if (!val('almFiltroUm')) return;
        almSoltarUm();
        almPintarAvanzado();
        almResetPick();
        almCargar();
    };
    // Los atajos globales del Consolidado ("Stock bajo" / "Con stock") son excluyentes con
    // filtrar por texto o categoría, y se SUELTAN al APLICAR el filtro nuevo (almBuscarEnter,
    // almBuscarPick, almCatEnter, almCatPick llaman a almResetBadges), NO al hacer foco en el
    // campo: soltarlos al foco recargaba la tabla sin ningún filtro y, como el almacén sin
    // filtros abre vacío, la tabla quedaba en blanco antes de escribir nada (18-09-2026).
    // Mientras se escribe, la tabla sigue mostrando lo del atajo.
    window.almResetBadges = function() {
        soloConSaldo = false;
        soloBajo = false;
        almPintarBadges();
    };
    // Reset COMPLETO del estado del módulo — lo llama el guard cuando la vista se re-monta por
    // navegación SPA. Reúne las piezas que ya limpian cada cosa (badges + pick + selección) para
    // no duplicar lógica; almSelClear vacía almSeleccion/almSoloSel y refresca la barra flotante.
    window.almResetOnRemount = function () {
        almTomarDatos();
        window.almResetBadges();
        if (typeof almResetPick === 'function') almResetPick();
        almVerTodoActivo = false;
        almUltimaVista = null;
        if (typeof window.almSelClear === 'function') window.almSelClear();
        // El pick que trae la URL nueva (?id_producto=): almResetPick lo acaba de borrar. Con
        // pick, la fila se vuelve a seleccionar sola al cargar, igual que en la primera apertura.
        almBuscarPickedId = almPickDeUrl();
        _almPendingAutoSelect = (almBuscarPickedId != null);
        // Recolocar Consolidado y "En otros almacenes" en el DOM NUEVO: el cuerpo del IIFE
        // (que los coloca al montar) no vuelve a correr en una re-entrada por SPA.
        if (typeof window.almColocarSidebarMovil === 'function') window.almColocarSidebarMovil();
        // Mismo motivo: el observador de la lista de frentes apunta al <div> del montaje
        // anterior, que ya no existe (ver almFrentesObservar).
        if (typeof almFrentesObservar === 'function') almFrentesObservar();
        // Y lo mismo con el escaneo: LectorBarras solo recuerda la ÚLTIMA vista que se enganchó, así
        // que al volver de Movimientos o Recepción hay que reclamarlo para este buscador o el
        // lector USB no escanea aquí (ver almEngancharEscaneo).
        if (typeof almEngancharEscaneo === 'function') almEngancharEscaneo();
        // Red de seguridad del guard anti doble-alta: vive en window, así que si una
        // excepción SÍNCRONA cortara almGuardarProducto antes de lanzar la petición, el
        // finally no correría y el modal se quedaría mudo hasta recargar la página. Al
        // reabrir el módulo no hay ninguna alta en vuelo, así que soltarlo es seguro.
        window._almGuardandoProducto = false;
        // Pintar con el filtro de la URL nueva: el arranque lo hace una sola vez.
        window.almCargar();
    };
    // Pintar al inicio para reflejar el estado leido de la URL.
    almPintarBadges();

    // ── Autocompletado del filtro "Buscar" (código o descripción), con el look de los desplegables de la app ──
    // Normalizacion (sin acentos + minusculas): delega en el modulo compartido FuzzySearch.
    function almNorm(s) { return window.FuzzySearch.norm(s); }
    function almSuggestHide() { var box = el('almFiltroBuscarSuggest'); if (box) box.classList.remove('open'); }
    function almCatSuggestHide() { var box = el('almFiltroCatSuggest'); if (box) box.classList.remove('open'); }

    // Helpers compartidos por todos los autocompletes del modulo (almBuscar/almCat/almProdCat/almProdUm).
    // `almSuggestFilter` aplica el patron "lista filtrada por term normalizado o todo si forceAll/term vacio".
    // `almSuggestApply` setea el HTML del box (con fallback a empty state) y lo abre.
    function almSuggestFilter(lista, term, getKey, forceAll) {
        if (forceAll || term === '') return (lista || []).slice(0);
        return (lista || []).filter(function (it) { return almNorm(getKey(it)).indexOf(term) > -1; });
    }
    // Pinta, abre y ancla la lista: el mismo código que las sugerencias de vehículo y chofer de
    // la Nota de Entrega (almacen_salida_nota.js). El cierre del menú Acciones antes de abrirla
    // va en su antesDeSugerir (ver almAbrirSalidaModal y el arranque del módulo).
    function almSuggestApply(box, html, emptyHtml) {
        window.AlmSalidaNota.mostrarSugerencias(box, html, emptyHtml);
    }
    // Mutex con el menu Acciones: si unas sugerencias se abren mientras Acciones estaba
    // desplegado, se cierra Acciones (no deben coexistir dos overlays).
    function almCerrarAccionesMenu() {
        var accMenu = document.getElementById('almAccionesMenu');
        if (accMenu && accMenu.style.display === 'block') accMenu.style.display = 'none';
    }
    // Ancla la lista de frentes contra su propia caja. El multiselect lo abre/cierra el
    // componente global (uicomponents.js) poniendo .active en el contenedor, así que aquí
    // no se toca ese comportamiento: solo se coloca la lista cuando ya está abierta.
    // SIEMPRE hacia abajo (lo pidió el usuario). Antes usaba anclarFlotante, que la abría hacia
    // arriba si abajo no cabía: salía unas veces arriba y otras abajo, y al filtrar arriba la
    // lista se encogía y quedaba flotando despegada del campo (el top no se movía).
    // Sin sitio abajo, el cuerpo del modal se desplaza para subir el campo. Como Frentes es el
    // último campo, al final del scroll no queda sitio: mientras la lista está abierta el cuerpo
    // lleva un relleno extra abajo (data-fr-extra) que deja subirlo; al cerrarla se quita. Si aun
    // así falta (ventana muy baja), la lista se acorta con su propio scroll.
    var ALM_FRENTES_ALTO_MIN = 200;   // lo que necesita la lista para verse cómoda
    function almFrentesRelleno(cuerpo, extra) {
        if (!cuerpo) return;
        if (extra > 0) {
            if (!cuerpo.dataset.frBase) cuerpo.dataset.frBase = parseFloat(getComputedStyle(cuerpo).paddingBottom) || 0;
            cuerpo.dataset.frExtra = extra;
            cuerpo.style.paddingBottom = (+cuerpo.dataset.frBase + extra) + 'px';
        } else if (cuerpo.dataset.frExtra) {
            cuerpo.style.paddingBottom = '';
            delete cuerpo.dataset.frExtra; delete cuerpo.dataset.frBase;
        }
    }
    function almFrentesAnclar() {
        var caja = document.getElementById('almNvFrentesSelect');
        if (!caja) return;
        var cuerpo = caja.closest('.alm-modal-body');
        if (!caja.classList.contains('active')) { almFrentesRelleno(cuerpo, 0); return; }
        var lista = caja.querySelector('.multiselect-content');
        if (!lista) return;
        var r = caja.getBoundingClientRect();
        var abajo = window.innerHeight - r.bottom - 12;
        if (abajo < ALM_FRENTES_ALTO_MIN && cuerpo) {
            var falta = ALM_FRENTES_ALTO_MIN - abajo;
            almFrentesRelleno(cuerpo, (+cuerpo.dataset.frExtra || 0) + falta);
            cuerpo.scrollTop += falta;   // el evento scroll vuelve a llamar aquí: ya cabe, no hace nada
            r = caja.getBoundingClientRect();
            abajo = window.innerHeight - r.bottom - 12;
        }
        lista.style.left = r.left + 'px';
        lista.style.width = r.width + 'px';
        lista.style.top = (r.bottom + 4) + 'px';
        lista.style.maxHeight = Math.max(120, Math.min(250, abajo)) + 'px';
    }
    // Al ser fixed, la lista no sigue sola a su campo: se reancla si la ventana cambia de
    // tamaño o si algo se desplaza (el cuerpo del modal, con scroll en captura porque el
    // evento scroll de un elemento no burbujea). Las sugerencias (.alm-suggest-float) las
    // reancla almacen_salida_nota.js, que es quien las pinta; aquí, la lista de frentes.
    function almSuggestReanclar() {
        almFrentesAnclar();
    }
    window.addEventListener('resize', almSuggestReanclar);
    document.addEventListener('scroll', almSuggestReanclar, true);
    // Quién ABRE la lista de frentes es el componente global (uicomponents.js) al poner
    // .active en el contenedor. En vez de tocar ese componente —lo comparten Permisos y
    // otros módulos— se observa esa clase: cada vez que cambia, se reancla. Así da igual
    // por dónde se abra (clic en el trigger, en el input, o cerrarla desde fuera).
    // Engancha —o RE-engancha— el observador a la caja de frentes que haya AHORA en el DOM.
    // Al volver al módulo por la navegación interna ese <div> es un nodo NUEVO: el
    // observador del primer montaje se quedaba vigilando uno ya desechado, así que la lista
    // no se anclaba AL ABRIRSE y salía descolocada hasta que un scroll o un resize la
    // recolocaban (almSuggestReanclar sí relee el nodo en cada evento). Por eso se vuelve a
    // llamar desde almResetOnRemount, igual que almColocarSidebarMovil.
    function almFrentesObservar() {
        // El disconnect va PRIMERO: si al remontar la caja todavía no estuviera en el DOM,
        // salir antes dejaría vivo el observador del montaje anterior, vigilando un nodo
        // huérfano. Desconectar sin nada que observar no cuesta nada.
        if (window.__almFrentesObs) { window.__almFrentesObs.disconnect(); window.__almFrentesObs = null; }
        var caja = document.getElementById('almNvFrentesSelect');
        if (!caja) return;
        window.__almFrentesObs = new MutationObserver(function () {
            // rAF: la clase se pone antes de que el navegador pinte la lista, y hasta que la
            // pinta su offsetHeight es 0 — anclar en ese momento la colocaría mal.
            requestAnimationFrame(almFrentesAnclar);
        });
        window.__almFrentesObs.observe(caja, { attributes: true, attributeFilter: ['class'] });
    }
    almFrentesObservar();
    // ── Buscador "estilo Google" — fuzzy + ranking por relevancia ─────────────
    //   El algoritmo (normaliza, tokeniza, tolera typos por Levenshtein y rankea por
    //   relevancia) vive en el módulo compartido window.FuzzySearch
    //   (public/js/maquinaria/fuzzy_search.js, cargado global en el layout base → SPA-safe),
    //   reutilizado también por Recepción. Aquí solo queda el alias del tokenizado (lo
    //   usa almBuscarSuggest para el link "VER TODO"); el ranking se hace con
    //   FuzzySearch.rank. Lo de "tipear + Enter" (la tabla) lo busca la copia local
    //   (almacen_local.js · buscador), no el servidor.
    function almTokenizar(raw) { return window.FuzzySearch.tokenize(raw); }

    window.almBuscarSuggest = function () {
        almCatSuggestHide();
        var inp = el('almFiltroBuscar'), box = el('almFiltroBuscarSuggest');
        if (!inp || !box) return;
        var rawTerm = inp.value.trim();
        var tokens = almTokenizar(rawTerm);
        var rawNorm = almNorm(rawTerm).replace(/\s+/g, ' ');
        var lista = window.almProductosLista || [];

        // "VER TODO EL STOCK" se comporta como una recomendación más de la
        // lista, igual que "TODOS LOS FRENTES" en el filtro de /admin/equipos:
        // sale con el campo vacío y, al escribir, solo si el texto coincide con
        // ella (substring). Al clickearla filtra a "Con stock" (solo con existencias >0).
        var verTodoLink = (tokens.length === 0 || (rawNorm && 'ver todo el stock'.indexOf(rawNorm) !== -1))
            ? '<div class="alm-suggest-item" data-action="ver-todo"><span class="nom">VER TODO EL STOCK</span></div>'
            : '';


        // Categoría ACTIVA (la que filtra la tabla). Lectura NO mutante: vive en data-active
        // tras un almCatPick; si el usuario tipeó pero no aplicó, cae al value. Sirve para
        // avisar cuando un material existe pero pertenece a otra categoría (badge + toast).
        var catActiva = (function () { var e = el('almFiltroCat'); if (!e) return ''; return String(e.dataset.active || e.value || '').trim(); })();
        var catActivaNorm = almNorm(catActiva);
        // Mismo criterio que el backend (CATEGORIA LIKE %cat%): "pertenece" = la categoría del
        // producto CONTIENE el texto filtrado (normalizado). Sin filtro → todo pertenece.
        function perteneceACat(catProd) {
            if (!catActivaNorm) return true;
            return almNorm(catProd || '').indexOf(catActivaNorm) !== -1;
        }

        // Agrupacion por DESCRIPCION (regla compartida, window.ProductoSuggest): desde que
        // Recepcion permite la misma descripcion en varias presentaciones (distinta UM =
        // producto aparte), el catalogo puede tener N productos con identico NOMBRE. La lista
        // muestra UNA sola entrada por descripcion con un badge de cuantas presentaciones
        // tiene; al clickearla, si tiene >1 se mandan TODOS sus ids (id_producto_in) para que
        // la tabla liste exactamente esas, y si es unica se fija id_producto (match exacto).
        var grupos = window.ProductoSuggest.agrupar(lista);

        // Recorremos la lista una vez y recogemos TODOS los matches del catalogo (esten o no
        // en este almacen). Razon (pedido del cliente 2026-05-19): si un producto existe en el
        // sistema, debe SIEMPRE aparecer en la sugerencia — sino la gente cree que no esta
        // registrado y crea duplicados. Los que no tienen fila en almacen_stock del almacen
        // actual se marcan con un badge "sin stock aquí" pero IGUAL se pueden clickear.
        // Con la invariante de storeProducto (asegurarStock para todos los almacenes activos)
        // este caso debería ser raro, pero es defensa en profundidad por si un almacén nuevo
        // se crea después de un producto o por importaciones legacy.
        //
        // Ranking + dedupe compartidos: término vacío → catálogo en su orden natural (NOMBRE);
        // con término → mejores por relevancia (fuzzy + score, incluyendo nºs de parte
        // equivalentes). El dedupe deja una entrada por descripción (los filtros, una por
        // producto: son modelos distintos) hasta 17. Lo ÚNICO propio de esta vista es el
        // filtro por categoría activa, que va como predicado `aceptar`.
        var matches = window.ProductoSuggest.dedupe(
            window.ProductoSuggest.rankear(lista, rawTerm), grupos, 17,
            function (p, grp) {
                if (!catActivaNorm) return true;
                // Un filtro se juzga por su propia categoría; una descripción agrupada entra si
                // ALGUNA de sus presentaciones pertenece (suelen compartir categoría).
                if (esFiltroCat(p)) return perteneceACat(p.CATEGORIA);
                return !!(grp && grp.items.some(function (x) { return perteneceACat(x.CATEGORIA); }));
            }
        );

        if (!matches.length) {
            // Mientras la copia no ha llegado se dice "Cargando…" y no "Sin coincidencias"
            // (que sugeriría por error que el producto no existe → riesgo de crear duplicados).
            var vacioHtml = (!window.almProductosCargados)
                ? '<div class="alm-suggest-empty">Cargando productos…</div>'
                : '<div class="alm-suggest-empty">Sin coincidencias.</div>';
            box.innerHTML = verTodoLink + vacioHtml;
        } else {
            // Mostrar SOLO el NOMBRE; data-pick guarda el texto que va al cuadro al elegir: el
            // NOMBRE y —en filtros que matchearon por nº de parte— ese nº DELANTE del nombre, para
            // que se vea CUÁL equivalencia buscaste. Escribir encima del texto pegado sigue dando
            // coincidencias via LIKE %term% del backend (tokeniza y matchea nº de parte + nombre).
            // (El badge "sin stock aquí" se retiró a pedido del cliente.) Los filtros muestran su
            // número de parte delante del nombre y NO se agrupan (cada uno es un modelo distinto).
            var html = verTodoLink + matches.map(function (p) {
                // escHtml (helper central), NO un replace que BORRE caracteres: 237 productos
                // llevan comillas en el nombre porque ahi van las pulgadas (DISCO DE CORTE 7").
                // Borrandolas, la sugerencia perdia la medida y el texto que se copia al cuadro
                // salia mutilado.
                //
                // escHtml y NO escapeAttrJs aunque vaya en un atributo: estos (title, data-*)
                // los lee getAttribute, no los evalua ningun JS. escapeAttrJs anade ademas la
                // capa de literal JS (\' y \\), y esos backslashes se quedarian EN EL TEXTO.
                // escapeAttrJs solo vale cuando el valor va dentro de un onclick="fn('…')".
                var nom = escHtml(p.NOMBRE || '');
                var cod = escHtml(p.CODIGO || '');
                // grupo de ESTA sugerencia (los filtros tienen el suyo propio, de 1: cada uno
                // es un modelo aparte, no una presentación — lo resuelve claveGrupo).
                var grp = grupos[window.ProductoSuggest.claveGrupo(p)] || { count: 1, ids: [p.ID_PRODUCTO] };
                var multi = grp.count > 1;
                // Clic en la sugerencia:
                //  - Descripcion UNICA → data-pid = id exacto (match de 1 producto).
                //  - VARIAS presentaciones → data-pids = CSV de los IDs de ESAS presentaciones;
                //    el clic manda id_producto_in y la tabla muestra EXACTAMENTE esas (no
                //    substrings: "ABRAZADERA" no debe arrastrar "ABRAZADERA 5\" PARA MANGUERA…").
                var pid  = multi ? '' : (p.ID_PRODUCTO || '');
                var pids = multi ? (grp.ids || []).join(',') : '';
                // El codigo/serial NO se muestra en la lista (pedido cliente): la sugerencia
                // queda limpia con SOLO la descripcion. Igual se PUEDE buscar por serial (el
                // scoring del autocomplete y el backend matchean CODIGO) y el serial sigue en
                // el title de la fila (hover). Cuando una descripcion tiene varias
                // presentaciones se muestra un ICONO compacto (layers) + el numero, en
                // vez del texto "N pres." (robaba ancho a la descripcion). El detalle
                // completo queda en el tooltip.
                var rightBadge = window.ProductoSuggest.badgePresentaciones(grp, 'alm-suggest-cod');
                // Filtros: el nº de parte va DELANTE del tipo. Se muestra la EQUIVALENCIA que
                // COINCIDE con lo buscado (si buscas "AL-7723" sale ese, no la principal) —
                // helper compartido de FuzzySearch (misma lógica que movimientos/recepción).
                var parteMostrar = window.FuzzySearch.matchedPart(rawTerm, p.PARTES, p.PARTE);
                // Mismo tipo de letra/color/tamaño que la descripción (.nom): 13.5px, #475569,
                // peso 600 — para que el nº de parte se lea igual que el tipo, no más apagado.
                var parteSafe   = parteMostrar ? escHtml(String(parteMostrar)) : '';
                var partePrefix = parteSafe
                    ? '<span style="font-size:13.5px;color:#475569;font-weight:600;margin-right:7px;white-space:nowrap;">' + parteSafe + '</span>'
                    : '';
                // Texto que queda en el cuadro al elegir: si la sugerencia matcheó por nº de parte
                // (equivalencia, p.ej. "P164378"), ese nº va DELANTE de la descripción para que se
                // vea CUÁL equivalencia buscaste — no solo la descripción. El filtrado real sigue
                // usando id_producto (match exacto), así que este texto es solo lo que se muestra.
                // Va en un data-* que se lee con getAttribute: escHtml sobre el texto ORIGINAL
                // (nom ya viene escapado, escaparlo otra vez lo doblaria). NO escapeAttrJs:
                // sus backslashes de literal JS se quedarian escritos en el cuadro.
                var pickText    = escHtml(
                    (parteMostrar ? String(parteMostrar) + ' · ' : '') + (p.NOMBRE || '')
                );
                return '<div class="alm-suggest-item" data-pid="' + pid + '" data-pids="' + pids + '" data-pick="' + pickText + '" title="' + cod + '">'
                     /* nº de parte (si es filtro) + nom; el badge de presentaciones va a la derecha. */
                     + '<div class="alm-suggest-line">' + partePrefix + '<span class="nom">' + nom + '</span>' + rightBadge + '</div>'
                     + '</div>';
            }).join('');
            box.innerHTML = html;
        }
        box.classList.add('open');
        window.ajustarListaAbajo(box);   // uicomponents.js: hacia abajo y entera, también con el teclado
    };
    // Reglas del filtro "Descripción":
    //   (a) Escribir refresca solo la LISTA de sugerencias, NO la tabla. Si el usuario
    //       venía de un clic previo (id_producto fijado), se DESCARTA en cuanto edita el
    //       texto — porque ya quiere algo distinto.
    //   (b) Clic en una sugerencia [almBuscarPick] → fija id_producto = match EXACTO
    //       (solo aparece esa fila en la tabla).
    //   (c) Enter, o tocar la lupa del campo [almBuscarEnter] → similitudes (sin id_producto),
    //       ordenadas de la mas parecida a la mas lejana (AlmacenLocal.inventario).
    //   (d) Limpiar [almBuscarLimpiar] → quita texto + id_producto, recarga sin filtro.
    window.almBuscarInput = function () {
        // Si el texto ya no coincide con la última sugerencia elegida, el id pegado deja
        // de aplicar. Lo más simple: descartar siempre que se vuelva a teclear.
        almResetPick();
        window.LectorBarras.iconToggle();   // ocultar el icono escanear mientras hay texto
        window.almBuscarSuggest();
    };
    // Buscar por código o descripción: el foco solo abre sugerencias; los atajos "Stock
    // bajo"/"Con stock" se sueltan al aplicar la búsqueda (ver almResetBadges).
    window.almBuscarFocus = function () {
        // Si la copia aún no estaba al entrar, el catálogo se arma ahora (sale de la copia, sin pedir nada).
        // Al llegar se rehacen las sugerencias: si no, el «Cargando productos…» se quedaba
        // hasta la siguiente tecla.
        if (!window.almProductosCargados) {
            window.almCargarProductos().then(function () {
                if (document.activeElement === el('almFiltroBuscar')) window.almBuscarSuggest();
            });
        }
        window.almBuscarSuggest();
    };
    // Se llama de dos sitios: la tecla del teclado (con evento) y el clic en la lupa del
    // campo (sin evento). Sin `ev` es siempre una peticion explicita de buscar.
    // El keyCode 13 va ademas del key 'Enter' porque algunos teclados de telefono mandan
    // el codigo pero no ponen `key` (llega como 'Unidentified'), y entonces no filtraba.
    window.almBuscarEnter = function (ev) {
        if (ev && ev.key !== 'Enter' && ev.keyCode !== 13) return;
        if (ev) ev.preventDefault();
        // Sin nada escrito no hay busqueda que hacer, y seguir seria DESTRUCTIVO: mas abajo
        // se sueltan "Stock bajo"/"Con stock", asi que tocar la lupa con el campo vacio
        // dejaba la tabla sin ningun filtro y en "Usa los filtros...". En el telefono la
        // lupa cae justo donde se toca para enfocar el campo, asi que pasaba facil.
        var _inp = el('almFiltroBuscar');
        if (_inp && !_inp.value.trim() && !(_inp.dataset.active || '').trim()) {
            _inp.focus();
            return;
        }
        almResetPick();
        // Buscar algo nuevo es una acción explícita del usuario para ver OTRA cosa —
        // no debe quedar recortada en silencio por un atajo "Con stock"/"Stock bajo"
        // que seguía encendido de antes (mismo bug que resolvía almVerTodo). Sin esto
        // el backend hacía search AND solo_bajo y el usuario veía resultados
        // incoherentes con lo que pidió. Ver almResetBadges().
        almResetBadges();
        almSuggestHide();
        almCargar();
    };
    window.almBuscarPick = function (texto, idProducto, idsCsv) {
        // Patron placeholder-background: el termino elegido va al value temporalmente
        // para que filtros() -> valActive() lo promueva a data-active + placeholder.
        var inp = el('almFiltroBuscar'); if (inp) inp.value = texto;
        almBuscarPickedId  = idProducto ? parseInt(idProducto, 10) : null;
        // idsCsv: presentaciones agrupadas (misma descripcion). Si viene, el filtro usa
        // id_producto_in con esos IDs exactos en vez del LIKE por texto.
        almBuscarPickedIds = (idsCsv && idsCsv.length) ? idsCsv : null;
        // Nota: las sugerencias ya se limitan a la categoría activa (ver almBuscarSuggest),
        // así que el clic nunca trae un material de otra categoría — no hay que tocar el
        // filtro de categoría aquí.
        // Mismo motivo que almBuscarEnter: un clic en sugerencia pide ver ESE producto
        // puntual — un "Stock bajo" o una unidad de medida puestos de antes podían ocultarlo.
        almSoltarUm();
        almResetBadges();
        almSuggestHide();
        almCargar();
    };
    // Ver el MISMO producto en otro almacén (clic en el sidebar "En otros almacenes").
    // Antes hacía window.location.href → recarga completa de la página. Ahora reusa el
    // flujo AJAX del módulo (preloader + almCargar, igual que cambiar el almacén en el
    // dropdown): fija el producto enfocado y cambia el almacén con selectOption, que
    // dispara 'dropdown-selection' → almCargar (refresca tabla + KPIs + el propio sidebar).
    window.almVerProductoEnAlmacen = function (idAlmacen, nombre, idProducto) {
        // Solo el producto enfocado (sin arrastrar el texto de búsqueda previo), igual
        // que el link viejo que solo llevaba id_almacen + id_producto.
        var inp = el('almFiltroBuscar');
        if (inp) { inp.value = ''; inp.dataset.active = ''; inp.placeholder = inp.dataset.placeholderEmpty || 'Buscar por código o descripción…'; }
        almBuscarPickedId  = idProducto ? parseInt(idProducto, 10) : null;
        almBuscarPickedIds = null;
        // Un "Stock bajo"/"Con stock" pegado del almacén anterior podía ocultar este
        // producto puntual en el nuevo almacén (solo_bajo/solo_con_saldo NO se
        // exceptúan para id_producto — ver filtrarInventario en almacen_local.js). Igual la unidad.
        almSoltarUm();
        almResetBadges();
        window.LectorBarras.iconToggle();
        almSuggestHide();
        if (typeof selectOption === 'function') {
            selectOption('almSelAlmacenDropdown', String(idAlmacen), nombre);
        } else {
            var h = el('almSelAlmacen'); if (h) h.value = idAlmacen;
            almCargar();
        }
    };
    window.almBuscarLimpiar = function () {
        var inp = el('almFiltroBuscar');
        if (inp) {
            inp.value = '';
            inp.dataset.active = '';                                  // borrar el filtro activo
            inp.placeholder = inp.dataset.placeholderEmpty || 'Buscar por código o descripción…';
        }
        almResetPick();
        almSuggestHide();
        almCargar();   // → filtros() sincroniza la "x" y el icono de escanear
    };
    // ── Autocompletado del filtro "Categoría" (lista de categorías ya registradas), mismo look que "Buscar" ──
    window.almCatSuggest = function () {
        almSuggestHide();
        var inp = el('almFiltroCat'), box = el('almFiltroCatSuggest');
        if (!inp || !box) return;
        var lista = (window.almCategoriasLista || []);
        var matches = almSuggestFilter(lista, almNorm(inp.value.trim()), function (c) { return c; }, false);
        var html = matches.map(function (c) {
            // Aquí NO hay id que salve la situación, a diferencia del buscador de productos:
            // lo que se elija viaja tal cual como `categoria=` y el backend filtra con LIKE.
            // Con el replace que BORRABA caracteres, una categoría con &, <, > o comillas se
            // ofrecía ya mutilada y su LIKE no encontraba nada: quedaba inalcanzable desde la
            // sugerencia.
            //
            // escHtml para los DOS (texto y data-pick): el atributo se lee con getAttribute,
            // así que el navegador deshace las entidades y llega el texto original. Con
            // escapeAttrJs se colarían sus backslashes (CABLE 3' → CABLE 3\') y el LIKE
            // volvería a no encontrar nada, que es justo lo que se está arreglando.
            var texto = escHtml(String(c));
            return '<div class="alm-suggest-item" data-pick="' + texto + '"><span class="nom">' + texto + '</span></div>';
        }).join('');
        var empty = '<div class="alm-suggest-empty">' + (lista.length ? 'Sin categorías que coincidan.' : 'No hay categorías registradas.') + '</div>';
        almSuggestApply(box, html, empty);
    };
    // Escribir SOLO refresca la lista de sugerencias — NO dispara la búsqueda en la tabla.
    // La tabla se filtra cuando el usuario (a) elige una sugerencia [almCatPick],
    // (b) pulsa Enter [almCatEnter], o (c) limpia el campo con la X [almCatLimpiar].
    window.almCatInput = function () { window.almCatSuggest(); };
    window.almCatFocus = function () { window.almCatSuggest(); };
    window.almCatEnter = function (ev) {
        if (ev && ev.key !== 'Enter') return;
        if (ev) ev.preventDefault();
        almResetPick(); // filtrar por categoría no debe quedar anulado por un pick exacto pegado
        almResetBadges(); // idem almBuscarEnter: no combinar en silencio con "Stock bajo"/"Con stock"
        almCatSuggestHide();
        almCargar();
    };
    window.almCatPick = function (cat) {
        var inp = el('almFiltroCat'); if (inp) inp.value = cat;
        almResetPick(); // filtrar por categoría no debe quedar anulado por un pick exacto pegado
        almResetBadges(); // idem almBuscarEnter: no combinar en silencio con "Stock bajo"/"Con stock"
        almCatSuggestHide();
        almCargar();
    };
    window.almCatLimpiar = function () {
        var inp = el('almFiltroCat');
        if (inp) {
            inp.value = '';
            inp.dataset.active = '';
            inp.placeholder = inp.dataset.placeholderEmpty || 'Filtrar por categoría…';
        }
        almCatSuggestHide();
        almCargar();
    };

    // ── Filtro de almacén: ahora usa el componente custom-dropdown global (selectOption / dropdown-selection).
    //    El hidden #almSelAlmacen sigue siendo la fuente de verdad que lee filtros(); el listener de abajo
    //    recarga la tabla cuando el usuario elige un almacén distinto.
    window.addEventListener('dropdown-selection', function (e) {
        var id = e.detail && e.detail.dropdownId;
        if (id === 'almSelAlmacenDropdown') {
            // Al cambiar de almacén, DESCARTAR la selección de productos del almacén anterior:
            // una Salida / Nota de Entrega es SIEMPRE de un único almacén, así que arrastrar
            // productos de otro permitiría un movimiento mezclado (los del otro almacén tienen
            // saldo 0 aquí). Se limpia antes de recargar para que la barra flotante y la tabla
            // reflejen solo el almacén nuevo.
            if (typeof window.almSelClear === 'function') window.almSelClear();
            almCargar();
        }
        // (El proyecto del modal "Registrar salida" lo escucha almacen_salida_nota.js.)
        // Unidad de medida del panel "Filtros avanzados".
        if (id === 'almFiltroUmDropdown' && !window.__almUmSilencio) window.almAvanzadoUm();
    });

    // Click en una sugerencia (Buscar / Categoría) / click fuera / Escape — el filtro Almacén ya no usa este sistema.
    document.addEventListener('click', function (e) {
        var item = e.target.closest('#almFiltroBuscarSuggest .alm-suggest-item');
        if (item) {
            e.preventDefault();
            // Item especial "VER TODO EL STOCK" → muestra SOLO los productos con
            // existencias (>0), encendiendo el badge "Con stock". El catálogo completo
            // (incl. stock 0) sigue disponible al pulsar el total "PRODUCTOS" del Consolidado.
            if (item.getAttribute('data-action') === 'ver-todo') {
                almSuggestHide();
                almSoltarUm();
                if (window.almFiltrarConSaldo) window.almFiltrarConSaldo(true);
                return;
            }
            // data-pid → match exacto en el backend; data-pick → texto visible en el input.
            window.almBuscarPick(item.getAttribute('data-pick') || '', item.getAttribute('data-pid') || '', item.getAttribute('data-pids') || '');
            return;
        }
        var catItem = e.target.closest('#almFiltroCatSuggest .alm-suggest-item');
        if (catItem) { e.preventDefault(); window.almCatPick(catItem.getAttribute('data-pick') || ''); return; }
        if (!e.target.closest('.alm-filter')) { almSuggestHide(); almCatSuggestHide(); }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { almSuggestHide(); almCatSuggestHide(); } });

    // El paginador clásico fue reemplazado por auto-carga continua por offset (ver almCargar).
    // ════════════════════════════════════════════════════════════════════════
    //  Selección de productos en la tabla — IGUAL que /admin/equipos:
    //  clic en una fila → se resalta en azul (.selected-row-maquinaria) y aparece
    //  la barra flotante #almBulkBar con el conteo y las acciones.
    //  Las cantidades a sacar/enviar viven AHORA en la propia fila de la tabla:
    //  cada fila tiene un <input.alm-row-cant> que se habilita al seleccionarla. El
    //  valor se guarda en almSeleccion[id].cantidad y sobrevive a recargas del tbody
    //  (paginación/filtros) gracias a almSelApplyToVisible(). El modal #almSalidaModal
    //  ya NO muestra una tabla de productos — solo los campos de la Nota de Entrega.
    // ════════════════════════════════════════════════════════════════════════
    var almSeleccion = {}; // { id_producto: { codigo, nombre, um, saldo, cantidad } }
    // Producto de la última fila cuyo detalle se abrió con el ojo (almMarcarVista). Queda
    // marcada al cerrar el modal; almSelApplyToRows la repone tras cada repintado.
    var almUltimaVista = null;
    // IDs de productos seleccionados que NO tienen cantidad válida en el último intento de
    // "Registrar salida". Sobrevive a recargas del tbody y se limpia cuando el usuario
    // teclea una cantidad válida, deselecciona el producto, o limpia toda la selección.
    var almFaltantes = {};
    // IDs de productos cuya cantidad tecleada EXCEDE el saldo disponible. Misma mecánica
    // que almFaltantes pero distinto motivo de bloqueo: aquí el usuario SÍ puso un número,
    // pero ese número es mayor que el stock del almacén. Mantenemos lo escrito (no recortamos)
    // para que el usuario vea el valor inválido y lo corrija — la fila se pinta de rojo y el
    // modal "Registrar salida" queda bloqueado hasta que la cantidad baje al saldo o menos.
    var almExceden = {};
    // Modo "Ver solo seleccionados" activado desde el contador de la barra flotante. Al
    // (re)activarlo, almToggleSoloSel recarga vía AJAX mandando id_producto_in con la
    // selección actual → el backend devuelve SOLO esos productos. Deseleccionar una fila NO
    // la oculta al instante: queda visible (sin marcar) para poder re-seleccionarla si fue un
    // clic accidental; desaparece recién al volver a pulsar el toggle (nueva recarga). Se
    // desactiva automáticamente al limpiar la selección.
    var almSoloSel = false;
    // Observación que deja el último kit cargado ("KIT 250H × 3 · CHUTO HOWO"): el modal de la
    // salida la pone al abrirse (el usuario puede cambiarla). Se olvida al limpiar la selección,
    // que es también lo que pasa al registrar la salida.
    var almKitMotivo = '';
    function almSelCount() { return Object.keys(almSeleccion).length; }
    function almAplicarFaltantes() {
        document.querySelectorAll('#almTableBody tr.alm-row').forEach(function (tr) {
            var id = tr.getAttribute('data-id-producto');
            tr.classList.toggle('alm-row-missing-cant', !!almFaltantes[id]);
        });
    }
    function almLimpiarFaltante(id) {
        if (!almFaltantes[id]) return;
        delete almFaltantes[id];
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (tr) tr.classList.remove('alm-row-missing-cant');
        almPintarAvisoSalida();
    }
    function almAplicarExceden() {
        document.querySelectorAll('#almTableBody tr.alm-row').forEach(function (tr) {
            var id = tr.getAttribute('data-id-producto');
            tr.classList.toggle('alm-row-exceeds-stock', !!almExceden[id]);
        });
    }
    function almLimpiarExceden(id) {
        if (!almExceden[id]) return;
        delete almExceden[id];
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (tr) tr.classList.remove('alm-row-exceeds-stock');
        almPintarAvisoSalida();
    }
    function almMarcarExceden(id) {
        almExceden[id] = true;
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (tr) tr.classList.add('alm-row-exceeds-stock');
        almPintarAvisoSalida();
    }

    // ── Aviso del número que no tiene ningún producto (#almBuscarAviso) ──
    // «guante 10» sin ningún guante talla 10: se buscó sin el número (AlmacenLocal · buscador) y
    // hay que decirlo, o parecería que todos son talla 10. La búsqueda por parecidos (un error
    // de tipeo) NO se anuncia: el cliente pidió quitar ese aviso (24-11-2026).
    function almPintarAvisoNumeros(sinNumeros) {
        var box = el('almBuscarAviso'); if (!box) return;
        box.innerHTML = window.AlmacenLocal ? window.AlmacenLocal.avisoSinNumeros(sinNumeros) : '';
        box.hidden = !box.innerHTML;
    }

    // ── Aviso de la salida por corregir (#almSalidaAviso) ──
    // Lo enciende almSelAccion al fallar y se repinta con cada corrección (almLimpiar* /
    // almMarcarExceden / almSelRefreshBar) hasta que no queda nada: entonces se apaga solo.
    // Antes era un aviso emergente, que se iba a los segundos y se apilaba al volver a pulsar.
    var almAvisoSalidaActivo = false;
    // Resume cuántos productos tienen cada problema; cuáles son lo dice la tabla, que ya muestra
    // solo los de la salida con el motivo bajo cada caja de cantidad.
    function almPintarAvisoSalida() {
        var box = el('almSalidaAviso'); if (!box) return;
        var falta = 0, supera = 0, sinStock = 0, sinParte = 0;
        Object.keys(almSeleccion).forEach(function (id) { if (almPideParte(id)) sinParte++; });
        Object.keys(almExceden).forEach(function (id) { if (almSeleccion[id]) supera++; });
        Object.keys(almFaltantes).forEach(function (id) {
            var s = almSeleccion[id]; if (!s) return;
            // Sin saldo no hay cantidad que valga: se pide quitarlo, no escribirla.
            if ((parseFloat(s.saldo) || 0) <= 0) sinStock++; else falta++;
        });
        var plural = function (n, uno, varios) { return n === 1 ? uno : n + varios; };
        var partes = [];
        if (sinParte) partes.push('falta la equivalencia en ' + plural(sinParte, '1 producto', ' productos'));
        if (falta) partes.push('falta la cantidad en ' + plural(falta, '1 producto', ' productos'));
        if (supera) partes.push(plural(supera, '1 producto supera', ' productos superan') + ' el stock');
        if (sinStock) partes.push(plural(sinStock, '1 producto sin stock en este almacén (quítalo)', ' productos sin stock en este almacén (quítalos)'));
        if (!partes.length) almAvisoSalidaActivo = false;
        box.hidden = !almAvisoSalidaActivo;
        if (box.hidden) { box.innerHTML = ''; box.removeAttribute('title'); return; }
        var unir = function (l) { return l.length === 1 ? l[0] : l.slice(0, -1).join(', ') + ' y ' + l[l.length - 1]; };
        // UNA sola línea: cuáles son ya lo dice la tabla (filas en rojo con el motivo en su caja
        // de Salida, los mismos textos del ::after de .alm-td-cant). Si no cabe, el texto
        // completo queda en el title.
        var texto = 'No se puede registrar la salida: ' + unir(partes) + '.';
        box.title = texto;
        box.innerHTML = '<i class="material-icons">error_outline</i><div>'
            + '<strong>No se puede registrar la salida:</strong> ' + unir(partes) + '.</div>';
    }
    // Lleva a la fila de un producto por corregir y deja el cursor en su cantidad.
    function almIrAProblema(id) {
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (!tr) return;
        tr.scrollIntoView({ behavior: 'smooth', block: 'center' });
        almEnfocarCantidad(tr, true);
    }

    // Enciende o apaga "ver solo seleccionados": la tabla se recarga con SOLO los productos de
    // la selección (filtros() manda id_producto_in) y el contador de la barra lo marca.
    function almAplicarSoloSel(on) {
        // El reset va ANTES de fijar el estado: descarta el pick exacto para no mandar
        // id_producto e id_producto_in a la vez (query contradictoria + URL incoherente), y
        // de paso apaga este mismo modo — por eso el valor pedido se asigna después, o el
        // reset lo dejaría siempre apagado.
        almResetPick();
        almSoloSel = on;
        // El circulo ambar en el numero (.is-filtering) refleja el estado actual.
        var btn = el('almBulkCounter');
        if (btn) btn.classList.toggle('is-filtering', almSoloSel);
        // Recargar la tabla via AJAX. Cuando solo_sel esta ON, filtros() manda
        // id_producto_in y el backend hace whitelist por esos IDs (ignorando los
        // demas filtros de contenido). Cuando esta OFF, vuelve al filtrado normal.
        almCargar();
        if (almSoloSel) {
            // Llevar al usuario al inicio de la tabla para que vea inmediatamente las filas
            // filtradas (la primera seleccionada). Sin "smooth" para que sea instantáneo.
            var tbody = el('almTableBody');
            if (tbody) tbody.scrollIntoView({ block: 'start' });
        }
    }
    window.almToggleSoloSel = function (e) {
        if (e) { e.preventDefault(); e.stopPropagation(); }
        if (!almSelCount()) { toast('No hay productos seleccionados todavía.', 'error'); return; }
        almAplicarSoloSel(!almSoloSel);
    };
    function almSelRefreshBar() {
        almPintarAvisoSalida();
        var bar = el('almBulkBar'); if (!bar) return;
        var n = almSelCount();
        bar.classList.toggle('active', n > 0);
        var c = el('almBulkCount'); if (c) c.textContent = n;
        // Si la selección quedó vacía y el filtro "solo seleccionados" estaba activo,
        // hay que apagarlo y volver a mostrar todas las filas (la barra se oculta sola).
        if (n === 0 && almSoloSel) {
            almSoloSel = false;
            document.querySelectorAll('#almTableBody tr.alm-row').forEach(function (tr) { tr.style.display = ''; });
            var btn = el('almBulkCounter'); if (btn) btn.classList.remove('is-filtering');
        }
    }
    function almSelMarkRow(tr, on) {
        if (!tr) return;
        tr.classList.toggle('selected-row-maquinaria', !!on);
        // Stepper de cantidad: el input + los dos botones +/− se habilitan en bloque.
        // El estilo "activo" lo aporta la clase .is-active sobre el wrapper (CSS arriba).
        var wrap = tr.querySelector('.alm-cant-stepper');
        var inp  = tr.querySelector('.alm-row-cant');
        // Con varias equivalencias y ninguna elegida, la cantidad espera a que se elija.
        var pide = !!on && almPideParte(tr.getAttribute('data-id-producto'));
        tr.classList.toggle('alm-row-pide-parte', pide);
        if (wrap) wrap.classList.toggle('is-active', !!on && !pide);
        // Desmarcar la fila olvida la equivalencia elegida: al volver a seleccionarla se vuelve
        // a pedir, igual que la cantidad, que se borra aquí abajo.
        if (!on) almRowParteReset(tr);
        if (!inp) return;
        var btns = tr.querySelectorAll('.alm-cant-btn');
        if (on) {
            var id = tr.getAttribute('data-id-producto');
            var s  = id ? almSeleccion[id] : null;
            // Saldo en varios proyectos: la cantidad se escribe en «¿De qué proyecto sale?»
            // (tocar la casilla lo abre) y aquí solo se ve la suma.
            var porProyecto = almFilaPorProyecto(tr);
            inp.disabled = pide;
            inp.readOnly = porProyecto;
            inp.value = (s && s.cantidad != null && s.cantidad !== '') ? s.cantidad : '';
            btns.forEach(function (b) { b.disabled = pide || porProyecto; });
        } else {
            inp.disabled = true;
            inp.value = '';
            btns.forEach(function (b) { b.disabled = true; });
        }
    }
    // Stepper +/−: incrementa/decrementa la cantidad del producto de esa fila. Mínimo 1
    // (no permite 0 ni negativos — el "−" se queda en 1 cuando ya está en 1). El paso es
    // entero porque en general se entregan unidades enteras; si el usuario necesita
    // decimales puede teclearlos directamente en el input. Si la cantidad supera el stock,
    // NO se recorta: se permite teclear/subir el valor y la fila se pinta de rojo
    // (.alm-row-exceeds-stock) para que el usuario vea el error y corrija. El modal de
    // "Registrar salida" queda bloqueado hasta que la cantidad vuelva a ser <= saldo.
    window.almRowCantStep = function (btn, dir) {
        var tr = btn.closest('tr.alm-row'); if (!tr) return;
        var inp = tr.querySelector('.alm-row-cant'); if (!inp || inp.disabled) return;
        var id = tr.getAttribute('data-id-producto');
        var s  = id ? almSeleccion[id] : null; if (!s) return;
        var cur = parseFloat(String(inp.value || '0').replace(',', '.')) || 0;
        var next = cur + (dir > 0 ? 1 : -1);
        // Con menos de 1 (p. ej. 0,5) el «−» no la sube a 1: se queda como está.
        if (next < 1) next = cur > 1 ? 1 : cur;
        inp.value = String(next);
        s.cantidad = String(next);
        var saldo = parseFloat(s.saldo) || 0;
        if (next > saldo) almMarcarExceden(id);
        else              almLimpiarExceden(id);
        if (next > 0)     almLimpiarFaltante(id);
    };
    // Bloquea en el teclado los caracteres prohibidos (signos, "e", letras) para que el
    // input solo acepte dígitos y un único separador decimal. Permite teclas de control
    // (Backspace, Delete, flechas, Tab, Enter, Home/End, copiar/pegar/cortar/seleccionar).
    window.almRowCantKeyDown = function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey) return true;
        var k = e.key || '';
        var control = ['Backspace','Delete','ArrowLeft','ArrowRight','ArrowUp','ArrowDown','Tab','Enter','Home','End','Escape'];
        if (control.indexOf(k) !== -1) return true;
        // Solo dígitos o un único punto/coma decimal.
        if (/^[0-9]$/.test(k)) return true;
        if ((k === '.' || k === ',') && e.target && (e.target.value || '').indexOf('.') === -1 && (e.target.value || '').indexOf(',') === -1) return true;
        e.preventDefault();
        return false;
    };
    // Sanitiza lo pegado: deja solo dígitos y a lo más un punto decimal.
    window.almRowCantPaste = function (e) {
        try {
            var raw = (e.clipboardData || window.clipboardData).getData('text');
            if (raw == null) return true;
            var clean = String(raw).replace(',', '.').replace(/[^0-9.]/g, '');
            var parts = clean.split('.');
            if (parts.length > 2) clean = parts[0] + '.' + parts.slice(1).join('');
            e.preventDefault();
            if (e.target) {
                e.target.value = clean;
                if (typeof window.almRowCantInput === 'function') window.almRowCantInput(e.target);
            }
        } catch (_) {}
        return false;
    };
    // Re-pinta el resaltado azul + estado del input cantidad tras cada recarga AJAX del tbody.
    function almSelApplyToVisible() {
        // Auto-seleccion desde URL (?id_producto=NNN): si es el primer render y la
        // fila del producto pickeado esta en el tbody, la promovemos a almSeleccion
        // antes de marcar las filas. Tras esto, _almPendingAutoSelect se apaga para
        // que clicks de deseleccion posteriores no se reviertan en cada recarga.
        if (_almPendingAutoSelect && almBuscarPickedId) {
            var trPick = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + almBuscarPickedId + '"]');
            if (trPick && !almSeleccion[almBuscarPickedId]) {
                // Mismo camino que el clic en la fila: con varios proyectos pregunta de cuál
                // sale (al elegir queda seleccionada); si no, se selecciona directo.
                if (almSelEnsureRow(trPick)) almSelRefreshBar();
            }
            // Apagar el flag aunque la fila no haya aparecido (ej. backend filtro vacio)
            // — sin esto, el siguiente almCargar() volveria a auto-seleccionar y se
            // perderia la intencion del usuario.
            _almPendingAutoSelect = false;
        }
        almSelApplyToRows(document.querySelectorAll('#almTableBody tr.alm-row'));
        // Foco pendiente (Auditoría, salida por corregir): tras recargar, dejar el teclado listo
        // en el input de cantidad de esa fila (si sigue seleccionada). Se consume UNA vez.
        if (_almPendingFocusId) {
            var trF = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + _almPendingFocusId + '"]');
            _almPendingFocusId = null;
            if (trF && almSeleccion[trF.getAttribute('data-id-producto')]) {
                trF.scrollIntoView({ block: 'center' });
                almEnfocarCantidad(trF);
            }
        }
    }
    // Aplica TODO el estado de una fila (selección azul + última vista + faltante/exceso de
    // stock + filtro "solo seleccionados") en UNA sola pasada por fila. En el scroll-infinito
    // (append) se llama SOLO con las filas recién agregadas — antes se re-iteraba todo
    // el tbody (×4) en cada lote, lo que era O(n²) y congelaba el navegador al cargarse
    // todo el stock.
    function almSelApplyToRows(rows) {
        rows.forEach(function (tr) {
            var id = tr.getAttribute('data-id-producto');
            // Refrescar el saldo CACHEADO de la selección con el del render fresco. Tras una
            // auditoría/movimiento el saldo del servidor cambió, y el control "excede stock" de
            // la salida compara la cantidad contra ESTE saldo cacheado. Sin esto comparaba contra
            // el saldo viejo (antes de auditar) y pintaba la fila de rojo como si la salida
            // excediera, aunque el usuario aún no realiza la salida.
            var sel = almSeleccion[id];
            if (sel) {
                var ds = parseFloat(tr.getAttribute('data-saldo'));
                if (!isNaN(ds)) {
                    sel.saldo = ds;
                    // Re-evaluar el "excede" con el saldo nuevo por si la cantidad ya tecleada
                    // dejó de exceder (o pasó a exceder) tras el cambio de stock.
                    var cant = parseFloat(String(sel.cantidad || '').replace(',', '.'));
                    if (!isNaN(cant) && cant > 0) {
                        if (cant > ds) almExceden[id] = true; else delete almExceden[id];
                    }
                }
            }
            almSelMarkRow(tr, !!almSeleccion[id]);
            tr.classList.toggle('alm-row-vista', id === almUltimaVista);
            tr.classList.toggle('alm-row-missing-cant', !!almFaltantes[id]);
            tr.classList.toggle('alm-row-exceeds-stock', !!almExceden[id]);
            if (almSoloSel && !almSeleccion[id]) tr.style.display = 'none';
            // Re-aplicar el nº de parte elegido (filtros) tras recargas del tbody: resalta el
            // número clickeado en la nueva fila para conservar la elección.
            var psel = almSeleccion[id] && almSeleccion[id].parte;
            if (psel) {
                tr.dataset.parteSel = psel;
                tr.querySelectorAll('.alm-parte-opt').forEach(function (o) {
                    o.classList.toggle('alm-parte-on', o.getAttribute('data-parte') === psel);
                });
            }
        });
    }
    // Selecciona una fila (idempotente): crea su entrada en almSeleccion, la marca y enfoca
    // el input de cantidad. Si ya estaba seleccionada NO hace nada (nunca deselecciona).
    // Fuente única de la lógica de "seleccionar" — la usan el clic en la fila y el clic en un
    // número de parte. Devuelve true si quedó seleccionada; false si espera a que se elija el
    // proyecto en el modal «¿De qué proyecto sale?» (almBolsaAceptar la selecciona entonces).
    function almSelEnsureRow(tr) {
        var id = tr.getAttribute('data-id-producto'); if (!id) return false;
        if (almSeleccion[id]) return true;
        // «¿De qué proyecto sale?» solo cuando hay de dónde elegir: con el saldo en UN solo
        // proyecto (o solo en la común) el modal mostraba una única opción y había que tocarla
        // igual. Esa bolsa se toma sola.
        var bolsas = almBolsasDeFila(tr);
        if (bolsas.length > 1) { almPedirBolsa(tr); return false; }
        almSeleccion[id] = almSelNuevaEntrada(tr);
        if (bolsas.length === 1) almSeleccion[id].bolsa = String(parseInt(bolsas[0].f, 10));
        almSelMarkRow(tr, true);
        almEnfocarCantidad(tr);
        return true;
    }
    // Entrada de almSeleccion para una fila. Fuente única: la usan el clic en la fila y la
    // auto-selección por URL (?id_producto=).
    function almSelNuevaEntrada(tr) {
        return {
            codigo: tr.getAttribute('data-codigo') || '',
            nombre: tr.getAttribute('data-nombre') || '',
            um:     tr.getAttribute('data-um') || '',
            saldo:  parseFloat(tr.getAttribute('data-saldo') || '0') || 0,
            cantidad: '',
            // Equivalencias (filtros): con más de una hay que elegir cuál se entrega.
            partes: (tr.getAttribute('data-equiv') || '').split('|').filter(Boolean).length,
            // Nº de parte a entregar: el elegido en la fila, o el único que tenga. Vacío en
            // productos sin equivalencias y en los de varias hasta que se elija.
            parte:  tr.getAttribute('data-parte-sel') || '',
            // Proyecto del que se descuenta (ID_FRENTE; 0 = saldo común). Vacío = sin elección:
            // el almacén no separa por proyecto, o el producto sale de varios (ver reparto).
            bolsa:  '',
            // Sale de VARIOS proyectos: [{f: frente, q: cantidad}], escrito en el modal
            // «¿De qué proyecto sale?»; cantidad es la suma. null = un solo proyecto (bolsa).
            reparto: null,
            // DESTINO del renglón (solo nota horizontal), escrito en el modal de salida.
            destino: '',
        };
    }
    // Reparto por proyecto de una fila ([{f: frente, n: nombre, q: cantidad, c: común}]). Solo
    // lo traen las filas con saldo de un almacén que separa por proyecto (data-bolsas, ver
    // partials/table_rows).
    function almBolsasDeFila(tr) {
        var raw = tr && tr.getAttribute('data-bolsas');
        if (!raw) return [];
        try { return JSON.parse(raw) || []; } catch (e) { return []; }
    }
    // ¿La cantidad de esta fila se escribe en el modal «¿De qué proyecto sale?»? Sí cuando el
    // saldo está en varios proyectos: la casilla de la fila solo muestra la suma.
    function almFilaPorProyecto(tr) { return almBolsasDeFila(tr).length > 1; }
    // Clic en la casilla de cantidad (corta la propagación para no desmarcar la fila): si es la
    // suma de varios proyectos (solo lectura), abre su modal para cambiarla. El resto de la
    // celda lo atiende el clic de la fila.
    window.almRowCantClick = function (inp) {
        var tr = inp.readOnly && inp.closest('tr.alm-row');
        if (tr && almSeleccion[tr.getAttribute('data-id-producto')]) almPedirBolsa(tr);
    };
    // Fila que espera el modal «¿De qué proyecto sale?».
    var almBolsaFila = null;
    // Abre el modal con cuánto tiene cada proyecto del producto y una casilla para lo que sale de
    // cada uno, con lo ya escrito si la fila estaba seleccionada. La fila NO cambia hasta
    // Aceptar (almBolsaAceptar), así que cerrar con la X la deja como estaba.
    function almPedirBolsa(tr) {
        var esc = window.escapeHtml, um = esc(tr.getAttribute('data-um') || '');
        var s = almSeleccion[tr.getAttribute('data-id-producto')];
        var previo = {};
        if (s && s.reparto) s.reparto.forEach(function (r) { previo[r.f] = r.q; });
        else if (s && s.bolsa !== '' && s.cantidad !== '') previo[s.bolsa] = s.cantidad;
        almBolsaFila = tr;
        el('almBolsaProducto').innerHTML = '<b>' + esc(tr.getAttribute('data-codigo') || '') + '</b> · ' + esc(tr.getAttribute('data-nombre') || '');
        var lista = el('almBolsaLista');
        lista.innerHTML = almBolsasDeFila(tr).map(function (b) {
            var f = String(parseInt(b.f, 10));
            return '<div class="alm-aj-bolsa">'
                + '<span class="nom' + (b.c ? ' comun' : '') + '" title="' + esc(b.n) + '">' + esc(b.n) + '</span>'
                + '<span class="qty">' + formatNum(b.q) + (um ? ' ' + um : '') + '</span>'
                + '<input type="number" min="0" step="any" class="alm-bolsa-cant" placeholder="—"'
                + ' data-frente="' + f + '" data-max="' + (parseFloat(b.q) || 0) + '" data-nombre="' + esc(b.n) + '"'
                + ' value="' + (previo[f] != null ? esc(String(previo[f])) : '') + '" aria-label="Sale de ' + esc(b.n) + '">'
                + '</div>';
        }).join('');
        showErr('almBolsaError', '');
        lista.oninput = function () { showErr('almBolsaError', ''); };
        lista.onkeydown = function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); window.almBolsaAceptar(); } };
        almOpen('almBolsaModal');
        var inps = lista.querySelectorAll('input');
        var primero = [].filter.call(inps, function (i) { return i.value !== ''; })[0] || inps[0];
        if (primero) setTimeout(function () { try { primero.focus(); primero.select(); } catch (e) {} }, 30);
    }
    // Aceptar: lo escrito en cada proyecto pasa a la fila, que queda seleccionada — un proyecto
    // queda como su bolsa, varios como reparto, y la cantidad es la suma. Ninguno puede pasar de
    // lo que tiene ese proyecto. Si mientras tanto se repintó la tabla, se busca la fila nueva.
    window.almBolsaAceptar = function () {
        var tr = almBolsaFila; if (!tr) { almCerrar('almBolsaModal'); return; }
        var um = tr.getAttribute('data-um') || '';
        var reparto = [], total = 0;
        var inps = document.querySelectorAll('#almBolsaLista .alm-bolsa-cant');
        for (var i = 0; i < inps.length; i++) {
            // Lo que el navegador no entiende como número (p. ej. "1,5" según el idioma) llega
            // como '' y se saltaba en silencio: la salida salía con menos.
            if (inps[i].validity && inps[i].validity.badInput) {
                showErr('almBolsaError', 'Revisa la cantidad de ' + inps[i].getAttribute('data-nombre') + ': usa punto para los decimales.');
                inps[i].focus(); return;
            }
            var raw = String(inps[i].value).replace(',', '.').trim();
            if (raw === '') continue;
            var q = parseFloat(raw), max = parseFloat(inps[i].getAttribute('data-max')) || 0;
            if (isNaN(q) || q < 0) { showErr('almBolsaError', 'La cantidad debe ser un número mayor o igual a 0.'); inps[i].focus(); return; }
            if (q > max + 0.0005) {
                showErr('almBolsaError', inps[i].getAttribute('data-nombre') + ' solo tiene ' + formatNum(max) + (um ? ' ' + um : '') + '.');
                inps[i].focus(); return;
            }
            if (q > 0) { reparto.push({ f: inps[i].getAttribute('data-frente'), q: q }); total += q; }
        }
        if (!reparto.length) { showErr('almBolsaError', 'Escribe cuánto sale de al menos un proyecto.'); return; }
        almBolsaFila = null;
        almCerrar('almBolsaModal');
        var id = tr.getAttribute('data-id-producto');
        if (!tr.isConnected) tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (!tr) return;
        var s = almSeleccion[id] || (almSeleccion[id] = almSelNuevaEntrada(tr));
        s.cantidad = String(Math.round(total * 1000) / 1000);
        s.bolsa    = reparto.length === 1 ? reparto[0].f : '';
        s.reparto  = reparto.length > 1 ? reparto : null;
        almLimpiarFaltante(id); almLimpiarExceden(id);
        almSelMarkRow(tr, true);
        if (almPideParte(id)) almPedirParte(tr);
        almSelRefreshBar();
    };
    // Quita la equivalencia elegida de una fila con varias (con una sola no hay nada que elegir).
    function almRowParteReset(tr) {
        if ((tr.getAttribute('data-equiv') || '').split('|').filter(Boolean).length < 2) return;
        tr.dataset.parteSel = '';
        tr.querySelectorAll('.alm-parte-opt.alm-parte-on').forEach(function (o) { o.classList.remove('alm-parte-on'); });
    }
    // ¿Falta elegir la equivalencia de este producto seleccionado?
    function almPideParte(id) {
        var s = id ? almSeleccion[id] : null;
        return !!s && s.partes > 1 && !s.parte;
    }
    // Hace destellar los números de parte de la fila: "elige uno primero".
    function almPedirParte(tr) {
        var l = tr.querySelector('.alm-parte-list'); if (!l) return;
        l.classList.remove('alm-parte-pulso'); void l.offsetWidth; l.classList.add('alm-parte-pulso');
    }
    // Deja el cursor en la cantidad de la fila; si falta la equivalencia, la pide en su lugar.
    // Único punto por el que se vuelve a habilitar y enfocar la caja fuera de almSelMarkRow.
    function almEnfocarCantidad(tr, seleccionar) {
        if (almPideParte(tr.getAttribute('data-id-producto'))) { almPedirParte(tr); return; }
        var inp = tr.querySelector('.alm-row-cant'); if (!inp || almFilaPorProyecto(tr)) return;
        inp.disabled = false;
        setTimeout(function () { try { inp.focus(); if (seleccionar) inp.select(); } catch (e) {} }, 30);
    }
    // Clic en un número de parte de la descripción: lo marca como el que se ENTREGA (resalta
    // dentro de la fila), lo guarda en la fila y en almSeleccion, y SELECCIONA la fila si no
    // lo estaba. Cada número de parte lleva data-no-toggle (su clic no pasa por el handler
    // genérico de la fila), así que sin esto tocar un número no seleccionaba nada. El hueco y los
    // separadores de la línea no llevan la marca: ahí el clic selecciona la fila como en el resto.
    window.almRowPartePick = function (el) {
        var tr = el.closest('tr.alm-row'); if (!tr) return;
        var id = tr.getAttribute('data-id-producto');
        var parte = el.getAttribute('data-parte') || '';
        tr.querySelectorAll('.alm-parte-opt').forEach(function (o) { o.classList.toggle('alm-parte-on', o === el); });
        tr.dataset.parteSel = parte;
        if (!almSeleccion[id]) { almSelEnsureRow(tr); almSelRefreshBar(); return; }
        // Ya seleccionada (p. ej. esperando la equivalencia): se habilita la cantidad.
        almSeleccion[id].parte = parte;
        almSelMarkRow(tr, true);
        almEnfocarCantidad(tr);
        almSelRefreshBar();
    };
    window.almSelClear = function (e) {
        if (e) { e.preventDefault(); e.stopPropagation(); }
        almSeleccion = {};
        almFaltantes = {};
        almExceden = {};
        almKitMotivo = '';
        // La tabla filtrada la trajo el servidor (id_producto_in): con solo mostrar las filas
        // quedaría con los que estaban seleccionados. El botón Limpiar la recarga entera; los
        // demás llamados (cambio de almacén, salida registrada) ya recargan por su cuenta.
        var recargar = !!e && almSoloSel;
        almSoloSel = false; // sin selección, el filtro local no tiene sentido
        document.querySelectorAll('#almTableBody tr.alm-row').forEach(function (tr) {
            almSelMarkRow(tr, false);
            tr.classList.remove('alm-row-missing-cant');
            tr.classList.remove('alm-row-exceeds-stock');
            tr.style.display = '';
        });
        var btn = el('almBulkCounter'); if (btn) btn.classList.remove('is-filtering');
        almSelRefreshBar();
        if (recargar) almCargar();
    };
    // Carga en la salida los materiales de un kit (Acciones → Kits, js/maquinaria/almacen_kits.js):
    // lineas = [{id_producto, cantidad}], con la cantidad YA multiplicada por los kits. Es lo
    // mismo que seleccionar cada fila a mano: trae las filas del almacén actual aunque no estén
    // en pantalla (id_producto_in), crea cada entrada con almSelNuevaEntrada y, si el producto ya
    // estaba en la salida, SUMA. Con el saldo en un solo proyecto la bolsa se toma sola, igual
    // que al tocar la fila (almSelEnsureRow); con varios queda sin elegir: sale del proyecto
    // destino y la común, y si no alcanza el servidor dice qué proyecto tiene saldo para que se
    // elija en la fila. El nº de parte, cuando hay varios, lo pide la fila como siempre. Termina mostrando solo lo
    // seleccionado. Resuelve con { sinParte, noEstan } (cuántos piden parte / no llegaron).
    window.almKitCargarEnSalida = function (lineas, motivo) {
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para registrar movimientos de inventario.')) return Promise.reject(new Error('permiso'));
        var idAlm = almSelAlmacenActual();
        if (!idAlm) { toast('Elige primero el almacén del que sale el material.', 'error'); return Promise.reject(new Error('almacen')); }
        return almVista()
            .then(function (vista) {
                var filas = document.createElement('tbody');
                filas.innerHTML = window.AlmacenLocal.inventario(vista, {
                    id_almacen: idAlm, solo_filas: '1',
                    id_producto_in: lineas.map(function (l) { return l.id_producto; }).join(','),
                }, 0, POR_DEFECTO).html;
                var res = { sinParte: 0, noEstan: 0 };
                lineas.forEach(function (l) {
                    var id = String(l.id_producto);
                    var tr = filas.querySelector('tr.alm-row[data-id-producto="' + id + '"]');
                    if (!tr) { res.noEstan++; return; }
                    var s = almSeleccion[id] || (almSeleccion[id] = almSelNuevaEntrada(tr));
                    var previa = parseFloat(String(s.cantidad || '').replace(',', '.')) || 0;
                    s.cantidad = String(Math.round((previa + Number(l.cantidad)) * 1000) / 1000);
                    // La suma ya no es la del reparto por proyecto: se vuelve a elegir la bolsa.
                    if (s.reparto) { s.reparto = null; s.bolsa = ''; }
                    var bolsas = almBolsasDeFila(tr);
                    if (s.bolsa === '' || s.bolsa == null) s.bolsa = bolsas.length === 1 ? String(parseInt(bolsas[0].f, 10)) : '';
                    delete almFaltantes[id];
                    if (almPideParte(id)) res.sinParte++;
                });
                almKitMotivo = String(motivo || '').slice(0, 200);
                almSelRefreshBar();
                almAplicarSoloSel(true);
                return res;
            });
    };
    // Handler del input de cantidad en cada fila — guarda en almSeleccion (sobrevive a
    // recargas del tbody). Sanitiza (sin letras ni negativos) PERO NO recorta al stock:
    // si el usuario teclea más que el saldo disponible, dejamos el valor tal cual y
    // pintamos la fila en rojo (.alm-row-exceeds-stock). El bloqueo del modal "Registrar
    // salida" se hace en almSelAccion(); aquí solo marcamos visualmente el error para que
    // el usuario vea exactamente qué número tecleó y pueda corregirlo sin perder dígitos.
    window.almRowCantInput = function (inp) {
        var tr = inp.closest('tr.alm-row'); if (!tr) return;
        var id = tr.getAttribute('data-id-producto'); if (!id) return;
        var s  = almSeleccion[id]; if (!s) return;

        // Sanitizar: dejar solo dígitos y un único punto decimal.
        var raw = String(inp.value == null ? '' : inp.value).replace(',', '.');
        raw = raw.replace(/[^0-9.]/g, '');
        var parts = raw.split('.');
        if (parts.length > 2) raw = parts[0] + '.' + parts.slice(1).join('');

        if (raw !== inp.value) inp.value = raw;
        s.cantidad = raw;

        var c = parseFloat(raw);
        var saldo = parseFloat(s.saldo) || 0;
        // Marcar/desmarcar exceso de stock. Solo aplica si tecleó un número finito > 0,
        // de lo contrario es "faltante" — esa otra condición la chequea almSelAccion al
        // intentar abrir el modal (no queremos pintar rojo apenas se vacía el input).
        if (isFinite(c) && c > 0 && c > saldo) almMarcarExceden(id);
        else                                   almLimpiarExceden(id);
        // Si ahora la cantidad es válida (mayor que cero), limpiar el resaltado rojo "faltante".
        if (isFinite(c) && c > 0) almLimpiarFaltante(id);
    };
    // Panel lateral "En otros almacenes" del producto de la fila tocada, sin recargar la tabla:
    // con varias filas de búsqueda es la forma de saber si ese producto hay en otro almacén.
    // _almOtrosId = el producto que enseña el panel (null = la distribución por categoría).
    var _almOtrosId = null;
    function almPanelOtros(idProducto) {
        var dc = el('almDistribucionContainer'); if (!dc || !idProducto) return;
        _almOtrosId = idProducto;
        var idAlm = almSelAlmacenActual();
        almVista().then(function (vista) {
            if (_almOtrosId !== idProducto || !vista.estado.listo) return;   // manda el último toque
            dc.innerHTML = window.AlmacenLocal.panelOtros(vista, idProducto, idAlm);
        });
    }
    // Clic en una fila de la tabla → toggle de selección. Ignora clics sobre botones / inputs
    // (incluido el input .alm-row-cant que va dentro de un td[data-no-toggle]), salvo la celda de
    // cantidad de una fila sin marcar, que la selecciona.
    document.addEventListener('click', function (e) {
        var tr = e.target.closest('#almTableBody tr.alm-row');
        if (!tr) return;
        // La columna de la FOTO no selecciona: la foto abre su visor y el resto de la celda (el
        // hueco alrededor, o el icono de "sin foto") no hace nada. Antes cualquier toque ahí
        // marcaba la fila y abría «¿De qué proyecto sale?».
        if (e.target.closest('.alm-td-foto')) return;
        if (tr.classList.contains('alm-row-pide-parte') && e.target.closest('.alm-td-cant')) { almPedirParte(tr); return; }
        var id = tr.getAttribute('data-id-producto'); if (!id) return;
        // Ya marcada y con saldo en varios proyectos, la cantidad se cambia en su modal.
        if (almSeleccion[id] && almFilaPorProyecto(tr) && e.target.closest('.alm-td-cant')) { almPedirBolsa(tr); return; }
        // La celda de cantidad de una fila SIN marcar la selecciona: en el teléfono es media
        // tarjeta y el toque se perdía (ni selección, ni modal de proyecto, ni panel, y el toque
        // siguiente quedaba desfasado). Ya marcada, esa celda es para escribir la cantidad.
        var cantidadLibre = !almSeleccion[id] && e.target.closest('.alm-td-cant');
        if (!cantidadLibre) {
            if (e.target.closest('[data-no-toggle]')) return;
            if (e.target.closest('button') || e.target.closest('a') || e.target.closest('input') || e.target.closest('select') || e.target.closest('.custom-dropdown')) return;
        }
        if (almSeleccion[id]) { delete almSeleccion[id]; almSelMarkRow(tr, false); almLimpiarFaltante(id); almLimpiarExceden(id); }
        else almSelEnsureRow(tr);
        // En modo "Ver solo seleccionados" NO re-ocultamos la fila al deseleccionar: queda
        // visible (sin marcar) para poder volver a seleccionarla si el clic fue accidental.
        // La fila desaparece recién al volver a pulsar el toggle (recarga → almSelApplyToRows).
        almPanelOtros(id);
        almSelRefreshBar();
    });
    function almSelAlmacenActual() { var s = el('almSelAlmacen'); return s ? s.value : ''; }
    // Único botón de la barra flotante: abre el modal Nota de Entrega.
    // Salida con productos por corregir: la tabla pasa a mostrar SOLO los productos de la salida
    // —como el contador de la barra— para que ninguno quede fuera del filtro que hubiera, el
    // aviso fijo de arriba dice qué falta, cada caja de cantidad marca el suyo y el cursor va a
    // la cantidad del primero.
    function almMostrarProblemasSalida(primerId) {
        almAvisoSalidaActivo = true;
        almPintarAvisoSalida();
        var box = el('almSalidaAviso');
        if (box) { box.classList.remove('alm-aviso-sacude'); void box.offsetWidth; box.classList.add('alm-aviso-sacude'); }
        if (!almSoloSel) {
            _almPendingFocusId = primerId;   // lo consume almSelApplyToVisible al recargar
            almAplicarSoloSel(true);
            return;
        }
        almIrAProblema(primerId);
    }
    // El backend decide si es SALIDA (consumo en el mismo almacén) o TRASPASO (envío
    // a otro almacén) según el frente destino elegido en el formulario.
    window.almSelAccion = function () {
        if (!almSelCount()) { toast('Selecciona al menos un producto (clic en su fila).', 'error'); return; }
        // Guard de permiso: registrar una salida exige la clave 'almacen.movimiento'
        // (mismo patrón que el modal de Auditoría). Sin la clave no se abre el modal.
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para registrar movimientos de inventario.')) return;
        var idAlm = almSelAlmacenActual();
        if (!idAlm) { toast('No hay un almacén seleccionado.', 'error'); return; }
        // Bloquear apertura del modal si alguna fila seleccionada (a) excede el stock o
        // (b) no tiene cantidad válida. Las dos se marcan en su fila de forma persistente
        // (sobrevive a recargas/filtros) hasta que el usuario corrija — teclee una cantidad
        // <= saldo, deseleccione el producto, o limpie toda la selección — y el aviso fijo
        // de arriba dice qué corregir en cada una.
        //
        // Un input vacío NO marca exceso, así que ningún producto cae en los dos casos.
        almExceden = {};
        almFaltantes = {};
        var exceden = [];   // ids de producto, en cada lista
        var faltan  = [];
        // Sin cantidad + sin saldo: no es que el usuario "olvidara" escribirla, es que no hay
        // nada que sacar. Se separa de `faltan` para no pedirle una cantidad que ningún valor
        // válido podría satisfacer (cualquier c > 0 caería luego en `exceden`).
        var sinSaldo = [];
        var sinParte = [];   // varias equivalencias y ninguna elegida (la cantidad aún no se pudo poner)
        Object.keys(almSeleccion).forEach(function (id) {
            var s = almSeleccion[id] || {};
            if (almPideParte(id)) { sinParte.push(id); return; }
            var c = parseFloat(String(s.cantidad == null ? '' : s.cantidad).replace(',', '.').trim());
            var saldo = parseFloat(s.saldo) || 0;
            if (!isFinite(c) || c <= 0) {
                (saldo <= 0 ? sinSaldo : faltan).push(id);
                almFaltantes[id] = true;
            } else if (c > saldo) {
                exceden.push(id);
                almExceden[id] = true;
            }
        });
        // Repintar SIEMPRE: si el usuario corrigió antes de pulsar el botón, las marcas rojas
        // antiguas se borran solas; si quedan errores, se vuelven a pintar las filas afectadas.
        almAplicarFaltantes();
        almAplicarExceden();
        // Primero la equivalencia (sin ella no se puede escribir la cantidad), luego el exceso,
        // sin saldo y por último sin cantidad: a un producto sin saldo no se le pide una
        // cantidad que ningún valor podría satisfacer.
        var problemas = sinParte.concat(exceden, sinSaldo, faltan);
        if (problemas.length) {
            almMostrarProblemasSalida(problemas[0]);
            return;
        }
        // Detrás del modal, la tabla con SOLO lo que sale (como cuando hay algo por corregir).
        if (!almSoloSel) almAplicarSoloSel(true);
        window.almAbrirSalidaModal(idAlm);
    };

    // ── Campo "Categoría" del modal de producto: desplegable de categorías ya registradas + "escribir una nueva" ──
    // Es un <input> normal (puedes teclear cualquier cosa) con un caret que abre la lista de
    // categorías existentes. Si lo que escribes no está en la lista, aparece "Usar nueva categoría: …"
    // y al guardar el producto esa categoría queda registrada (la lista se deriva de productos_inventario).
    function almProdCatHide() {
        var b = el('almProdCatSuggest'); if (b) b.classList.remove('open');
        var c = el('almProdCatCaret');   if (c) c.classList.remove('open');
    }
    // forceAll = true → muestra TODAS las categorías ignorando el texto actual (lo usan el caret y el focus).
    window.almProdCatSuggest = function (forceAll) {
        var inp = el('almProdCategoria'), box = el('almProdCatSuggest'), caret = el('almProdCatCaret');
        if (!inp || !box) return;
        var term = almNorm(inp.value.trim());
        var matches = almSuggestFilter(window.almCategoriasLista, term, function (c) { return c; }, !!forceAll);
        // Solo categorias existentes; el usuario puede escribir una nueva y se guardara al crear el producto.
        var html = matches.map(function (c) {
            var sel = almNorm(c) === term ? ' si-sel' : '';
            return '<div class="si-item' + sel + '" data-cat="' + escHtml(c) + '">' + escHtml(c) + '</div>';
        }).join('');
        almSuggestApply(box, html, '<div class="alm-suggest-empty">Sin coincidencias. Escribe para crear una nueva categoría.</div>');
        if (caret) caret.classList.add('open');
    };
    window.almProdCatToggle = function (e) {
        if (e) { e.preventDefault(); e.stopPropagation(); }
        var box = el('almProdCatSuggest');
        if (box && box.classList.contains('open')) { almProdCatHide(); return; }
        window.almProdCatSuggest(true);
        var inp = el('almProdCategoria'); if (inp) inp.focus();
    };
    window.almProdCatPick = function (cat) {
        var inp = el('almProdCategoria'); if (inp) inp.value = cat; almProdCatHide();
        // Re-sincroniza la visibilidad del campo de Equivalencias: solo aplica a FILTROS.
        // El oninput ya lo hace al teclear; aquí lo hacemos al ELEGIR del dropdown / Enter,
        // si no, cambiar la categoría por la lista dejaba el campo mostrado/oculto de forma
        // incoherente (las equivalencias son SOLO para la lógica de los filtros).
        if (window.almProdEquivSyncVisible) window.almProdEquivSyncVisible();
    };

    // Delegación: click en una opción de la lista / click fuera del campo lo cierra.
    document.addEventListener('click', function (e) {
        var item = e.target.closest('#almProdCatSuggest .si-item');
        if (item) { e.preventDefault(); window.almProdCatPick(item.getAttribute('data-cat') || ''); return; }
        // No cerrar si el click fue dentro del propio campo (input + caret + lista,
        // que ahora vive DENTRO de .alm-cat-field — por eso un solo closest cubre todo).
        if (!e.target.closest('.alm-cat-field')) almProdCatHide();
    });
    // Enter dentro del input → si hay coincidencia exacta o "nueva", la fija y cierra.
    var _almProdCatInp = el('almProdCategoria');
    if (_almProdCatInp) _almProdCatInp.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); window.almProdCatPick(this.value.trim()); }
        else if (e.key === 'Escape') { almProdCatHide(); }
    });

    // ── Campo "Unidad de Medida" del modal de producto: autocomplete con las UMs ya registradas ──
    // Permite seleccionar una UM existente o escribir una nueva libremente.
    function almProdUmHide() {
        var b = el('almProdUmSuggestBox'); if (b) b.classList.remove('open');
    }
    window.almProdUmSuggest = function (forceAll) {
        var inp = el('almProdUm'), box = el('almProdUmSuggestBox');
        if (!inp || !box) return;
        var term = almNorm(inp.value.trim());
        var lista = (window.almUnidadesMedida || []);
        var matches = almSuggestFilter(lista, term, function (u) { return u; }, !!forceAll);
        // Solo lista las UMs existentes; si el usuario escribe una nueva, queda en el
        // input tal cual y se guarda al crear el producto — no se ofrece como sugerencia.
        var html = matches.map(function (u) {
            var sel = almNorm(u) === term ? ' si-sel' : '';
            return '<div class="si-item' + sel + '" data-um="' + escHtml(u) + '">' + escHtml(u) + '</div>';
        }).join('');
        almSuggestApply(box, html, '<div class="alm-suggest-empty">Sin coincidencias.</div>');
    };
    // Delegación de clic para las opciones del autocomplete de UM
    document.addEventListener('click', function (e) {
        var item = e.target.closest('#almProdUmSuggestBox .si-item');
        if (item) {
            e.preventDefault();
            var inp = el('almProdUm');
            if (inp) inp.value = item.getAttribute('data-um') || '';
            almProdUmHide();
            return;
        }
        if (!e.target.closest('#almProdUm') && !e.target.closest('#almProdUmSuggestBox')) almProdUmHide();
    });
    var _almProdUmInp = el('almProdUm');
    if (_almProdUmInp) _almProdUmInp.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') almProdUmHide();
    });

    // ── modales ──
    // almOpen (no `open`): `open` a secas sombreaba window.open en todo el IIFE — foot-gun
    // para cualquier uso futuro de window.open dentro del closure. Renombrado explícito.
    function almOpen(id)  { var m = el(id); if (m) m.classList.add('open'); }
    window.almCerrar = function (id) { var m = el(id); if (m) m.classList.remove('open'); };
    // El cierre por clic en el backdrop fue removido por preferencia del usuario:
    // cada modal tiene su propio botón "✕" / "Cancelar". Escape sí lo sigue cerrando.
    // Caso especial: el modal #almPreviewModal tiene cleanup propio (revoca el blob
    // URL del PDF y reabre el modal de salida) — delegamos en almPreviewCerrar para
    // no filtrar memoria ni dejar al usuario sin camino de vuelta a la edicion.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        // El visor de la foto va encima de todo: Escape lo cierra a él solo.
        var visor = el('almVisorFoto');
        if (visor && visor.classList.contains('abierto')) { window.almCerrarFoto(); return; }
        var preview = el('almPreviewModal');
        if (preview && preview.classList.contains('open') && typeof window.almPreviewCerrar === 'function') {
            window.almPreviewCerrar();
            return; // almPreviewCerrar ya manejo el cleanup + reabrir salida; no cerrar mas.
        }
        // Detalles del producto: cerrar con Escape también devuelve el foco al input de
        // cantidad de la fila seleccionada (mismo criterio que la "✕", vía almDetalleCerrar).
        var detalle = el('almDetalleModal');
        if (detalle && detalle.classList.contains('open') && typeof window.almDetalleCerrar === 'function') {
            window.almDetalleCerrar();
            return;
        }
        // Nuevo/Editar almacén: mismo criterio que los dos de arriba. Si se llegó desde
        // "Gestionar almacenes", Escape tiene que devolver ahí igual que la ✕ y el Cancelar
        // — si no, cerraría a secas y dejaría la bandera almDesdeGestionar encendida para
        // la próxima vez (ver almCerrarAlmacenModal).
        var nuevoAlm = el('almAlmacenModal');
        if (nuevoAlm && nuevoAlm.classList.contains('open') && typeof window.almCerrarAlmacenModal === 'function') {
            window.almCerrarAlmacenModal();
            return;
        }
        document.querySelectorAll('.alm-modal-overlay.open').forEach(function (m) { m.classList.remove('open'); });
    });

    // ── Botón "Acciones" (dropdown estilo /admin/equipos) ──
    window.almToggleAcciones = function (e) {
        if (e) e.stopPropagation();
        var m = el('almAccionesMenu'); if (!m) return;

        // Cerrar los demás filtros estándar si están abiertos
        if (typeof window.closeAllDropdowns === 'function') window.closeAllDropdowns();
        document.querySelectorAll('.custom-dropdown.active').forEach(d => d.classList.remove('active'));
        document.querySelectorAll('.dropdown-content').forEach(d => d.style.display = '');
        // Mutex con los paneles de sugerencias (Buscar / Categoría): si estaban
        // abiertos los cerramos ahora — no debe haber dos overlays a la vez.
        almSuggestHide();
        almCatSuggestHide();
        var adv = el('almAdvPanel'); if (adv) adv.style.display = 'none';

        m.style.display = (m.style.display === 'block') ? 'none' : 'block';
    };
    // El panel de filtros avanzados se cierra con un clic fuera o cuando el foco sale de él
    // (Tab / "siguiente" del teclado del teléfono): un desplegable a la vez.
    function almCerrarAvanzadoSiFuera(e) {
        var adv = el('almAdvPanel'), t = e.target;
        if (adv && adv.style.display === 'block' && t && t.closest && !t.closest('#almAdvPanel') && !t.closest('#almAdvBtn')) {
            adv.style.display = 'none';
        }
    }
    document.addEventListener('focusin', almCerrarAvanzadoSiFuera);
    document.addEventListener('click', function (e) {
        almCerrarAvanzadoSiFuera(e);
        var m = el('almAccionesMenu');
        if (m && m.style.display === 'block') {
            // Cerrar si hace clic fuera, o si hace clic en cualquier otro botón de filtro (dropdown-trigger)
            if (!e.target.closest('#almAccionesMenu') && !e.target.closest('#almBtnAcciones') || e.target.closest('.dropdown-trigger')) {
                m.style.display = 'none';
            }
        }
    });
    window.almAccion = function (which) {
        var m = el('almAccionesMenu'); if (m) m.style.display = 'none';
        switch (which) {
            // Ya no hay case 'almacen': crear almacén se pide desde el botón de "Gestionar
            // almacenes" (almBtnNuevoAlmacen), que llama directo a window.almAbrirAlmacen.
            case 'admin':    if (window.almAbrirAdminAlmacenes) window.almAbrirAdminAlmacenes(); break;
            case 'producto': if (window.almAbrirProducto)       window.almAbrirProducto();       break;
            case 'export': almPreguntarExcel(); break;
        }
    };

    // Excel del inventario (22-12-2026): antes de bajar se pregunta qué se quiere —
    //   · «Todo el catálogo»: todas las descripciones (las de stock 0 también), sin filtros,
    //     con el stock del almacén elegido (incluir_cero=1).
    //   · «Solo con stock»: lo de siempre, los productos que filtra la tabla con saldo > 0.
    // Modal propio (#almExcelModal, index.blade.php) con la X arriba como los demás del módulo:
    // cerrarlo no baja nada.
    function almExportar(catalogo) {
        almCerrar('almExcelModal');
        // Los ids los resuelve la copia local, puesta al día en este momento, con filtros()
        // —la única fuente de verdad de los filtros activos— y el servidor arma el archivo con
        // esos ids y el stock de la base.
        window.exportarDesdeCopia('almacen', function (vista) {
            var f = Object.fromEntries(filtros());
            if (catalogo) f = { id_almacen: f.id_almacen, ver_todo: '1' };
            var fd = new FormData();
            fd.append('id_almacen', val('almSelAlmacen'));
            fd.append('ids', window.AlmacenLocal.idsInventario(vista, f, POR_DEFECTO).join(','));
            if (catalogo) fd.append('incluir_cero', '1');
            return window.descargarArchivo(CFG.rutas.export, fd,
                catalogo ? 'Catalogo_Inventario.xlsx' : 'Copia_Inventario.xlsx', 'No se pudo generar el Excel.');
        });
    }
    window.almExportarCatalogo = function () { almExportar(true); };
    window.almExportarConStock = function () { almExportar(false); };
    function almPreguntarExcel() {
        // Las cifras del Consolidado (ya con miles con punto); sin ellas, el texto genérico.
        var txt = function (id) { var e = el(id); var t = e ? e.textContent.trim() : ''; return t === '—' ? '' : t; };
        var total = txt('almStatsTotal'), conStock = txt('almStatsConSaldo');
        var cat = el('almExcelCatDet'), stk = el('almExcelStockDet');
        if (cat) cat.textContent = (total ? total + ' descripciones' : 'Todas las descripciones') + ', también las que están en 0';
        if (stk) stk.textContent = 'Los productos con existencia' + (conStock ? ' (' + conStock + ')' : '') + ', con los filtros de la tabla';
        almOpen('almExcelModal');
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  ETIQUETAS CON CÓDIGO DE BARRAS + ESCANEO  (como las de producto del supermercado)
    //   · Imprimir: almEtiquetasModal (cantidad y tamaño) → lista GET almacen.etiquetas →
    //     vista previa (almEtqPreviaModal) → impresora. Diseño de las etiquetas de la app de la
    //     tienda: descripción terminada en ": MEDIDA", código de barras Code 128 del CODIGO y,
    //     debajo, el código centrado.
    //   · Escanear: window.LectorBarras (módulo compartido con Movimientos y Recepción) →
    //     resuelve el CODIGO vía almacen.buscar-codigo → filtra la tabla a ese producto.
    //  Read-only: sin permiso especial (mismo criterio que el export del inventario).
    // ═══════════════════════════════════════════════════════════════════════
    var ROUTE_ETIQUETAS = CFG.rutas.etiquetas;

    // Tamaños (mm). Rollo = una etiqueta por página, al tamaño de la tira de la etiquetadora;
    // carta = 30 por hoja (3 × 10, centradas) con su línea de corte para la tijera.
    // `barras` / `barrasMax` = alto del código de barras (mm), mínimo y máximo: la descripción toma
    // lo que necesite, el código crece con lo que sobre hasta el máximo y, si aún sobra, el bloque
    // queda centrado en la etiqueta (sin un hueco entre la descripción y las barras). El mínimo es
    // de sobra para el lector: Code 128 pide unos 6 mm o el 15 % del ancho.
    var ETQ_FORMATOS = {
        '50x30': { nombre: 'Rollo 50 × 30 mm', w: 50, h: 30, barras: 9, barrasMax: 14, hoja: null },
        '40x25': { nombre: 'Rollo 40 × 25 mm', w: 40, h: 25, barras: 7, barrasMax: 11, hoja: null },
        carta:   { nombre: 'Hoja carta (30 por hoja)', w: 66, h: 26, barras: 7, barrasMax: 11, hoja: { w: 215.9, h: 279.4, cols: 3, filas: 10 } },
    };
    var ETQ_MAX_PREVIA = 60;   // en la vista previa; con más se avisa cuántas faltan
    var etqPendiente = null;   // lo que muestra la vista previa: { lista, formato }

    // Código de barras Code 128 (JsBarcode) como SVG que se estira a su caja, con bordes nítidos
    // (sin suavizado, que en la térmica emborrona las barras). Si el código trae algo que un
    // código de barras no admite (ñ, tildes) se deja el hueco vacío: el código ya va escrito
    // debajo. Hoy no pasa: los códigos del catálogo son números de 5 o 6 cifras.
    function almEtqBarras(codigo) {
        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        try {
            window.JsBarcode(svg, codigo, { format: 'CODE128', height: 40, width: 2, margin: 0, displayValue: false });
        } catch (e) {
            return '';
        }
        var w = parseFloat(svg.getAttribute('width')), h = parseFloat(svg.getAttribute('height'));
        svg.removeAttribute('width'); svg.removeAttribute('height'); svg.removeAttribute('style');
        svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.setAttribute('shape-rendering', 'crispEdges');
        return svg.outerHTML;
    }

    // UNA etiqueta. La misma para la vista previa y para la impresión: arriba la descripción, a
    // todo el ancho y terminada en ": MEDIDA" (con la medida en una columna aparte la descripción
    // se partía en tres renglones); debajo la ubicación (si tiene), el código de barras y el
    // código. Si almEtqMedir le achicó la letra para que quepa entera, va en e.pt.
    function almEtqHTML(e, f) {
        return '<div class="etq' + (f.hoja ? ' etq-corte' : '') + '">'
            + '<div class="etq-nombre"' + (e.pt ? ' style="font-size:' + e.pt + 'pt"' : '') + '>' + escHtml(e.nombre)
            +   (e.um ? '<span class="etq-um">: ' + escHtml(e.um) + '</span>' : '') + '</div>'
            + (e.ubicacion ? '<div class="etq-var">Ubicación: ' + escHtml(e.ubicacion) + '</div>' : '')
            + '<div class="etq-barras">' + almEtqBarras(e.codigo) + '</div>'
            + '<div class="etq-cod">' + escHtml(e.codigo) + '</div>'
            + '</div>';
    }

    // Estilo de la etiqueta en milímetros y puntos, para la vista previa y la impresión.
    // Letra de la descripción con la que se empieza: menor en las etiquetas BAJAS (40×25 y la
    // celda de 66×26 de la carta). almEtqMedir la achica si así no cabe entera.
    function almEtqPtNombre(f) { return f.h < 28 ? 7 : 8.5; }

    function almEtqEstilo(f) {
        var baja = f.h < 28;
        // safe center: centrado si sobra alto; si no cabe, arranca arriba (así se mide el desborde).
        return '.etq { width:' + f.w + 'mm; height:' + f.h + 'mm; padding:1.5mm 2mm; box-sizing:border-box; display:flex; flex-direction:column; justify-content:safe center; overflow:hidden;'
            +   ' font-family:Arial, Helvetica, sans-serif; color:#000; background:#fff; }'
            + ' .etq-corte { border:.15mm dashed #000; border-radius:1.8mm; }'
            // Descripción ENTERA, a todo el ancho, en los renglones que haga falta y con el alto
            // justo; si no cabe, almEtqMedir le baja la letra. ": MEDIDA" no se parte.
            + ' .etq-nombre { flex:none; font-size:' + almEtqPtNombre(f) + 'pt; font-weight:normal; line-height:1.15; overflow-wrap:anywhere; }'
            + ' .etq-um { white-space:nowrap; }'
            + ' .etq-var { font-size:' + (baja ? 6 : 7) + 'pt; line-height:1.15; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }'
            // Margen blanco a cada lado del código (zona de silencio): sin él, estirado de borde a
            // borde, el lector no siempre encuentra dónde empieza y dónde termina.
            + ' .etq-barras { flex:1 1 auto; min-height:' + f.barras + 'mm; max-height:' + f.barrasMax + 'mm; margin:1mm 2.5mm .4mm; }'
            + ' .etq-barras svg { width:100%; height:100%; display:block; }'
            // El código, centrado bajo las barras: lo que se teclea si el lector falla.
            + ' .etq-cod { text-align:center; font-size:' + (baja ? 6.5 : 7.5) + 'pt; letter-spacing:.08em; line-height:1; }';
    }

    // Mide UNA etiqueta de cada producto, fuera de la vista, y elige la letra de su descripción
    // (e.pt): primero la más grande con la que cabe ENTERA (bajando de medio punto en medio
    // punto, hasta 5 pt) y, si con hasta 1,5 pt menos ocupa MENOS renglones, esa: una palabra
    // larga que no cabía dejaba la descripción en tres renglones cortos. Así la vista previa y la
    // impresión salen iguales y se mide una vez por producto, no por copia.
    function almEtqMedir(lista, f) {
        var host = document.createElement('div');
        host.setAttribute('aria-hidden', 'true');
        host.style.cssText = 'position:absolute;left:-10000px;top:0;visibility:hidden;';
        host.innerHTML = '<style>' + almEtqEstilo(f) + '</style>' + lista.map(function (e) { return almEtqHTML(e, f); }).join('');
        document.body.appendChild(host);
        var etqs = host.querySelectorAll('.etq');
        lista.forEach(function (e, i) {
            // No cabe = la etiqueta desborda aun con el código de barras en su alto mínimo.
            var etq = etqs[i], nom = etq.querySelector('.etq-nombre');
            var pt = almEtqPtNombre(f);
            while (etq.scrollHeight > etq.clientHeight + 1 && pt > 5) {
                pt -= 0.5;
                nom.style.fontSize = pt + 'pt';
            }
            var renglones = function () { return Math.round(nom.getBoundingClientRect().height / parseFloat(getComputedStyle(nom).lineHeight)); };
            var mejor = pt, menos = renglones();
            for (var p = pt - 0.5; p >= Math.max(5, pt - 1.5); p -= 0.5) {
                nom.style.fontSize = p + 'pt';
                var r = renglones();
                if (r < menos) { mejor = p; menos = r; }
            }
            e.pt = mejor < almEtqPtNombre(f) ? mejor : null;
        });
        host.remove();
    }

    // Vista previa: las etiquetas tal cual van a salir; desde ahí se imprimen. Con más de
    // ETQ_MAX_PREVIA se enseña primero UNA de cada producto (que no quede ninguno sin ver) y
    // luego el resto de copias, hasta el tope. El HTML de cada producto se arma una sola vez.
    function almEtqVistaPrevia(lista, formato) {
        var f = ETQ_FORMATOS[formato] || ETQ_FORMATOS['50x30'];
        almEtqMedir(lista, f);
        var html = lista.map(function (e) { return '<div>' + almEtqHTML(e, f) + '</div>'; });
        var total = 0, muestras = [];
        lista.forEach(function (e, i) { total += e.copias; if (muestras.length < ETQ_MAX_PREVIA) muestras.push(html[i]); });
        lista.forEach(function (e, i) {
            for (var n = 1; n < e.copias && muestras.length < ETQ_MAX_PREVIA; n++) muestras.push(html[i]);
        });
        etqPendiente = { lista: lista, formato: formato };
        el('almEtqPreviaInfo').textContent = total + (total === 1 ? ' etiqueta' : ' etiquetas') + ' · ' + f.nombre;
        el('almEtqPrevia').innerHTML = '<style>' + almEtqEstilo(f) + '</style>' + muestras.join('');
        var mas = el('almEtqPreviaMas');
        mas.hidden = total <= muestras.length;
        mas.textContent = 'y ' + (total - muestras.length) + ' más que no se muestran aquí (se imprimen todas)';
        almOpen('almEtqPreviaModal');
    }

    // Manda a la impresora lo de la vista previa: rollo = una etiqueta por página al tamaño de
    // la tira; carta = rejillas de 3 × 10 centradas en la hoja. Se arma en un marco invisible
    // para que el diálogo de impresión salga solo con las etiquetas. Cada página (.pag) corta
    // DESPUÉS de sí salvo la última —si no, salía una hoja en blanco al final, que en el rollo
    // gasta una etiqueta— y en el rollo mide una pizca menos que la tira, para que un redondeo
    // no empuje media etiqueta a otra página.
    window.almEtqImprimir = function () {
        if (!etqPendiente) return;
        var f = ETQ_FORMATOS[etqPendiente.formato] || ETQ_FORMATOS['50x30'];
        var todas = [];
        etqPendiente.lista.forEach(function (e) {
            var html = almEtqHTML(e, f);
            for (var i = 0; i < e.copias; i++) todas.push(html);
        });
        var paginas = [], pagina, estiloPag;
        if (!f.hoja) {
            pagina = '@page { size:' + f.w + 'mm ' + f.h + 'mm; margin:0; }';
            estiloPag = ' .pag { width:' + f.w + 'mm; height:calc(' + f.h + 'mm - .2mm); overflow:hidden; }';
            paginas = todas;
        } else {
            var h = f.hoja, porHoja = h.cols * h.filas;
            var ml = (h.w - h.cols * f.w) / 2, mt = (h.h - h.filas * f.h) / 2;
            pagina = '@page { size:' + h.w + 'mm ' + h.h + 'mm; margin:0; }';
            estiloPag = ' .pag { padding:' + mt + 'mm 0 0 ' + ml + 'mm; display:grid; grid-template-columns:repeat(' + h.cols + ',' + f.w + 'mm); }';
            for (var i = 0; i < todas.length; i += porHoja) paginas.push(todas.slice(i, i + porHoja).join(''));
        }
        var cuerpo = paginas.map(function (t) { return '<div class="pag">' + t + '</div>'; }).join('');
        var fr = el('almEtqImpresion');
        var doc = fr.contentDocument;
        doc.open();
        doc.write('<!doctype html><html><head><meta charset="utf-8"><title>Etiquetas</title><style>' + pagina
            + ' html,body{margin:0;padding:0;} .pag{break-after:page;} .pag:last-child{break-after:auto;}' + estiloPag + ' '
            + almEtqEstilo(f) + '</style></head><body>' + cuerpo + '</body></html>');
        doc.close();
        almCerrar('almEtqPreviaModal');
        // print() del marco no necesita darle el foco, y al volver se le devuelve a la página: si
        // se quedara en el marco invisible, Escape y el lector USB (que escuchan en la página)
        // dejarían de responder hasta hacer clic en algún sitio.
        setTimeout(function () { fr.contentWindow.print(); window.focus(); }, 150);
    };

    // Engancha el escaneo (icono del buscador + cámara + lector USB) a ESTE buscador.
    // Al resolver un código, reusa el "pick" del filtro (almBuscarPick → almCargar),
    // que ya deja la tabla en ese producto y muestra su saldo en el almacén activo.
    //
    // En FUNCIÓN, no suelto, porque hay que repetirlo en CADA visita: LectorBarras guarda UNA
    // sola configuración —la de la última vista que llamó a init— y decide por ella si un
    // escaneo le toca. Al volver aquí desde Movimientos o Recepción el cuerpo de este IIFE
    // ya no corre (guard de re-montaje de arriba), así que sin esto la configuración se
    // quedaba apuntando al buscador de aquel módulo, que aquí no existe: el lector USB
    // dejaba de escanear en Inventario hasta recargar con F5, y el icono del cuadro de
    // búsqueda se quedaba como estuviera. Por eso almResetOnRemount lo vuelve a llamar.
    function almEngancharEscaneo() {
        window.LectorBarras.init({
            input:      'almFiltroBuscar',
            icono:      'almBuscarScan',
            // En PC ese hueco lo ocupa el acceso a KITS: alli el de escanear no abria nada (el lector
            // USB teclea directo en el buscador). Quien decide cual se ve es LectorBarras.iconToggle.
            // OJO: el de Kits NO se esconde al filtrar —es el unico acceso que tiene— y convive
            // con la "x" de limpiar; el que se turna con ella es solo el de escanear.
            iconoPc:    'almBuscarKits',
            // Mismo criterio que la "x" de limpiar en filtros() (patrón placeholder-background:
            // texto tecleado o filtro aplicado en data-active), para que el icono de escanear y
            // la "x" no se pisen dentro del cuadro.
            activo:     function () { return !!buscarActivo(); },
            onProducto: function (p, label) { window.almBuscarPick(label, p.id); },
        });
    }
    almEngancharEscaneo();

    // Abre el modal de etiquetas. Según cuántos productos lleguen en `lista`
    // ([{ id, codigo, nombre }]) se arma de dos formas:
    //   · sin lista o UNO → solo la fila de abajo: la cantidad (#almEtqCopias) y el lápiz del
    //     tamaño; al generar manda ?copias. Se etiqueta lo que indique idsCsv, o el filtro de
    //     categoría si viene vacío.
    //   · VARIOS          → cada producto lleva su propio campo y la cantidad de abajo se
    //     esconde; al generar manda ?items=ID:CANT,ID:CANT.
    // El tamaño arranca siempre escondido y en 50 × 30: si se quedara el de la vez anterior
    // sin verse, se imprimiría en otro tamaño sin que nadie lo notara.
    window.almAbrirEtiquetas = function (idsCsv, lista) {
        var m = el('almEtiquetasModal'); if (!m) return;
        m.dataset.ids = idsCsv || '';
        almEtqFormatoPorDefecto();
        almEtqMostrarFormato(false);

        // El bloque de productos SOLO aparece cuando hay VARIOS: ahí cada uno lleva su propio
        // campo de cantidad al lado y el código + descripción es lo que dice cuál es cuál.
        // Con UN solo producto ese rótulo sobra —se acaba de elegir ese producto— y el
        // cliente pidió quitarlo; su cantidad la toma el campo de abajo, junto al lápiz.
        var porProducto = Array.isArray(lista) && lista.length > 1;
        var wrapLista = el('almEtqModoLista'), copias = el('almEtqCopias');
        if (wrapLista) wrapLista.style.display = porProducto ? '' : 'none';
        if (copias)    copias.style.display    = porProducto ? 'none' : '';

        var cont = el('almEtqLista');
        // Vaciar SIEMPRE antes de repintar: si no, al volver a abrir el modal con OTRA
        // selección (o con un solo producto) después de haberlo usado con varios, los campos
        // .alm-etq-cant de aquella selección seguían en el DOM (ocultos) y almEtiquetasGenerar
        // los tomaba como modo "por producto" → se etiquetaba lo de la vez anterior en vez de
        // lo pedido ahora.
        if (cont) cont.innerHTML = '';

        if (porProducto) {
            if (cont) {
                // Ficha por producto CENTRADA y sin recuadro: código y descripción con el
                // MISMO color y cuerpo, uno debajo del otro. Antes cada una iba en una caja
                // gris con el código en azul y más chico que la descripción — tres estilos
                // distintos para dos datos del mismo producto.
                cont.innerHTML = lista.map(function (it) {
                    var id  = escHtml(String(it.id));
                    var cod = escHtml(String(it.codigo || ''));
                    // it.label es el formato viejo "COD — NOMBRE"; se conserva como respaldo.
                    var nom = escHtml(String(it.nombre || it.label || ('#' + it.id)));
                    return '<div style="display:flex;align-items:center;gap:10px;">'
                        +   '<div style="flex:1;min-width:0;text-align:center;font-size:13px;color:#1e293b;line-height:1.35;">'
                        +     (cod ? '<div>' + cod + '</div>' : '')
                        +     '<div title="' + nom + '">' + nom + '</div>'
                        +   '</div>'
                        +   '<input type="number" class="alm-etq-cant" id="almEtqCant' + id + '" name="etq_cant_' + id + '" data-id="' + id + '" value="1" min="1" max="200" step="1" '
                        +     'aria-label="Cantidad de etiquetas de ' + nom + '" '
                        +     'style="width:62px;height:32px;border:1px solid #cbd5e0;border-radius:6px;padding:0 8px;font-size:13px;text-align:center;outline:none;flex:0 0 auto;">'
                        + '</div>';
                }).join('');
            }
        }
        almOpen('almEtiquetasModal');
        // El cursor, listo en la cantidad (la de abajo o, con varios, la del primero) y con el
        // número seleccionado para escribir encima. Tras el pintado del modal: oculto no enfoca.
        var campo = porProducto ? (cont && cont.querySelector('.alm-etq-cant')) : copias;
        if (campo) setTimeout(function () { campo.focus(); campo.select(); }, 50);
    };
    // Enter en un campo del modal = Aceptar (lo engancha el onkeydown del propio modal, que
    // sobrevive a la navegación SPA porque viaja en el HTML).
    window.almEtqTecla = function (e) {
        if (e.key !== 'Enter' || !e.target || e.target.tagName !== 'INPUT') return;
        e.preventDefault();
        window.almEtiquetasGenerar();
    };
    // Vuelve el tamaño a 50 × 30 (el de data-default-label). selectOption lo deja pintado como
    // "filtro activo" (azul) con cualquier valor, también si ya era 50 × 30; aquí no es un
    // filtro, así que el campo recupera siempre su aspecto de inicio (el del HTML) para verse
    // igual cada vez que se abre el lápiz.
    function almEtqFormatoPorDefecto() {
        var dd = el('almEtqFormatoDropdown');
        if (!dd) return;
        window.selectOption('almEtqFormatoDropdown', '50x30', dd.dataset.defaultLabel);
        var t = dd.querySelector('.dropdown-trigger');
        t.classList.remove('filter-active');
        t.style.background = '#fff';
        t.style.borderColor = '#cbd5e0';
    }
    // Lápiz del modal de etiquetas: muestra u oculta el tamaño de la tira.
    function almEtqMostrarFormato(ver) {
        var dd = el('almEtqFormatoDropdown'), btn = el('almEtqFormatoBtn');
        if (!dd || !btn) return;
        dd.hidden = !ver;
        if (!ver) dd.classList.remove('active');   // que no quede la lista abierta al esconderlo
        btn.classList.toggle('activo', ver);
        btn.setAttribute('aria-expanded', ver ? 'true' : 'false');
    }
    window.almEtqVerFormato = function () {
        var dd = el('almEtqFormatoDropdown');
        if (dd) almEtqMostrarFormato(dd.hidden);
    };
    window.almEtiquetasGenerar = function () {
        var m = el('almEtiquetasModal'); if (!m) return;
        var fmt = (el('almEtqFormato') && el('almEtqFormato').value) || '50x30';
        var u = new URL(ROUTE_ETIQUETAS, window.location.origin);   // el tamaño no viaja: lo aplica la pantalla al dibujarlas

        // El modo se decide por la PRESENCIA de campos por producto (solo existen con VARIOS),
        // no por si la lista está visible: mirar el display llegó a mandar items= vacío →
        // "No hay productos para etiquetar" con el producto elegido.
        var camposPorProducto = el('almEtqLista') ? el('almEtqLista').querySelectorAll('.alm-etq-cant') : [];
        if (camposPorProducto.length) {
            // MODO POR PRODUCTO → items=ID:CANT,ID:CANT (cada uno con su cantidad).
            var pares = [];
            camposPorProducto.forEach(function (inp) {
                var id = inp.getAttribute('data-id');
                var q = parseInt(inp.value, 10);
                if (!isFinite(q) || q < 1) q = 1;
                if (q > 200) q = 200;
                if (id) pares.push(id + ':' + q);
            });
            if (!pares.length) { toast('No hay productos para etiquetar.', 'error'); return; }
            u.searchParams.set('items', pares.join(','));
        } else {
            // MODO ÚNICO → misma cantidad para todos (?copias) sobre ids o categoría.
            var ids = m.dataset.ids || '';
            var copias = parseInt((el('almEtqCopias') && el('almEtqCopias').value) || '1', 10);
            if (!isFinite(copias) || copias < 1) copias = 1;
            if (copias > 200) copias = 200;
            u.searchParams.set('copias', String(copias));
            if (ids) {
                u.searchParams.set('ids', ids);
            } else {
                // Sin selección: respeta el filtro de categoría APLICADO (data-active), mismo
                // criterio que el export. El almacén no aplica (la etiqueta es del catálogo).
                var catEl = el('almFiltroCat');
                var cat = catEl ? String(catEl.dataset.active || '').trim() : '';
                if (cat) u.searchParams.set('categoria', cat);
            }
        }
        // Pide la lista y la librería del código de barras a la vez (con spinner) y abre la
        // vista previa; la librería se baja solo la primera vez.
        almCerrar('almEtiquetasModal');
        pre();
        var lista = window.apiFetch(u.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); });
        var libreria = window.cargarScriptUnaVez(CFG.rutas.libBarras, function () { return typeof window.JsBarcode === 'function'; });
        Promise.all([lista, libreria])
            .then(function (res) {
                unpre();
                var j = res[0].j || {};
                if (!res[0].ok || !Array.isArray(j.etiquetas) || !j.etiquetas.length) {
                    toast(j.message || 'No hay productos con código para las etiquetas.', 'error');
                    return;
                }
                almEtqVistaPrevia(j.etiquetas, fmt);
            })
            .catch(function () {
                unpre();
                toast('No se pudieron generar las etiquetas.', 'error');
            });
    };
    // Botón "Etiquetas" de la barra de selección masiva → MODO POR PRODUCTO: cada
    // producto seleccionado con su propio campo de cantidad.
    window.almSelEtiquetas = function () {
        if (!almSelCount()) { toast('Selecciona al menos un producto (clic en su fila).', 'error'); return; }
        var ids = Object.keys(almSeleccion);
        var lista = ids.map(function (id) {
            var s = almSeleccion[id] || {};
            // codigo y nombre van SEPARADOS para que la ficha del modal los maquete en dos
            // renglones; `label` se mantiene por compatibilidad con el render de respaldo.
            var label = (s.codigo || '') + (s.codigo && s.nombre ? ' — ' : '') + (s.nombre || ('#' + id));
            return { id: id, codigo: s.codigo || '', nombre: s.nombre || '', label: label };
        });
        window.almAbrirEtiquetas(ids.join(','), lista);
    };

    function hoy() { var d = new Date(); var p = function (n) { return (n < 10 ? '0' : '') + n; }; return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()); }
    // El aviso queda al pie del modal: en el teléfono caía debajo del borde y «Previsualizar»
    // parecía no hacer nada. Se desplaza lo justo para que se vea (todos los avisos de aquí).
    function showErr(id, msg) {
        var e = el(id); if (!e) return;
        e.textContent = msg; e.style.display = msg ? 'block' : 'none';
        if (msg) { try { e.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (x) { e.scrollIntoView(false); } }
    }
    // Resalta un campo input con borde rojo cuando hay error, lo quita cuando msg está vacío.
    function almProdFieldErr(fieldId, hasError) {
        var f = el(fieldId);
        if (!f) return;
        if (hasError) {
            f.style.borderColor = '#dc2626';
            f.style.boxShadow  = '0 0 0 2px rgba(220,38,38,0.18)';
            f.style.background = '#fff5f5';
        } else {
            f.style.borderColor = '';
            f.style.boxShadow  = '';
            f.style.background = '';
        }
    }

    // Funciones almAbrirMovimiento / almGuardarMovimiento ELIMINADAS en 2026-05-13
    // junto con el modal #almMovModal. El flujo de entrada/salida ya no se hace
    // por producto individual: ENTRADA → /admin/almacen/recepcion · SALIDA →
    // selección de filas + barra flotante (Nota de Entrega). Para AJUSTE puntual
    // se usa el modal #almAjusteModal (Auditoría de Inventario).

    // ── Modal "Detalles del producto" (lo abre el ojo de cada fila; agrupa todas las acciones) ──
    // El tooltip de equipos (.tooltip-bubble) vive dentro de la celda, pero el wrap de la tabla
    // tiene overflow (recorta) y el thead sticky lo tapaba en búsquedas de una sola fila. Al
    // pasar por la fila la sacamos con position:fixed, por encima de todo y del lado que tenga
    // sitio (almTipShow). Se rastrea UNA sola burbuja activa y se RESTAURA al salir de la fila
    // o al hacer scroll/clic — si no, quedaba "flotando dentro de la lista" — y se vuelve a
    // colocar si el mouse sigue encima (almTipRecolocar).
    var _almTipActiva = null;
    function almTipReset() {
        var b = _almTipActiva; if (!b) return; _almTipActiva = null;
        // Restaurar el ancla POR DEFECTO del blade: ARRIBA de la celda (bottom:100%).
        // OJO: NO limpiar `bottom` a '' — eso borraba el `bottom:100%` inline del blade y
        // la burbuja caía DEBAJO de la fila (bug: "sale por abajo"). Se restauran los
        // valores originales para que, aunque almTipShow no alcance a re-posicionar, la
        // burbuja quede siempre arriba.
        b.style.position = 'absolute';
        b.style.left = '0';
        b.style.right = 'auto';
        b.style.bottom = '100%';
        b.style.top = 'auto';
        b.style.transform = 'translateY(5px)';
        b.style.margin = '';
        b.style.zIndex = '';
        b.style.maxHeight = '';
        b.style.overflow = '';
        b.classList.remove('alm-tip-on', 'alm-tip-abajo');
    }
    function almTipShow(cell) {
        var bub = cell.querySelector(':scope > .tooltip-bubble'); if (!bub) { almTipReset(); return; }
        if (_almTipActiva === bub) return;   // ya colocada: mover el mouse dentro de la fila no la recalcula
        if (_almTipActiva) almTipReset();
        var r = cell.getBoundingClientRect();
        bub.style.position = 'fixed';
        bub.style.right = 'auto';
        bub.style.transform = 'none';
        bub.style.margin = '0';
        bub.style.zIndex = '10050';
        bub.style.maxHeight = '';
        bub.style.overflow = '';
        // Del lado que tenga sitio: ARRIBA de la fila si cabe entre ella y la barra superior de
        // la app; si no, DEBAJO; si no cabe en ninguno (muchos equipos en una pantalla baja),
        // en el más amplio con el alto justo. Así nunca queda debajo de la barra superior, ni
        // encima de la fila que describe, ni fuera de la pantalla — antes iba siempre arriba
        // y, con la tabla filtrada (fila cerca del tope), subía hasta tapar la barra o se cortaba.
        var h = bub.offsetHeight, w = bub.offsetWidth;
        var barra = document.querySelector('.dashboard-header');
        var tope = Math.max(6, barra ? barra.getBoundingClientRect().bottom + 6 : 6);
        var arriba = r.top - 6 - tope, abajo = window.innerHeight - r.bottom - 12;
        var top;
        if (h <= arriba) top = r.top - h - 6;
        else if (h <= abajo) top = r.bottom + 6;
        else if (arriba >= abajo) { bub.style.maxHeight = arriba + 'px'; bub.style.overflow = 'hidden'; top = tope; }
        else { bub.style.maxHeight = abajo + 'px'; bub.style.overflow = 'hidden'; top = r.bottom + 6; }
        bub.style.top = top + 'px';
        bub.style.bottom = 'auto';
        bub.style.left = Math.max(6, Math.min(r.left, window.innerWidth - w - 6)) + 'px';
        bub.classList.toggle('alm-tip-abajo', top > r.top);
        bub.classList.add('alm-tip-on');
        _almTipActiva = bub;
    }
    // La burbuja de la fila bajo el mouse (la celda de la descripción es la que la lleva).
    function almTipDeFila(tr) {
        var cell = tr && tr.querySelector('.alm-td-nombre');
        if (cell) almTipShow(cell); else almTipReset();
    }
    // Tras un clic o un desplazamiento la fila se mueve o se reacomoda (se selecciona, salen
    // los botones de las equivalencias…): se quita la burbuja y, si el mouse sigue encima, se
    // vuelve a colocar donde toca.
    var _almTipEspera = null;
    function almTipRecolocar(ms) {
        almTipReset();
        clearTimeout(_almTipEspera);
        _almTipEspera = setTimeout(function () {
            var tr = document.querySelector('#almTableBody tr.alm-row:hover');
            if (tr) almTipDeFila(tr);
        }, ms);
    }
    document.addEventListener('mouseover', function (e) {
        almTipDeFila(e.target.closest ? e.target.closest('#almTableBody tr.alm-row') : null);
    });
    // Captura = true para atrapar también el scroll del wrap de la tabla.
    window.addEventListener('scroll', function () { almTipRecolocar(150); }, true);
    document.addEventListener('click', function () { almTipRecolocar(60); }, true);
    // Marca la fila del producto cuyo detalle se abre (y desmarca la anterior).
    function almMarcarVista(id) {
        almUltimaVista = String(id);
        document.querySelectorAll('#almTableBody tr.alm-row.alm-row-vista').forEach(function (tr) {
            tr.classList.remove('alm-row-vista');
        });
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + almUltimaVista + '"]');
        if (tr) tr.classList.add('alm-row-vista');
    }
    window.almAbrirDetalle = function (id, cod, nom, um, cat, saldo, minimo, ubicacion) {
        var m = el('almDetalleModal'); if (!m) return;
        almMarcarVista(id);
        var hasMin = (minimo !== null && minimo !== undefined && minimo !== '');
        m.dataset.id = id;
        m.dataset.cod = cod || ''; m.dataset.nom = nom || ''; m.dataset.um = um || ''; m.dataset.cat = cat || '';
        m.dataset.ubicacion = ubicacion || '';
        m.dataset.saldo = (saldo == null ? '0' : String(saldo));
        m.dataset.minimo = hasMin ? String(minimo) : '';
        var bajo = hasMin && parseFloat(saldo || 0) <= parseFloat(minimo);
        // 'flex' (no '' ni 'block'): el badge es una columna flex centrada (título con su
        // ícono y la explicación debajo). Ver markup arriba.
        el('almDetBajoBadge').style.display = bajo ? 'flex' : 'none';
        if (el('almDetUbicacion')) { el('almDetUbicacion').value = ubicacion || ''; showErr('almDetUbicacionError', ''); }

        // Abre al instante, sin spinner. La compatibilidad (solo filtros y repuestos) y el
        // reparto por proyecto llegan después en una sola consulta.
        almOpen('almDetalleModal');
        window.almCargarCompat(id, almLlevaCompat(cat));
    };

    // ── Foto del producto ─────────────────────────────────────────────────────
    // Se ve y se cambia en la tabla (AlmacenLocal.celdaFoto) y en Nuevo/Editar producto; la
    // ficha «Detalles del producto» ya no la lleva.

    // Deja la fila de la tabla al día sin recargar el módulo entero.
    function almFotoEnLaTabla(id, url) {
        var fila = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        var celda = fila && fila.querySelector('.alm-td-foto');
        if (!celda) return;
        celda.innerHTML = window.AlmacenLocal.celdaFoto(id, url, fila.getAttribute('data-nombre'));
    }

    // Archivo elegido -> encuadrarlo en el recorte (el mismo del Catálogo) -> subirlo al
    // producto `id`. Lo usa la cámara de la fila de la tabla.
    function almFotoRecortarYSubir(input, id, marcar) {
        var archivo = input && input.files && input.files[0];
        input.value = '';                      // permite volver a elegir el mismo archivo
        if (!archivo) return;
        if (archivo.size > 10 * 1024 * 1024) { window.toast('La foto supera los 10 MB.', 'error'); return; }
        window._openCropModal(archivo, function (recortada) { almFotoSubir(id, recortada, marcar); });
    }

    // Un único <input file> oculto para la cámara de la fila y el «Cambiar» del visor: se
    // crea la primera vez.
    function almFotoInput() {
        var input = el('almFotoFilaInput');
        if (!input) {
            input = document.createElement('input');
            input.type = 'file'; input.id = 'almFotoFilaInput'; input.hidden = true;
            input.accept = 'image/jpeg,image/png,image/webp';
            document.body.appendChild(input);
        }
        return input;
    }

    // Cámara de la fila sin foto (permiso almacen.foto, ver AlmacenLocal.celdaFoto).
    window.almFotoFilaElegir = function (id, boton) {
        if (!ensurePerm(CFG.puedeFoto, 'No tienes permiso para subir fotos de productos.')) return;
        var input = almFotoInput();
        input.onchange = function () {
            almFotoRecortarYSubir(input, String(id), function (on) {
                // La fila pudo repintarse mientras se recortaba: se busca su botón de nuevo.
                var b = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"] .alm-foto-subir') || boton;
                if (b) b.classList.toggle('subiendo', on);
            });
        };
        input.click();
    };

    // Aviso tras subir una foto, según `fondo_blanco` (AlmacenController::subirFotoProducto):
    // true = la IA la rehizo tipo catálogo; false = no pudo y quedó la original; null = no hay
    // IA configurada.
    function almFotoAviso(b) {
        if (b.fondo_blanco === true) window.toast('Foto rehecha con IA tipo catálogo.', 'success');
        else if (b.fondo_blanco === false) window.toast('Foto guardada tal cual: la IA no pudo rehacerla.', 'warning');
        else window.toast('Foto actualizada.', 'success');
    }

    // marcar(true|false): enciende/apaga el "subiendo" de la cámara de la fila.
    function almFotoSubir(id, archivo, marcar) {
        marcar(true);
        window.apiPostForm(CFG.rutas.productosBase + '/' + id + '/foto',
                           { foto: archivo }, 'No se pudo subir la foto.')
            .then(function (b) {
                almFotoEnLaTabla(id, b.foto);
                almFotoAviso(b);
            })
            .catch(function (e) { window.toast(e.message, 'error'); })
            .finally(function () { marcar(false); });
    }

    // Foto entera de una miniatura (?sz=w120 → sin sz).
    function almFotoEntera(src) { return String(src || '').replace(/[?&]sz=[^&]*$/, ''); }

    // Bajar la foto entera ANTES de que se pida, para que el visor abra al instante (pedido
    // del cliente, 25-11-2026: tardaba en abrir). La deja en la caché del navegador, que el
    // servidor ya marca por 21 días (GoogleDriveController::proxy). Una vez por foto. La
    // llaman: la miniatura al cargarse (onload en celdaFoto; como es loading="lazy", eso solo
    // pasa con las filas que están a la vista) y el dedo o el mouse al apoyarse en ella.
    // Las de la vista van en FILA, de una en una y con el navegador libre: veinte tarjetas
    // no lanzan veinte peticiones a la vez contra el servidor. La del dedo se adelanta.
    // Con «Ahorro de datos» del teléfono solo se baja al tocar.
    var almFotosPrecargadas = {};
    var almFotosEnFila = [];
    var almFotoBajando = false;
    function almBajarFoto(entera, urgente, despues) {
        var im = new Image();
        if (!urgente) im.fetchPriority = 'low';
        im.decoding = 'async';
        if (despues) im.onload = im.onerror = despues;
        im.src = entera;
    }
    function almSiguienteFoto() {
        almFotoBajando = false;
        var entera = almFotosEnFila.shift();
        if (!entera) return;
        almFotoBajando = true;
        var ir = function () { almBajarFoto(entera, false, almSiguienteFoto); };
        if (window.requestIdleCallback) window.requestIdleCallback(ir, { timeout: 2000 }); else ir();
    }
    window.almPrecargarFoto = function (src, yaPedida) {
        var entera = almFotoEntera(src);
        if (!entera || almFotosPrecargadas[entera]) return;
        var con = navigator.connection;
        if (!yaPedida && con && con.saveData) return;
        almFotosPrecargadas[entera] = true;
        if (yaPedida) { almBajarFoto(entera, true); return; }
        almFotosEnFila.push(entera);
        if (!almFotoBajando) almSiguienteFoto();
    };
    // El dedo (o el mouse) sobre una miniatura: la foto entera empieza a bajar ya, unos
    // cientos de ms antes del clic.
    ['pointerdown', 'mouseover'].forEach(function (tipo) {
        document.addEventListener(tipo, function (e) {
            var im = e.target && e.target.closest && e.target.closest('#almTableBody img.alm-foto');
            if (im) window.almPrecargarFoto(im.src, true);
        }, { passive: true });
    });

    // Visor de la foto: lo abre la miniatura de la tabla (id = el producto, para Cambiar y
    // la papelera). Abre con la foto entera si ya está bajada; si no llega en 80 ms (la del
    // disco del navegador tarda unos pocos), muestra la miniatura en grande —ya está en
    // caché— y la cambia por la entera en cuanto llega. Si la entera falla, la miniatura
    // vuelve a su tamaño (no se queda estirada y borrosa) y se avisa.
    window.almVerFoto = function (src, id) {
        if (!src) return;
        var img = el('almVisorFotoImg');
        var entera = almFotoEntera(src);
        var vigente = function () { return img.dataset.entera === entera; };   // no se cerró ni se abrió otra
        img.dataset.entera = entera;
        img.classList.remove('alm-visor-previa');
        img.removeAttribute('src');
        var pre = new Image();
        var llego = false;
        pre.onload = function () {
            llego = true;
            if (!vigente()) return;
            img.src = entera;
            img.classList.remove('alm-visor-previa');
        };
        pre.onerror = function () {
            llego = true;
            if (!vigente()) return;
            img.classList.remove('alm-visor-previa');
            img.src = src;
            window.toast('No se pudo abrir la foto en grande.', 'warning');
        };
        pre.src = entera;
        setTimeout(function () {
            if (llego || !vigente()) return;
            img.classList.add('alm-visor-previa');
            img.src = src;
        }, 80);
        el('almVisorFoto').dataset.id = id ? String(id) : '';
        el('almVisorFoto').classList.add('abierto');
    };
    window.almCerrarFoto = function () {
        var v = el('almVisorFoto'); if (!v) return;
        v.classList.remove('abierto');
        var img = el('almVisorFotoImg');
        img.removeAttribute('src');
        img.classList.remove('alm-visor-previa');
        delete img.dataset.entera;
    };

    // Producto de la foto abierta en el visor ('' si no hay).
    function almVisorId() {
        var v = el('almVisorFoto');
        return (v && v.dataset.id) || '';
    }

    // «Cambiar» del visor: el visor se cierra (el recorte y los avisos quedan debajo de él)
    // y sigue el mismo camino que la cámara de la fila.
    window.almVisorCambiar = function () {
        var id = almVisorId();
        if (!id || !ensurePerm(CFG.puedeFoto, 'No tienes permiso para cambiar fotos de productos.')) return;
        window.almCerrarFoto();
        var input = almFotoInput();
        input.onchange = function () { almFotoRecortarYSubir(input, id, function () {}); };
        input.click();
    };

    // Papelera del visor: quita la foto del producto (el archivo va a la papelera de Drive).
    window.almVisorEliminar = function () {
        var id = almVisorId();
        if (!id || !ensurePerm(CFG.puedeFoto, 'No tienes permiso para eliminar fotos de productos.')) return;
        window.almCerrarFoto();
        almConfirm('¿Eliminar la foto de este producto?', function () {
            window.apiFetch(CFG.rutas.productosBase + '/' + id + '/foto',
                            { method: 'DELETE', headers: { 'Accept': 'application/json' } })
                .then(function (r) { if (!r.ok) throw new Error('No se pudo eliminar la foto.'); return r.json(); })
                .then(function () { almFotoEnLaTabla(id, null); window.toast('Foto eliminada.', 'success'); })
                .catch(function (e) { window.toast(e.message, 'error'); });
        });
    };

    // Trae equivalencias + equipos y el reparto por proyecto, y los pinta en el detalle. Las
    // secciones de compatibilidad solo se muestran si `conCompat` (filtros y repuestos). Si el
    // usuario abre otro producto mientras carga, se ignora la respuesta vieja (compara el id).
    window.almCargarCompat = function (id, conCompat) {
        var esc = window.escapeHtml;   // helper central (dom_helpers.js)
        var wrap = el('almDetCompat'); if (!wrap) return;
        var proyWrap = el('almDetProyectosWrap'), proyBox = el('almDetProyectos');
        if (proyWrap) proyWrap.style.display = 'none';
        if (proyBox) proyBox.innerHTML = '';
        almDetFormCerrar();
        // Cada ficha abre con las dos secciones cerradas, aunque en la anterior se hubieran abierto.
        almDetSeccion('almDetPartesWrap', false);
        almDetSeccion('almDetEquiposWrap', false);
        almDetCompatPintar({ equivalencias: [], equipos: [] }, true);

        // El almacén abierto viaja en la URL: sin él el backend no sabe de qué inventario
        // sacar el reparto por proyecto (la compatibilidad no depende del almacén).
        var idAlm = (el('almSelAlmacen') || {}).value || '';
        var url = CFG.rutas.compatibilidad.replace('__PID__', id)
                + (idAlm ? '?id_almacen=' + encodeURIComponent(idAlm) : '');
        window.apiFetch(url, { headers: { 'Accept': 'application/json' } })
            // Un error del servidor NO es "sin datos": pintarlo mostraría "(0)" como si el
            // producto no tuviera equipos. Se descarta y la sección queda oculta.
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (d) {
                var m = el('almDetalleModal');
                if (!m || String(m.dataset.id) !== String(id)) return; // cambió de producto mientras cargaba
                // Reparto por proyecto: viene vacío en los almacenes que no separan.
                var proyectos = d.proyectos || [];
                // Mismo formato de cantidad que el panel lateral, que pinta ESTE MISMO dato
                // (almacen_local.js): toLocaleString no agrupa los miles de 4 dígitos y "1663"
                // desentonaría con el "1.663" del panel.
                var fmtQty = window.AlmacenLocal.fmt;
                if (proyectos.length && proyBox && proyWrap) {
                    proyBox.innerHTML = proyectos.map(function (p) {
                        // La bolsa común va en cursiva y gris: es saldo real, pero de nadie
                        // en particular — el mismo criterio del panel lateral.
                        var nombre = p.comun
                            ? '<span style="font-style:italic;color:#64748b;">' + esc(p.proyecto) + '</span>'
                            : '<span style="font-weight:600;color:#334155;">' + esc(p.proyecto) + '</span>';
                        return '<div style="display:flex;align-items:center;gap:8px;background:#f8fafc;border:1px solid #eef2f7;border-radius:7px;padding:6px 9px;">' +
                               '<span style="font-size:12.5px;flex:1;min-width:0;">' + nombre + '</span>' +
                               '<span style="font-size:13px;font-weight:800;color:#0f172a;">' + fmtQty(p.cantidad) + '</span></div>';
                    }).join('');
                    proyWrap.style.display = 'block';
                }
                if (conCompat) almDetCompatPintar(d);
            })
            .catch(function () { /* silencioso: el detalle sigue usable sin la compatibilidad */ });
    };

    // Pinta números de parte y equipos. `oculta` = estado de carga (todo escondido). Sin
    // permiso de edición solo se ven las secciones con datos, y nada si no hay ninguno (sin
    // mensaje de "vacío": el cliente lo pidió fuera); con permiso, las dos con su +.
    var almDetEquiposPintados = [], almDetEquipoOpciones = [];
    function almDetCompatPintar(d, oculta) {
        var esc = window.escapeHtml;
        var partes = d.equivalencias || [], equipos = d.equipos || [];
        var edita = HAS_PRODUCTOS;
        var quitar = function (attrs, titulo) {
            return edita ? '<button type="button" class="alm-det-quitar" title="' + titulo + '" ' + attrs + '><i class="material-icons">close</i></button>' : '';
        };
        el('almDetPartes').innerHTML = partes.map(function (p) {
            return '<span class="alm-det-chip">' + esc(p) + quitar('data-parte="' + esc(p) + '" onclick="window.almDetParteQuitar(this.dataset.parte)"', 'Quitar este número de parte') + '</span>';
        }).join('');
        el('almDetPartesCount').textContent = '(' + partes.length + ')';
        el('almDetEquiposCount').textContent = '(' + equipos.length + ')';
        // La × manda los `ids` de la fila (un modelo con varias fichas del catálogo son varios).
        almDetEquiposPintados = equipos;
        // La ETAPA (primario/secundario) va por EQUIPO, no por producto: el mismo filtro puede
        // ser primario en una máquina y secundario en otra. Sin confirmar no se muestra.
        el('almDetEquipos').innerHTML = equipos.map(function (e, i) {
            return '<div class="alm-det-eq">'
                + '<span class="alm-det-eq-tipo" title="' + esc(e.tipo) + '">' + esc(e.tipo) + '</span>'
                + '<span class="alm-det-eq-mod">' + esc(e.modelo) + '</span>'
                + (e.cant > 1 ? '<span class="alm-det-eq-dato">x' + e.cant + '</span>' : '')
                + (e.etapa ? '<span class="alm-det-eq-etapa">' + esc(e.etapa) + '</span>' : '')
                + quitar('onclick="window.almDetEquipoQuitar(' + i + ')"', 'Desvincular este equipo')
                + '</div>';
        }).join('');
        // Sin elementos no hay nada que desplegar: la flecha se apaga y la sección se cierra
        // (salvo que su formulario esté abierto: con permiso, el "+" sigue funcionando).
        [['almDetPartesWrap', partes.length, 'almDetParteForm'], ['almDetEquiposWrap', equipos.length, 'almDetEquipoForm']].forEach(function (s) {
            el(s[0]).querySelector('.alm-det-sec-tog').disabled = !s[1];
            if (!s[1] && el(s[2]).hidden) almDetSeccion(s[0], false);
        });
        document.querySelectorAll('#almDetCompat .alm-det-solo-edita').forEach(function (b) { b.hidden = !edita; });
        el('almDetPartesWrap').hidden = !(edita || partes.length);
        el('almDetEquiposWrap').hidden = !(edita || equipos.length);
        el('almDetCompat').hidden = !!oculta || !(edita || partes.length || equipos.length);
    }
    // Abre (true), cierra (false) o alterna (sin segundo argumento) un desplegable de la ficha.
    function almDetSeccion(idWrap, abrir) {
        var wrap = el(idWrap); if (!wrap) return;
        var cuerpo = wrap.querySelector('.alm-det-sec-cuerpo'), tog = wrap.querySelector('.alm-det-sec-tog');
        var abierto = abrir === undefined ? cuerpo.hidden : !!abrir;
        cuerpo.hidden = !abierto;
        tog.setAttribute('aria-expanded', abierto ? 'true' : 'false');
    }
    window.almDetSeccion = almDetSeccion;

    function almDetCompatMsg(texto) {
        var m = el('almDetCompatMsg'); if (!m) return;
        m.textContent = texto || ''; m.hidden = !texto;
    }
    function almDetFormCerrar() {
        ['almDetParteForm', 'almDetEquipoForm'].forEach(function (f) { var x = el(f); if (x) x.hidden = true; });
        var s = el('almDetEquipoSug'); if (s) s.innerHTML = '';
        almDetCompatMsg('');
    }
    window.almDetFormCerrar = almDetFormCerrar;

    // Guarda un cambio de compatibilidad (+ / ×) del producto abierto. El servidor responde con
    // la compatibilidad ya al día y se repinta; la fila de la tabla se recarga (lleva los
    // números de parte y de ahí los toma "Editar producto" y la salida).
    var ROUTE_COMPAT = {
        equivalencias: CFG.rutas.equivalenciasStore,
        equipos:       CFG.rutas.equiposStore,
        opciones:      CFG.rutas.equiposOpciones,
    };
    // Uno a la vez: un doble clic mandaba dos veces lo mismo y el segundo volvía con "ya está".
    var almDetCompatOcupado = false;
    function almDetCompatCambiar(que, metodo, cuerpo) {
        var m = el('almDetalleModal'); var id = m ? m.dataset.id : '';
        if (almDetCompatOcupado || !id || !ensurePerm(HAS_PRODUCTOS, 'No tienes permiso para editar productos.')) return;
        almDetCompatOcupado = true;
        almDetCompatMsg('');
        window.apiFetch(ROUTE_COMPAT[que].replace('__PID__', id), {
            method: metodo,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
            body: JSON.stringify(cuerpo)
        })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (b) { return { ok: r.ok, b: b }; }); })
            .then(function (res) {
                if (String(el('almDetalleModal').dataset.id) !== String(id)) return;
                if (!res.ok) {
                    var errs = res.b.errors ? Object.values(res.b.errors).map(function (e) { return e[0]; }) : [];
                    almDetCompatMsg(errs[0] || res.b.message || 'No se pudo guardar.');
                    return;
                }
                almDetFormCerrar();
                almDetCompatPintar(res.b);
                almDetCompatAplicarASeleccion(id, res.b.equivalencias || []);
                almRecargarMostrando(id);
            })
            .catch(function () { almDetCompatMsg('No se pudo contactar al servidor.'); })
            .finally(function () { almDetCompatOcupado = false; });
    }
    // Si el producto está en la salida en curso, su entrada sigue a las equivalencias nuevas:
    // con una sola, es esa; si se quitó la que estaba elegida, se vuelve a pedir.
    function almDetCompatAplicarASeleccion(id, partes) {
        var s = almSeleccion[id]; if (!s) return;
        s.partes = partes.length;
        if (s.parte && partes.indexOf(s.parte) === -1) s.parte = '';
        if (!s.parte && partes.length === 1) s.parte = partes[0];
    }

    window.almDetParteAbrir = function () {
        almDetFormCerrar();
        almDetSeccion('almDetPartesWrap', true);
        el('almDetParteForm').hidden = false;
        var i = el('almDetParteInput'); i.value = ''; i.focus();
    };
    window.almDetParteGuardar = function () {
        var np = (el('almDetParteInput').value || '').trim();
        if (!np) { almDetCompatMsg('Escribe el número de parte.'); return; }
        almDetCompatCambiar('equivalencias', 'POST', { numero_parte: np });
    };
    window.almDetParteQuitar = function (np) { almDetCompatCambiar('equivalencias', 'DELETE', { numero_parte: np }); };

    var _almDetEquipoEspera = null, _almDetEquipoPedido = 0;
    window.almDetEquipoAbrir = function () {
        almDetFormCerrar();
        almDetSeccion('almDetEquiposWrap', true);
        el('almDetEquipoForm').hidden = false;
        var i = el('almDetEquipoInput'); i.value = ''; i.focus();
        window.almDetEquipoBuscar();
    };
    // "placa X" bajo el modelo de la sugerencia. Con la placa a medio escribir un mismo modelo
    // puede traer muchas (medido: 9 con "A46BN"): se muestran 2 y "+N", y la lista entera va en el title.
    function almDetPlacasEtiqueta(placas) {
        if (!placas || !placas.length) return '';
        var esc = window.escapeHtml;
        // \u00a0 (espacio que no parte): el "+N" nunca queda solo en otra línea.
        var txt = placas.slice(0, 2).join(', ') + (placas.length > 2 ? '\u00a0+' + (placas.length - 2) : '');
        return '<span class="alm-det-sug-placa" title="' + esc(placas.join(', ')) + '">placa ' + esc(txt) + '</span>';
    }
    // Sugerencias del servidor (modelos del catálogo y auxiliares que el producto aún no tiene;
    // escribiendo una placa, el modelo de ese equipo, marcado con la placa).
    // Solo pinta la respuesta de la ÚLTIMA búsqueda: si una anterior llega tarde, se descarta.
    window.almDetEquipoBuscar = function () {
        clearTimeout(_almDetEquipoEspera);
        _almDetEquipoEspera = setTimeout(function () {
            var m = el('almDetalleModal'); var id = m ? m.dataset.id : ''; if (!id) return;
            var q = (el('almDetEquipoInput').value || '').trim(), pedido = ++_almDetEquipoPedido;
            window.apiFetch(ROUTE_COMPAT.opciones.replace('__PID__', id) + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    var box = el('almDetEquipoSug'); if (!box || el('almDetEquipoForm').hidden || pedido !== _almDetEquipoPedido) return;
                    var esc = window.escapeHtml, ops = d.opciones || [];
                    almDetEquipoOpciones = ops;
                    box.innerHTML = ops.length
                        ? ops.map(function (o, i) {
                            return '<div class="alm-det-sug-item" onclick="window.almDetEquipoVincular(' + i + ')">'
                                + '<span class="alm-det-eq-tipo" title="' + esc(o.tipo) + '">' + esc(o.tipo) + '</span>'
                                + '<span class="alm-det-eq-mod">' + esc(o.modelo) + almDetPlacasEtiqueta(o.placas) + '</span>'
                                + '</div>';
                          }).join('')
                        : '<div class="alm-det-sug-vacio">Ningún equipo coincide' + (q ? ' con «' + esc(q) + '»' : '') + '.</div>';
                })
                .catch(function () {});
        }, 180);
    };
    window.almDetEquipoVincular = function (i) {
        var o = almDetEquipoOpciones[i]; if (!o) return;
        almDetCompatCambiar('equipos', 'POST', { origen: o.origen, refs: o.refs });
    };
    window.almDetEquipoQuitar = function (i) {
        var e = almDetEquiposPintados[i]; if (!e) return;
        almDetCompatCambiar('equipos', 'DELETE', { origen: e.origen, ids: e.ids });
    };
    // Cierra "Detalles del producto" y, si la fila de ese producto SIGUE seleccionada,
    // devuelve el foco a su input de cantidad — así el usuario escribe la salida de una
    // (como al recién seleccionar). Sin esto el registro quedaba seleccionado pero el input
    // sin foco tras el modal, y había que deseleccionar/reseleccionar para poder escribir.
    window.almDetalleCerrar = function () {
        var m  = el('almDetalleModal');
        var id = m ? (m.dataset.id || '') : '';
        // Persistir la ubicación tecleada ANTES de cerrar (el modal ya no tiene botón
        // "Guardar"). Es no-op si el texto no cambió. Único punto: por aquí pasan tanto
        // la "✕" como el Escape del handler global.
        if (window.almGuardarUbicacionDetalle) window.almGuardarUbicacionDetalle();
        almCerrar('almDetalleModal');
        if (!id || !almSeleccion[id]) return;
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + id + '"]');
        if (tr) almEnfocarCantidad(tr);
    };
    // Cancelar de un sub-modal (Auditoría / Stock mínimo / Editar): cierra ese modal y, si
    // venía de "Detalles del producto" (window.almDesdeDetalle), REABRE Detalles — sus datos
    // siguen en el dataset. La X de cada modal cierra del todo (no llama a esto). El flag se
    // pone en false al abrir "Nuevo producto" (almAbrirProducto), que comparte el modal Editar
    // pero NO viene de Detalles.
    window.almVolverADetalle = function (subId) {
        almCerrar(subId);
        var det = el('almDetalleModal');
        if (window.almDesdeDetalle && det && det.dataset.id) almOpen('almDetalleModal');
        window.almDesdeDetalle = false;
    };
    window.almDetalleAccion = function (which) {
        var m = el('almDetalleModal'); if (!m) return;
        var d = m.dataset, id = parseInt(d.id, 10);
        var minimo = (d.minimo === '' ? null : parseFloat(d.minimo));
        var saldo  = parseFloat(d.saldo || 0);
        // Ubicación TECLEADA (puede diferir de d.ubicacion, que es la última guardada).
        var ubicInput = el('almDetUbicacion');
        var ubicViva  = ubicInput ? (ubicInput.value || '').trim() : (d.ubicacion || '');

        // Salir a un sub-modal también abandona "Detalles", así que la ubicación tecleada se
        // persiste igual que al cerrar — si no, escribirla y tocar "Auditoría" la perdía en
        // silencio (ya no hay botón "Guardar" que la respalde). Dos excepciones:
        //   · 'editar'  → el modal de edición YA guarda UBICACION; le pasamos el valor vivo y
        //                 dejamos que él lo persista. Guardar aquí sería un PATCH duplicado.
        //   · 'eliminar'→ el producto se va; guardarle la ubicación antes es trabajo perdido.
        if (which !== 'editar' && which !== 'eliminar') window.almGuardarUbicacionDetalle();

        almCerrar('almDetalleModal');
        window.almDesdeDetalle = true;   // los sub-modales que siguen se abrieron desde Detalles
        switch (which) {
            // 'entrada'/'salida' removidos (esos flujos ya no van por producto individual).
            case 'ajuste':   if (window.almAbrirAjuste)         window.almAbrirAjuste(id, d.cod, d.nom, d.um, saldo); break;
            // 'minimo' → modal propio (separado de la Auditoría) para configurar el stock minimo.
            case 'minimo':   if (window.almAbrirMinimo)         window.almAbrirMinimo(id, d.nom, minimo); break;
            // 'kardex' antes navegaba a /admin/almacen/movimientos; ahora abre un
            // modal local con los movimientos solo de este producto + filtros mínimos.
            case 'kardex':   if (window.almAbrirKardexProducto) window.almAbrirKardexProducto(id, d.cod, d.nom, d.um, saldo); break;
            case 'editar':   if (window.almEditarProducto)      window.almEditarProducto(id, d.cod, d.nom, d.um, d.cat, ubicViva); break;
            case 'eliminar': if (window.almEliminarProducto)    window.almEliminarProducto(id); break;
        }
    };

    // Guarda SOLO la ubicación desde "Detalles del producto" (sin pasar por el modal
    // completo de Editar). Reusa el mismo endpoint PATCH que almGuardarProducto, mandando
    // el resto de campos (NOMBRE/UM/CATEGORIA/CODIGO) tal cual están en el dataset del
    // modal para no pisarlos — este endpoint no soporta PATCH parcial (ver validarProducto).
    //
    // Se dispara desde DOS sitios (ya no hay botón "Guardar"): Enter en el input y el cierre
    // del modal vía almDetalleCerrar. Por eso arranca comparando contra el valor con el que
    // se abrió el modal: sin ese corte, cada cierre lanzaría un PATCH y un toast aunque el
    // usuario no hubiera tocado el campo.
    window.almGuardarUbicacionDetalle = function () {
        var m = el('almDetalleModal'); if (!m || !m.dataset.id) return;
        var input = el('almDetUbicacion'); if (!input) return;
        var ubicacion = (input.value || '').trim();
        if (ubicacion === (m.dataset.ubicacion || '').trim()) return; // sin cambios → no molestar
        // El permiso se chequea DESPUÉS de detectar el cambio: si no, cerrar el modal sin
        // tocar nada le lanzaría el toast de "no tienes permiso" a cualquier usuario de solo lectura.
        if (!ensurePerm(HAS_PRODUCTOS, 'No tienes permiso para editar la ubicación.')) {
            input.value = m.dataset.ubicacion || ''; // revertir lo tecleado
            return;
        }
        var id = parseInt(m.dataset.id, 10);
        // Se da por guardada YA: Enter y cerrar enseguida (los dos la guardan) mandaban el mismo
        // PATCH dos veces. Si falla, se devuelve la anterior para que el próximo intento salga.
        var anterior = m.dataset.ubicacion || '';
        m.dataset.ubicacion = ubicacion;
        var revertir = function () { if (String(m.dataset.id) === String(id)) m.dataset.ubicacion = anterior; };
        showErr('almDetUbicacionError', '');
        pre();
        window.apiFetch(ROUTE_PROD_ITEM(id), {
            method: 'PATCH',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json'},
            body: JSON.stringify({
                NOMBRE: m.dataset.nom, UM: m.dataset.um, CATEGORIA: m.dataset.cat || null,
                UBICACION: ubicacion || null
            })
        })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
        .then(function (res) {
            unpre();
            if (res.ok) {
                toast('Ubicación actualizada.');
                almRecargarMostrando(id);
            } else {
                // El error va TAMBIÉN por toast: si el guardado se disparó al cerrar el modal,
                // el mensaje inline queda dentro de un modal ya oculto y nadie lo vería.
                var msg = (res.b && res.b.message) || 'No se pudo guardar la ubicación.';
                revertir();
                showErr('almDetUbicacionError', msg);
                toast(msg, 'error');
            }
        })
        .catch(function () {
            unpre();
            revertir();
            showErr('almDetUbicacionError', 'Error de red.');
            toast('Error de red al guardar la ubicación.', 'error');
        });
    };

    // ── Modal "Movimientos del producto" (kardex de UN producto en el almacén abierto) ──
    // Sale de la copia local (AlmacenLocal.movimientos con mini). Estado en window.__almKp.
    window.__almKp = { idProducto: null, tipo: '', desde: '', hasta: '' };

    // Deja los tres controles (tipo + ambas fechas) en blanco y sincroniza el estado.
    // NO recarga: quien la llama decide cuándo pedir los datos. La usan tanto la
    // apertura del modal como el botón "Limpiar" — antes estaba copiada en las dos.
    function almKpResetFiltros() {
        if (el('almKpDesde'))      el('almKpDesde').value = '';
        if (el('almKpHasta'))      el('almKpHasta').value = '';
        if (el('almKpTipoSelect')) el('almKpTipoSelect').value = '';
        window.__almKp.tipo = window.__almKp.desde = window.__almKp.hasta = '';
    }

    window.almAbrirKardexProducto = function (idProducto, codigo, nombre, um, saldo) {
        window.__almKp.idProducto = idProducto;
        almKpResetFiltros();
        el('almKpCodigo').textContent = codigo || '—';
        el('almKpNombre').textContent = nombre || '';
        el('almKpSaldo').textContent  = formatNum(saldo);
        el('almKpUm').textContent     = um || '';
        // Saldo en cero → en rojo, mismo criterio visual que una cantidad que resta.
        var box = el('almKpSaldoBox');
        if (box) box.classList.toggle('cero', !(parseFloat(saldo) > 0));
        almOpen('almKardexProductoModal');
        window.almKpCargar();
    };

    // almKpChipSelect: gestiona el filtro de tipo desde el <select> del modal kardex.
    window.almKpChipSelect = function (tipo) {
        window.__almKp.tipo = tipo || '';
        window.almKpCargar();
    };

    // Quita los tres filtros de golpe y recarga. El botón que la llama solo se ve
    // cuando hay alguno puesto (lo gobierna almKpCargar).
    window.almKpLimpiar = function () {
        almKpResetFiltros();
        window.almKpCargar();
    };

    window.almKpCargar = function (pagina) {
        if (!window.__almKp.idProducto) return;
        window.__almKp.desde = (el('almKpDesde') && el('almKpDesde').value) || '';
        window.__almKp.hasta = (el('almKpHasta') && el('almKpHasta').value) || '';

        // Fecha sin elegir → su texto nativo (dd/mm/aaaa) en gris claro; y "Limpiar"
        // aparece solo si algún filtro está puesto.
        if (el('almKpDesde')) el('almKpDesde').classList.toggle('alm-kp-sinfecha', !window.__almKp.desde);
        if (el('almKpHasta')) el('almKpHasta').classList.toggle('alm-kp-sinfecha', !window.__almKp.hasta);
        var btnLimpiar = el('almKpBtnLimpiar');
        if (btnLimpiar) btnLimpiar.hidden = !(window.__almKp.tipo || window.__almKp.desde || window.__almKp.hasta);

        var f = {
            id_producto: window.__almKp.idProducto, id_almacen: val('almSelAlmacen'),
            tipo: window.__almKp.tipo, desde: window.__almKp.desde, hasta: window.__almKp.hasta,
        };
        almVista().then(function (vista) {
            var data = window.AlmacenLocal.movimientos(vista, f, pagina, { mini: true, porDefecto: POR_DEFECTO });
            var body = el('almKpBody'); if (body) body.innerHTML = data.html;
            var pg = el('almKpPag'); if (pg) pg.innerHTML = data.pagination;
        });
    };

    // Click en links de paginación del kardex del producto.
    document.addEventListener('click', function (e) {
        var a = e.target.closest('#almKpPag a.page-link'); if (!a) return;
        e.preventDefault(); e.stopImmediatePropagation();
        window.almKpCargar(a.dataset.page);
    }, true);

    window.almAbrirAjuste = function (idProducto, codigo, nombre, um, saldo) {
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para registrar movimientos de inventario.')) return;
        var m = el('almAjusteModal');
        m.dataset.idProducto = idProducto;
        m.dataset.nombre = nombre || '';
        m.dataset.saldoVisto = String(parseFloat(saldo) || 0);   // ver almGuardarAjuste
        // Mostrar el saldo actual (sistema) para que el usuario sepa desde qué valor ajusta.
        var sv = el('almAjSaldoActual');
        if (sv) { var s = parseFloat(saldo); sv.textContent = (isNaN(s) ? '—' : formatNum(s)) + (um ? ' ' + um : ''); }
        el('almAjNuevoSaldo').value = '';
        showErr('almAjError', '');
        // En un almacén que lleva el inventario POR PROYECTO el conteo es de cada proyecto: el
        // total no dice a cuál le sobra o le falta, y ajustarlo caía entero en la bolsa común.
        // Las bolsas salen de la copia local (la misma que pinta la tabla), así que sirve
        // también sin internet.
        var idAlm = val('almSelAlmacen');
        almVista().then(function (vista) {
            // Sin la copia no se sabe si el almacén separa por proyecto: abrir con el conteo
            // único en uno que sí separa terminaría en un rechazo del servidor.
            if (!vista.estado.listo) { toast('El inventario aún se está cargando. Intenta de nuevo en unos segundos.', 'error'); return; }
            var bolsas = idAlm ? window.AlmacenLocal.bolsasAuditoria(vista, idAlm, idProducto) : null;
            almAjustePintarBolsas(bolsas, um);
            almOpen('almAjusteModal');
            var primero = bolsas ? document.querySelector('#almAjBolsas input') : el('almAjNuevoSaldo');
            if (primero) setTimeout(function () { try { primero.focus(); } catch (e) {} }, 30);
        }).catch(function () { toast('No se pudo abrir la auditoría. Recarga la página.', 'error'); });
    };
    // Modo del modal: un solo conteo (el total) o uno por proyecto (bolsas != null).
    function almAjustePintarBolsas(bolsas, um) {
        var m = el('almAjusteModal'), multi = !!bolsas;
        m.dataset.multi = multi ? '1' : '';
        m.querySelector('.alm-modal').style.maxWidth = multi ? '480px' : '340px';
        el('almAjSaldoRotulo').textContent = multi ? 'Saldo total del almacén (sistema)' : 'Saldo actual (sistema)';
        el('almAjUnicoWrap').style.display  = multi ? 'none' : '';
        el('almAjBolsasWrap').style.display = multi ? '' : 'none';
        var esc = window.escapeHtml, umTxt = um ? ' ' + esc(um) : '';
        el('almAjBolsas').innerHTML = multi ? bolsas.map(function (b) {
            return '<div class="alm-aj-bolsa' + (b.auditable ? '' : ' fija') + '" data-saldo="' + b.q + '">'
                + '<span class="nom' + (b.c ? ' comun' : '') + '" title="' + esc(b.n) + '">' + esc(b.n) + '</span>'
                + '<span class="qty">' + formatNum(b.q) + umTxt + '</span>'
                + (b.auditable
                    ? '<input type="number" min="0" step="any" class="alm-aj-conteo" placeholder="—" aria-label="Conteo de ' + esc(b.n) + '"'
                      + ' data-frente="' + parseInt(b.f, 10) + '">'
                    : '<span class="fija-txt">Ya no está en este almacén</span>')
                + '</div>';
        }).join('') : '';
        // El aviso de un intento anterior se va al corregir.
        el('almAjBolsas').oninput = function () { showErr('almAjError', ''); };
    }
    // Líneas del ajuste en modo por proyecto: una por cada bolsa CONTADA, también si coincide
    // con lo que muestra la pantalla —como el conteo único—. La copia local puede ir atrás del
    // servidor (otro equipo sacó material): descartar aquí "lo que no cambia" dejaba sin
    // ajustar una bolsa contada. Devuelve {lineas, total} o {error}.
    function almAjusteLineasPorProyecto(idProducto) {
        var total = 0, lineas = [];
        // Con una salida de este producto esperando en la bandeja, lo que se ve por proyecto es
        // una suposición (a qué bolsa irá: el servidor decide al subir) y el saldo visto por
        // bolsa podía no coincidir aunque nadie más lo moviera: entonces no se manda.
        var pend = (window.Bandeja && window.Bandeja.pendientes) ? window.Bandeja.pendientes() : [];
        var supuesto = pend.some(function (it) {
            return it.estado === 'pendiente' && it.cuerpo && Array.isArray(it.cuerpo.lineas)
                && it.cuerpo.lineas.some(function (l) { return String(l.id_producto) === String(idProducto); });
        });
        var filas = document.querySelectorAll('#almAjBolsas .alm-aj-bolsa');
        for (var i = 0; i < filas.length; i++) {
            var fila = filas[i], inp = fila.querySelector('input');
            var sistema = parseFloat(fila.getAttribute('data-saldo')) || 0;
            var raw = inp ? inp.value.trim() : '';
            if (raw === '') { total += sistema; continue; }
            var q = parseFloat(raw);
            if (isNaN(q) || q < 0) return { error: 'El conteo debe ser un número ≥ 0.' };
            // «Sin asignar» solo se cuenta a la baja; si quedó en negativo, se puede llevar a 0.
            if (parseInt(inp.getAttribute('data-frente'), 10) === 0 && q > Math.max(sistema, 0)) {
                return { error: 'El material que sobra cuéntalo en el proyecto al que pertenece, no en «sin asignar».' };
            }
            total += q;
            var linea = { id_producto: idProducto, cantidad: q, id_frente_saldo: parseInt(inp.getAttribute('data-frente'), 10) };
            if (!supuesto) linea.saldo_visto = sistema;
            lineas.push(linea);
        }
        if (!lineas.length) return { error: 'Escribe el conteo de al menos un proyecto.' };
        return { lineas: lineas, total: Math.round(total * 1000) / 1000 };
    }

    // Reevalúa el resaltado de "stock bajo" de una fila con un saldo nuevo, SIN esperar la
    // recarga: actualiza data-saldo y togglea .alm-row-bajo comparando contra data-minimo.
    // Así el color de la fila se actualiza AL INSTANTE tras una auditoría (la
    // recarga posterior lo confirma). Antes el color quedaba "pegado" hasta deseleccionar
    // o recargar. Reutilizable por cualquier operación que cambie el stock de un producto visible.
    function almReevaluarStockFila(idProducto, nuevoSaldo) {
        var tr = document.querySelector('#almTableBody tr.alm-row[data-id-producto="' + idProducto + '"]');
        if (!tr) return;
        var saldo = parseFloat(nuevoSaldo);
        if (isNaN(saldo)) return;
        tr.dataset.saldo = String(saldo);
        var minStr = tr.dataset.minimo;
        var bajo = (minStr !== undefined && minStr !== '') && saldo <= parseFloat(minStr);
        tr.classList.toggle('alm-row-bajo', bajo);
        tr.dataset.bajo = bajo ? '1' : '0';
        // Sincronizar el saldo CACHEADO de la selección (si la fila está seleccionada) para que
        // el control "excede stock" use el saldo nuevo. La RE-EVALUACIÓN del "excede" no se hace
        // aquí: la auditoría siempre recarga a continuación (almRecargarMostrando), y almSelApplyToRows la
        // recalcula en la recarga (evitamos duplicar esa lógica).
        if (almSeleccion[idProducto]) almSeleccion[idProducto].saldo = saldo;
    }

    // Candados anti doble envío de Auditoría y Stock mínimo: el spinner tapa el ratón pero no
    // el teclado, y Enter repetido (atajo Enter de los modales) mandaba el guardado dos veces.
    var almGuardandoAjuste = false, almGuardandoMinimo = false;
    window.almGuardarAjuste = function () {
        if (almGuardandoAjuste) return;
        // Guard de permiso: la Auditoría registra un AJUSTE de inventario, que exige la
        // clave almacen.movimiento. (El stock mínimo se movió a su propio modal/flujo.)
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para registrar movimientos de inventario.')) return;
        var m = el('almAjusteModal');
        var idAlm = val('almSelAlmacen'); if (!idAlm) { showErr('almAjError', 'No hay almacén seleccionado.'); return; }
        var idProducto = parseInt(m.dataset.idProducto, 10);
        // ns = saldo TOTAL que queda en el almacén (lo usa el resaltado de stock bajo de la fila).
        var ns, lineas, titulo;
        if (m.dataset.multi === '1') {
            // Por proyecto: una línea por bolsa contada, cada una con su proyecto.
            var r = almAjusteLineasPorProyecto(idProducto);
            if (r.error) { showErr('almAjError', r.error); return; }
            lineas = r.lineas; ns = r.total;
            titulo = 'Auditoría · ' + (m.dataset.nombre || ('Producto #' + idProducto)) + ' · ' + lineas.length + ' proyecto' + (lineas.length === 1 ? '' : 's');
        } else {
            var nuevoSaldoRaw = val('almAjNuevoSaldo');
            if (nuevoSaldoRaw === '') { showErr('almAjError', 'Indica el saldo según el conteo físico.'); return; }
            ns = parseFloat(nuevoSaldoRaw);
            if (isNaN(ns) || ns < 0) { showErr('almAjError', 'El nuevo saldo debe ser un número ≥ 0.'); return; }
            lineas = [{ id_producto: idProducto, cantidad: ns, saldo_visto: parseFloat(m.dataset.saldoVisto) || 0 }];
            titulo = 'Auditoría · ' + (m.dataset.nombre || ('Producto #' + idProducto)) + ' → ' + ns;
        }

        almGuardandoAjuste = true;
        pre();
        // Endpoint unificado de lote: la Auditoría se registra como un lote tipo=AJUSTE (una
        // línea, o una por proyecto). El backend ignora los campos de Nota de Entrega para
        // AJUSTE. Sin internet queda en la bandeja y el saldo contado ya se ve en la tabla.
        window.Bandeja.enviar(ROUTE_LOTE, {
            method: 'POST',
            body: { id_almacen: idAlm, tipo: 'AJUSTE', motivo: 'Auditoría de Inventario', lineas: lineas },
        }, {
            titulo: titulo,
            // saldo_visto + marcarDiferido: si esto espera sin internet y al subir el saldo ya no
            // es el que se contó (otro movió el producto), el servidor lo rechaza para recontar.
            tipo: 'ajuste', datos: { id_almacen: parseInt(idAlm, 10), lineas: lineas }, marcarDiferido: true,
        }).then(function (res) {
              unpre();
              if (res.enBandeja) { almCerrar('almAjusteModal'); toast('Auditoría guardada. Se registra al volver internet.'); return; }
              // Error: se recarga para ver el dato vigente (conservando "Ver todo"), pero SIN el
              // resalte de "cambiado", porque no cambió nada.
              if (!res.ok) { showErr('almAjError', (res.b && res.b.message) || 'No se pudo registrar la auditoría.'); almCargar({ verTodo: almVerTodoActivo }); return; }
              // Feedback instantáneo del resaltado (rojo/normal) con el saldo auditado;
              // almRecargarMostrando recarga, confirma con el dato fresco y deja la fila a la vista.
              almReevaluarStockFila(m.dataset.idProducto, ns);
              // Tras la recarga, dejar el teclado listo en el input de cantidad de esta fila
              // (sigue seleccionada) — sin tener que deseleccionar/reseleccionar para escribir.
              _almPendingFocusId = m.dataset.idProducto;
              almCerrar('almAjusteModal'); toast('Auditoría registrada.'); almRecargarMostrando(m.dataset.idProducto);
          }).catch(function () { unpre(); showErr('almAjError', 'Error de red.'); })
          .finally(function () { almGuardandoAjuste = false; });
    };

    // ── Modal "Stock mínimo (alerta)" — setea SOLO el mínimo de alerta del producto en el
    //    almacén actual (PATCH almacen.minimo). Separado de la Auditoría: son dos
    //    operaciones distintas con su propio botón en "Detalles del producto". ──
    window.almAbrirMinimo = function (idProducto, nombre, minimo) {
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para configurar el stock mínimo.')) return;
        var m = el('almMinimoModal'); if (!m) return;
        m.dataset.idProducto = idProducto;
        m.dataset.minimoOrig = (minimo == null ? '' : String(minimo)); // para detectar si cambió
        el('almMinValor').value = (minimo == null ? '' : minimo);
        showErr('almMinError', ''); almOpen('almMinimoModal');
    };

    window.almGuardarMinimo = function () {
        if (almGuardandoMinimo) return;
        if (!ensurePerm(HAS_MOVER, 'No tienes permiso para configurar el stock mínimo.')) return;
        var m = el('almMinimoModal');
        var idAlm = val('almSelAlmacen'); if (!idAlm) { showErr('almMinError', 'No hay almacén seleccionado.'); return; }
        var minimoRaw = val('almMinValor');
        // Si no cambió respecto al valor original, no hay nada que guardar.
        if (minimoRaw === (m.dataset.minimoOrig || '')) { almCerrar('almMinimoModal'); return; }
        var nuevoMinimo = null;
        if (minimoRaw !== '') {
            // El mínimo de alerta debe ser > 0 (un mínimo de 0 no avisa de nada, equivale a
            // "sin alerta" — que ya se logra dejando el campo vacío).
            nuevoMinimo = parseFloat(minimoRaw);
            if (isNaN(nuevoMinimo) || nuevoMinimo <= 0) { showErr('almMinError', 'El mínimo debe ser un número mayor que 0 (o dejarlo vacío para quitar la alerta).'); return; }
        }
        almGuardandoMinimo = true;
        pre();
        window.apiFetch(ROUTE_MIN(idAlm), {
            method: 'PATCH',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json'},
            body: JSON.stringify({ id_producto: m.dataset.idProducto, cantidad_minima: (minimoRaw === '' ? null : nuevoMinimo) })
        }).then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
          .then(function (res) {
              unpre();
              if (!res.ok) { showErr('almMinError', (res.b && res.b.message) || 'No se pudo actualizar el stock mínimo.'); return; }
              almCerrar('almMinimoModal'); toast('Stock mínimo actualizado.'); almRecargarMostrando(m.dataset.idProducto);
          }).catch(function () { unpre(); showErr('almMinError', 'Error de red.'); })
          .finally(function () { almGuardandoMinimo = false; });
    };

    // confirmación reutilizable (usa el modal estándar de la app si existe; si no, confirm()).
    // Atajo local sobre window.confirmarAccion (layout_ui.js), que ya trae dentro el
    // respaldo al confirm() del navegador y el quitado de etiquetas del mensaje. Ese
    // helper existe justamente para no repetir el if/else en cada módulo; aquí solo se
    // fijan el tipo y los rótulos que usa todo el inventario.
    function almConfirm(msg, onYes) {
        window.confirmarAccion({
            type: 'danger', title: '¿Confirmar?', message: msg,
            confirmText: 'Aceptar', cancelText: 'Cancelar',
        }, onYes);
    }

    // ── Bloque CRUD de Almacenes + Productos ──
    // Las funciones se definen SIEMPRE (sin guard de Blade alrededor del bloque).
    // Cada una llama a ensurePerm(...) antes de actuar — si el usuario no tiene
    // la clave necesaria, se muestra toast moderno y no se ejecuta nada mas. Esto
    // reemplaza al viejo patron donde el bloque entero estaba envuelto en un
    // condicional Blade con stubs en la rama alternativa, que dejaba al usuario
    // sin feedback visible (los botones se ocultaban).
    // NOTA: NUNCA escribas directivas Blade textualmente dentro de comentarios
    // JavaScript — Blade las compila aunque esten en un comentario y produce PHP
    // invalido al renderizar la vista.
    var ROUTE_ALM = CFG.rutas.almacenesStore;
    function ROUTE_ALM_ITEM(id) { return ROUTE_INDEX + '/almacenes/' + id; }
    function ROUTE_ALM_LOGISTICA(id) { return ROUTE_ALM_ITEM(id) + '/logistica'; }
    function ROUTE_PROD_ITEM(id) { return ROUTE_INDEX + '/productos/' + id; }

    // Selección del custom-dropdown "Tipo" en el modal de almacén
    window.almNvTipoSelect = function (value, label) {
        var hidden = document.getElementById('almNvTipo');
        var display = document.getElementById('almNvTipoDisplay');
        var dropdown = document.getElementById('almNvTipoDropdown');
        if (hidden) hidden.value = value;
        if (display) display.value = label;
        // Marcar el item seleccionado
        dropdown.querySelectorAll('.dropdown-item').forEach(function(i) {
            i.classList.toggle('selected', i.dataset.value === value);
        });
        // Cerrar el dropdown (dejar que el CSS lo oculte al quitar .active)
        dropdown.classList.remove('active');
        var content = dropdown.querySelector('.dropdown-content');
        if (content) content.style.display = '';
        var trigger = dropdown.querySelector('.dropdown-trigger');
        if (trigger) trigger.style.borderColor = '#cbd5e0';
        // Actualizar visibilidad del panel de frentes
        window.almToggleFrentes();
        // El campo Nombre cambia de sentido con el tipo: en PROYECTO es el nombre del
        // proyecto (se elige de la lista); en GENERAL es un almacén central, que no
        // corresponde a ningún frente y por eso se escribe.
        window.almNvNombreModo();
    };

    // Ajusta el campo Nombre al tipo elegido. UN solo sitio decide qué se ve, para que el
    // texto de ayuda, el placeholder y la lista no puedan quedar diciendo cosas distintas.
    // En GENERAL no lleva texto de ayuda: el placeholder ya dice qué escribir.
    window.almNvNombreModo = function () {
        var esProyecto = (el('almNvTipo') || {}).value !== 'GENERAL';
        var inp  = el('almNvNombre');
        var hint = el('almNvNombreHint');
        var dd   = el('almNvNombreDropdown');
        if (inp)  inp.placeholder = esProyecto ? 'Elige el proyecto…' : 'Ej: ALMACÉN CENTRAL CARACAS';
        if (hint) hint.hidden = !esProyecto;
        // En GENERAL la lista de proyectos sobra: se oculta y el campo queda como uno de
        // texto normal (el caret desaparece con ella).
        if (dd) {
            dd.classList.toggle('alm-dd-sin-lista', !esProyecto);
            if (!esProyecto) dd.classList.remove('active');
        }
    };

    // Filtra la lista de proyectos por lo que se va escribiendo: la lista guía, pero lo que
    // vale es el texto del input.
    window.almNvNombreFilter = function (inp) {
        var t = (inp.value || '').trim();
        var items = document.querySelectorAll('#almNvNombreItems .dropdown-item');
        // Las palabras en cualquier orden, sin acentos, con margen si nada sale exacto
        // (fuzzy_search.js · filtrar, la misma regla que los filtros Frente de las pantallas).
        var quedan = new Set(window.FuzzySearch.filtrar(Array.prototype.slice.call(items), t,
            function (i) { return i.dataset.nombre || ''; }));
        var visibles = 0;
        items.forEach(function (i) {
            var ok = quedan.has(i);
            i.style.display = ok ? '' : 'none';
            if (ok) visibles++;
        });
        var nm = el('almNvNombreNoMatch'); if (nm) nm.style.display = (visibles === 0 && t) ? '' : 'none';
        // En GENERAL no hay lista que abrir (la oculta .alm-dd-sin-lista): marcarla como
        // abierta dejaria el desplegable en un estado que no se ve pero existe.
        var dd = el('almNvNombreDropdown');
        if (dd && !dd.classList.contains('alm-dd-sin-lista')) dd.classList.add('active');
    };

    // Elegir un proyecto pone su nombre Y lo tilda abajo en "Frentes del almacén":
    // es el mismo dato, y dejar el almacén llamado como un frente que no atiende era el
    // error mas facil de cometer. Los demas frentes ya tildados se respetan (un almacen de
    // proyecto puede servir a varios, como Patio El Tigre).
    window.almNvNombrePick = function (idFrente, nombre) {
        var inp = el('almNvNombre'); if (inp) inp.value = nombre;
        var chk = el('almNvFrente_' + idFrente);
        if (chk && !chk.checked) { chk.checked = true; window.almNvFrentesUpdate(); }
        var dd = el('almNvNombreDropdown'); if (dd) dd.classList.remove('active');
    };

    // Formato por defecto (Almacen::FORMATO_NOTA_VERTICAL). Los formatos VÁLIDOS no se
    // repiten aquí: son los checks que el blade ya pintó desde Almacen::FORMATOS_NOTA, así
    // que una lista aparte en JS solo podría desincronizarse.
    var ALM_FORMATO_NOTA_DEF = CFG.formatoNotaDef;
    // El valor HORIZONTAL sale del modelo (Almacen::FORMATO_NOTA_HORIZONTAL) y no escrito a
    // mano: se le pasa al formulario compartido de la Nota (AlmSalidaNota), que con él decide
    // qué campos pide el modal de salida. Es el ÚNICO formato que el JS necesita nombrar (el resto se comporta como el
    // vertical de siempre), por eso va este solo y no una copia de FORMATOS_NOTA.
    var ALM_FORMATO_NOTA_HORIZONTAL = CFG.formatoNotaHorizontal;

    // Firmantes fijos de la nota horizontal: ÚNICO sitio que empareja cada campo del modal
    // con su columna en la BD. Lo usan el reset, la carga al editar y el guardado, así que
    // esos tres no se pueden desincronizar (antes de esto habría que repetir la lista 3 veces
    // y un renombre a medias dejaba el campo guardándose vacío sin avisar).
    var ALM_FIRMANTES_CAMPOS = [
        { id: 'almNvCedulaAlmacenista', col: 'CEDULA_ALMACENISTA' },
        { id: 'almNvSop1Nom',           col: 'SOPORTE_1_NOM' },
        { id: 'almNvSop1Car',           col: 'SOPORTE_1_CAR' },
        { id: 'almNvSop1Ced',           col: 'SOPORTE_1_CED' },
        { id: 'almNvSop2Nom',           col: 'SOPORTE_2_NOM' },
        { id: 'almNvSop2Car',           col: 'SOPORTE_2_CAR' },
        { id: 'almNvSop2Ced',           col: 'SOPORTE_2_CED' },
        { id: 'almNvSegNom',            col: 'SEGURIDAD_NOM' },
        { id: 'almNvSegCar',            col: 'SEGURIDAD_CAR' },
        { id: 'almNvSegCed',            col: 'SEGURIDAD_CED' }
    ];

    // Deja tildado UN formato y destilda el resto. Es el ÚNICO sitio que escribe el hidden
    // #almNvFormato, así que los checks y el valor que se guarda no se pueden separar: lo
    // llaman los propios checks (onchange), el reset y la carga al editar.
    //
    // Volver a tildar el que ya estaba lo deja igual: el navegador lo destilda al hacer clic
    // y aquí se vuelve a marcar, así que SIEMPRE queda exactamente uno.
    window.almNvFormatoSelect = function (value) {
        var checks = Array.prototype.slice.call(document.querySelectorAll('#almNvFormatoOpts input[type="checkbox"]'));
        // Un valor que no corresponde a ningún check cae al default, igual que
        // Almacen::normalizarFormatoNota en el backend: el modal nunca queda con un formato
        // que el servidor no acepta.
        if (!checks.some(function (c) { return c.value === value; })) value = ALM_FORMATO_NOTA_DEF;
        var hidden = el('almNvFormato');
        if (hidden) hidden.value = value;
        checks.forEach(function (c) { c.checked = (c.value === value); });
        // Los dos SOPORTADO solo existen en el formato horizontal (ENTREGADO no: lo imprimen
        // los dos, ver el modal). Se OCULTAN, no se limpian: alternar de formato no debe
        // borrar lo que el usuario ya escribió.
        var firm = el('almNvFirmantesWrap');
        if (firm) firm.hidden = (value !== 'HORIZONTAL');
    };

    window.almToggleFrentes = function () {
        // El selector de frentes aplica a AMBOS tipos de almacén: la visibilidad
        // para los usuarios LOCAL se define por los frentes asociados, sea GENERAL
        // o PROYECTO (ver Almacen::visiblesPara). Antes se ocultaba para GENERAL.
        var wrap = el('almNvFrentesWrap');
        if (wrap) wrap.style.display = '';
        almNvUnicoModo();
    };
    // Checkboxes del multiselect de frentes del modal de almacén.
    function almNvFrenteChecks() { return Array.prototype.slice.call(document.querySelectorAll('#almNvFrentesSelect input[type="checkbox"]')); }
    // Filtra las opciones de frente al escribir en el input principal del trigger.
    window.almNvFrentesFilter = function (inp) {
        var v = (inp && inp.value || '').trim();
        var visibles = 0;
        var opts = document.querySelectorAll('#almNvFrentesSelect .alm-frente-opt');
        // Las palabras en cualquier orden, sin acentos, con margen si nada sale exacto
        // (fuzzy_search.js · filtrar, la misma regla que los filtros Frente de las pantallas).
        var quedan = new Set(window.FuzzySearch.filtrar(Array.prototype.slice.call(opts), v,
            function (i) { return i.textContent; }));
        opts.forEach(function (i) {
            var match = quedan.has(i);
            i.style.display = match ? '' : 'none';
            if (match) visibles++;
        });
        var noMatch = el('almNvFrentesNoMatch');
        if (noMatch) noMatch.style.display = (v !== '' && visibles === 0) ? '' : 'none';
        // Mientras filtra, mantener el menú abierto.
        var box = el('almNvFrentesSelect');
        if (box && v !== '' && !box.classList.contains('active')) box.classList.add('active');
    };
    // Actualiza el placeholder del trigger según cuántos frentes están marcados.
    window.almNvFrentesUpdate = function () {
        var inp = el('almNvFrentesInput'); if (!inp) return;
        var sel = almNvFrenteChecks().filter(function (c) { return c.checked; });
        if (sel.length === 0)      inp.placeholder = 'Selecciona los frentes…';
        else if (sel.length === 1) {
            var sp = sel[0].closest('.multiselect-item').querySelector('span');
            inp.placeholder = sp ? sp.textContent.trim() : '1 frente';
        }
        else inp.placeholder = sel.length + ' frentes seleccionados';
        almNvUnicoModo();
    };
    // «Un solo inventario» solo se ofrece donde hay qué juntar: PROYECTO con 2 o más frentes.
    // Oculta conserva su valor, que se manda igual (quitar un frente no la borra).
    function almNvUnicoModo() {
        var wrap = el('almNvUnicoWrap'); if (!wrap) return;
        var n = almNvFrenteChecks().filter(function (c) { return c.checked; }).length;
        wrap.hidden = (el('almNvTipo') || {}).value === 'GENERAL' || n < 2;
    }
    function almNvSetFrentes(ids) {
        var set = {}; (ids || []).forEach(function (x) { set[String(x)] = true; });
        almNvFrenteChecks().forEach(function (c) { c.checked = !!set[c.value]; });
        // Reset del filtro (vaciar el input principal y volver a mostrar todas las opciones).
        var inp = el('almNvFrentesInput'); if (inp) inp.value = '';
        var box = el('almNvFrentesSelect');
        if (box) {
            box.querySelectorAll('.alm-frente-opt').forEach(function (i) { i.style.display = ''; });
            var nm = el('almNvFrentesNoMatch'); if (nm) nm.style.display = 'none';
            box.classList.remove('active');
        }
        window.almNvFrentesUpdate();
    }
    // Logística del almacén en el modal: una fila editable por chofer o vehículo. Se manda al
    // guardar SOLO si se terminó de cargar (ALM_NV_LOG_LISTA): guardar una lista que no llegó
    // borraría la del almacén.
    var ALM_NV_LOG_LISTA = false;
    var ALM_NV_LOG = {
        choferes:  { caja: 'almNvLogChoferes',  doc: 'Cédula', max: 30, vacio: 'Sin choferes.' },
        vehiculos: { caja: 'almNvLogVehiculos', doc: 'Placa',  max: 30, vacio: 'Sin vehículos.' }
    };
    function almNvLogFila(tipo, it) {
        var cfg = ALM_NV_LOG[tipo];
        return '<div class="alm-firm-fila alm-log-fila">'
            + '<input type="text" data-campo="nombre" maxlength="150" autocomplete="off" aria-label="' + (tipo === 'choferes' ? 'Nombre del chofer' : 'Vehículo') + '"'
            +   ' placeholder="' + (tipo === 'choferes' ? 'Nombre y apellido' : 'Tipo, marca y modelo') + '" value="' + escHtml(it.nombre || '') + '">'
            + '<input type="text" data-campo="documento" maxlength="' + cfg.max + '" autocomplete="off" aria-label="' + cfg.doc + '" placeholder="' + cfg.doc + '" value="' + escHtml(it.documento || '') + '">'
            + '<button type="button" class="alm-det-quitar" title="Quitar" onclick="window.almNvLogQuitar(this)"><i class="material-icons">close</i></button>'
            + '</div>';
    }
    function almNvLogPintar(tipo, lista) {
        var caja = el(ALM_NV_LOG[tipo].caja); if (!caja) return;
        caja.innerHTML = lista.length ? lista.map(function (it) { return almNvLogFila(tipo, it); }).join('')
            : '<div class="alm-log-vacio">' + ALM_NV_LOG[tipo].vacio + '</div>';
    }
    window.almNvLogAgregar = function (tipo) {
        var caja = el(ALM_NV_LOG[tipo].caja); if (!caja) return;
        var vacio = caja.querySelector('.alm-log-vacio'); if (vacio) vacio.remove();
        caja.insertAdjacentHTML('beforeend', almNvLogFila(tipo, {}));
        caja.lastElementChild.querySelector('input').focus();
    };
    window.almNvLogQuitar = function (btn) {
        var caja = btn.closest('.alm-log-filas');
        btn.closest('.alm-log-fila').remove();
        if (caja && !caja.querySelector('.alm-log-fila')) {
            almNvLogPintar(caja.id === ALM_NV_LOG.choferes.caja ? 'choferes' : 'vehiculos', []);
        }
    };
    function almNvLogLeer(tipo) {
        return Array.prototype.map.call(document.querySelectorAll('#' + ALM_NV_LOG[tipo].caja + ' .alm-log-fila'), function (f) {
            return { nombre: f.querySelector('[data-campo="nombre"]').value.trim(), documento: f.querySelector('[data-campo="documento"]').value.trim() };
        }).filter(function (x) { return x.nombre || x.documento; });
    }
    function almNvLogCargar(id) {
        ALM_NV_LOG_LISTA = false;
        window.apiFetch(ROUTE_ALM_LOGISTICA(id), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || el('almAlmacenModal').dataset.idAlmacen !== String(id)) return;
                // Solo las de la lista del almacén: la flota se sugiere sola y no se edita aquí.
                var propias = function (l) { return (l || []).filter(function (x) { return x.origen === 'almacen'; }); };
                almNvLogPintar('choferes', propias(d.choferes));
                almNvLogPintar('vehiculos', propias(d.vehiculos));
                ALM_NV_LOG_LISTA = true;
            })
            .catch(function () {});
    }
    function almResetAlmacenModal() {
        delete el('almAlmacenModal').dataset.idAlmacen;
        almNvLogPintar('choferes', []); almNvLogPintar('vehiculos', []);
        ALM_NV_LOG_LISTA = true;   // almacén nuevo: su lista es la vacía de arriba
        el('almNvNombre').value = ''; el('almNvUbicacion').value = '';
        if (el('almNvAlmacenista'))      el('almNvAlmacenista').value = '';
        if (el('almNvCargoAlmacenista')) el('almNvCargoAlmacenista').value = '';
        ALM_FIRMANTES_CAMPOS.forEach(function (c) { var e = el(c.id); if (e) e.value = ''; });
        // Almacén nuevo = formato por defecto; cambiarlo es una decisión explícita.
        almNvFormatoSelect(ALM_FORMATO_NOTA_DEF);
        // Reset del filtro de la lista de proyectos del campo Nombre.
        var nvNom = el('almNvNombre'); if (nvNom) window.almNvNombreFilter(nvNom);
        var nvDd  = el('almNvNombreDropdown'); if (nvDd) nvDd.classList.remove('active');
        // Ya deja el Nombre en modo PROYECTO (almNvTipoSelect llama a almNvNombreModo).
        almNvTipoSelect('PROYECTO', 'Proyecto (por frentes)');
        el('almNvUnico').checked = false;
        almNvSetFrentes([]);
        showErr('almNvError', '');
    }
    // Al abrir el modal el cursor va al Nombre, pero SIN desplegar la lista de proyectos:
    // el focusin global de uicomponents.js abre cualquier desplegable al enfocar su campo,
    // y el modal aparecía con la lista ya abierta tapando el formulario. La lista se abre al
    // hacer clic en el campo o al escribir (almNvNombreFilter). En el teléfono no se enfoca:
    // subiría el teclado encima del modal nada más abrirlo.
    function almNvEnfocarNombre() {
        if (!window.matchMedia('(hover: hover)').matches) return;
        var inp = el('almNvNombre'); if (!inp) return;
        inp.focus();
        var dd = el('almNvNombreDropdown'); if (dd) dd.classList.remove('active');
    }
    /**
     * Cierra "Nuevo/Editar almacén" y, si se llegó desde "Gestionar almacenes", VUELVE allí.
     *
     * Sin esto, cancelar dejaba al usuario en la tabla de inventario, sin ningún modal: había
     * abierto Gestionar, pulsado "Nuevo almacén" —que cierra Gestionar para no apilar dos— y al
     * arrepentirse perdía el sitio donde estaba. Es el mismo patrón que almVolverADetalle usa
     * en los sub-modales de "Detalles del producto".
     */
    window.almCerrarAlmacenModal = function () {
        almCerrar('almAlmacenModal');
        if (window.almDesdeGestionar && el('almAdminAlmacenesModal')) almOpen('almAdminAlmacenesModal');
        window.almDesdeGestionar = false;
    };
    /**
     * El botón "Nuevo almacén" que vive DENTRO de "Gestionar almacenes".
     *
     * En una función y no en el onclick del blade para que las tres cosas que hay que hacer
     * —marcar de dónde se viene, cerrar Gestionar y abrir el formulario— pasen juntas o no
     * pasen: escritas sueltas en el HTML, si el módulo aún no había cargado se cerraba
     * Gestionar y no se abría nada, dejando la pantalla pelada y la bandera encendida.
     */
    window.almNuevoAlmacenDesdeGestionar = function () {
        window.almDesdeGestionar = true;
        // Se abre PRIMERO y solo entonces se cierra Gestionar: si faltara el permiso,
        // almAbrirAlmacen sale por su toast sin abrir nada, y cerrar antes habría dejado al
        // usuario mirando la tabla sin saber por qué.
        window.almAbrirAlmacen();
        var nuevo = el('almAlmacenModal');
        if (nuevo && nuevo.classList.contains('open')) almCerrar('almAdminAlmacenesModal');
        else window.almDesdeGestionar = false;
    };
    window.almAbrirAlmacen = function () {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para crear almacenes.')) return;
        almResetAlmacenModal();
        el('almNvTitulo').textContent = 'Nuevo almacén';
        almOpen('almAlmacenModal'); setTimeout(almNvEnfocarNombre, 60);
    };
    window.almEditarAlmacen = function (id) {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para editar almacenes.')) return;
        // La bandera se pone DESPUÉS de comprobar que el almacén existe: si no, este camino
        // salía por el toast dejándola encendida sin que nadie la apagara, y el siguiente
        // cierre del modal reabría Gestionar sin venir de allí.
        var d = (window.almAlmacenesData || {})[id]; if (!d) { toast('No se encontró el almacén.', 'error'); return; }
        // Editar SIEMPRE se entra desde Gestionar: al cancelar se vuelve allí.
        window.almDesdeGestionar = true;
        almResetAlmacenModal();
        el('almAlmacenModal').dataset.idAlmacen = id;
        el('almNvTitulo').textContent = 'Editar almacén';
        el('almNvNombre').value = d.NOMBRE || ''; el('almNvUbicacion').value = d.UBICACION || '';
        if (el('almNvAlmacenista'))      el('almNvAlmacenista').value      = d.ALMACENISTA || '';
        if (el('almNvCargoAlmacenista')) el('almNvCargoAlmacenista').value = d.CARGO_ALMACENISTA || '';
        ALM_FIRMANTES_CAMPOS.forEach(function (c) { var e = el(c.id); if (e) e.value = d[c.col] || ''; });
        // Va DESPUÉS de rellenar los firmantes: es quien decide si el bloque se ve o se oculta.
        almNvFormatoSelect(d.FORMATO_NOTA);
        var tipo = d.TIPO || 'PROYECTO';
        almNvTipoSelect(tipo, tipo === 'GENERAL' ? 'General (central)' : 'Proyecto (por frentes)');
        el('almNvUnico').checked = !!d.INVENTARIO_UNICO;
        almNvSetFrentes(d.frentes || []);
        window.almToggleFrentes();
        almNvLogCargar(id);
        almCerrar('almAdminAlmacenesModal');
        almOpen('almAlmacenModal'); setTimeout(almNvEnfocarNombre, 60);
    };
    window.almGuardarAlmacen = function () {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para guardar almacenes.')) return;
        var m = el('almAlmacenModal');
        if (!m) { toast('Modal no encontrado.', 'error'); return; } // defensa: nunca deberia pasar
        var id = m.dataset.idAlmacen || null;
        var nombre = val('almNvNombre'), tipo = val('almNvTipo') || 'PROYECTO';
        var almacenista = val('almNvAlmacenista');
        var cargo       = val('almNvCargoAlmacenista');
        // Siempre se manda: al editar, omitirlo dejaría el formato como estaba (el backend no
        // lo toca si no viene), y aquí SÍ queremos que mande lo que el usuario ve tildado.
        var formato     = val('almNvFormato') || ALM_FORMATO_NOTA_DEF;
        // Validacion local: mostramos banner + toast + foco. Sin esto el usuario solo
        // veia una linea chiquita al pie del modal y reportaba "el boton no hace nada".
        function _fail(msg, focusId) {
            showErr('almNvError', msg);
            toast(msg, 'error');
            if (focusId) { var inp = el(focusId); if (inp) inp.focus(); }
        }
        if (!nombre)      { _fail('El nombre es obligatorio.',                'almNvNombre');          return; }
        if (!tipo)        { _fail('El tipo es obligatorio.',                  'almNvTipoDisplay');     return; }
        if (!almacenista) { _fail('El nombre de quien ENTREGA es obligatorio.', 'almNvAlmacenista');     return; }
        if (!cargo)       { _fail('El cargo de quien ENTREGA es obligatorio.',  'almNvCargoAlmacenista');return; }
        // Frentes para AMBOS tipos: la asociación define qué usuarios LOCAL ven el
        // almacén (ver Almacen::visiblesPara). Mínimo 1, sea GENERAL o PROYECTO.
        var frentes = [];
        almNvFrenteChecks().forEach(function (c) { if (c.checked) frentes.push(parseInt(c.value, 10)); });
        if (frentes.length === 0) { _fail('Selecciona al menos un frente.', 'almNvFrentesInput'); return; }
        // Firmantes: se mandan SIEMPRE, tildado el formato que esté. Si se mandaran solo con
        // HORIZONTAL, pasar un almacén a Vertical y volver a Horizontal perdería lo escrito en
        // ese guardado intermedio. El backend los acepta en los dos formatos y el vertical
        // simplemente no los imprime.
        var cuerpo = {
            NOMBRE:            nombre,
            TIPO:              tipo,
            UBICACION:         val('almNvUbicacion') || null,
            ALMACENISTA:       val('almNvAlmacenista') || null,
            CARGO_ALMACENISTA: val('almNvCargoAlmacenista') || null,
            FORMATO_NOTA:      formato,
            INVENTARIO_UNICO:  el('almNvUnico').checked,
            frentes:           frentes
        };
        ALM_FIRMANTES_CAMPOS.forEach(function (c) { cuerpo[c.col] = val(c.id) || null; });
        if (ALM_NV_LOG_LISTA) {
            var logistica = { choferes: almNvLogLeer('choferes'), vehiculos: almNvLogLeer('vehiculos') };
            var incompleto = logistica.choferes.concat(logistica.vehiculos).filter(function (x) { return !x.nombre || !x.documento; })[0];
            if (incompleto) { _fail('En la logística, cada chofer lleva nombre y cédula y cada vehículo, descripción y placa.'); return; }
            cuerpo.logistica = logistica;
        }

        // Sin internet no se guarda (cambia frentes y saldos en el servidor): lo escrito queda en
        // el modal para guardarlo al volver la conexión. Antes solo decía «Error de red».
        if (window.Bandeja.sinConexion()) { _fail('Sin conexión no se puede guardar el almacén. Inténtalo al volver internet.'); return; }
        var url = id ? ROUTE_ALM_ITEM(id) : ROUTE_ALM;
        pre();
        window.apiFetch(url, {
            method: id ? 'PATCH' : 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json'},
            body: JSON.stringify(cuerpo)
        })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
        .then(function (res) {
            unpre();
            if (res.ok) {
                // Se cierra a secas, sin volver a Gestionar: la pagina entera se rehace abajo
                // con la lista ya al dia. La bandera se apaga igual para que su ciclo de vida
                // quede completo aqui y no dependa de que la recarga la borre.
                window.almDesdeGestionar = false;
                almCerrar('almAlmacenModal'); toast(res.b.message || (id ? 'Almacén actualizado.' : 'Almacén creado.'));
                var newId = res.b.almacen && (res.b.almacen.ID_ALMACEN || res.b.almacen.id);
                // Recargar (cambió la lista del selector / nombres) cuando la copia local ya trae
                // el guardado (alDia, máx. 10 s): si no, la tabla nueva se pintaba con el almacén
                // de antes — p. ej. «Un solo inventario» recién marcado seguía preguntando el
                // proyecto. El medio segundo deja leer el aviso.
                Promise.all([
                    window.CopiaLocal.alDia('almacen'),
                    new Promise(function (listo) { setTimeout(listo, 500); }),
                ]).then(function () { window.location = ROUTE_INDEX + ((id || newId) ? ('?id_almacen=' + (id || newId)) : ''); });
            } else {
                // Error del servidor (validacion 422, conflicto, etc.). Mostramos
                // banner + toast — el toast es la garantia visual de que algo paso.
                var msg = (res.b && res.b.message) || 'No se pudo guardar el almacén.';
                if (res.b && res.b.errors) { msg = Object.values(res.b.errors).map(function (a) { return a.join(' '); }).join(' '); }
                showErr('almNvError', msg);
                toast(msg, 'error');
            }
        })
        .catch(function () { unpre(); showErr('almNvError', 'Error de red.'); toast('Error de red.', 'error'); });
    };
    window.almAbrirAdminAlmacenes = function () {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para gestionar almacenes.')) return;
        almOpen('almAdminAlmacenesModal');
    };
    window.almEliminarAlmacen = function (id, nombre) {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para eliminar almacenes.')) return;
        // El nombre va escapado: el mensaje se pinta con innerHTML (showModal) y el nombre
        // del almacén es texto libre escrito en este mismo módulo.
        almConfirm('¿Eliminar el almacén "<strong>' + escHtml(String(nombre)) + '</strong>"? Si tiene movimientos registrados se desactivará en lugar de borrarse.', function () {
            pre();
            window.apiFetch(ROUTE_ALM_ITEM(id), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, method: 'DELETE'})
            .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
            .then(function (res) {
                unpre();
                if (!res.ok) { toast((res.b && res.b.message) || 'No se pudo eliminar.', 'error'); return; }
                toast(res.b.message || 'Almacén eliminado.');
                // Actualización EN SITIO — sin window.location. Antes se redirigía a
                // ROUTE_INDEX: eso disparaba el spinner de recarga total de la página
                // y, durante el delay de 500ms, se seguía viendo el almacén ya borrado.
                // 1) Quitar la fila del modal "Gestionar almacenes".
                var fila = document.querySelector('#almAdminAlmacenesModal .alm-admin-row[data-id="' + id + '"]');
                if (fila) fila.remove();
                var lista = document.querySelector('#almAdminAlmacenesModal .alm-admin-list');
                if (lista && !lista.querySelector('.alm-admin-row')) {
                    // MISMO texto y mismo estilo que el @empty del blade (index.blade.php, la
                    // lista de "Gestionar almacenes"): borrar el último almacén desde aquí tiene
                    // que dejar la lista igual que si se hubiera abierto ya vacía. Si se cambia
                    // uno hay que cambiar el otro.
                    lista.innerHTML = '<p style="color:#94a3b8;font-size:13px;text-align:center;padding:20px 0;">No hay almacenes todavía. Crea el primero con el botón de abajo.</p>';
                }
                // 2) Quitar la opción del dropdown "Almacén" del header.
                var opt = document.querySelector('#almSelAlmacenDropdown .dropdown-item[data-value="' + id + '"]');
                if (opt) opt.remove();
                // 3) Si el almacén borrado era el filtro activo, limpiarlo para no
                //    pedirle al backend un id que ya no existe.
                var sel = el('almSelAlmacen');
                if (sel && String(sel.value) === String(id)) sel.value = '';
                // 4) Refrescar la tabla de inventario con el filtro vigente (AJAX).
                if (window.almCargar) window.almCargar();
            })
            .catch(function () { unpre(); toast('Error de red.', 'error'); });
        });
    };

    function almResetProductoModal() {
        delete el('almProductoModal').dataset.idProducto;
        delete el('almProductoModal').dataset.ubicacion;
        el('almProdNombre').value = ''; el('almProdUm').value = 'UND'; el('almProdCategoria').value = '';
        if (el('almProdCantInicial')) el('almProdCantInicial').value = '';
        var cs = el('almProdCatSuggest'); if (cs) cs.innerHTML = '';
        var us = el('almProdUmSuggestBox'); if (us) { us.innerHTML = ''; us.classList.remove('open'); }
        almProdFotoLimpiar();
        almProdCatHide();
        // Limpiar resaltados de error de todos los campos del modal
        almProdFieldErr('almProdNombre',  false);
        almProdFieldErr('almProdUm',      false);
        showErr('almProdError', '');
        // Reset de la lista de equivalencias (filtros).
        window._almProdEquivs = [];
        var _ei = el('almProdEquivInput'); if (_ei) _ei.value = '';
        almProdEquivRender();
        var _ew = el('almProdEquivWrap'); if (_ew) _ew.style.display = 'none';
    }
    // ── Foto opcional del alta / edición de producto ──────────────────────────────────
    //
    // Al CREAR no hay id todavía, así que la foto NO se puede subir en el momento: se recorta,
    // se deja en memoria (_almProdFotoPend) y se sube cuando guardar devuelve el id. Al EDITAR
    // se podría subir al instante, pero se hace igual al guardar para que Cancelar no deje una
    // foto cambiada en un producto que no se llegó a guardar.
    //
    // El recorte y la subida son los MISMOS de la cámara de la tabla: window._openCropModal
    // (partials/recorte_foto) y el endpoint productosBase/<id>/foto, que ya convierte a WebP,
    // sube a Drive y borra la anterior. Lo único que se repite de almFotoRecortarYSubir es el guard
    // de entrada (que haya archivo y no pase de 10 MB): son cuatro líneas y sacarlas a una
    // función común costaría más leerlo de lo que ahorra.
    //
    // Ese tope de 10 MB es del archivo que ELIGE el usuario —la foto de un teléfono—, no del
    // que se sube: al recorte le sale un WebP de unos cientos de KB, muy por debajo del
    // max:8192 que valida el servidor. Son dos límites de dos cosas distintas.
    var _almProdFotoPend = null;    // Blob recortado esperando a que exista el producto
    var _almProdFotoUrl  = null;    // object URL de la vista previa, para revocarlo

    function almProdFotoPintar(url) {
        var img = el('almProdFotoImg'), sin = el('almProdFotoSin');
        if (!img || !sin) return;
        if (url) { img.src = url; img.style.display = ''; sin.style.display = 'none'; }
        else     { img.removeAttribute('src'); img.style.display = 'none'; sin.style.display = ''; }
    }
    function almProdFotoLimpiar() {
        _almProdFotoPend = null;
        // Sin revocar, cada foto elegida y descartada se queda en memoria hasta recargar.
        if (_almProdFotoUrl) { try { URL.revokeObjectURL(_almProdFotoUrl); } catch (_) {} _almProdFotoUrl = null; }
        var inp = el('almProdFotoInput'); if (inp) inp.value = '';
        almProdFotoPintar('');
    }
    window.almProdFotoElegir = function (input) {
        var archivo = input && input.files && input.files[0];
        input.value = '';                      // permite volver a elegir el mismo archivo
        if (!archivo) return;
        if (archivo.size > 10 * 1024 * 1024) { toast('La foto supera los 10 MB.', 'error'); return; }
        window._openCropModal(archivo, function (recortada) {
            if (_almProdFotoUrl) { try { URL.revokeObjectURL(_almProdFotoUrl); } catch (_) {} }
            _almProdFotoPend = recortada;
            _almProdFotoUrl  = URL.createObjectURL(recortada);
            almProdFotoPintar(_almProdFotoUrl);
        });
    };
    /**
     * Sube la foto pendiente, si la hay, al producto que acaba de guardarse.
     *
     * Devuelve SIEMPRE una promesa cumplida: que Drive falle no puede tumbar el guardado —el
     * producto ya existe— así que se avisa y se sigue. La foto se vuelve a intentar desde
     * "Detalles del producto" cuando haga falta.
     */
    function almProdSubirFotoPendiente(idProducto) {
        if (!_almProdFotoPend || !idProducto) return Promise.resolve(null);
        var archivo = _almProdFotoPend;
        // Con la IA la subida puede tardar: que se sepa que la foto viene en camino.
        toast('Subiendo la foto del producto…');
        return window.apiPostForm(CFG.rutas.productosBase + '/' + idProducto + '/foto',
                                  { foto: archivo }, 'No se pudo subir la foto.')
            .then(function (b) { if (b) almFotoAviso(b); return (b && b.foto) || null; })
            .catch(function (e) {
                toast('El producto se guardó, pero la foto no: ' + e.message, 'error');
                return null;
            });
    }

    // ── Equivalencias del filtro: lista editable dentro de "Editar producto" ──────────
    // Estado en memoria; se sincroniza al Guardar (updateProducto manda el conjunto completo).
    // Solo FILTROS y solo al EDITAR (para crear, primero se crea el filtro y luego se edita).
    window._almProdEquivs = [];
    function almProdEquivRender() {
        var box = el('almProdEquivList'); if (!box) return;
        if (!window._almProdEquivs.length) {
            box.innerHTML = '<span style="font-size:12px;color:#94a3b8;font-style:italic;">Sin equivalencias aún.</span>';
            return;
        }
        box.innerHTML = window._almProdEquivs.map(function (np, i) {
            var safe = window.escapeHtml(np);   // helper central: antes solo escapaba & y <
            return '<span style="display:inline-flex;align-items:center;gap:6px;background:#f1f5f9;border:1px solid #e2e8f0;color:#334155;border-radius:14px;padding:3px 6px 3px 10px;font-size:12.5px;font-weight:600;">'
                 + safe
                 + '<button type="button" title="Quitar" onclick="window.almProdEquivRemove(' + i + ')" style="border:none;background:#e2e8f0;color:#475569;border-radius:50%;width:18px;height:18px;line-height:1;cursor:pointer;font-weight:700;padding:0;">&times;</button>'
                 + '</span>';
        }).join('');
    }
    window.almProdEquivAdd = function () {
        var inp = el('almProdEquivInput'); if (!inp) return;
        var np = (inp.value || '').trim();
        if (!np) { inp.focus(); return; }
        var norm = function (s) { return String(s).replace(/\s+/g, '').toUpperCase(); }; // sin distinguir may/espacios
        if (window._almProdEquivs.some(function (x) { return norm(x) === norm(np); })) {
            toast('Ese número de parte ya está en la lista.', 'error'); inp.select(); return;
        }
        window._almProdEquivs.push(np);
        almProdEquivRender();
        inp.value = ''; inp.focus();
    };
    window.almProdEquivRemove = function (i) {
        window._almProdEquivs.splice(i, 1);
        almProdEquivRender();
    };
    // Muestra la sección SOLO si se EDITA (idProducto) un filtro o un repuesto (almLlevaCompat).
    window.almProdEquivSyncVisible = function () {
        var wrap = el('almProdEquivWrap'); if (!wrap) return;
        var editing = !!el('almProductoModal').dataset.idProducto;
        wrap.style.display = (editing && almLlevaCompat(val('almProdCategoria'))) ? '' : 'none';
    };
    window.almAbrirProducto = function () {
        if (!ensurePerm(HAS_PRODUCTOS, 'No tienes permiso para crear productos.')) return;
        window.almDesdeDetalle = false;   // "Nuevo producto" NO viene de Detalles → Cancelar no regresa allí
        almResetProductoModal();
        el('almProdIcono').textContent = 'add_circle';
        el('almProdTitulo').textContent = 'Nuevo producto'; el('almProdSubmit').textContent = 'Guardar';
        // Mostrar "Cantidad inicial" solo si hay un almacén seleccionado (el producto se
        // registrará en ese almacén). Si no hay, ocultamos el campo (no tiene sentido).
        var wrap = el('almProdCantInicialWrap');
        if (wrap) wrap.style.display = almSelAlmacenActual() ? '' : 'none';
        almProdPintarProyectos(almSelAlmacenActual());
        almOpen('almProductoModal'); setTimeout(function () { el('almProdNombre').focus(); }, 60);
    };
    // Si el almacén separa por proyecto, la cantidad inicial va a uno de sus proyectos: no
    // puede quedar material «sin asignar». Los proyectos salen de la copia local (sirve sin internet).
    // Cada apertura del modal lleva su número: la respuesta de una apertura anterior (crear) que
    // llega tarde no pinta el selector en la siguiente (editar, que no lo usa).
    var _almProdProyTurno = 0;
    function almProdPintarProyectos(idAlmacen) {
        var wrap = el('almProdProyectoWrap'), sel = el('almProdProyecto');
        if (!wrap || !sel) return;
        var turno = ++_almProdProyTurno;
        wrap.style.display = 'none';
        sel.innerHTML = '<option value="">Elige el proyecto…</option>';
        if (!idAlmacen) return;
        almVista().then(function (vista) {
            if (turno !== _almProdProyTurno) return;
            // Copia local aún cargando (recién abierta la página): se pinta cuando esté lista.
            if (!vista.estado.listo) {
                window.addEventListener('copia-local', function listo(e) {
                    if (e.detail.dominio !== 'almacen' || !e.detail.estado || !e.detail.estado.listo) return;
                    window.removeEventListener('copia-local', listo);
                    if (turno === _almProdProyTurno && el('almProductoModal').classList.contains('open')) almProdPintarProyectos(idAlmacen);
                });
                return;
            }
            var alm = vista.catalogo('almacenes').filter(function (a) { return String(a.id) === String(idAlmacen); })[0];
            if (!alm || !alm.separa) return;
            var nombres = {};
            vista.catalogo('frentes').forEach(function (f) { nombres[f.id] = f.nombre; });
            var esc = window.escapeHtml;
            sel.innerHTML += (alm.frentes || []).map(function (f) { return { id: f, n: nombres[f] || ('#' + f) }; })
                .sort(function (a, b) { return a.n.localeCompare(b.n); })
                .map(function (f) { return '<option value="' + parseInt(f.id, 10) + '">' + esc(f.n) + '</option>'; }).join('');
            wrap.style.display = '';
        }).catch(function () {});
    }
    window.almEditarProducto = function (id, cod, nom, um, cat, ubicacion) {
        if (!ensurePerm(HAS_PRODUCTOS, 'No tienes permiso para editar productos.')) return;
        almResetProductoModal();
        el('almProductoModal').dataset.idProducto = id;
        // La ubicación ya NO se edita en este modal (se movió a "Detalles del producto"),
        // pero almGuardarProducto la reenvía tal cual para no borrarla al editar otro campo.
        el('almProductoModal').dataset.ubicacion = ubicacion || '';
        // El código no se edita (lo puso el sistema al crear): va en el título, de referencia.
        el('almProdIcono').textContent = 'edit';
        el('almProdTitulo').textContent = 'Editar producto' + (cod ? ' · ' + cod : ''); el('almProdSubmit').textContent = 'Guardar';
        el('almProdNombre').value = nom || ''; el('almProdUm').value = um || 'UND'; el('almProdCategoria').value = cat || '';
        // Cantidad inicial: solo aplica al CREAR. Al editar se oculta — el saldo se cambia
        // desde el modal de Ajuste / Entrada / Salida.
        var wrap = el('almProdCantInicialWrap'); if (wrap) wrap.style.display = 'none';
        almProdPintarProyectos(null);
        // Equivalencias (filtros): se cargan desde la fila (data-equiv) y la sección se muestra
        // solo si el producto es FILTRO. La lista se sincroniza al Guardar.
        var trE = document.querySelector('tr.alm-row[data-id-producto="' + id + '"]');
        // La foto que ya tiene, para que se vea lo que hay antes de cambiarla. Sale de la
        // miniatura de su fila (la tabla ya la trae) — sin pedir nada al servidor.
        var imgFila = trE && trE.querySelector('.alm-td-foto img');
        if (imgFila) almProdFotoPintar(imgFila.getAttribute('src'));
        window._almProdEquivs = (trE && trE.dataset.equiv) ? trE.dataset.equiv.split('|').filter(Boolean) : [];
        almProdEquivRender();
        window.almProdEquivSyncVisible();
        almOpen('almProductoModal'); setTimeout(function () { el('almProdNombre').focus(); }, 60);
    };

    // ── Papelera de productos (eliminados / soft-delete): buscar + restaurar ──────
    var ROUTE_PROD_PAPELERA = ROUTE_INDEX + '/productos/papelera';
    function ROUTE_PROD_RESTAURAR(id) { return ROUTE_INDEX + '/productos/' + id + '/restaurar'; }
    function ROUTE_PROD_ELIMINAR_PERM(id) { return ROUTE_INDEX + '/productos/' + id + '/permanente'; }
    var _almPapeleraTimer = null;

    window.almAbrirPapelera = function () {
        if (!ensurePerm(HAS_NOTA_ELIMINAR, 'No tienes permiso para ver o restaurar productos eliminados.')) return;
        var inp = el('almPapeleraSearch'); if (inp) inp.value = '';
        almOpen('almPapeleraModal');
        window.almPapeleraBuscar();
        setTimeout(function () { if (inp) inp.focus(); }, 60);
    };

    window.almPapeleraBuscar = function () {
        clearTimeout(_almPapeleraTimer);
        _almPapeleraTimer = setTimeout(function () {
            var cont = el('almPapeleraLista'); if (!cont) return;
            var term = (el('almPapeleraSearch') ? el('almPapeleraSearch').value : '').trim();
            cont.innerHTML = '<div style="text-align:center;color:#94a3b8;font-size:13px;padding:24px 0;">Cargando…</div>';
            window.apiFetch(ROUTE_PROD_PAPELERA + (term ? ('?search=' + encodeURIComponent(term)) : ''), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var rows = (data && data.productos) || [];
                if (!rows.length) {
                    cont.innerHTML = '<div style="text-align:center;color:#94a3b8;font-size:13px;padding:24px 0;">No hay productos eliminados' + (term ? ' que coincidan.' : '.') + '</div>';
                    return;
                }
                // Misma fila que "Gestionar almacenes" (.alm-admin-row): icono + bloque de
                // texto + botones SOLO icono (.alm-btn), estos apilados en columna. Código y
                // descripción van en la MISMA línea, sin negrita y en cuerpo chico, y la
                // descripción se muestra completa (envuelve en varias líneas si hace falta)
                // — antes se cortaba con puntos suspensivos.
                cont.innerHTML = rows.map(function (p) {
                    // escHtml en TODO: CODIGO/NOMBRE/UM/CATEGORIA son texto libre editable en el
                    // modal de producto. Sin escapar, una categoría tipo "<img src=x onerror=…>"
                    // ejecutaría script al verse en la papelera (XSS almacenado).
                    var cod = escHtml(p.CODIGO ? String(p.CODIGO) : '—');
                    var nom = escHtml(String(p.NOMBRE || ''));
                    var meta = escHtml((p.UM || '') + (p.CATEGORIA ? (' · ' + p.CATEGORIA) : ''));
                    // Código, descripción y unidad/categoría van con el MISMO cuerpo y el MISMO
                    // color: son datos del mismo producto y antes se veían en tres tonos y dos
                    // tamaños distintos (código gris, descripción oscura, meta aún más clara y
                    // pequeña), lo que hacía parecer que la última línea era menos fiable.
                    return '<div class="alm-admin-row">' +
                        '<i class="material-icons" style="font-size:18px;color:#94a3b8;flex:0 0 auto;">inventory_2</i>' +
                        '<div style="flex:1;min-width:0;font-size:12.5px;color:#1e293b;line-height:1.35;">' +
                            '<div>' + cod + ' ' + nom + '</div>' +
                            '<div>' + meta + '</div>' +
                        '</div>' +
                        '<div style="display:flex;flex-direction:column;gap:4px;flex:0 0 auto;">' +
                            '<button type="button" onclick="window.almRestaurarProducto(' + p.ID_PRODUCTO + ')" class="alm-btn alm-btn-restore" title="Restaurar">' +
                                '<i class="material-icons" style="font-size:16px;">restore</i></button>' +
                            // Borrado permanente: solo super.admin (HAS_ALM_MANAGE).
                            (HAS_ALM_MANAGE ? ('<button type="button" onclick="window.almEliminarPermanenteProducto(' + p.ID_PRODUCTO + ')" class="alm-btn alm-btn-del" title="Eliminar de la papelera (permanente)">' +
                                '<i class="material-icons" style="font-size:16px;">delete_forever</i></button>') : '') +
                        '</div>' +
                    '</div>';
                }).join('');
            })
            .catch(function () {
                cont.innerHTML = '<div style="text-align:center;color:#dc2626;font-size:13px;padding:24px 0;">No se pudo cargar la papelera.</div>';
            });
        }, 250);
    };

    window.almRestaurarProducto = function (id) {
        if (!ensurePerm(HAS_NOTA_ELIMINAR, 'No tienes permiso para restaurar productos.')) return;
        pre();
        window.apiFetch(ROUTE_PROD_RESTAURAR(id), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            method: 'POST'})
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
        .then(function (res) {
            unpre();
            if (res.ok) {
                toast(res.b.message || 'Producto restaurado.');
                window.almPapeleraBuscar();
                if (typeof window.almCargar === 'function') window.almCargar();
            } else {
                toast((res.b && res.b.message) || 'No se pudo restaurar el producto.', 'error');
            }
        })
        .catch(function () { unpre(); toast('Error de red al restaurar.', 'error'); });
    };

    // Eliminar PERMANENTE desde la papelera — solo super.admin. Con historial no se borra el
    // kardex ni las notas: el producto sale de la papelera y deja de poder restaurarse
    // (AlmacenController::eliminarPermanenteProducto).
    window.almEliminarPermanenteProducto = function (id) {
        if (!ensurePerm(HAS_ALM_MANAGE, 'No tienes permiso para eliminar productos de la papelera.')) return;
        almConfirm('Vas a eliminar este producto <strong>de forma permanente</strong>: sale de la papelera y no se puede restaurar. Si tiene movimientos, su historial (kardex y Notas de Entrega) se conserva.', function () {
            pre();
            window.apiFetch(ROUTE_PROD_ELIMINAR_PERM(id), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                method: 'DELETE'})
            .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
            .then(function (res) {
                unpre();
                if (res.ok) {
                    toast(res.b.message || 'Producto eliminado permanentemente.');
                    window.almPapeleraBuscar();   // refresca la papelera (ya no aparece)
                } else {
                    toast((res.b && res.b.message) || 'No se pudo eliminar el producto.', 'error');
                }
            })
            .catch(function () { unpre(); toast('Error de red al eliminar.', 'error'); });
        });
    };

    window.almGuardarProducto = function () {
        if (!ensurePerm(HAS_PRODUCTOS, 'No tienes permiso para guardar productos.')) return;
        // Guard de doble envío. NO basta con que el preloader tape la pantalla: el clic de
        // ratón sí lo frena, pero el ENTER no — hay un keydown en document (ver el <script>
        // del final de index.blade.php) que dispara esta función mientras el modal esté
        // abierto, y el preloader no bloquea el teclado. Dos Enter seguidos con la red lenta
        // = dos POST = producto CREADO DOS VECES (el PATCH de edición es idempotente, el
        // alta no). Se suelta en el finally, para poder reintentar si falló.
        if (window._almGuardandoProducto) return;
        window._almGuardandoProducto = true;
        var m = el('almProductoModal'), id = m.dataset.idProducto || null;
        // Sin botón "Agregar": si quedó un nº de parte escrito (sin Enter) en la sección de
        // equivalencias visible, recógelo antes de guardar para no perderlo.
        var _eqW = el('almProdEquivWrap'), _eqI = el('almProdEquivInput');
        if (_eqW && _eqW.style.display !== 'none' && _eqI && _eqI.value.trim() && typeof window.almProdEquivAdd === 'function') {
            window.almProdEquivAdd();
        }
        var nombre = val('almProdNombre'), um = val('almProdUm') || 'UND', cat = val('almProdCategoria');
        // La ubicación ya no se edita aquí (ver "Detalles del producto"): al crear no hay
        // ninguna todavía; al editar viajó en el dataset (almEditarProducto) para no perderla.
        var ubicacion = m.dataset.ubicacion || '';
        // Validaciones previas al envío.
        // Soltar el guard en CADA salida temprana: si no, tras un error de validación el
        // modal se quedaba mudo y había que cerrarlo y volver a abrirlo para poder guardar.
        if (!nombre) {
            window._almGuardandoProducto = false;
            almProdFieldErr('almProdNombre', true);
            showErr('almProdError', 'La descripción es obligatoria.');
            return;
        }
        // Cantidad inicial (solo al CREAR y solo si hay almacén seleccionado).
        var idAlmacen = !id ? almSelAlmacenActual() : '';
        var cantInicial = 0;
        if (!id && idAlmacen) {
            var rawCant = val('almProdCantInicial');
            if (rawCant !== '' && rawCant != null) {
                var nCant = Number(rawCant);
                if (!isFinite(nCant) || nCant < 0) {
                    window._almGuardandoProducto = false;   // ver el guard de arriba
                    showErr('almProdError', 'La cantidad inicial debe ser un número ≥ 0.');
                    return;
                }
                cantInicial = nCant;
            }
        }
        var proyWrap = el('almProdProyectoWrap');
        var idFrenteInicial = (proyWrap && proyWrap.style.display !== 'none') ? val('almProdProyecto') : '';
        if (cantInicial > 0 && proyWrap && proyWrap.style.display !== 'none' && !idFrenteInicial) {
            window._almGuardandoProducto = false;   // ver el guard de arriba
            showErr('almProdError', 'Elige el proyecto que recibe la cantidad.');
            return;
        }
        // Limpiar errores visuales antes de enviar
        almProdFieldErr('almProdNombre', false);
        pre();
        var bodyCreate = { NOMBRE: nombre, UM: um, CATEGORIA: cat || null, UBICACION: ubicacion || null };
        if (idAlmacen) {
            bodyCreate.id_almacen      = parseInt(idAlmacen, 10);
            bodyCreate.cantidad_inicial = cantInicial;
            if (cantInicial > 0 && idFrenteInicial) bodyCreate.id_frente = parseInt(idFrenteInicial, 10);
        }
        window.apiFetch(id ? ROUTE_PROD_ITEM(id) : ROUTE_PROD, {
            method: id ? 'PATCH' : 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json'},
            body: JSON.stringify(id
                // Al editar: sin CODIGO (no se cambia). En filtros y repuestos se manda la lista
                // COMPLETA de equivalencias para sincronizarla en el backend.
                ? Object.assign(
                    { NOMBRE: nombre, UM: um, CATEGORIA: cat || null, UBICACION: ubicacion || null },
                    almLlevaCompat(cat) ? { equivalencias: window._almProdEquivs } : {}
                  )
                // Al crear: opcionalmente id_almacen + cantidad_inicial para asegurar/abrir la fila en el almacén actual.
                : bodyCreate
            )
        })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
        .then(function (res) {
            unpre();
            if (res.ok) {
                almCerrar('almProductoModal');
                toast(res.b.message || (id ? 'Producto actualizado.' : 'Producto creado.'));

                // Filtro o repuesto editado: refleja las equivalencias en la fila (data-equiv) para que el
                // modal de Detalles y el tooltip queden consistentes sin recargar. La descripción
                // visible de la tabla se rehace al recargar/filtrar.
                if (id && almLlevaCompat(cat)) {
                    var trU = document.querySelector('tr.alm-row[data-id-producto="' + id + '"]');
                    if (trU) trU.dataset.equiv = window._almProdEquivs.join('|');
                }

                // La foto va DESPUES de guardar: al crear, hasta aquí no había id al que
                // colgarla. Se espera a que suba antes de recargar la tabla, o la fila se
                // repintaría todavía sin ella (ver almProdSubirFotoPendiente).
                var idFinal = id || (res.b && res.b.producto && res.b.producto.ID_PRODUCTO);
                // Al terminar NO se limpia la foto pendiente: de eso se encarga
                // almResetProductoModal al ABRIR el modal. Limpiarla aquí era una carrera —
                // si mientras la foto subía el usuario abría "Nuevo producto" otra vez y
                // elegía otra, este .then le borraba la recién elegida (y su vista previa)
                // sin decir nada. La subida ya trabaja con su propia copia del archivo.
                almProdSubirFotoPendiente(idFinal).then(function () {
                    almRecargarMostrando(idFinal);
                });
            }
            else {
                var msg = (res.b && res.b.message) || 'No se pudo guardar el producto.';
                var fieldError = false;
                if (res.b && res.b.errors) {
                    msg = Object.values(res.b.errors).map(function (a) { return a.join(' '); }).join(' ');
                    // Resaltar el campo específico según la clave de error
                    if (res.b.errors.NOMBRE)  { almProdFieldErr('almProdNombre', true);  fieldError = true; }
                    if (res.b.errors.UM)      { almProdFieldErr('almProdUm',     true);  fieldError = true; }
                }
                showErr('almProdError', msg);
            }
        })
        .catch(function () { unpre(); showErr('almProdError', 'Error de red.'); })
        .finally(function () { window._almGuardandoProducto = false; });
    };
    window.almEliminarProducto = function (id) {
        if (!ensurePerm(HAS_NOTA_ELIMINAR, 'No tienes permiso para eliminar productos.')) return;
        almConfirm('¿Eliminar este producto?', function () {
            pre();
            window.apiFetch(ROUTE_PROD_ITEM(id), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, method: 'DELETE'})
            .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
            .then(function (res) { unpre(); if (res.ok) { toast(res.b.message || 'Producto eliminado.'); almCargar(); } else { toast((res.b && res.b.message) || 'No se pudo eliminar.', 'error'); } })
            .catch(function () { unpre(); toast('Error de red.', 'error'); });
        });
    };
    // Stubs de la rama alternativa fueron removidos: cada funcion CRUD verifica
    // permiso via ensurePerm(...) al inicio y muestra toast si falta. Sin guard
    // duplicado en el bloque.

    if (CFG.puedeMover) {
    // Todo lo que sigue solo tiene sentido con permiso para mover material: su HTML (los
    // modales de salida y de vista previa) tampoco se pinta sin el. Antes este trozo ni
    // siquiera se enviaba al navegador: lo envolvia un condicional de Blade.
    // Números de Nota para registrar salidas si se va el internet (bandeja.js los repone).
    window.layoutListo().then(function () { window.Bandeja.apartarNumeros(); });
    // ── Modal "Registrar salida" unificado ─────────────────────────────────────
    //  Un solo formulario para ambos casos: salida para consumo (mismo almacén) o
    //  salida hacia otro proyecto (TRASPASO). El backend decide qué hacer según el
    //  frente destino — ambos generan Nota de Entrega NE-YYYY-NNNN.
    //  ALM_SAL.idAlmacen = almacén de origen (el que muestra la tabla).
    //  Los CAMPOS de la Nota (proyecto, contrato, almacén destino, fecha, RQ, solicitante,
    //  departamento, transporte, observaciones) son el formulario compartido con la recepción
    //  de materiales: partials/salida_nota_campos + almacen_salida_nota.js (AlmSalidaNota).
    var ALM_SAL = { idAlmacen: '' };
    // Datos del formulario de la Nota. Se pasan al abrir el modal —y no una sola vez— porque
    // el formulario es compartido: la recepción pudo dejar los suyos si se pasó por ella.
    function almSalidaNotaConfigurar() {
        // Formato de la hoja y proyectos de cada almacén, de los datos del almacén (al día si se
        // editó en el modal "Editar almacén" sin recargar).
        var formatos = {}, frentes = {};
        Object.keys(window.almAlmacenesData || {}).forEach(function (id) {
            formatos[id] = window.almAlmacenesData[id].FORMATO_NOTA;
            frentes[id] = window.almAlmacenesData[id].frentes || [];
        });
        window.AlmSalidaNota.configurar({
            frenteContratos:       window.almFrenteContratos || {},
            almacenesPorFrente:    CFG.almacenesPorFrente || {},
            frentesPorAlmacen:     frentes,
            formatoPorAlmacen:     formatos,
            formatoNotaHorizontal: ALM_FORMATO_NOTA_HORIZONTAL,
            rutaLogistica:         ROUTE_ALM_LOGISTICA('__ID__'),
            idUsuario:             CFG.idUsuario,
            antesDeSugerir:        almCerrarAccionesMenu,
        });
    }
    almSalidaNotaConfigurar();
    if (window.NotaEntregaLocal) window.NotaEntregaLocal.prepararSinRed();

    // Un renglón por producto seleccionado con su DESTINO (una dirección, opcional), solo si el
    // almacén emite la Nota acostada (esa hoja lleva DESTINO en cada renglón). La sección va
    // plegada y se abre sola si ya hay alguno escrito. Lo escrito vive en
    // almSeleccion[id].destino: sobrevive a cerrar y reabrir el modal ("Editar").
    function almSalidaPintarDestinos() {
        var wrap = el('almSalidaDestinosWrap'), lista = el('almSalidaDestinosLista');
        if (!wrap || !lista) return;
        var ids = window.AlmSalidaNota.esHorizontal(ALM_SAL.idAlmacen) ? Object.keys(almSeleccion) : [];
        wrap.hidden = !ids.length;
        lista.innerHTML = ids.map(function (id) {
            var s = almSeleccion[id] || {};
            return '<div class="alm-sal-dest-fila">'
                + '<span class="prod" title="' + escHtml((s.codigo ? s.codigo + ' · ' : '') + (s.nombre || '')) + '">'
                +   (s.codigo ? '<b>' + escHtml(s.codigo) + '</b> ' : '') + escHtml(s.nombre || ('#' + id)) + '</span>'
                + '<input type="text" class="alm-nota-input" maxlength="150" autocomplete="off" placeholder="Dirección de entrega"'
                +   ' aria-label="Destino de ' + escHtml(s.nombre || ('#' + id)) + '"'
                +   ' data-id="' + escHtml(id) + '" value="' + escHtml(s.destino || '') + '"'
                +   ' oninput="window.almSalidaDestinoCambio(this)">'
                + '</div>';
        }).join('');
        wrap.open = almSalidaDestinosCuenta() > 0;
    }
    // Cuántos destinos hay escritos; lo dice el resumen de la sección plegada.
    function almSalidaDestinosCuenta() {
        var inps = document.querySelectorAll('#almSalidaDestinosLista input');
        var escritos = [].filter.call(inps, function (i) { return i.value.trim() !== ''; }).length;
        el('almSalidaDestinosCuenta').textContent = escritos ? escritos + ' de ' + inps.length : '';
        return escritos;
    }
    window.almSalidaDestinoCambio = function (inp) {
        var s = almSeleccion[inp.getAttribute('data-id')];
        if (s) s.destino = inp.value;
        almSalidaDestinosCuenta();
    };

    window.almAbrirSalidaModal = function (idAlmacen) {
        ALM_SAL = { idAlmacen: String(idAlmacen || '') };
        almSalidaNotaConfigurar();
        // La salida viene de un kit: su nombre, cuántos y el equipo quedan en Observaciones
        // (el campo que imprime la Nota), para que conste de dónde salió el material.
        window.AlmSalidaNota.abrir(ALM_SAL.idAlmacen, { motivo: almKitMotivo });
        almSalidaPintarDestinos();
        showErr('almSalidaError', '');
        almOpen('almSalidaModal');
    };

    // Payload de la salida congelado al apretar "Vista previa". Lo reusamos en
    // "Registrar" del preview para que el PDF final corresponda EXACTAMENTE al que
    // el usuario revisó (si edita despues, se regenera al apretar "Vista previa"
    // de nuevo). Tambien guardamos el blob URL del preview para revocarlo al
    // cerrar el modal y no acumular memoria.
    var almSalidaDraft   = null;
    // La vista previa se armó sin internet con los números apartados del equipo: al registrar
    // se usan esos mismos aunque ya haya vuelto la red (la Nota que se vio lleva ese número).
    var almSalidaPreviaLocal = false;
    var almPreviewBlobUrl = null;

    // Construye el payload desde los campos del modal + almSeleccion. Devuelve
    // null y muestra error si falta el frente destino o no hay lineas validas.
    // Lo usan almSalidaVistaPrevia (POST a preview) y almPreviewConfirmar (POST
    // a lote real) — separado para garantizar consistencia: el PDF preview y el
    // registro final se generan a partir del MISMO payload.
    function almSalidaConstruirPayload() {
        // Los datos de la Nota (formulario compartido): proyecto, almacén destino si hay que
        // elegirlo, fecha, contrato, RQ, solicitante, departamento, transporte y observaciones.
        var nota = window.AlmSalidaNota.datos();
        // El aviso de Proyecto / Almacén destino ya sale debajo de ese campo (datos()): aquí
        // solo se borra el del pie, para no mostrar dos mensajes.
        if (nota.error) { showErr('almSalidaError', ''); return null; }
        // Mismo criterio que la validación previa a abrir el modal (ver almSelAccion):
        // "sin cantidad + sin saldo" se reporta como stock insuficiente, no como un olvido.
        var lineas = [], faltan = [], sinSaldo = [];
        var conDestino = window.AlmSalidaNota.esHorizontal(ALM_SAL.idAlmacen);
        Object.keys(almSeleccion).forEach(function (id) {
            var s   = almSeleccion[id] || {};
            var raw = String(s.cantidad == null ? '' : s.cantidad).replace(',', '.').trim();
            var c   = parseFloat(raw);
            var nombre = s.nombre || ('#' + id);
            if (!isFinite(c) || c <= 0) { ((parseFloat(s.saldo) || 0) <= 0 ? sinSaldo : faltan).push(nombre); return; }
            var linea = function (cant, bolsa) {
                return {
                    id_producto:  parseInt(id, 10),
                    cantidad:     cant,
                    numero_parte: s.parte || null,
                    // DESTINO del renglón: solo lo imprime la nota horizontal.
                    destino:      (conDestino && String(s.destino || '').trim()) || null,
                    // Proyecto del que sale. null = sin elección (la bolsa del destino). Se compara
                    // con '' y no por truthy: 0 es la bolsa común, una elección válida.
                    id_frente_saldo: (bolsa === '' || bolsa == null) ? null : parseInt(bolsa, 10),
                };
            };
            // De varios proyectos: una línea por proyecto con lo que sale de él.
            if (s.reparto) s.reparto.forEach(function (r) { lineas.push(linea(r.q, r.f)); });
            else lineas.push(linea(c, s.bolsa));
        });
        var listar = function (arr) { return arr.slice(0, 4).join(', ') + (arr.length > 4 ? '…' : ''); };
        if (sinSaldo.length) { showErr('almSalidaError', 'Stock insuficiente de: ' + listar(sinSaldo) + '.'); return null; }
        if (!lineas.length) { showErr('almSalidaError', 'Indica una cantidad mayor que cero en al menos un producto (columna "Salida" de la tabla).'); return null; }
        if (faltan.length)  { showErr('almSalidaError', 'Falta indicar la cantidad de salida (debe ser mayor que cero) en: ' + listar(faltan) + '. Corrígelos en la tabla o deselecciónalos.'); return null; }
        showErr('almSalidaError', '');

        // Único endpoint: registrarMovimientoLote tipo=SALIDA + id_frente_destino.
        // El backend decide internamente:
        //   - Si el frente destino comparte el almacén origen → SALIDA pura (consumo).
        //   - Si el frente destino tiene OTRO almacén → crea un Traspaso + envía + asigna
        //     NUMERO_NOTA. En ambos casos se devuelve nota_url con el PDF.
        var payload = Object.assign({
            tipo:       'SALIDA',
            id_almacen: ALM_SAL.idAlmacen,
            id_frente:  nota.datos.id_frente_destino, // back-compat: SALIDA mismo-almacén usa id_frente
            lineas:     lineas,
        }, nota.datos);
        return payload;
    }

    // Vista previa: POSTea al endpoint /salida/preview-pdf (NO commitea nada),
    // recibe el binario del PDF y lo carga en el iframe del modal #almPreviewModal.
    // Guarda el payload en almSalidaDraft para que "Registrar" del preview lo
    // reuse exactamente igual.
    window.almSalidaVistaPrevia = function () {
        var payload = almSalidaConstruirPayload();
        if (!payload) return;
        almSalidaDraft = payload;
        almSalidaPreviaLocal = window.Bandeja.sinConexion();
        if (almSalidaPreviaLocal) { almSalidaPreviaSinInternet(payload); return; }

        pre();
        window.apiFetch(ROUTE_PREVIEW_SALIDA, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json', 'Accept': 'application/json, application/pdf' },
            body: JSON.stringify(payload)
        })
        .then(function (r) {
            // El backend devuelve PDF binario en exito, JSON con {message} en error.
            var ct = r.headers.get('Content-Type') || '';
            if (!r.ok) {
                // Un 500 o la sesión vencida no traen JSON: mensaje genérico, no el error del parser.
                return r.json().catch(function () { return {}; }).then(function (b) { throw new Error((b && b.message) || 'No se pudo generar la vista previa.'); });
            }
            if (ct.indexOf('application/pdf') === -1) {
                throw new Error('Respuesta inesperada del servidor (no es PDF).');
            }
            return r.blob();
        })
        .then(function (blob) {
            unpre();
            // Revocar blob URL viejo (sesion anterior) antes de crear uno nuevo
            // para no filtrar memoria si el usuario reabre el preview varias veces.
            if (almPreviewBlobUrl) { try { URL.revokeObjectURL(almPreviewBlobUrl); } catch (e) {} }
            almPreviewBlobUrl = URL.createObjectURL(blob);
            // Ocultar el modal de salida (sin destruir sus inputs — almCerrar solo
            // quita .open, los valores quedan listos para "Editar") y abrir el preview
            // ANTES de renderizar, para que el canvas mida bien el ancho disponible.
            almCerrar('almSalidaModal');
            // Con internet no hay aviso: se quita el «Sin internet» de una vista previa anterior.
            var avisoBox = el('almPreviewAviso');
            if (avisoBox) { avisoBox.innerHTML = ''; avisoBox.style.display = 'none'; }
            almOpen('almPreviewModal');
            window.mostrarPdfPrevia(el('almPreviewFrame'), el('almPreviewCanvas'), blob, almPreviewBlobUrl);   // dom_helpers.js
        })
        .catch(function (err) {
            unpre();
            // Sin respuesta (TypeError de fetch): se cortó la red y la pantalla aún no lo sabía.
            // Se sigue como sin internet, con un número apartado, en vez de dejar el error.
            if (err instanceof TypeError) {
                window.Bandeja.marcarSinConexion();
                almSalidaPreviaSinInternet(payload);
                return;
            }
            showErr('almSalidaError', err.message || 'Error generando vista previa.');
        });
    };

    // Los datos de la Nota armada en el navegador (NotaEntregaLocal), con lo mismo que usa el
    // servidor (AlmacenController::respuestaVistaPreviaNota): el almacén y sus firmantes salen
    // de almAlmacenesData, el proyecto del combo, y nombre/código/UM de la fila elegida.
    function almNotaLocalDatos(payload, numero) {
        var a = (window.almAlmacenesData || {})[payload.id_almacen] || {};
        var t = function (v) { return String(v == null ? '' : v).trim(); };
        var item = document.querySelector('#almSalidaProyectoDropdown .dropdown-item[data-value="' + payload.id_frente_destino + '"]');
        var f = payload.fecha ? String(payload.fecha).split('-') : null;
        var ahora = new Date();
        var dd = function (n) { return String(n).padStart(2, '0'); };
        // Transporte como LogisticaAlmacenService::transporteDe: espacios de más fuera,
        // mayúsculas (menos la cédula) y la placa sin espacios.
        var tr = function (c) {
            var v = t(payload[c]).replace(/\s+/g, ' ');
            if (c === 'transporte_placa') v = v.replace(/ /g, '');
            return c === 'transporte_cedula' ? v : v.toUpperCase();
        };
        var firmante = function (rol, n, c, ce) { return { rol: rol, nombre: t(a[n]), cargo: t(a[c]), cedula: t(a[ce]) }; };
        return {
            formato:      a.FORMATO_NOTA,
            numero:       numero,
            // La opción elegida; si la lista se repintó sin ella, el nombre que se guardó al
            // elegirla (almacen_salida_nota.js): el papel no sale con PROYECTO vacío habiendo uno.
            proyecto:     item ? t(item.textContent) : t(((document.getElementById('almSalidaProyecto') || {}).dataset || {}).nombre),
            contrato:     t(payload.numero_contrato),
            fecha:        f && f.length === 3 ? f[2] + '/' + f[1] + '/' + f[0] : dd(ahora.getDate()) + '/' + dd(ahora.getMonth() + 1) + '/' + ahora.getFullYear(),
            hora:         dd(ahora.getHours() % 12 || 12) + ':' + dd(ahora.getMinutes()) + ' ' + (ahora.getHours() < 12 ? 'AM' : 'PM'),
            rq:           t(payload.numero_rq),
            solicitante:  t(payload.solicitante),
            departamento: t(payload.departamento),
            almacen:      t(a.NOMBRE),
            entregado_por: t(a.ALMACENISTA),
            cargo_entrega: t(a.CARGO_ALMACENISTA),
            motivo:       t(payload.motivo),
            transporte_vehiculo: tr('transporte_vehiculo'),
            transporte_placa:    tr('transporte_placa'),
            transporte_chofer:   tr('transporte_chofer'),
            transporte_cedula:   tr('transporte_cedula'),
            recibido_por:  t(payload.recibido_por),
            cargo_recibe:  t(payload.cargo_recibe),
            // Lo mismo que guardará el servidor (CONSUMO_INTERNO): la vertical va sin transporte.
            consumo_interno: window.AlmSalidaNota.consumoInterno(payload.id_frente_destino),
            // Almacen::firmantesNota + conRecibido (los de la nota horizontal), en el mismo orden:
            // RECIBIDO va de último, con el Solicitante y su Cargo.
            firmantes: [
                firmante('ENTREGADO', 'ALMACENISTA', 'CARGO_ALMACENISTA', 'CEDULA_ALMACENISTA'),
                firmante('SOPORTADO', 'SOPORTE_1_NOM', 'SOPORTE_1_CAR', 'SOPORTE_1_CED'),
                firmante('SOPORTADO', 'SOPORTE_2_NOM', 'SOPORTE_2_CAR', 'SOPORTE_2_CED'),
                firmante('SEGURIDAD', 'SEGURIDAD_NOM', 'SEGURIDAD_CAR', 'SEGURIDAD_CED'),
                { rol: 'RECIBIDO', nombre: t(payload.recibido_por), cargo: t(payload.cargo_recibe), cedula: '' },
            ],
            lineas: payload.lineas.map(function (l) {
                var s = almSeleccion[l.id_producto] || {};
                return { clave: l.id_producto, cantidad: l.cantidad, um: s.um || '', nombre: s.nombre || ('#' + l.id_producto),
                         codigo: s.codigo || '', numero_parte: l.numero_parte || '', destino: l.destino || '' };
            }),
        };
    }

    // Sin internet la Nota se arma en el navegador (NotaEntregaLocal): la misma hoja que haría el
    // servidor, con el número apartado que tomará al registrar (Bandeja.apartarNumeros, al abrir
    // el módulo con internet). Sin números no se puede: el número tiene que ser el definitivo.
    // Cuántas Notas lleva la salida (una por cada 20 materiales, NotaEntregaLocal.tandas = el
    // reparto del servidor): sin internet hace falta un número apartado para cada una.
    function almSalidaCuantasNotas(payload) {
        return window.NotaEntregaLocal ? window.NotaEntregaLocal.tandas(almNotaLocalDatos(payload, '').lineas).length : 1;
    }
    function almSalidaPreviaSinInternet(payload) {
        var cuantas = almSalidaCuantasNotas(payload);
        if (window.Bandeja.numerosLibres() < cuantas) {
            showErr('almSalidaError', cuantas > 1
                ? 'Sin internet, esta salida va en ' + cuantas + ' Notas y este equipo tiene ' + window.Bandeja.numerosLibres() + ' número(s) apartado(s): conéctate una vez para apartar más.'
                : 'Sin internet y sin números de Nota apartados en este equipo: conéctate una vez para apartarlos.');
            return;
        }
        almCerrar('almSalidaModal');
        var avisoBox = el('almPreviewAviso');
        if (avisoBox) {
            avisoBox.innerHTML = '<i class="material-icons" style="font-size:18px;color:#b45309;flex-shrink:0;">cloud_off</i>'
                + '<span><b>Sin internet:</b> al registrar, ' + (cuantas > 1 ? 'las ' + cuantas + ' Notas (una por cada 20 materiales) se descargan'
                    : 'la Nota se descarga') + ' para imprimir y la salida se registra sola al volver internet.</span>';
            avisoBox.style.display = 'flex';
        }
        var frame = el('almPreviewFrame'); if (frame) { frame.src = 'about:blank'; frame.style.display = 'none'; }
        var cont = el('almPreviewCanvas');
        almOpen('almPreviewModal');
        if (window.NotaEntregaLocal) {
            pre();
            var numeros = window.Bandeja.verNumerosNota(cuantas);
            window.NotaEntregaLocal.generar(Object.assign(almNotaLocalDatos(payload, numeros[0]), { numeros: numeros }))
                .then(function (blob) {
                    unpre();
                    // Se cerró la vista previa mientras se armaba: no pintar en el modal cerrado.
                    var modal = el('almPreviewModal');
                    if (modal && !modal.classList.contains('open')) return;
                    if (almPreviewBlobUrl) { try { URL.revokeObjectURL(almPreviewBlobUrl); } catch (e) {} }
                    almPreviewBlobUrl = URL.createObjectURL(blob);
                    window.mostrarPdfPrevia(frame, cont, blob, almPreviewBlobUrl);   // dom_helpers.js
                })
                .catch(function (err) {
                    unpre();
                    console.error('[Almacén] Nota sin internet:', err);
                    almSalidaListaSinPdf(cont, payload);
                });
            return;
        }
        almSalidaListaSinPdf(cont, payload);
    }

    // Si la Nota no se pudo armar (la librería del PDF nunca llegó a este equipo): la lista de lo
    // que sale, para que la salida igual se pueda registrar.
    function almSalidaListaSinPdf(cont, payload) {
        if (cont) {
            cont.style.display = 'block';
            cont.innerHTML = '<div style="background:#fff;border-radius:8px;padding:18px 20px;max-width:560px;margin:0 auto;color:#0f172a;font-size:13px;">'
                + '<div style="display:flex;gap:8px;align-items:center;font-weight:700;font-size:14px;margin-bottom:10px;"><i class="material-icons" style="color:#b45309;">cloud_off</i>Sin internet</div>'
                + '<p style="margin:0 0 10px;color:#475569;">No se pudo armar la Nota en este equipo (abre Almacén una vez con internet). La salida queda guardada y se registra sola al volver internet; entonces se descarga el PDF.</p>'
                + '<ul style="margin:0;padding-left:18px;">' + payload.lineas.map(function (l) {
                    var s = almSeleccion[l.id_producto] || {};
                    return '<li>' + window.escapeHtml(s.nombre || ('#' + l.id_producto)) + ' — <b>' + l.cantidad + '</b>'
                        + (l.destino ? ' → ' + window.escapeHtml(l.destino) : '') + '</li>';
                }).join('') + '</ul></div>';
        }
    }

    // "Editar" del modal preview: vuelve al modal de salida con todos los datos
    // intactos (los inputs no se destruyen, solo se ocultan via .open). El usuario
    // puede cambiar campos del formulario o salir, modificar la seleccion en la
    // tabla, y volver a apretar "Vista previa" — se regenera el PDF.
    window.almPreviewEditar = function () {
        almCerrar('almPreviewModal');
        // La selección pudo cambiar mientras estaba la vista previa: el destino por producto
        // se repinta desde almSeleccion (lo ya escrito se conserva ahí).
        almSalidaPintarDestinos();
        almOpen('almSalidaModal');
    };

    // Cerrar preview con la X: equivalente a "Editar" — vuelve al modal de salida
    // con los datos preservados, asi el usuario decide si cancela todo (boton
    // Cancelar del modal de salida) o continua. Limpia el blob URL para no
    // acumular memoria, pero NO descarta el draft: la siguiente «Previsualizar» lo
    // reemplaza.
    window.almPreviewCerrar = function () {
        almCerrar('almPreviewModal');
        if (almPreviewBlobUrl) { try { URL.revokeObjectURL(almPreviewBlobUrl); } catch (e) {} almPreviewBlobUrl = null; }
        var frame = el('almPreviewFrame'); if (frame) frame.src = 'about:blank';
        var cont = el('almPreviewCanvas'); if (cont) { cont.innerHTML = ''; cont.style.display = 'none'; }
        almOpen('almSalidaModal');
    };

    // Sin internet: la Nota ya registrada en la bandeja, con su número definitivo, se baja como
    // archivo (igual que con red) para imprimirla. Cuando la salida sube, la bandeja baja además
    // la del servidor (bandeja.js).
    function almDescargarNotaLocal(datos) {
        window.NotaEntregaLocal.generar(datos)
            .then(function (blob) { window.descargarBlob(blob, window.NotaEntregaLocal.archivo(datos)); })   // dom_helpers.js
            .catch(function (err) {
                console.error('[Almacén] Nota sin internet:', err);
                // La salida sí quedó guardada; solo falta el papel, que baja al subir.
                toast('No se pudo armar la Nota ' + window.NotaEntregaLocal.numeros(datos).join(', ') + ' en este equipo: se descarga al volver internet.', 'error');
            });
    }

    // "Registrar" del preview: POSTea el draft al endpoint real (movimientos-lote)
    // que SI guarda en BD, asigna NUMERO_NOTA y devuelve la URL del PDF final.
    // Tras el commit, descargamos el PDF al disco (fetch → blob → anchor) y
    // dejamos al usuario en el modulo de inventario — NO abrimos visor in-page
    // (el flujo ya pidio aprobacion en el modal #almPreviewModal). El payload
    // viene del draft sin reconstruir, asi el PDF final = exactamente lo aprobado.
    window.almPreviewConfirmar = function () {
        if (!almSalidaDraft) { toast('Sin datos para registrar — vuelve a "Editar" y aprieta "Vista previa".', 'error'); return; }
        // Anti doble-submit: si ya hay un registro en curso, no dispares otro (evita movimiento
        // + Nota de Entrega DUPLICADOS). Antes solo lo tapaba el preloader; ahora es explícito,
        // igual que "Registrar entrada" de recepción. Se libera en el .finally.
        if (window._almConfirmando) return;
        window._almConfirmando = true;
        var payload = almSalidaDraft;
        // Sin internet, o con algo esperando en la bandeja (esto irá detrás, sin mandarse ahora),
        // sale con un número apartado: es el definitivo, el de la Nota que se imprime ya.
        var vaABandeja = window.Bandeja.sinConexion()
            || window.Bandeja.pendientes().some(function (x) { return x.estado === 'pendiente'; });
        // Una por Nota (una cada 20 materiales); si no alcanzan, ninguna: el servidor las numera
        // al subir y las Notas bajan entonces.
        if ((vaABandeja || almSalidaPreviaLocal) && !payload.numero_nota_reservado) {
            var tomados = window.Bandeja.tomarNumerosNota(almSalidaCuantasNotas(payload));
            if (tomados.length) {
                payload.numero_nota_reservado = tomados[0];
                if (tomados.length > 1) payload.numeros_nota_extra = tomados.slice(1);
            }
        }
        var apartados = payload.numero_nota_reservado ? [payload.numero_nota_reservado].concat(payload.numeros_nota_extra || []) : [];

        // Los datos de la Nota se leen YA: al registrar se limpia la selección (nombres, UM).
        var notaLocal = (apartados.length && window.NotaEntregaLocal)
            ? Object.assign(almNotaLocalDatos(payload, apartados[0]), { numeros: apartados }) : null;
        // La fecha y la hora que lleva ese papel: la Nota del servidor imprime las mismas al
        // subir (sin la fecha, una salida de las 11:50 PM que sube al otro día salía con el día
        // de la subida).
        if (notaLocal) {
            payload.hora_emision = notaLocal.hora;
            if (!payload.fecha) payload.fecha = notaLocal.fecha.split('/').reverse().join('-');
        }

        pre();
        window.Bandeja.enviar(ROUTE_LOTE, { method: 'POST', body: payload }, {
            titulo: 'Salida' + (apartados.length ? ' · Nota ' + apartados.join(', ') : ''),
            tipo: 'salida',
            // nota: para volver a bajarla desde la bandeja mientras no suba (bandeja.js · bajarNota).
            datos: { id_almacen: Number(payload.id_almacen), id_frente_destino: Number(payload.id_frente_destino) || null, lineas: payload.lineas, nota: notaLocal },
        })
        .then(function (res) {
            unpre();
            if (res.ok || res.enBandeja) {
                // Exito: cerramos ambos modales, limpiamos seleccion y el draft, recargamos
                // la tabla y DESCARGAMOS el PDF al disco (NO abrimos el visor in-page —
                // el usuario ya aprobo la vista previa, ese segundo visor sobra).
                almCerrar('almPreviewModal');
                almCerrar('almSalidaModal');
                if (almPreviewBlobUrl) { try { URL.revokeObjectURL(almPreviewBlobUrl); } catch (e) {} almPreviewBlobUrl = null; }
                var frame0 = el('almPreviewFrame'); if (frame0) frame0.src = 'about:blank';
                // El departamento se recuerda AQUI: la nota quedó registrada, así que ese
                // texto es un departamento de verdad y no un borrador a medias.
                window.AlmSalidaNota.recordarDepto(almSalidaDraft && almSalidaDraft.departamento);
                almSalidaDraft = null;
                if (window.almSelClear) window.almSelClear();
                toast(res.enBandeja
                    ? 'Salida guardada' + (apartados.length
                        ? ' (Nota ' + apartados.join(', ') + '). Se registra al volver internet.'
                        // Se cortó la red con la petición en camino: pudo haber llegado, así
                        // que el número lo pone el servidor y la Nota baja cuando suba.
                        : '. Se registra al volver internet y entonces se descarga su Nota.')
                    : (res.b.message || 'Movimiento registrado.'));
                almCargar();
                if (res.enBandeja && notaLocal) almDescargarNotaLocal(notaLocal);
                // Como archivo, sin abrir otro visor (dom_helpers.js): una por Nota.
                window.descargarNotas(res.b);
            } else {
                // Error tardio (algo cambio entre el preview y el confirm: stock se
                // movio, validacion fallo, etc.). Cerramos preview y reabrimos salida
                // con el mensaje. Mostramos el error EN DOS LADOS:
                //   1) toast — visible incluso si el usuario cierra el modal de salida
                //      sin leer (clave para no creer que se registro cuando no fue asi).
                //   2) inline (almSalidaError) — contexto al pie del modal de salida.
                var msg = (res.b && res.b.message) || 'No se pudo registrar el movimiento.';
                if (res.b && res.b.errors) msg = Object.values(res.b.errors).map(function (a) { return a.join(' '); }).join(' ');
                window.almPreviewCerrar(); // tambien reabre salida
                showErr('almSalidaError', msg);
                toast(msg, 'error');
            }
        })
        .catch(function () {
            unpre();
            window.almPreviewCerrar();
            var netMsg = 'Error de red al confirmar la salida.';
            showErr('almSalidaError', netMsg);
            toast(netMsg, 'error');
        })
        .finally(function () { window._almConfirmando = false; }); // libera la guarda anti doble-submit
    };
    }   // fin de CFG.puedeMover

    // La tabla, el Consolidado y el panel lateral se pintan al entrar desde la copia local, con
    // el filtro que traiga la URL (?search=, ?categoria=, ?id_producto=…) o, sin él, el aviso
    // "Usa los filtros…". También al reabrir el módulo por la SPA (almResetOnRemount).
    window.almCargar();

    // ── Posicion de Consolidado + "En otros almacenes" en mobile ─────────────
    // Default DOM (desktop): .counter-sidebar es sibling del .admin-card dentro
    // de .page-layout-grid. Contiene el Consolidado (totales) Y el #almDistWrapper
    // (panel "En otros almacenes" / chart de categorias).
    //
    // Mobile: el cliente quiere los DOS bloques en posiciones DISTINTAS:
    //   - Consolidado: debajo del boton Acciones (despues de #almFilters), arriba
    //     de la tabla. Movemos la .counter-sidebar entera ahi (el #almDistWrapper
    //     hijo se saca antes para no arrastrarlo).
    //   - #almDistWrapper (En otros almacenes): al FINAL de la tabla, separado.
    //     Anchor: #almLoadingMore (vive justo despues del .alm-table-wrap).
    //
    // Desktop: restaurar el #almDistWrapper DENTRO de .counter-sidebar y la
    // sidebar al .page-layout-grid — vuelve al layout original.
    (function placeSidebarMobile() {
        // 1024px: MISMO corte que el colapso a 1 columna de .page-layout-grid y que
        // la regla CSS que muestra/apila el Consolidado (ver el @media de arriba en
        // este archivo). Antes era 768 — entre 769 y 1024px el grid ya colapsaba
        // pero el JS no reubicaba nada, así que el Consolidado quedaba flotando en
        // su posición de grid por defecto (debajo de la tabla).
        var BREAKPOINT = 1024;
        function place() {
            var sidebar  = document.querySelector('.counter-sidebar');
            var distWrap = document.getElementById('almDistWrapper');
            var filters  = document.getElementById('almFilters');
            var anchor   = document.getElementById('almLoadingMore');
            var grid     = document.querySelector('.page-layout-grid');
            if (!sidebar || !filters || !grid) return;
            if (window.innerWidth <= BREAKPOINT) {
                // Sacar el #almDistWrapper de la sidebar (si aun esta dentro) y
                // anclarlo despues de la tabla.
                if (distWrap && anchor) {
                    if (distWrap.previousElementSibling !== anchor) {
                        anchor.parentNode.insertBefore(distWrap, anchor.nextSibling);
                    }
                }
                // Sidebar (ahora solo con el Consolidado) → despues de #almFilters
                if (sidebar.previousElementSibling !== filters) {
                    filters.parentNode.insertBefore(sidebar, filters.nextSibling);
                }
            } else {
                // Desktop: restaurar el #almDistWrapper dentro de la sidebar.
                if (distWrap && sidebar && distWrap.parentNode !== sidebar) {
                    sidebar.appendChild(distWrap);
                }
                // Y la sidebar como sibling del admin-card.
                if (sidebar.parentNode !== grid) {
                    grid.appendChild(sidebar);
                }
            }
        }
        place();
        // Se expone porque este IIFE vive DENTRO del bloque protegido por
        // window.__almIndexInit: en una re-entrada por SPA ese guard sale antes y place()
        // NO se vuelve a ejecutar, aunque el DOM sea nuevo. Sin esto el Consolidado se
        // quedaba en su posición por defecto del grid (debajo de la tabla) en vez de subir
        // bajo el botón Acciones — el "a veces sí, a veces no" que reportó el cliente:
        // salía bien al entrar por URL o al recargar (primer montaje) y mal al llegar por
        // el menú. Lo llama almResetOnRemount(), que es el punto por el que ya pasa todo
        // re-montaje para resincronizarse contra el DOM nuevo.
        window.almColocarSidebarMovil = place;
        var resizeTimer;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(place, 100);
        });
    })();
})();
