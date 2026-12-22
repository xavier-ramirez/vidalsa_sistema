{{-- ════════════════════════════════════════════════════════════════════════
     Modal "Dashboard de Consumo" — COMPARTIDO por /admin/almacen y
     /admin/almacen/movimientos (ambos lo incluyen y lo abren desde su botón
     Acciones con window.abrirConsumoDashboard()).

     INDEPENDIENTE de los filtros generales del módulo: tiene sus PROPIOS filtros
     (categoría + rango de fechas Desde/Hasta, por día). Datos: GET almacen.consumoDashboard
     (JSON) — consumo real (SALIDA) de todos los almacenes visibles.

     Chart.js lo pide este modal al abrirse, con window.ensureChartJS() — ya no viene
     del layout, que lo cargaba en todas las páginas para tres pantallas.
     Las funciones se cuelgan de window para sobrevivir la navegación SPA.
═══════════════════════════════════════════════════════════════════════════ --}}
<link rel="stylesheet" href="{{ asset('css/vistas/admin_almacen_partials_consumo_dashboard_modal.css') }}?v={{ @filemtime(public_path('css/vistas/admin_almacen_partials_consumo_dashboard_modal.css')) }}">

{{-- El fondo cierra el modal solo si el clic EMPEZÓ en él: al elegir en una lista el
     dashboard esconde sus gráficos mientras carga, el modal se achica y el botón del mouse
     se soltaba ya sobre el fondo — contaba como "clic afuera" y se cerraba todo. --}}
<div id="consumoDashModal" class="cdash-overlay" onmousedown="this._desdeFondo = (event.target === this)" onclick="if(event.target===this && this._desdeFondo) window.cerrarConsumoDashboard()">
    <div class="cdash-modal">
        <div class="cdash-head">
            {{-- Solo el título: el subtítulo descriptivo se quitó para que el encabezado
                 ocupe menos alto y quede más contenido a la vista sin hacer scroll. --}}
            <h3><i class="material-icons">analytics</i> Dashboard de Consumo</h3>
            <div style="display:flex;align-items:center;gap:4px;">
                {{-- Descarga los DATOS (XLSX) con los filtros puestos, no una foto de los
                     graficos: una imagen se ve pero no se puede trabajar. Las camaras de
                     cada tarjeta siguen bajando su grafico como PNG. --}}
                <button type="button" class="cdash-x" onclick="window._cdashDescargarExcel()" aria-label="Descargar Excel" title="Descargar los datos filtrados en Excel"><i class="material-icons">download</i></button>
                <button type="button" class="cdash-x" onclick="window.cerrarConsumoDashboard()" aria-label="Cerrar"><i class="material-icons">close</i></button>
            </div>
        </div>
        <div class="cdash-body">
            {{-- Filtros propios del dashboard. En la barra van solo los dos de uso corriente:
                 Descripción (el principal) y Categoría, y al lado el botón que despliega los
                 avanzados. El frente de destino y el rango Desde/Hasta ya NO viven aquí: se
                 recogieron en ese panel para no ocupar una fila entera siempre visible.
                 Sin títulos: cada control se identifica por su placeholder/valor. --}}
            <div class="cdash-filtros">
                <div class="f-group f-group-desc">
                    {{-- .cdash-cat-wrap: reutiliza el posicionamiento (position:relative) para
                         que el dropdown de recomendaciones (#cdashDescList) caiga bajo el input. --}}
                    <div class="cdash-cat-wrap">
                        <div class="cdash-inp-box" id="cdashDescBox">
                            <i class="material-icons">search</i>
                            <input type="text" id="cdashDescripcion" placeholder="Descripción del producto…" autocomplete="off"
                                   oninput="window._cdashDescInput()"
                                   {{-- Enter consulta YA y cierra las recomendaciones. El clearTimeout mata el
                                        debounce del tecleo, o 350 ms después saldría una segunda consulta igual. --}}
                                   onkeydown="if(event.key==='Enter'){event.preventDefault();clearTimeout(window._cdashDescTimer);window._cdashDescCloseSug();window._cdashFetch();}"
                                   onblur="setTimeout(function(){window._cdashDescCloseSug();},180)">
                            <i class="material-icons clr" id="cdashDescClear" style="display:none;" onclick="window._cdashDescClear()">close</i>
                        </div>
                        {{-- Recomendaciones (nombres de producto) — mismo look que la lista de Categoría. --}}
                        <div class="cdash-cat-list" id="cdashDescList"></div>
                    </div>
                </div>
                <div class="f-group f-group-cat">
                    <div class="cdash-cat-wrap">
                        <input type="hidden" id="cdashCategoria" value="">
                        <div class="cdash-inp-box cdash-cat-box" id="cdashCatBox" onmousedown="window._cdashCatToggle(event)">
                            {{-- Caret, NO lupa: esto es un desplegable de categorías, no un
                                 buscador. Con la lupa, al lado de la de Descripción, parecían
                                 dos buscadores del mismo campo. --}}
                            <i class="material-icons">expand_more</i>
                            <input type="text" id="cdashCatInput" placeholder="Categoría" autocomplete="off"
                                   oninput="window._cdashCatFilter()"
                                   onfocus="window._cdashCatOpen()"
                                   onblur="setTimeout(function(){window._cdashCatClose()},180)">
                            <i class="material-icons clr" id="cdashCatClear" style="display:none;" onmousedown="event.preventDefault();event.stopPropagation();" onclick="window._cdashCatSelect('',CDASH_CAT_LBL);">close</i>
                        </div>
                        <div class="cdash-cat-list" id="cdashCatList"></div>
                    </div>
                </div>

            {{-- Filtros avanzados. Mismo patrón que /admin/equipos: botón cuadrado con
                 filter_list y un panel que cuelga debajo. Aquí viven los filtros que NO
                 son de uso corriente —frente de destino y el rango de fechas—, que antes
                 ocupaban una fila entera siempre visible.

                 VA DENTRO de .cdash-filtros, justo detrás de Categoría, y no como hermano
                 de la barra: fuera de ella caía a una línea propia debajo de los filtros,
                 lejos del control al que acompaña. En teléfono comparte fila con Categoría
                 por lo mismo (ver el flex-basis del @media de arriba).

                 Con algun filtro puesto el boton vira a rojizo, igual que en equipos:
                 recogidos en un panel, sin esa senal no habria forma de saber que el
                 dashboard esta acotado. Lo aplica _cdashMarcarAvanzados(). --}}
            <div class="cdash-adv-wrap">
                <button type="button" id="cdashAdvBtn" class="btn-primary-maquinaria"
                        title="Filtros avanzados: frente de destino y rango de fechas"
                        onclick="window._cdashAdvToggle(event)">
                    <i class="material-icons">filter_list</i>
                </button>

                <div id="cdashAdvPanel" class="cdash-adv-panel" style="display:none;">
                    <h4>
                        Filtros Avanzados
                        <button type="button" class="panel-filtro-avanzado-limpiar" title="Limpiar todo" aria-label="Limpiar todo" onclick="window._cdashAdvLimpiar()"></button>
                    </h4>
                {{-- Frente: buscador con sugerencias, no un <select>. Son decenas de
                     frentes y desplegarlos todos obligaba a recorrer la lista a ojo.
                     Misma mecánica que Categoría: el hidden guarda el ID (que es lo que
                     viaja al backend) y el input visible solo sirve para buscar. --}}
                {{-- <div> y no <label>: un label reenvía al campo de texto cualquier clic que caiga
                     dentro —en la × o en una opción de la lista— y el foco volvía a abrir la lista. --}}
                <div class="cdash-adv-field" style="flex:1 1 240px;"><span id="cdashFrenteLbl">Frente de destino</span>
                    <div class="cdash-cat-wrap">
                        <input type="hidden" id="cdashFrente" value="">
                        {{-- SIN icono, a peticion del cliente: llevaba una lupa pegada al
                             cuadro de texto y sobraba. Ojo si se piensa reponer: la de
                             Descripcion es la unica lupa del modal —es el unico campo de
                             texto libre—; Categoria usa flecha por ser desplegable (ver su
                             comentario mas arriba) y este campo tiene esa misma mecanica,
                             asi que lo suyo seria la flecha, nunca la lupa. --}}
                        <div class="cdash-inp-box cdash-cat-box" id="cdashFrenteBox" onmousedown="window._cdashFrenteToggle(event)">
                            <input type="text" id="cdashFrenteInput" placeholder="Todos los frentes" autocomplete="off" aria-labelledby="cdashFrenteLbl"
                                   oninput="window._cdashFrenteFilter()"
                                   onfocus="window._cdashFrenteOpen()"
                                   onblur="setTimeout(function(){window._cdashFrenteClose()},180)">
                            <i class="material-icons clr" id="cdashFrenteClear" style="display:none;" onmousedown="event.preventDefault();event.stopPropagation();" onclick="window._cdashFrenteSelect('',CDASH_FRE_LBL);">close</i>
                        </div>
                        <div class="cdash-cat-list" id="cdashFrenteList"></div>
                    </div>
                </div>
                {{-- Desde y Hasta comparten fila: son los dos extremos del MISMO rango y
                     leerlos uno debajo del otro obligaba a recomponer mentalmente el
                     periodo. Cada uno se lleva la mitad (flex:1 1 0 + min-width:0), asi
                     que encogen juntos y caben tambien en el panel estrecho del telefono. --}}
                <div class="cdash-adv-fila">
                {{-- Por DÍA (pedido 08-10-2026): antes eran <input type="month">. --}}
                <label class="cdash-adv-field"><span>Desde</span>
                    <input type="date" id="cdashDesde" title="Desde (día)" onchange="window._cdashFetch()" onclick="try{ this.showPicker(); }catch(e){}">
                </label>
                <label class="cdash-adv-field"><span>Hasta</span>
                    <input type="date" id="cdashHasta" title="Hasta (día)" onchange="window._cdashFetch()" onclick="try{ this.showPicker(); }catch(e){}">
                </label>
                </div>
                </div>
            </div>
            </div>
            <div id="cdashLoading" class="cdash-loading"><i class="material-icons cdash-spin">refresh</i><span>Cargando datos de consumo…</span></div>
            <div id="cdashContent" style="display:none;">
                <div class="cdash-grid">
                    <div class="cdash-card full"><h4>Top {{ \App\Http\Controllers\AlmacenController::TOP_PRODUCTOS_GRAFICO }} productos consumidos<button type="button" class="cdash-chart-dl" onclick="window._cdashDescargarGrafico(this,'top-productos-consumidos')" title="Descargar gráfico" aria-label="Descargar gráfico"><i class="material-icons">photo_camera</i></button></h4>
                        <div class="cdash-canvas-wrap tall"><canvas id="cdashChartTop"></canvas></div></div>
                    {{-- Ranking del MES ACTUAL: qué proyecto consume más este mes, de mayor a
                         menor. Sale de los mismos datos de la gráfica de abajo (por_mes_frente),
                         con los colores del Top de productos. Con un rango de fechas
                         que no llega a este mes, se muestra el mes del extremo del rango. --}}
                    <div class="cdash-card full"><h4><span>Proyecto con mayor volumen de material despachado · <span id="cdashMesActualLbl"></span></span><button type="button" class="cdash-chart-dl" onclick="window._cdashDescargarGrafico(this,'proyecto-con-mayor-volumen-despachado')" title="Descargar gráfico" aria-label="Descargar gráfico"><i class="material-icons">photo_camera</i></button></h4>
                        <div class="cdash-canvas-wrap" id="cdashMesActualWrap"><canvas id="cdashChartMesActual"></canvas></div>
                        <div id="cdashMesActualVacio" class="cdash-mesact-vacio" style="display:none;">Ningún proyecto ha consumido en este mes.</div></div>
                    {{-- Una barra por mes, apilada por PROYECTO (lo dice el título y lo enseña la
                         leyenda). Sin nota debajo: alargaba el modal y el cliente lo quiere corto.

                         EL TÍTULO ES EL DEL CLIENTE (17-09-2026), y dice lo que hay: se comparan
                         VOLÚMENES despachados -unidades entregadas, no la cantidad de notas ni de
                         renglones- del stock del almacén que se tiene abierto, repartidos POR
                         PROYECTO. Lo que entra son solo SALIDAS: no entradas, no ajustes de
                         auditoría, no traspasos (consumoDashboardQuery filtra TIPO = 'SALIDA').
                         Lo de "unidades y no movimientos" se preguntó una y otra vez al ver un
                         mes con pocas notas y una barra alta, por eso queda escrito. --}}
                    <div class="cdash-card full"><h4>Comparación volumétrica de despacho de stock por proyecto<button type="button" class="cdash-chart-dl" onclick="window._cdashDescargarGrafico(this,'despacho-de-stock-por-proyecto')" title="Descargar gráfico" aria-label="Descargar gráfico"><i class="material-icons">photo_camera</i></button></h4>
                        <div class="cdash-canvas-wrap conleyenda"><canvas id="cdashChartMes"></canvas></div></div>
                    <div class="cdash-card full"><h4>Consumo por almacén<button type="button" class="cdash-chart-dl" onclick="window._cdashDescargarGrafico(this,'consumo-por-almacen')" title="Descargar gráfico" aria-label="Descargar gráfico"><i class="material-icons">photo_camera</i></button></h4><div class="cdash-canvas-wrap"><canvas id="cdashChartAlm"></canvas></div></div>
                </div>
            </div>
            <div id="cdashEmpty" class="cdash-empty" style="display:none;">No hay consumo registrado para los filtros seleccionados.</div>
        </div>
    </div>
</div>

<script>
    // URL del endpoint (sin querystring). El dashboard NO usa los filtros del módulo:
    // arma su propio querystring desde sus controles (desde/hasta/categoría).
    window.CONSUMO_DASH_URL = "{{ route('almacen.consumoDashboard') }}";
    window.CONSUMO_DASH_EXPORT_URL = "{{ route('almacen.consumoDashboardExport') }}";

    // Instancias de Chart para destruirlas antes de re-renderizar (evita el error
    // "Canvas is already in use" al reabrir el modal o al cambiar un filtro).
    window._cdashCharts = window._cdashCharts || {};
    // El <select> de categoría se llena una sola vez (con lo que devuelve el endpoint).
    window._cdashCatsCargadas = false;
    // Las recomendaciones del filtro Descripción (nombres de producto) también se cargan
    // UNA sola vez: el modal pide la lista con con_productos=1 en el primer fetch y la cachea.
    window._cdashProdsCargados = false;
    // El <select> de "Frente de destino" del panel avanzado también se llena una sola vez.
    window._cdashFrentesCargados = false;

    // Formato de número estilo VE: miles con punto, decimales con coma. Sin decimales
    // si es entero (las unidades suelen serlo, pero soporta fraccionarios).
    window.cdashFmt = function (n) {
        n = Number(n) || 0;
        var dec = (n % 1 === 0) ? 0 : 2;
        return n.toLocaleString('es-VE', { minimumFractionDigits: dec, maximumFractionDigits: 2 });
    };

    // "2026-06" → "Jun 2026" (mes en palabra, no en número). Robusto si no llega bien formado.
    window.cdashMesLabel = function (ym) {
        var M = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
        var p = String(ym || '').split('-');
        if (p.length < 2) return String(ym || '');
        var i = parseInt(p[1], 10) - 1;
        return (M[i] || p[1]) + ' ' + p[0];
    };

    window.cerrarConsumoDashboard = function () {
        var m = document.getElementById('consumoDashModal');
        if (m) m.classList.remove('open');
        window.restaurarScrollFondo();
    };
    // Escape lo cierra, como a los demás modales del almacén; con una lista de sugerencias o
    // el panel de filtros abiertos, cierra primero eso. Una sola escucha aunque la SPA vuelva
    // a correr este script en cada navegación.
    if (!window.__cdashEscapeBound) {
        window.__cdashEscapeBound = true;
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            var m = document.getElementById('consumoDashModal');
            if (!m || !m.classList.contains('open')) return;
            var panel = document.getElementById('cdashAdvPanel');
            var desplegado = (panel && panel.style.display !== 'none') || window._cdashListas.some(function (id) {
                var l = document.getElementById(id);
                return l && l.classList.contains('open');
            });
            if (desplegado) window._cdashCerrarListas();
            else window.cerrarConsumoDashboard();
        });
    }


    // Carga html2canvas bajo demanda y ejecuta el callback. Lo usan tanto la descarga
    // del dashboard completo como la de cada gráfico. La inyección la hace el cargador
    // compartido (js/maquinaria/lazy_loader.js), que ya garantiza una sola descarga.
    window._cdashConHtml2Canvas = function (cb) {
        {{-- ?v= obligatorio: nginx sirve /js con Cache-Control immutable, así que un
             asset sin versión se queda pegado en el navegador PARA SIEMPRE y una
             actualización de la librería no llegaría nunca. --}}
        window.cargarScriptUnaVez(
            "{{ asset('js/html2canvas.min.js') . '?v=' . @filemtime(public_path('js/html2canvas.min.js')) }}",
            function () { return typeof html2canvas !== 'undefined'; }
        ).then(cb).catch(function () {
            window.avisar('No se pudo cargar la librería de captura. Revisa tu conexión.');
        });
    };

    // Captura un elemento del DOM y lo baja como PNG. Los botones de cámara se ocultan
    // en el CLON que html2canvas renderiza (onclone) — no en el DOM real: así la foto
    // sale limpia sin que la pantalla parpadee. Mismo patrón que descargarPanelHtmlFDM
    // (fleet_dashboard.js) y capturaPanelHtml (consumibles/graficos).
    window._cdashCapturarPng = function (elemento, nombre) {
        if (!elemento) return;
        window._cdashConHtml2Canvas(function () {
            html2canvas(elemento, {
                backgroundColor: '#ffffff', scale: 2, useCORS: true, logging: false,
                onclone: function (doc) {
                    doc.querySelectorAll('.cdash-chart-dl').forEach(function (b) { b.style.display = 'none'; });
                }
            }).then(function (canvas) {
                window.descargarEnlace(canvas.toDataURL('image/png'), (nombre || 'grafico') + '.png');   // dom_helpers.js
            }).catch(function () {});
        });
    };

    // Descarga UN gráfico como PNG. Captura la TARJETA completa (título + gráfico +
    // fondo blanco con su borde), no solo el canvas: así la foto se entiende sola.
    // `btn` es el propio botón de cámara — de él se cuelga el .cdash-card contenedor.
    window._cdashDescargarGrafico = function (btn, nombre) {
        var card = btn && btn.closest ? btn.closest('.cdash-card') : null;
        window._cdashCapturarPng(card, nombre);
    };

    window.abrirConsumoDashboard = function () {
        var m = document.getElementById('consumoDashModal');
        if (!m) return;
        m.classList.add('open');
        // Mientras está abierto, la única barra de scroll es la del modal, no la del módulo.
        window.bloquearScrollFondo();
        window._cdashFetch();
    };

    // Lee los filtros del modal y arma el querystring. FUENTE UNICA: la usan el fetch de
    // los graficos Y la descarga a Excel, para que el archivo salga con EXACTAMENTE lo
    // que se esta viendo en pantalla.
    window._cdashParams = function () {
        var desde  = (document.getElementById('cdashDesde') || {}).value || '';
        var hasta  = (document.getElementById('cdashHasta') || {}).value || '';
        var cat    = (document.getElementById('cdashCategoria') || {}).value || '';
        var desc   = ((document.getElementById('cdashDescripcion') || {}).value || '').trim();
        var frente = (document.getElementById('cdashFrente') || {}).value || '';

        // Desde/Hasta son <input type="date">: ya dan el día ("YYYY-MM-DD") y viajan tal
        // cual; el backend filtra con whereDate, ambos extremos incluidos.
        var p = new URLSearchParams();
        if (desde)  p.set('desde', desde);
        if (hasta)  p.set('hasta', hasta);
        if (cat)    p.set('categoria', cat);
        if (desc)   p.set('descripcion', desc);
        if (frente) p.set('frente', frente);
        // El dashboard es del almacen que se tiene ABIERTO: lo que se ve aqui tiene que
        // cuadrar con el Historial de ese mismo almacen. Antes sumaba todos los almacenes
        // visibles y aparecian proyectos cuyo consumo estaba en otro patio (pedido del
        // cliente, 16-09-2026). Sin almacen abierto -no deberia pasar- vuelve a ser global.
        // El almacen abierto vive en el campo oculto #almSelAlmacen, que es de donde lo
        // toman todas las peticiones del modulo (ver almParams en index.blade). NO se lee
        // de la URL: navegando por la SPA la direccion no siempre lo lleva.
        var campoAlm = document.getElementById('almSelAlmacen');
        var alm = campoAlm ? campoAlm.value : '';
        if (alm) p.set('id_almacen', alm);
        return p;
    };

    // Descarga los DATOS filtrados en XLSX (4 hojas: detalle + las 3 agregaciones). Los arma
    // el servidor desde la base con los filtros del modal (GET); descargarArchivo pone el
    // spinner, ignora el doble clic y avisa si algo falla.
    window._cdashDescargarExcel = function () {
        var qs = window._cdashParams().toString();
        window.descargarArchivo(window.CONSUMO_DASH_EXPORT_URL + (qs ? ('?' + qs) : ''), null,
            'Dashboard_Consumo.xlsx', 'No se pudo generar el Excel.');
    };

    // Lee los filtros PROPIOS del modal y pide los datos. Independiente del módulo.
    // Punto único por el que pasan TODOS los filtros: aquí se refresca la señal del
    // botón avanzado, así ninguna vía puede cambiar un filtro sin actualizarla.
    // conservarSug=true: NO cierra las recomendaciones de Descripción. Lo pasa así el
    // filtrado en vivo mientras se teclea, porque ahí el usuario SIGUE escribiendo y
    // necesita la lista delante — cerrarla en cada consulta era lo que "contraía el
    // buscador" a media palabra. Los demás caminos (Enter, elegir de la lista, cambiar
    // otro filtro) la cierran como siempre: en esos el usuario ya terminó de elegir.
    window._cdashFetch = function (conservarSug) {
        // El modal ya no está en el DOM → no hay nada que refrescar. Esta consulta puede
        // llegar TARDE: el filtro Descripción la programa con 350 ms de retardo, y en ese
        // hueco el usuario puede haber navegado a otro módulo, con lo que la SPA ya
        // reemplazó el contenido y estos ids no existen. Sin la salida temprana, ldEl es
        // null y la línea siguiente revienta con TypeError al escribir en .style.
        // Los tres ids viven en este mismo partial, así que comprobar uno vale por todos.
        var ldEl = document.getElementById('cdashLoading');
        if (!ldEl) return;
        // Cierra las sugerencias de Descripción para que el spinner de carga quede
        // visible (mismo feedback que al filtrar por Categoría).
        if (!conservarSug && window._cdashDescCloseSug) window._cdashDescCloseSug();
        // Los filtros avanzados van recogidos: el COLOR del boton es lo unico que
        // avisa de que hay alguno puesto. Se refresca aqui y no en cada control,
        // porque por aqui pasan todos sin excepcion.
        if (window._cdashMarcarAvanzados) window._cdashMarcarAvanzados();
        ldEl.style.display = 'flex';
        ldEl.innerHTML = '<i class="material-icons cdash-spin">refresh</i><span>Cargando datos de consumo…</span>';
        document.getElementById('cdashContent').style.display = 'none';
        document.getElementById('cdashEmpty').style.display = 'none';

        var p = window._cdashParams();
        // Pide la lista de nombres para las recomendaciones SOLO la primera vez (luego se cachea).
        if (!window._cdashProdsCargados) p.set('con_productos', '1');
        var qs = p.toString();

        // Chart.js va EN PARALELO con el fetch: el modal ya no depende de que el layout
        // lo hubiera cargado en todas las páginas, lo pide al abrirse (idempotente, así
        // que reabrirlo no vuelve a descargar nada).
        var chartListo = window.ensureChartJS();

        Promise.all([
            // Una respuesta de error (403, 419, 500…) también trae JSON, pero sin por_mes ni
            // top_productos: leída como datos salía "No hay consumo registrado" y escondía
            // el fallo. Se corta aquí y el aviso dice el código que devolvió el servidor.
            window.apiFetch(window.CONSUMO_DASH_URL + (qs ? ('?' + qs) : ''), { headers: { 'Accept': 'application/json' } })
                .then(function (r) {
                    if (!r.ok) { var e = new Error('El servidor respondió ' + r.status + '.'); e.http = r.status; throw e; }
                    return r.json();
                }),
            chartListo
        ])
            .then(function (res) { window._cdashRender(res[0]); })
            .catch(function (err) {
                var ldErr = document.getElementById('cdashLoading');
                ldErr.innerHTML = '<i class="material-icons" style="font-size:28px;color:#ef4444;">error_outline</i><span>No se pudo cargar el dashboard.</span>';
                if (err && err.http) {   // solo el error HTTP de arriba; uno de red o de Chart.js no trae código
                    var det = document.createElement('small');
                    det.textContent = err.message;
                    ldErr.appendChild(det);
                }
            });
    };

    // Su único llamador la invoca tras el Promise.all de arriba, así que aquí Chart ya
    // está cargado: sobra comprobarlo (si la carga falla, el .catch de allí es quien
    // avisa). Antes hacía falta porque dependía de que el layout lo hubiera traído.
    window._cdashRender = function (data) {

        if (!window._cdashCatsCargadas && Array.isArray(data.categorias)) {
            window._cdashCatsData = data.categorias;
            window._cdashCatsCargadas = true;
            window._cdashCatRenderList();
        }

        // Frentes de destino: se cachean la primera vez que llegan y alimentan las
        // sugerencias del buscador (antes rellenaban los <option> de un select).
        if (!window._cdashFrentesCargados && Array.isArray(data.frentes)) {
            window._cdashFrentesCargados = true;
            window._cdashFrentesData = data.frentes;
        }

        // Recomendaciones del filtro Descripción: se cachean la primera vez que llegan.
        if (!window._cdashProdsCargados && Array.isArray(data.productos)) {
            window._cdashProdsData = data.productos;
            window._cdashProdsCargados = true;
        }

        var sinDatos = (!data.por_mes || !data.por_mes.length) &&
                       (!data.top_productos || !data.top_productos.length);
        document.getElementById('cdashLoading').style.display = 'none';
        if (sinDatos) {
            document.getElementById('cdashContent').style.display = 'none';
            document.getElementById('cdashEmpty').style.display = 'flex';   // flex: centra el mensaje en su alto mínimo
            return;
        }
        document.getElementById('cdashEmpty').style.display = 'none';
        document.getElementById('cdashContent').style.display = 'block';

        // Destruir charts previos.
        Object.keys(window._cdashCharts).forEach(function (key) {
            if (window._cdashCharts[key]) { window._cdashCharts[key].destroy(); window._cdashCharts[key] = null; }
        });

        var fmt = window.cdashFmt;

        // chartjs-plugin-datalabels queda registrado GLOBALMENTE en Chart: lo hace el propio
        // ensureChartJS() de arriba, y también /admin/consumibles/graficos y el dashboard de
        // flota. Como la app es SPA, ese registro sobrevive a la navegación y este dashboard
        // —que pinta sus valores con el plugin propio cdValLabels— mostraría CADA cantidad
        // dos veces: la del plugin global dentro de la barra y la de cdValLabels fuera. Por
        // eso los CUATRO gráficos de aquí lo apagan uno por uno.
        var CD_SIN_DATALABELS = { display: false };

        // Estilo COMÚN, formal y coherente (paleta corporativa azul, sin arcoíris).
        var cdTooltip = {
            backgroundColor: 'rgba(15,23,42,0.92)', titleColor: '#fff', bodyColor: '#e2e8f0',
            padding: 10, cornerRadius: 8, displayColors: false,
            titleFont: { weight: '700', size: 12 }, bodyFont: { size: 12 }
        };
        var cdGrid  = { color: 'rgba(148,163,184,0.18)', drawBorder: false, borderDash: [4, 4] };
        // Rotulos de los ejes en tinta oscura: en gris claro no se leian (lo pidio el cliente).
        var cdTick  = { color: '#334155', font: { size: 11, weight: 600 } };
        // ¿Ese color de relleno es claro? (luminancia de un #rrggbb). Sirve para escribir encima
        // en blanco o en tinta: cuando el total del mes no cabe ARRIBA de la barra hay que
        // pintarlo DENTRO de la barra, y sobre el ambar o el celeste de la
        // paleta el blanco no se lee. Corte en 135 de luminancia.
        function cdEsClaro(hex) {
            if (typeof hex !== 'string' || !/^#[0-9a-f]{6}$/i.test(hex)) return false;
            var r = parseInt(hex.slice(1, 3), 16), g = parseInt(hex.slice(3, 5), 16), b = parseInt(hex.slice(5, 7), 16);
            return (0.299 * r + 0.587 * g + 0.114 * b) > 135;
        }

        // Plugin: dibuja la CANTIDAD sobre cada barra/segmento (visible SIN pasar el mouse).
        // Soporta barras verticales (encima), horizontales (al final; dentro si la barra es
        // muy larga) y dona (en el centro del segmento).
        // Alto aproximado del texto del valor (font-size 11px). Se usa para saber si la
        // etiqueta cabe encima de la barra sin salirse del area del grafico.
        var CD_ALTO_VALOR = 11;
        var cdValLabels = {
            id: 'cdValLabels',
            afterDatasetsDraw: function (chart) {
                var ctx = chart.ctx;
                var horizontal = chart.options.indexAxis === 'y';
                var isDoughnut = chart.config.type === 'doughnut';
                var area = chart.chartArea;
                // Barras APILADAS (consumo por mes y proyecto): un solo número por mes —el
                // total de la pila, encima— en vez de uno por segmento, que se pisaban entre sí.
                var apilado = !isDoughnut && !horizontal && chart.options.scales && chart.options.scales.y && chart.options.scales.y.stacked;
                if (apilado) {
                    var totales = [], cima = [], tramos = [];
                    chart.data.datasets.forEach(function (ds, di) {
                        if (chart.getDatasetMeta(di).hidden) return;
                        chart.getDatasetMeta(di).data.forEach(function (el, i) {
                            totales[i] = (totales[i] || 0) + (Number(ds.data[i]) || 0);
                            if (cima[i] === undefined || el.y < cima[i]) cima[i] = el.y;
                            (tramos[i] = tramos[i] || []).push({ arriba: el.y, abajo: el.base,
                                color: typeof ds.backgroundColor === 'string' ? ds.backgroundColor : null });
                        });
                    });
                    // Color del tramo sobre el que CAE el numero cuando toca pintarlo dentro
                    // (no el de mas arriba: puede ser una franja de 1 px y el numero queda
                    // encima del de abajo). Decide si va en blanco o en tinta (ver cdEsClaro).
                    var colorBajoTexto = function (i) {
                        var y = cima[i] + 5 + CD_ALTO_VALOR / 2, t = tramos[i] || [];
                        for (var k = 0; k < t.length; k++) if (t[k].arriba <= y && y <= t[k].abajo && t[k].abajo > t[k].arriba) return t[k].color;
                        return null;
                    };
                    ctx.save();
                    ctx.font = "700 11px 'Inter','Segoe UI',sans-serif";
                    ctx.textAlign = 'center';
                    totales.forEach(function (v, i) {
                        if (!v) return;
                        var el = chart.getDatasetMeta(0).data[i]; if (!el) return;
                        var cabeArriba = !area || (cima[i] - 4 - CD_ALTO_VALOR) >= area.top;
                        if (cabeArriba) { ctx.fillStyle = '#334155'; ctx.textBaseline = 'bottom'; ctx.fillText(fmt(v), el.x, cima[i] - 4); }
                        else { ctx.fillStyle = cdEsClaro(colorBajoTexto(i)) ? '#0f172a' : '#fff'; ctx.textBaseline = 'top'; ctx.fillText(fmt(v), el.x, cima[i] + 5); }
                    });
                    ctx.restore();
                    return;
                }
                chart.data.datasets.forEach(function (ds, di) {
                    chart.getDatasetMeta(di).data.forEach(function (el, i) {
                        var v = ds.data[i];
                        if (v == null || v === 0) return;
                        var txt = fmt(v);
                        ctx.save();
                        ctx.font = "700 11px 'Inter','Segoe UI',sans-serif";
                        if (isDoughnut) {
                            var p = el.tooltipPosition ? el.tooltipPosition() : { x: el.x, y: el.y };
                            ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                            ctx.fillText(txt, p.x, p.y);
                        } else if (horizontal) {
                            var dentro = area && el.x > area.left + (area.right - area.left) * 0.82;
                            ctx.textBaseline = 'middle';
                            if (dentro) { var fondoH = Array.isArray(ds.backgroundColor) ? ds.backgroundColor[i] : ds.backgroundColor; ctx.fillStyle = cdEsClaro(fondoH) ? '#0f172a' : '#fff'; ctx.textAlign = 'right'; ctx.fillText(txt, el.x - 6, el.y); }
                            else { ctx.fillStyle = '#334155'; ctx.textAlign = 'left'; ctx.fillText(txt, el.x + 6, el.y); }
                        } else {
                            // Barras verticales: el valor va ENCIMA de la barra, pero la barra
                            // mas alta llega al techo del area y el texto quedaba recortado —
                            // en el mes de mayor consumo no se veia el numero. Si no cabe
                            // arriba, se pinta DENTRO en blanco, igual que en las horizontales.
                            var cabeArriba = !area || (el.y - 4 - CD_ALTO_VALOR) >= area.top;
                            ctx.textAlign = 'center';
                            if (cabeArriba) {
                                ctx.fillStyle = '#334155'; ctx.textBaseline = 'bottom';
                                ctx.fillText(txt, el.x, el.y - 4);
                            } else {
                                ctx.fillStyle = '#fff'; ctx.textBaseline = 'top';
                                ctx.fillText(txt, el.x, el.y + 5);
                            }
                        }
                        ctx.restore();
                    });
                });
            }
        };

        // ── 1) Comparacion volumetrica de despacho de stock por proyecto (apiladas) ──
        // Una barra por mes; cada tramo, lo que consumió un proyecto (solo proyectos: lo que
        // salió sin frente no entra, ver consumoPorMesFrente). Salen TODOS los proyectos con
        // consumo, cada uno con su color (ver COLORES, abajo). La leyenda va a la
        // IZQUIERDA, un proyecto debajo de otro, y no come ancho de barra.
        var cdEstrecho = window.innerWidth < 640;   // telefono: la leyenda va abajo y mas chica
        var mes = data.por_mes || [];
        // La grafica ARRANCA EN JUNIO (pedido del cliente, 17-09-2026). Abril y mayo son la
        // carga historica con la que se cuadraron los saldos de arranque: 1.007 salidas sin
        // proyecto (que ya no se pintan), que dejarian dos meses casi vacios al principio.
        // Solo se saltan si el usuario NO pidio un rango propio: si escribe un "Desde" en el
        // filtro, manda el suyo.
        var CD_PRIMER_MES = '2026-06';
        if (!((document.getElementById('cdashDesde') || {}).value || '')) {
            mes = mes.filter(function (x) { return String(x.mes) >= CD_PRIMER_MES; });
        }
        var meses = mes.map(function (x) { return x.mes; });
        // Solo los meses que se DIBUJAN: el servidor manda tambien abril y mayo (los recorta el
        // corte de junio de arriba), y un proyecto que solo consumio esos meses salia en la
        // leyenda sin ningun tramo en el grafico, y ademas movia el orden de los colores.
        var enGrafico = {};
        meses.forEach(function (m) { enGrafico[m] = true; });
        var porProy = (data.por_mes_frente || []).filter(function (x) { return enGrafico[x.mes]; });
        // COLORES de la pila. Los tres primeros puestos: rojo, azul medio y ambar; el rojo
        // se lo queda el proyecto que MAS saco (aqui no significa "mal", como en el resto del
        // sistema).
        //
        // Del cuarto en adelante, antes iba una escala de AZULES intercalada (oscuro, claro,
        // oscuro...). Con 18 proyectos eran 15 azules y el cliente veia "el azul repetido
        // varias veces"; y una lista con lilas, verdes y rosados "no pegaba" (07-10-2026).
        // Ahora cada proyecto tiene un color PROPIO sacado de la MISMA familia de la lamina:
        // marino y celeste primero (como antes), y despues bronce, petroleo, turquesa,
        // amarillo claro, gris calido, arena, cafe, pizarra, carmesi, azul medio, celeste
        // palido, pizarra oscura, rosa palido y rojo frambuesa.
        //
        // El ORDEN lo eligio scripts/validate_palette.js (skill dataviz): dos tramos PEGADOS,
        // y tambien los que quedan a uno de distancia, se separan siempre (vecinos dE >= 14,2
        // con daltonismo, minimo 8; >= 19,1 a ojo normal, minimo 15; medido con el orden
        // anterior al cambio del 26-11, ver abajo). El marino, el ambar y los tonos claros quedan fuera de
        // la banda de luz del validador; se aceptan porque cada barra lleva su total escrito,
        // y la leyenda y el tooltip dicen quien es quien. Si se tocan estos hex o su orden,
        // hay que volver a validarlos.
        // 26-11-2026: el 2.º puesto pasó del naranja (#ef5f24) al azul medio (#138be1), que
        // bajó al 15.º: con rojo, naranja y ámbar en el podio la base de cada barra se veía
        // toda naranja (pedido del cliente). Este cambio no pasó por el validador.
        var CD_PALETA = ['#8f1410', '#138be1', '#f2b53c', '#10335b', '#60c7fb', '#a16207', '#0e7490',
            '#2dbbb4', '#fde68a', '#78716c', '#d6a96b', '#7c2d12', '#94a3b8', '#be123c', '#ef5f24',
            '#a5dcfd', '#475569', '#fda4af', '#e11d48'];
        // Mas de 19 proyectos: se repite la lista desde el CUARTO color (#10335b). Los tres
        // acentos son solo del podio, y el ultimo (#e11d48) pegado al rojo se confundiria.
        function cdColorProyecto(i) {
            var n = CD_PALETA.length;
            return i < n ? CD_PALETA[i] : CD_PALETA[3 + (i - n) % (n - 3)];
        }

        // En la leyenda solo los proyectos que CONSUMIERON en los meses dibujados: el servidor
        // ya descarta cada mes que queda en cero o en negativo (devoluciones que se comen las
        // salidas: consumoPorMesFrente), asi que todo lo que llega aqui pinta un tramo.
        // Ordenados de mayor a menor consumo: el orden decide el color.
        var totalPorProy = {};
        porProy.forEach(function (x) { totalPorProy[x.proyecto] = (totalPorProy[x.proyecto] || 0) + x.total; });
        var series = Object.keys(totalPorProy)
            .sort(function (a, b) { return totalPorProy[b] - totalPorProy[a]; });

        var valor = {};    // proyecto|mes → total
        porProy.forEach(function (x) {
            var clave = x.proyecto + '|' + x.mes;
            valor[clave] = (valor[clave] || 0) + x.total;
        });

        var datasets = series.map(function (p, i) {
            return {
                label: p,
                data: meses.map(function (m) { return valor[p + '|' + m] || 0; }),
                // Color PLANO. Se probo con degradado dentro de cada tramo y el cliente lo
                // quito (17-09-2026): el degradado aclaraba la parte de arriba de cada tramo y
                // se confundia con el color del tramo de encima. Plano se lee mejor.
                backgroundColor: cdColorProyecto(i),
                // Sin raya blanca entre tramos: la quito el cliente (17-09-2026). La paleta
                // ya separa los colores sola, y el borde picaba la pila en trocitos.
                //
                // Esquinas RECTAS (borderRadius: 0). Con radio, Chart.js solo se lo pone al
                // tramo que cabe y deja cuadrados los estrechos, asi que la misma pila salia
                // con unos segmentos redondeados y otros no.
                borderWidth: 0, borderRadius: 0, borderSkipped: false, maxBarThickness: 48,
            };
        });
        // Sin desglose por proyecto (lo filtrado es todo de salidas SIN proyecto, p. ej. la
        // carga histórica de abril y mayo con un "Desde" propio): una sola barra con el
        // consumo del mes, en vez de un gráfico vacío habiendo consumo.
        if (!datasets.length && mes.some(function (x) { return Number(x.total) > 0; })) {
            datasets = [{ label: 'Consumo', data: mes.map(function (x) { return x.total; }),
                backgroundColor: '#0067b1', borderWidth: 0, borderRadius: 0, borderSkipped: false, maxBarThickness: 48 }];
        }

        // La leyenda de la izquierda crece hacia abajo con cada proyecto. Con los 320 px
        // fijos de .conleyenda, a partir de ~14 proyectos los ultimos quedaban cortados.
        // Se le da a la caja el alto que pide la leyenda, con 320 de piso.
        //
        // 26 px por renglon, MEDIDO en pantalla (fuente 11,5 + los 14 de padding que lleva
        // la leyenda): con los 21 de antes la cuenta se quedaba corta y, con una veintena de
        // proyectos, se perdian los ultimos por debajo del borde.
        var cdCaja = document.getElementById('cdashChartMes').parentElement;
        if (cdCaja && !cdEstrecho) {
            cdCaja.style.height = Math.max(320, datasets.length * 26 + 70) + 'px';
        }

        window._cdashCharts.mes = new Chart(document.getElementById('cdashChartMes'), {
            type: 'bar',
            plugins: [cdValLabels],
            data: { labels: mes.map(function (x) { return window.cdashMesLabel(x.mes); }), datasets: datasets },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: {
                    // A la IZQUIERDA (en el telefono abajo, que ahi no cabe): los proyectos
                    // quedan uno debajo de otro y las barras a su derecha.
                    legend: { display: datasets.length > 1, position: cdEstrecho ? 'bottom' : 'left', align: 'start',
                        maxWidth: 300,   // los nombres largos ("TUBERÍA DE 30'' VELADERO TRAMO I") se cortaban contra el eje
                        labels: {
                            // El frente "POR DEFINIR" no va en la leyenda (pedido del cliente,
                            // 25-11-2026). Su tramo sigue en la barra y en el tooltip, para que
                            // el total del mes no cambie.
                            filter: function (item) { return String(item.text || '').trim().toUpperCase() !== 'POR DEFINIR'; },
                            boxWidth: 9, boxHeight: 9, usePointStyle: true, pointStyle: 'circle',
                            padding: cdEstrecho ? 8 : 14,
                            font: { size: cdEstrecho ? 10 : 11.5, family: "'Inter','Segoe UI',sans-serif", weight: 600 }, color: '#334155' } },
                    datalabels: CD_SIN_DATALABELS,
                    tooltip: Object.assign({}, cdTooltip, { callbacks: {
                        label: function (c) { return c.dataset.label + ': ' + fmt(c.parsed.y); },
                        footer: function (items) {
                            var t = items.reduce(function (s, i) { return s + (Number(i.parsed.y) || 0); }, 0);
                            return items.length > 1 ? 'Total del mes: ' + fmt(t) : '';
                        }
                    } })
                },
                scales: {
                    x: { stacked: true, grid: { display: false, drawBorder: false }, ticks: cdTick },
                    y: { stacked: true, beginAtZero: true, grid: cdGrid, ticks: Object.assign({ callback: function (v) { return fmt(v); } }, cdTick) }
                }
            }
        });

        // COLORES de los rankings (Top productos y Proyecto con mayor volumen de material despachado), los de las
        // diapositivas de la empresa: los TRES primeros en rojo, del más oscuro al más claro
        // (pedido del cliente, 25-11-2026: todo azul no destacaba nada, y una sola barra roja
        // se leía como alerta), y del cuarto para abajo una escala del azul marino del
        // encabezado (#1f4e79) a celeste (#9dc3e6) que se aclara según baja el puesto. Las
        // barras no se tocan y cada una lleva su rótulo, así que no hace falta que los vecinos
        // se distingan por color (con el color de cada proyecto se veía un arcoíris).
        function cdMezcla(a, b, t) {
            var c = function (h, i) { return parseInt(h.slice(i, i + 2), 16); };
            return '#' + [1, 3, 5].map(function (i) {
                var v = Math.round(c(a, i) + (c(b, i) - c(a, i)) * t).toString(16);
                return v.length < 2 ? '0' + v : v;
            }).join('');
        }
        function cdColoresRanking(n) {
            var ROJOS = ['#8f1410', '#c0392b', '#e06666'], resto = n - ROJOS.length, out = [];
            for (var i = 0; i < n; i++) {
                out.push(i < ROJOS.length ? ROJOS[i]
                    : cdMezcla('#1f4e79', '#9dc3e6', resto > 1 ? (i - ROJOS.length) / (resto - 1) : 0));
            }
            return out;
        }

        // ── 1b) Proyecto con mayor volumen de material despachado en el MES ACTUAL (barras horizontales) ──
        // Mes en curso según el servidor, acotado al rango del filtro: con un "Hasta" anterior,
        // el mes de ese "Hasta"; con un "Desde" posterior, el de ese "Desde". Si ese mes no sale
        // en la gráfica de pilas (sin consumo, o antes del corte de junio), aviso de vacío: así
        // nunca la contradice.
        // "POR DEFINIR" no entra: no es un proyecto y no tiene sentido en un ranking (tampoco
        // va en la leyenda de arriba).
        var cdMesObj = String(data.mes_actual || '');
        var cdDesde = ((document.getElementById('cdashDesde') || {}).value || '').slice(0, 7);
        var cdHasta = ((document.getElementById('cdashHasta') || {}).value || '').slice(0, 7);
        if (cdHasta && cdHasta < cdMesObj) cdMesObj = cdHasta;
        if (cdDesde && cdDesde > cdMesObj) cdMesObj = cdDesde;
        var cdMesTot = {};
        (enGrafico[cdMesObj] ? porProy : []).forEach(function (x) {
            if (x.mes !== cdMesObj || String(x.proyecto || '').trim().toUpperCase() === 'POR DEFINIR') return;
            cdMesTot[x.proyecto] = (cdMesTot[x.proyecto] || 0) + x.total;
        });
        var cdMesProy = Object.keys(cdMesTot).sort(function (a, b) { return cdMesTot[b] - cdMesTot[a]; });
        document.getElementById('cdashMesActualLbl').textContent = window.cdashMesLabel(cdMesObj);
        var cdMesWrap = document.getElementById('cdashMesActualWrap');
        cdMesWrap.style.display = cdMesProy.length ? '' : 'none';
        document.getElementById('cdashMesActualVacio').style.display = cdMesProy.length ? 'none' : '';
        if (cdMesProy.length) {
            // Alto según la cantidad de proyectos (30 px por barra), con 240 de piso.
            cdMesWrap.style.height = Math.max(240, cdMesProy.length * 30 + 40) + 'px';
            var cdMesColores = cdColoresRanking(cdMesProy.length);
            window._cdashCharts.mesActual = new Chart(document.getElementById('cdashChartMesActual'), {
                type: 'bar',
                plugins: [cdValLabels],
                data: {
                    labels: cdMesProy.map(function (p) { return cdDosLineas(p, cdEstrecho ? 22 : 40); }),
                    datasets: [{ label: 'Consumo', data: cdMesProy.map(function (p) { return cdMesTot[p]; }),
                        backgroundColor: cdMesColores, borderWidth: 0, borderRadius: 4, maxBarThickness: 22 }]
                },
                options: {
                    indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    layout: { padding: { right: 40 } },   // hueco para la cifra al final de la barra
                    plugins: {
                        legend: { display: false },
                        datalabels: CD_SIN_DATALABELS,
                        tooltip: Object.assign({}, cdTooltip, { callbacks: {
                            title: function (items) { return cdMesProy[items[0].dataIndex]; },
                            label: function (c) { return 'Consumo: ' + fmt(c.parsed.x); }
                        } })
                    },
                    scales: {
                        x: { beginAtZero: true, grid: cdGrid, ticks: Object.assign({ callback: function (v) { return fmt(v); } }, cdTick) },
                        y: { grid: { display: false, drawBorder: false }, ticks: { color: '#0f172a', font: { size: 11, weight: 600 } } }
                    }
                }
            });
        }

        // ── 2) Top productos (barras horizontales) ───────────────────────────
        // Colores del ranking (cdColoresRanking, arriba).
        var top = data.top_productos || [];
        var cdTopColores = cdColoresRanking(top.length);

        // Rótulo del eje = Nº DE PARTE principal (identifica el filtro exacto). Muchos
        // filtros comparten descripción, así que rotular por descripción se veía
        // "combinado". El total ya es por producto (ID_PRODUCTO), no por descripción.
        //
        // Se parte en DOS LÍNEAS cuando no cabe, por el espacio que deja las dos mitades más
        // parecidas: las descripciones largas se salían del eje y Chart.js las cortaba, y
        // partidas en tres o cuatro renglones las barras quedaban lejísimos unas de otras.
        // Chart.js pinta un array como tick multilínea. El límite baja en móvil, donde el eje
        // dispone de menos ancho.
        var cdTopMax = window.innerWidth < 480 ? 16 : 24;
        function cdDosLineas(texto, max) {
            var t = String(texto || '').trim();
            if (t.length <= max) return t;
            var palabras = t.split(/\s+/);
            var corta = function (s) { return s.length > max ? s.slice(0, max - 1).trim() + '…' : s; };
            if (palabras.length < 2) return corta(t);
            var mejor = null;
            for (var i = 1; i < palabras.length; i++) {
                var a = palabras.slice(0, i).join(' '), b = palabras.slice(i).join(' ');
                // Lo más parejo posible, penalizando fuerte lo que se pase del ancho.
                var coste = Math.abs(a.length - b.length) + Math.max(0, a.length - max) * 10 + Math.max(0, b.length - max) * 10;
                if (!mejor || coste < mejor.coste) mejor = { a: a, b: b, coste: coste };
            }
            return [corta(mejor.a), corta(mejor.b)];
        }
        var cdTopLabels = top.map(function (x) { return cdDosLineas(x.parte || x.nombre || '', cdTopMax); });

        // El alto del panel NO puede seguir siendo fijo: con etiquetas de dos líneas, las
        // barras del top en los 650px de .tall se pisaban unas con otras. Se reserva el alto real
        // de cada etiqueta (sus líneas) MÁS un hueco por barra, igual que hace el Dashboard
        // de Flota, y se aplica al contenedor —que es quien manda, porque el gráfico va con
        // maintainAspectRatio:false—. El mínimo conserva los 650 de antes para que con
        // pocos productos el panel no encoja y descoloque el modal. El tope (3200) deja
        // entrar las 40 barras del top con dos líneas cada una (~1.700 px); con el de antes
        // (1500) se apretaban.
        (function () {
            var cont = document.getElementById('cdashChartTop');
            cont = cont && cont.parentElement;
            if (!cont) return;
            var lineas = cdTopLabels.reduce(function (s, l) { return s + (Array.isArray(l) ? l.length : 1); }, 0);
            var alto = Math.min(3200, Math.max(650, lineas * 15 + cdTopLabels.length * 12 + 60));
            cont.style.height = alto + 'px';
        })();

        window._cdashCharts.top = new Chart(document.getElementById('cdashChartTop'), {
            type: 'bar',
            plugins: [cdValLabels],
            data: {
                labels: cdTopLabels,
                datasets: [{ label: 'Consumo', data: top.map(function (x) { return x.total; }),
                    backgroundColor: cdTopColores,
                    {{-- Color PLANO por barra: el color ya dice el puesto. Al pasar el mouse
                         se OSCURECE un poco (mezcla con marino), que se lee como resaltado. --}}
                    hoverBackgroundColor: cdTopColores.map(function (h) { return cdMezcla(h, '#0f172a', 0.18); }),
                    borderRadius: 5, borderSkipped: false }]
            },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, datalabels: CD_SIN_DATALABELS, tooltip: Object.assign({}, cdTooltip, {
                    // Título en NEGRITA (titleFont weight 700): nombre + cantidad y unidad.
                    // El cuerpo (normal) lleva nº de parte y equipos, uno debajo del otro.
                    // La cantidad va SOLO en el título (no se repite en el cuerpo).
                    callbacks: {
                        title: function (items) {
                            var c = items[0] || {}; var d = top[c.dataIndex] || {};
                            // c.label es el RESPALDO y ahora puede venir partido en varias
                            // líneas (array): unirlo con espacio, o saldría "LINEA1,LINEA2".
                            var suelto = Array.isArray(c.label) ? c.label.join(' ') : (c.label || '');
                            return [ (d.nombre || suelto), fmt(c.parsed.x) + '   ' + (d.um || 'UND') ];
                        },
                        label: function (c) {
                            var d = top[c.dataIndex] || {};
                            var out = [];
                            // Nº de parte: lista completa (el eje ya muestra el principal).
                            if (d.partes && d.partes.length) {
                                out.push('Nº de parte: ' + d.partes.slice(0, 6).join(' / ') +
                                         (d.partes.length > 6 ? ' …' : ''));
                            }
                            if (d.equipos && d.equipos.length) {
                                out.push('Equipos que lo usan:');
                                d.equipos.slice(0, 8).forEach(function (e) { out.push('•  ' + e); });
                                if (d.equipos.length > 8) out.push('… y ' + (d.equipos.length - 8) + ' más');
                            }
                            return out;
                        }
                    }
                }) },
                scales: {
                    x: { beginAtZero: true, grid: cdGrid, ticks: Object.assign({ callback: function (v) { return fmt(v); } }, cdTick) },
                    y: { grid: { display: false, drawBorder: false }, ticks: { color: '#0f172a', font: { size: 11, weight: 600 }, callback: function (v) { var l = this.getLabelForValue(v); return l.length > 28 ? l.slice(0, 28) + '…' : l; } } }
                }
            }
        });

        // ── 3) Consumo por almacén (dona con total al centro) ────────────────
        var alm = data.por_almacen || [];
        // Paleta CATEGÓRICA (un color por almacén, sin relación de orden). Arranca en el
        // azul corporativo. Todos en versión OSCURA (700/600) a propósito: cdValLabels
        // escribe la cantidad en BLANCO dentro del segmento, y sobre un ámbar o un verde
        // claro esa cifra no se leía. Con estos tonos el texto blanco contrasta en los ocho.
        var paleta = ['#0067b1', '#0f766e', '#4f46e5', '#b45309', '#db2777', '#15803d', '#c2410c', '#475569'];
        var almTotal = alm.reduce(function (s, x) { return s + (Number(x.total) || 0); }, 0);
        window._cdashCharts.alm = new Chart(document.getElementById('cdashChartAlm'), {
            type: 'doughnut',
            data: {
                labels: alm.map(function (x) { return x.nombre; }),
                datasets: [{ data: alm.map(function (x) { return x.total; }),
                    backgroundColor: alm.map(function (_, i) { return paleta[i % paleta.length]; }),
                    borderColor: '#fff', borderWidth: 2, hoverOffset: 6 }]
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '64%',
                plugins: {
                    legend: { position: 'bottom', labels: { color: '#475569', font: { size: 11 }, boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'circle', padding: 12 } },
                    datalabels: CD_SIN_DATALABELS,
                    tooltip: Object.assign({}, cdTooltip, { callbacks: { label: function (c) {
                        var pct = almTotal ? Math.round((c.parsed / almTotal) * 100) : 0;
                        return c.label + ': ' + fmt(c.parsed) + ' (' + pct + '%)';
                    } } })
                }
            },
            plugins: [cdValLabels, {
                id: 'cdashCenter',
                beforeDraw: function (chart) {
                    var ar = chart.chartArea; if (!ar) return;
                    var ctx = chart.ctx, cx = (ar.left + ar.right) / 2, cy = (ar.top + ar.bottom) / 2;
                    ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                    ctx.fillStyle = '#0f172a'; ctx.font = "800 20px 'Inter','Segoe UI',sans-serif"; ctx.fillText(fmt(almTotal), cx, cy - 6);
                    ctx.fillStyle = '#94a3b8'; ctx.font = "700 10px 'Inter','Segoe UI',sans-serif"; ctx.fillText('TOTAL', cx, cy + 12);
                    ctx.restore();
                }
            }]
        });
    };

    // ── Filtro Descripción (texto libre sobre el NOMBRE del producto) ──────────
    // Filtra EN VIVO mientras se escribe, con dos condiciones que antes no estaban y que
    // eran justo lo que estorbaba:
    //
    //   · Desde CDASH_DESC_MIN caracteres. Con 1 o 2 la búsqueda es tan amplia que no dice
    //     nada y se gastaba una consulta por tecla.
    //   · SIN cerrar las recomendaciones: se llama a _cdashFetch(true). Antes cada consulta
    //     las cerraba —el cierre vive dentro de _cdashFetch— y el buscador se "contraía" a
    //     media palabra, así que no había forma de seguir escribiendo mirando la lista ni de
    //     elegir de ella.
    //
    // El campo VACÍO sí consulta: es quitar el filtro, y hay que hacerlo o el gráfico se
    // quedaría filtrado por lo anterior con el input en blanco. Entre 1 y 2 caracteres no se
    // consulta nada: son estados de paso mientras se escribe o se borra.
    //
    // Enter y elegir de la lista siguen consultando al instante, y esos SÍ cierran las
    // recomendaciones (ahí el usuario ya terminó). Comparte estética con Categoría.
    var CDASH_DESC_MIN = 3;
    window._cdashDescTimer = null;
    window._cdashDescInput = function () {
        var inp = document.getElementById('cdashDescripcion');
        var val = inp ? inp.value.trim() : '';
        var clr = document.getElementById('cdashDescClear'); if (clr) clr.style.display = val ? 'block' : 'none';
        var box = document.getElementById('cdashDescBox'); if (box) box.classList.toggle('active', !!val);
        window._cdashDescRenderSug();   // recomendaciones en vivo

        clearTimeout(window._cdashDescTimer);
        if (val.length >= CDASH_DESC_MIN || val.length === 0) {
            // 350 ms tras la última tecla: no se consulta por pulsación.
            window._cdashDescTimer = setTimeout(function () { window._cdashFetch(true); }, 350);
        }
    };
    window._cdashDescClear = function () {
        var inp = document.getElementById('cdashDescripcion'); if (inp) inp.value = '';
        var clr = document.getElementById('cdashDescClear'); if (clr) clr.style.display = 'none';
        var box = document.getElementById('cdashDescBox'); if (box) box.classList.remove('active');
        window._cdashDescCloseSug();
        clearTimeout(window._cdashDescTimer);   // que el debounce del tecleo no repita la consulta
        window._cdashFetch();   // la X sí consulta: quitar el filtro es una decisión del usuario
    };

    // ── Recomendaciones del filtro Descripción (nombres de producto) ───────────
    // Mismo look que la lista de Categoría (.cdash-cat-list/.cdash-cat-item) y mismos
    // escapes (escHtml/escAttr, definidos más abajo). Los nombres se cargaron 1 vez en
    // _cdashProdsData. Solo filtran/rellenan el input — NO tocan el back más allá del fetch.
    window._cdashProdsData = window._cdashProdsData || [];
    window._cdashDescRenderSug = function () {
        var list = document.getElementById('cdashDescList'); if (!list) return;
        var inp = document.getElementById('cdashDescripcion');
        var q = (inp ? inp.value : '').trim().toLowerCase();
        if (!q) { list.classList.remove('open'); list.innerHTML = ''; return; }
        // Primero los que EMPIEZAN por lo escrito, luego los que lo CONTIENEN. Máx 12.
        var starts = [], contains = [];
        window._cdashProdsData.forEach(function (n) {
            var i = String(n).toLowerCase().indexOf(q);
            if (i === 0) starts.push(n); else if (i > 0) contains.push(n);
        });
        var res = starts.concat(contains).slice(0, 12);
        if (!res.length) { list.classList.remove('open'); list.innerHTML = ''; return; }
        list.innerHTML = res.map(function (n) {
            var safe = escAttr(n);
            return '<div class="cdash-cat-item" onmousedown="event.preventDefault()" onclick="window._cdashDescSelectSug(\'' + safe + '\');">' + escHtml(n) + '</div>';
        }).join('');
        window._cdashCerrarListas('cdashDescList');
        list.classList.add('open');
    };
    window._cdashDescSelectSug = function (name) {
        var inp = document.getElementById('cdashDescripcion'); if (inp) inp.value = name;
        var clr = document.getElementById('cdashDescClear'); if (clr) clr.style.display = 'block';
        var box = document.getElementById('cdashDescBox'); if (box) box.classList.add('active');
        window._cdashDescCloseSug();
        clearTimeout(window._cdashDescTimer);   // que el debounce del tecleo no repita la consulta
        window._cdashFetch();   // elegir de la lista consulta al instante y cierra la lista
    };
    window._cdashDescCloseSug = function () {
        var list = document.getElementById('cdashDescList'); if (list) list.classList.remove('open');
    };

    window._cdashCatsData = window._cdashCatsData || [];
    // El nombre de categoría es texto libre editable desde el catálogo de productos: hay que
    // escaparlo en LOS DOS contextos donde se interpola, o una categoría llamada
    // `<img src=x onerror=...>` ejecuta al abrir la lista (XSS almacenado).
    //   escAttr → dentro de la cadena JS del onclick (comillas + < > & para cerrar el atributo).
    //   escHtml → como texto visible del <div>.
    // Ambos son los helpers centrales (dom_helpers.js): la pareja que estaba escrita aquí
    // se repetía casi igual en recepcion/index y _machinery.
    var escHtml = window.escapeHtml;
    var escAttr = window.escapeAttrJs;
    // Rótulo del campo cuando NO hay categoría elegida. Una sola definición: la comparten
    // la ✕, la opción "todas" de la lista y el respaldo de _cdashCatSelect — antes el mismo
    // literal estaba escrito en cuatro sitios.
    var CDASH_CAT_LBL = 'Categoría';
    window._cdashCatRenderList = function (filter) {
        var list = document.getElementById('cdashCatList'); if (!list) return;
        var q = (filter || '').toLowerCase();
        // La opción DICE "Todas las categorías" (describe qué hace al elegirla) pero deja el
        // campo rotulado con CDASH_CAT_LBL: el nombre del filtro, no su valor. Sin esto,
        // limpiar desde la lista devolvía el rótulo viejo y contradecía a la ✕.
        var html = '<div class="cdash-cat-item" onmousedown="event.preventDefault()" onclick="window._cdashCatSelect(\'\',CDASH_CAT_LBL);">Todas las categorías</div>';
        window._cdashCatsData.forEach(function (c) {
            var s = String(c);
            if (q && s.toLowerCase().indexOf(q) === -1) return;
            var safe = escAttr(s);
            html += '<div class="cdash-cat-item" onmousedown="event.preventDefault()" onclick="window._cdashCatSelect(\'' + safe + '\',\'' + safe + '\');">' + escHtml(s) + '</div>';
        });
        list.innerHTML = html;
    };
    // Los desplegables del modal: las tres listas (Descripción, Categoría, Frente) y el
    // panel de Filtros avanzados. Solo UNO puede estar abierto: al abrir cualquiera se
    // cierran los demás, para que no queden dos desplegados tapándose entre sí.
    // El panel entra en el reparto porque cuelga de la misma fila de filtros y se
    // montaba encima de la lista de Descripción o de Categoría.
    window._cdashListas = ['cdashDescList', 'cdashCatList', 'cdashFrenteList'];
    window._cdashCerrarListas = function (excepto) {
        window._cdashListas.forEach(function (id) {
            if (id === excepto) return;
            var l = document.getElementById(id);
            if (l) l.classList.remove('open');
        });
        // La lista de Frente vive DENTRO del panel avanzado: al abrirla el panel se
        // queda, y al cerrar el panel se lleva su lista por delante.
        if (excepto !== 'cdashFrenteList' && excepto !== 'cdashAdvPanel') {
            var f = document.getElementById('cdashFrenteList');
            if (f) f.classList.remove('open');
            if (window._cdashAdvCerrar) window._cdashAdvCerrar();
        }
    };

    // Abrir SIEMPRE dibuja con lo que hay escrito en el campo. Antes redibujaba la lista
    // COMPLETA y, como al teclear se dibujaba filtrada y enseguida se llamaba a abrir, el
    // filtro se perdía: salían todas las categorías en vez de las que coinciden.
    window._cdashCatOpen = function () {
        window._cdashCerrarListas('cdashCatList');
        var l = document.getElementById('cdashCatList');
        if (l) { l.classList.add('open'); window._cdashCatRenderList((document.getElementById('cdashCatInput') || {}).value); }
    };
    window._cdashCatClose = function () { var l = document.getElementById('cdashCatList'); if (l) l.classList.remove('open'); };
    window._cdashCatFilter = function () { window._cdashCatOpen(); };

    // Alterna en MOUSEDOWN, no en click: el foco llega antes que el click y volvía a
    // abrir la lista, asi que al segundo clic nunca se recogía. Al cerrar se quita el
    // foco a mano para que onfocus no la reabra.
    window._cdashCatToggle = function (ev) {
        var l = document.getElementById('cdashCatList');
        if (l && l.classList.contains('open')) {
            ev.preventDefault();
            window._cdashCatClose();
            var inp = document.getElementById('cdashCatInput'); if (inp) inp.blur();
            return;
        }
        window._cdashCatOpen();
    };
    window._cdashCatSelect = function (val, label) {
        var h = document.getElementById('cdashCategoria'); if (h) h.value = val;
        var inp = document.getElementById('cdashCatInput'); if (inp) { inp.value = ''; inp.placeholder = label || CDASH_CAT_LBL; }
        var box = document.getElementById('cdashCatBox'); if (box) box.classList.toggle('active', !!val);
        var clr = document.getElementById('cdashCatClear'); if (clr) clr.style.display = val ? 'block' : 'none';
        window._cdashCatClose();
        window._cdashFetch();
    };

    // ── Filtro FRENTE DE DESTINO ───────────────────────────────────────────────
    // Copia exacta de la mecánica de Categoría, con una diferencia: aquí el valor que
    // viaja al backend es el ID del frente y lo que se busca es su NOMBRE, así que el
    // hidden y el texto visible no guardan lo mismo.
    window._cdashFrentesData = window._cdashFrentesData || [];
    var CDASH_FRE_LBL = 'Todos los frentes';

    window._cdashFrenteRenderList = function (filter) {
        var list = document.getElementById('cdashFrenteList'); if (!list) return;
        var html = '<div class="cdash-cat-item" onmousedown="event.preventDefault()" onclick="window._cdashFrenteSelect(\'\',CDASH_FRE_LBL);">Todos los frentes</div>';
        // Las palabras en cualquier orden, sin acentos, con margen si nada sale exacto
        // (fuzzy_search.js · filtrar, la misma regla que los filtros Frente de las pantallas).
        window.FuzzySearch.filtrar(window._cdashFrentesData, filter || '', function (f) { return String(f.nombre || ''); }).forEach(function (f) {
            var nombre = String(f.nombre || '');
            html += '<div class="cdash-cat-item" onmousedown="event.preventDefault()" onclick="window._cdashFrenteSelect(\'' + escAttr(String(f.id)) + '\',\'' + escAttr(nombre) + '\');">' + escHtml(nombre) + '</div>';
        });
        list.innerHTML = html;
    };
    // Igual que Categoría: abrir dibuja con lo escrito, para no borrar el filtro al teclear.
    window._cdashFrenteOpen = function () {
        window._cdashCerrarListas('cdashFrenteList');
        var l = document.getElementById('cdashFrenteList');
        if (l) { l.classList.add('open'); window._cdashFrenteRenderList((document.getElementById('cdashFrenteInput') || {}).value); }
    };
    window._cdashFrenteClose = function () { var l = document.getElementById('cdashFrenteList'); if (l) l.classList.remove('open'); };
    window._cdashFrenteFilter = function () { window._cdashFrenteOpen(); };
    window._cdashFrenteToggle = function (ev) {
        var l = document.getElementById('cdashFrenteList');
        if (l && l.classList.contains('open')) {
            ev.preventDefault();
            window._cdashFrenteClose();
            var inp = document.getElementById('cdashFrenteInput'); if (inp) inp.blur();
            return;
        }
        window._cdashFrenteOpen();
    };
    // ── Filtros avanzados (frente + rango de fechas) ──────────────────────────
    // Mismo gesto que en /admin/equipos: el botón abre un panel colgante y un clic
    // fuera lo cierra. El listener del documento se registra UNA vez —el <script>
    // del modal se re-ejecuta en cada navegación SPA— o se acumularía uno por visita.
    window._cdashAdvToggle = function (ev) {
        if (ev) ev.stopPropagation();
        var panel = document.getElementById('cdashAdvPanel');
        if (!panel) return;
        var abrir = (panel.style.display === 'none' || !panel.style.display);
        // Al abrirlo se recogen las listas de Descripción y Categoría: el panel cuelga
        // justo encima de ellas.
        if (abrir) window._cdashCerrarListas('cdashAdvPanel');
        panel.style.display = abrir ? 'flex' : 'none';
        if (!abrir) window._cdashFrenteClose();
    };

    window._cdashAdvCerrar = function () {
        var panel = document.getElementById('cdashAdvPanel');
        if (panel) panel.style.display = 'none';
        // Su lista de Frente se va con él: si no, quedaba flotando sin panel debajo.
        var f = document.getElementById('cdashFrenteList');
        if (f) f.classList.remove('open');
    };

    if (!window._cdashAdvFueraBound) {
        window._cdashAdvFueraBound = true;
        document.addEventListener('mousedown', function (ev) {
            var panel = document.getElementById('cdashAdvPanel');
            if (!panel || panel.style.display === 'none') return;
            // Dentro del panel o sobre el propio botón: no se cierra.
            if (ev.target.closest('#cdashAdvPanel') || ev.target.closest('#cdashAdvBtn')) return;
            if (window._cdashAdvCerrar) window._cdashAdvCerrar();
        });
    }

    // Pinta el boton de rojizo cuando hay algun filtro avanzado puesto. Es la unica
    // senal de que el dashboard esta acotado: recogidos en un panel, sin ella no habria
    // forma de saberlo. Mismo gesto que en /admin/equipos.
    window._cdashMarcarAvanzados = function () {
        var btn = document.getElementById('cdashAdvBtn');
        if (!btn) return;
        var hay = !!(
            (document.getElementById('cdashFrente') || {}).value ||
            (document.getElementById('cdashDesde')  || {}).value ||
            (document.getElementById('cdashHasta')  || {}).value
        );
        btn.classList.toggle('con-filtros', hay);
    };

    window._cdashAdvLimpiar = function () {
        var d = document.getElementById('cdashDesde'); if (d) d.value = '';
        var h = document.getElementById('cdashHasta'); if (h) h.value = '';
        // Por su propio camino: deja el hidden, el placeholder y la X coherentes.
        window._cdashFrenteSelect('', '');
    };

    window._cdashFrenteSelect = function (val, label) {
        var h = document.getElementById('cdashFrente'); if (h) h.value = val;
        var inp = document.getElementById('cdashFrenteInput');
        if (inp) { inp.value = ''; inp.placeholder = label || CDASH_FRE_LBL; }
        var box = document.getElementById('cdashFrenteBox'); if (box) box.classList.toggle('active', !!val);
        var clr = document.getElementById('cdashFrenteClear'); if (clr) clr.style.display = val ? 'block' : 'none';
        window._cdashFrenteClose();
        window._cdashFetch();
    };
</script>
