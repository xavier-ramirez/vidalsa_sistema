/*
 * recepcion_entrada.js
 *
 * Este codigo vivia dentro del HTML de la vista y viajaba entero en CADA apertura del
 * modulo. Aqui se baja una sola vez y el navegador lo reutiliza.
 *
 * Es una FUNCION de arranque, no un bloque suelto, porque el modulo necesita volver a
 * correr en cada apertura para engancharse a la tabla nueva: la SPA no re-ejecuta un
 * <script src> ya cargado, asi que es el Blade quien llama a recepcionEntradaArrancar(CFG)
 * cada vez que se monta la pantalla. Lo que cambia entre una apertura y otra —rutas y los
 * datos de la Nota de Entrega— llega en ese CFG; el catálogo de productos sale de la copia
 * local del almacén.
 *
 * SIN INTERNET: la pantalla abre guardada (navegacion.js, PANTALLAS_LOCALES), el buscador
 * usa la copia local y "Registrar entrada" se guarda en la bandeja (bandeja.js) y sube sola
 * al volver la conexión. Lo que necesita al servidor se dice antes de empezar: crear un
 * producto nuevo (su código) y "Registrar y despachar" (el número y el PDF de la nota).
 */
window.recepcionEntradaArrancar = function (RECE_CFG) {
    RECE_CFG = RECE_CFG || {};
(function () {
    'use strict';
    if (!document.getElementById('entLineasTbody')) return;

    var ROUTE_ENTRADA = RECE_CFG.rutaAlmacenMovimientosLote;
    // "Registrar y despachar": entrada + salida con Nota de Entrega en un paso, y su vista previa.
    var ROUTE_DESPACHO = RECE_CFG.rutaRecepcionDespacho;
    var ROUTE_DESPACHO_PREVIEW = RECE_CFG.rutaRecepcionDespachoPreview;
    var ROUTE_PROD    = RECE_CFG.rutaAlmacenProductosStore;
    // Catálogo de productos (y las UMs que sugiere el campo UM): de la COPIA LOCAL del almacén
    // (window.CopiaLocal, dominio 'almacen'), la misma de la que salen el Inventario y la
    // Bitácora (AlmacenLocal.listaProductos, forma de ProductoInventario::listaAutocomplete).
    // Antes se bajaba del servidor en cada apertura (~260 KB, casi 1 s) y sin internet el
    // buscador quedaba vacío. La copia se mantiene al día sola y avisa con el evento
    // 'copia-local' (abajo), así un producto creado desde otro equipo aparece sin recargar.
    //
    // Sin copia todavía (el primer ingreso, mientras baja) NO cuenta como cargado: con la
    // lista vacía todo parecería nuevo y entAgregar registraría duplicados. El buscador dice
    // «Cargando…» y se rehace solo cuando llega.
    var PRODUCTOS = [];
    var PRODUCTOS_CARGADOS = false;
    var PRODUCTOS_CARGANDO = false;
    var UNIDADES_MEDIDA = [];
    // Productos creados aquí que la copia todavía no trae (llegan en la siguiente pregunta):
    // si la lista se rehiciera sin ellos, desaparecerían del buscador y de la foto de la tabla.
    var CREADOS = [];
    function tomarCatalogo(vista) {
        var lista = window.AlmacenLocal.listaProductos(vista);
        var enCopia = {};
        lista.forEach(function (p) { enCopia[p.ID_PRODUCTO] = true; });
        CREADOS = CREADOS.filter(function (p) { return !enCopia[p.ID_PRODUCTO]; });
        PRODUCTOS = lista.concat(CREADOS);
        // UMs distintas del catálogo activo (lo que antes calculaba el servidor), en orden.
        UNIDADES_MEDIDA = Captura.unidades(PRODUCTOS);
        PRODUCTOS_CARGADOS = true;
    }
    // Qué decir mientras no hay catálogo: sin internet y sin copia en este equipo no va a
    // llegar solo; con internet está bajando.
    function avisoSinCatalogo() {
        return (window.Bandeja && window.Bandeja.sinConexion())
            ? 'Este equipo todavía no tiene la lista de productos: conéctate a internet una vez para bajarla.'
            : 'Cargando la lista de productos…';
    }
    function cargarProductos() {
        if (PRODUCTOS_CARGANDO) return;
        PRODUCTOS_CARGANDO = true;
        window.layoutListo()
            .then(function () { return window.CopiaLocal.usar('almacen', miTabla); })
            .then(function (vista) {
                if (!montajeVivo() || !vista || !vista.estado.listo) return;
                tomarCatalogo(vista);
                if (entLineas.length) entRender();   // las fotos de la tabla salen del catálogo
            })
            .catch(function () { /* sin copia: el buscador lo dice y no se crean productos (ver entAgregar) */ })
            .finally(function () {
                PRODUCTOS_CARGANDO = false;
                // La lista que se abrió mientras tanto decía «Cargando…»: se rehace con lo que
                // llegó, sin que el usuario tenga que volver a escribir.
                var box = el('entSuggest');
                if (montajeVivo() && box && box.classList.contains('open')) window.entSuggest();
            });
    }
    // Proyecto al que se atribuye la entrada.
    //   SEPARA_PROYECTOS=true  → el almacen reparte el saldo entre varios proyectos: el
    //     usuario elige cual recibe en el desplegable #entProyecto (obligatorio).
    //   SEPARA_PROYECTOS=false → no hay nada que elegir; ID_FRENTE_DESTINO lleva el frente
    //     implicito solo para que el kardex muestre "Destino" con nombre en vez de "—".
    //     Null cuando el almacen no tiene frentes: el backend cae a su logica habitual y el
    //     partial del kardex usa el nombre del almacen como fallback (fix b6c326b).
    var SEPARA_PROYECTOS  = RECE_CFG.separaProyectos;
    var ID_FRENTE_DESTINO = RECE_CFG.idFrenteDestino;

    // Proyecto elegido, o undefined si el almacen separa y todavia no se eligio.
    function entFrenteElegido() {
        if (!SEPARA_PROYECTOS) return ID_FRENTE_DESTINO;
        var s = el('entProyecto');
        var n = s ? parseInt(s.value, 10) : NaN;
        return (isFinite(n) && n > 0) ? n : undefined;
    }
    window.entProyectoCambio = function () {
        var s = el('entProyecto'); if (!s) return;
        s.classList.toggle('falta', !s.value);
        if (s.value) showErr('');
    };

    function el(id) { return document.getElementById(id); }
    function v(id)  { var e = el(id); return e ? String(e.value).trim() : ''; }
    // Delega en window.toast (dom_helpers.js); aqui solo el default de esta pantalla.
    function toast(msg, type) { if (!window.toast(msg, type || 'success') && type === 'error') alert(msg); }
    var escHtml = window.escapeHtml;   // helper central (dom_helpers.js)
    function entDocAbierto() { var o = el('entDocOverlay'); return !!o && !o.hidden; }
    // Un solo aviso a la vez: dentro del modal de los datos del documento si está abierto
    // (ahí salen los errores del registro) y, si no, en el panel de captura.
    function showErr(msg) {
        ['entError', 'entDocError'].forEach(function (id) {
            var e = el(id); if (e) { e.style.display = 'none'; e.textContent = ''; }
        });
        var t = msg ? el(entDocAbierto() ? 'entDocError' : 'entError') : null;
        if (t) { t.style.display = 'block'; t.textContent = msg; }
    }
    // Normalizacion (tildes + mayusculas): delega en el modulo compartido FuzzySearch
    // (public/js/maquinaria/fuzzy_search.js, cargado global en el layout base).
    function norm(s) { return window.FuzzySearch.norm(s); }
    // Las reglas de la captura (UM, gemelos, producto ya existente) son las de
    // recepcion_captura.js, compartidas con la Compra directa de la bandeja.
    var Captura = window.RecepcionCaptura;

    // Captura vigente. Una respuesta del servidor que llega tarde (crear un producto al vuelo)
    // solo toca la tabla si nadie la vació entretanto (Cancelar, un registro) y si la pantalla
    // sigue siendo ESTA: al volver al módulo la SPA monta otra corrida con su propia tabla.
    var capturaId = 0;
    var miMontaje = window.__entMontaje = (window.__entMontaje || 0) + 1;
    var miTabla = document.getElementById('entLineasTbody');
    function montajeVivo() { return miMontaje === window.__entMontaje && miTabla.isConnected !== false; }

    // La copia trajo cambios (un producto creado o editado aquí o en otro equipo) o terminó su
    // primera descarga: el catálogo se rehace. Se REEMPLAZA en cada montaje, como los otros
    // oyentes de document/window de este archivo: el de la apertura anterior escribiría en
    // SU catálogo, que ya no es el que usa el buscador.
    if (window.__entCopiaLocal) window.removeEventListener('copia-local', window.__entCopiaLocal);
    window.__entCopiaLocal = function (e) {
        var d = e.detail || {};
        if (d.dominio !== 'almacen' || !montajeVivo()) return;
        if (d.cambio || (!PRODUCTOS_CARGADOS && d.estado && d.estado.listo)) cargarProductos();
    };
    window.addEventListener('copia-local', window.__entCopiaLocal);
    cargarProductos();

    // ── Estado ────────────────────────────────────────────────────────────
    // entLineas: array de {id_producto, codigo, nombre, um, cantidad}. Lo que
    // el usuario ya "agrego" arriba — se renderiza en la tabla #entLineasTbody
    // y se envia tal cual en el submit. No tocamos el DOM mas que para pintar.
    var entLineas = [];
    // entSelected: producto actualmente elegido del autocomplete (esperando
    // cantidad). null si no hay nada elegido.
    var entSelected = null;
    // Flag para evitar dobles POST al storeProducto endpoint mientras una
    // creacion al vuelo esta en curso.
    var entCreandoProducto = false;
    // Candado del registro (entGuardar): ver ahí.
    var entGuardando = false;

    // ── Autocomplete de producto ─────────────────────────────────────────
    // Filtra PRODUCTOS por match de CODIGO o NOMBRE contra el termino tipeado.
    // Sin endpoint AJAX — todo en cliente.
    // Flag para suprimir UNA sola llamada a entSuggest — usado cuando devolvemos
    // foco al buscador programaticamente despues de agregar una linea (Enter en
    // Cantidad). Sin esto el `onfocus="entSuggest()"` reabriria la lista de
    // sugerencias inmediatamente, confundiendo el flujo del usuario.
    var entSkipNextSuggest = false;

    window.entSuggest = function () {
        if (entSkipNextSuggest) { entSkipNextSuggest = false; var b0 = el('entSuggest'); if (b0) b0.classList.remove('open'); return; }
        var inp = el('entSearch'); if (!inp) return;
        var box = el('entSuggest'); if (!box) return;
        // Si ya hay un producto seleccionado, no mostrar sugerencias — el usuario
        // primero debe quitar la seleccion (X del badge) para volver a buscar.
        if (entSelected) { box.classList.remove('open'); return; }
        var rawTerm = inp.value.trim();
        // Sin el catálogo todavía, «Sin coincidencias… producto nuevo» sería falso: se dice
        // que está cargando (o que falta la copia sin internet). cargarProductos rehace esta
        // lista abierta en cuanto llega.
        if (rawTerm && !PRODUCTOS_CARGADOS) {
            cargarProductos();
            box.innerHTML = '<div class="ent-suggest-empty">' + escHtml(avisoSinCatalogo()) + '</div>';
            box.classList.add('open');
            window.ajustarListaAbajo(box);
            return;
        }
        // El MISMO ranking que el buscador del Inventario (ProductoSuggest.rankear: código,
        // nombre y nºs de parte equivalentes). NO se deduplica por nombre: cada presentación
        // (misma descripción, distinta UM) es un producto válido aparte que el usuario debe
        // poder elegir. Límite 12.
        var matches = window.ProductoSuggest.rankear(PRODUCTOS, rawTerm).slice(0, 12);
        if (matches.length === 0) {
            // Sin coincidencias → invitar a registrar el producto nuevo. El usuario
            // puede igual presionar Enter en Cantidad y se crea al vuelo (ver
            // entAgregar). Este hint visual evita el mensaje viejo "no existe" que
            // bloqueaba el flujo.
            var txt = inp.value.trim();
            box.innerHTML = txt
                ? '<div class="ent-suggest-empty">Sin coincidencias. Escribe la cantidad y presiona Enter para registrar <strong>"' + escHtml(txt) + '"</strong> como producto nuevo.</div>'
                : '<div class="ent-suggest-empty">Empieza a escribir para buscar.</div>';
        } else {
            box.innerHTML = matches.map(function (p) {
                var cod  = escHtml(p.CODIGO);
                var nom  = escHtml(p.NOMBRE);
                var um   = escHtml(p.UM);
                var cat  = escHtml(p.CATEGORIA || '');
                // Filtros: mostrar el nº de PARTE que COINCIDE con lo tecleado (o el principal),
                // como en /admin/almacen — helper compartido de FuzzySearch (una sola fuente).
                var parteMostrar = window.FuzzySearch.matchedPart(rawTerm, p.PARTES, p.PARTE);
                var partePrefix = parteMostrar ? '<span class="parte">' + escHtml(parteMostrar) + '</span>' : '';
                // Sugerencia: foto + nº de parte (si es filtro) + NOMBRE + UM (sin codigo — pedido cliente).
                // La UM se pinta como tag al final porque un mismo material puede existir en varias
                // presentaciones (mismo nombre, distinta UM) — sin la UM serian indistinguibles.
                // data-cod queda en el elemento (no visible) porque entPick lo usa para el badge
                // del producto seleccionado; data-um prefija el campo UM; data-cat para que una
                // presentacion nueva herede la categoria del original.
                return '<div class="ent-suggest-item" data-id="' + p.ID_PRODUCTO + '" data-cod="' + cod + '" data-nom="' + nom + '" data-um="' + um + '" data-cat="' + cat + '">'
                    +    window.AlmFoto.mini(p.FOTO, p.NOMBRE, true)
                    +    partePrefix + '<span class="nom">' + nom + '</span>'
                    +    (um ? '<span class="um">' + um + '</span>' : '')
                    +  '</div>';
            }).join('');
        }
        box.classList.add('open');
        // Siempre hacia abajo: sube la página o acorta la lista para que no quede bajo el
        // teclado del teléfono ni fuera de la pantalla (la misma regla de todas las listas).
        window.ajustarListaAbajo(box);
    };
    function entSuggestHide() { var b = el('entSuggest'); if (b) b.classList.remove('open'); }

    // Elegir sugerencia: pinta el badge, oculta el dropdown, salta a Cantidad.
    // Prefija el input de UM con la UM del producto pero lo deja EDITABLE — si el
    // usuario la cambia, entAgregar registra una presentacion aparte (ver caso 1).
    function entPick(item) {
        entElegir({
            id_producto: parseInt(item.getAttribute('data-id'), 10),
            codigo:      item.getAttribute('data-cod') || '',
            nombre:      item.getAttribute('data-nom') || '',
            um:          item.getAttribute('data-um') || '',
            categoria:   item.getAttribute('data-cat') || '',
        });
        // Saltar a cantidad para captura rapida: codigo → enter → cantidad → enter.
        setTimeout(function () { var c = el('entCant'); if (c) c.focus(); }, 30);
    }
    // Deja elegido un producto (badge + UM). Lo usan entPick y la creación al vuelo que
    // falla, para devolver la barra como estaba.
    function entElegir(prod) {
        entSelected = prod;
        var badge = el('entSelectedBadge');
        el('entSelectedCod').textContent = entSelected.codigo;
        // Solo CODIGO · NOMBRE en el badge. La UM se muestra (y eventualmente se edita)
        // en el input `#entUm` que tenemos al lado — duplicarla aqui era ruido visual.
        el('entSelectedNom').textContent = ' · ' + entSelected.nombre;
        // Su foto delante del código (la del catálogo, por el id; uno recién creado no tiene).
        el('entSelectedFoto').innerHTML = window.AlmFoto.mini(window.AlmFoto.de(PRODUCTOS, entSelected.id_producto), entSelected.nombre);
        var inp = el('entSearch');
        // Ocultamos el input y mostramos el badge encima — UX clara de "ya elegiste".
        inp.value = '';
        inp.style.display = 'none';
        badge.classList.add('show');
        entSuggestHide();

        // Prefijar el input de UM con la UM del producto, pero DEJARLO EDITABLE: un
        // mismo material puede entrar en distintas presentaciones (p.ej. UND vs CAJA
        // vs BARRIL). Si el usuario cambia la UM a una distinta de la del catalogo,
        // entAgregar lo trata como una presentacion NUEVA — registra/reusa un producto
        // con el MISMO nombre y la nueva UM, sin tocar el original (ver entAgregar caso 1).
        var umInp = el('entUm');
        if (umInp && entSelected.um) {
            umInp.value = entSelected.um;
            entUmHide();
        }
    }
    // El parametro (true) suprime el siguiente entSuggest para que el dropdown NO
    // se abra solo al refocar el buscador. Lo usan entInsertarLinea (tras agregar
    // una linea) y entLimpiarTodo (al vaciar el borrador en cancelar o tras un
    // registro exitoso): el refoco del buscador es automatico, no una intencion
    // de "ver sugerencias".
    window.entClearSelected = function (suppressSuggest) {
        entSelected = null;
        el('entSelectedBadge').classList.remove('show');
        var inp = el('entSearch'); inp.style.display = ''; inp.value = '';
        // Resetear el input de UM para la siguiente captura (queda en UND como default
        // — el usuario lo cambia si registra un producto nuevo o una presentacion distinta).
        var umInp = el('entUm');
        if (umInp) umInp.value = 'UND';
        if (suppressSuggest) entSkipNextSuggest = true;
        inp.focus();
    };
    // Tocar el producto elegido (fuera de su foto y de la X): vuelve al buscador con su
    // nombre escrito y seleccionado, para corregirlo o borrarlo escribiendo encima, sin
    // tener que pasar por la X. La UM y la cantidad se quedan como estaban (igual que en
    // Compra directa). La foto que abre el visor no cuenta; el recuadro gris sin foto sí.
    window.entEditarElegido = function (ev) {
        if (!entSelected || (ev && ev.target.closest('img.alm-foto, .clear'))) return;
        var inp = el('entSearch');
        inp.value = entSelected.nombre;
        entSelected = null;
        el('entSelectedBadge').classList.remove('show');
        inp.style.display = '';
        entSkipNextSuggest = false;
        inp.focus(); inp.select();
        window.entSuggest();
    };

    // ── Autocomplete del campo UM (Unidad de Medida) ──────────────────────
    // Sugiere las UMs distintas YA presentes en el catalogo de productos. Permite
    // tipear una UM nueva libremente (queda guardada al crear el producto). Mismo
    // patron que el modal "Nuevo producto" de /admin/almacen.
    function entUmHide() {
        var b = el('entUmSuggest'); if (b) b.classList.remove('open');
    }
    window.entUmSuggest = function (forceAll) {
        var inp = el('entUm'), box = el('entUmSuggest');
        if (!inp || !box) return;
        var term = norm(inp.value.trim());
        var matches = [];
        for (var i = 0; i < UNIDADES_MEDIDA.length; i++) {
            var u = UNIDADES_MEDIDA[i];
            if (forceAll || term === '' || norm(u).indexOf(term) !== -1) {
                matches.push(u);
                if (matches.length >= 20) break;
            }
        }
        if (matches.length === 0) {
            box.innerHTML = '<div class="ent-um-suggest-empty">Sin coincidencias. La UM se guardará tal cual la escribiste.</div>';
        } else {
            box.innerHTML = matches.map(function (u) {
                return '<div class="ent-um-suggest-item" data-um="' + escHtml(u) + '">' + escHtml(u) + '</div>';
            }).join('');
        }
        box.classList.add('open');
    };
    // Enter en el campo UM: la UM tal como la guarda el catálogo (Captura.resolverUm, la misma
    // regla que al agregar la línea: «galon» → GALÓN; nunca completa una UM a medias).
    window.entUmKey = function (ev) {
        if (ev.key === 'Escape') { entUmHide(); return; }
        if (ev.key === 'Enter') {
            ev.preventDefault();
            var inp = el('entUm');
            if (inp && inp.value.trim()) inp.value = Captura.resolverUm(inp.value, UNIDADES_MEDIDA);
            entUmHide();
            // Saltar a cantidad — pipeline rapido para producto nuevo.
            var c = el('entCant'); if (c) c.focus();
        }
    };

    // Click en sugerencia → pick. Click fuera → cerrar dropdown.
    // SPA: la función de arranque de este archivo vuelve a correr en cada visita a la
    // página, así que este listener de `document` se registraría otra vez cada vez.
    //
    // No basta con una bandera "registrar sólo la primera vez": estos handlers llaman a
    // entPick/entSuggestHide, que son funciones LOCALES y mutan el estado de SU corrida
    // (entLineas / entSelected). El listener de la primera visita seguiría escribiendo en el
    // array viejo mientras window.entAgregar lee el nuevo. Por eso REEMPLAZAMOS el listener:
    // se quita el de la corrida anterior y se registra el de ésta. Siempre hay exactamente
    // uno, y apunta al closure vivo.
    if (window.__entDocClick) document.removeEventListener('click', window.__entDocClick);
    window.__entDocClick = function (e) {
        var item = e.target.closest('#entSuggest .ent-suggest-item');
        if (item) { e.preventDefault(); entPick(item); return; }
        if (!e.target.closest('.ent-search-field')) entSuggestHide();
        // Autocomplete UM
        var umItem = e.target.closest('#entUmSuggest .ent-um-suggest-item');
        if (umItem) {
            e.preventDefault();
            var inp = el('entUm');
            if (inp) inp.value = umItem.getAttribute('data-um') || '';
            entUmHide();
            return;
        }
        if (!e.target.closest('.ent-um-wrap')) entUmHide();
    };
    document.addEventListener('click', window.__entDocClick);
    // Teclas en el input search: Esc cierra; Enter elige la PRIMERA sugerencia.
    window.entSearchKey = function (ev) {
        if (ev.key === 'Escape') { ev.preventDefault(); entSuggestHide(); return; }
        if (ev.key === 'Enter') {
            ev.preventDefault();
            var first = document.querySelector('#entSuggest .ent-suggest-item');
            if (first) entPick(first);
        }
    };
    // ── Agregar / quitar lineas ──────────────────────────────────────────
    // Enter en cantidad = mismo gesto que click en Agregar — pipeline rapido.
    // El input es type=text (no number) para mantener compatibilidad de estilo con
    // el stepper de /admin/almacen — bloqueamos teclas no numericas en el handler.
    window.entCantKey = function (ev) {
        // Bloquear letras/signos: solo digitos, punto, coma, backspace, navegacion.
        var allowed = ['Backspace','Delete','Tab','ArrowLeft','ArrowRight','Home','End'];
        if (allowed.indexOf(ev.key) !== -1) return;
        if (ev.key === 'Enter') { ev.preventDefault(); window.entAgregar(); return; }
        // ArrowUp/Down = stepper ±1
        if (ev.key === 'ArrowUp')   { ev.preventDefault(); window.entCantStep(1);  return; }
        if (ev.key === 'ArrowDown') { ev.preventDefault(); window.entCantStep(-1); return; }
        // Acepta digito o un solo separador decimal.
        if (/^[0-9]$/.test(ev.key)) return;
        if ((ev.key === '.' || ev.key === ',') && ev.target.value.indexOf('.') === -1 && ev.target.value.indexOf(',') === -1) return;
        // Cualquier otra tecla → bloquear (sin Ctrl/Cmd combos para copy/paste — esos pasan).
        if (!ev.ctrlKey && !ev.metaKey) ev.preventDefault();
    };
    // Flechas ↑↓ del teclado sobre el campo de cantidad: suman/restan 1 al valor (ver el
    // keydown de arriba, que es su único llamador — el stepper no tiene botones dibujados).
    // Si el campo está vacío o no es numérico, arrancan en 1. El mínimo es 0 (queda en blanco).
    window.entCantStep = function (dir) {
        var inp = el('entCant'); if (!inp) return;
        var raw = String(inp.value || '').replace(',', '.').trim();
        var n = parseFloat(raw);
        if (!isFinite(n)) n = 0;
        n = Math.max(0, n + (dir > 0 ? 1 : -1));
        inp.value = n > 0 ? String(n) : '';
        inp.focus();
    };
    // Inserta una linea ya resuelta (con id_producto valido) en entLineas.
    // Si el producto ya estaba, suma la cantidad en vez de duplicar la fila
    // — UX clasica de capturas tipo POS.
    // limpiar=false deja la barra de captura como está (ver entDoCreateProducto).
    function entInsertarLinea(prod, cant, limpiar) {
        var existing = entLineas.find(function (l) { return l.id_producto === prod.id_producto; });
        if (existing) {
            existing.cantidad = +(existing.cantidad + cant).toFixed(3);
        } else {
            entLineas.push({
                id_producto: prod.id_producto,
                codigo:      prod.codigo,
                nombre:      prod.nombre,
                um:          prod.um,
                cantidad:    cant,
            });
        }
        entRender();
        if (limpiar === false) return;
        // Limpiar inputs y devolver foco al buscador — siguiente producto. El flag
        // `true` suprime la auto-apertura del dropdown (Enter en Cantidad agrega
        // la linea; no es una intencion de "ver mas sugerencias").
        window.entClearSelected(true);
        el('entCant').value = '';
    }

    // POST al endpoint almacen.productos.store con el UM elegido por el usuario.
    // La UM ya viene del campo #entUm del panel de captura (entAgregar la lee y
    // la pasa). Antes esto se hacia via un mini-modal aparte — removido por
    // redundancia ahora que UM esta in-line en el panel.
    // Al volver con el id real del backend, lo insertamos a entLineas como una
    // linea mas y al catalogo en memoria (PRODUCTOS) para que aparezca en
    // busquedas posteriores sin recargar la pagina.
    function entDoCreateProducto(nombre, cant, um, categoria) {
        // El catalogo guarda NOMBRE y UM en MAYUSCULAS (backend: validarProducto hace
        // mb_strtoupper). Normalizamos aca tambien para que el payload, el catalogo en
        // memoria, la linea de la tabla y el toast queden en mayusculas — incluido el
        // camino de respaldo `|| nombre` si la respuesta no trajera el valor.
        nombre = String(nombre || '').trim().toUpperCase();
        um     = String(um || 'UND').trim().toUpperCase() || 'UND';
        // categoria: solo se usa cuando la presentacion nueva nace de un producto del
        // catalogo (cambiar la UM) — hereda la categoria del original. Para un producto
        // tecleado desde cero (caso 2) llega vacio y el producto queda sin categoria.
        categoria = String(categoria || '').trim();
        // Un producto nuevo necesita su código del servidor: sin internet no se puede crear
        // (la entrada de productos que ya existen sí se guarda y sube sola, ver entGuardar).
        // La barra se queda como estaba para elegir uno de la lista o probar con conexión.
        if (window.Bandeja && window.Bandeja.sinConexion()) {
            var mOff = 'Sin internet no se puede registrar un producto nuevo («' + nombre + '» en ' + um + '). Elige uno de la lista o inténtalo con conexión.';
            showErr(mOff); toast(mOff, 'error');
            return;
        }
        // NO usamos el preloader de pantalla completa aca: crear el producto al vuelo es
        // una operacion inline rapida (agregar una linea), y el overlay full-screen se
        // veia como una "recarga" de pagina. El preloader queda reservado para el submit
        // final (entGuardar / "Registrar" del modal). El guard entCreandoProducto ya
        // evita el doble-POST mientras la creacion esta en curso.
        entCreandoProducto = true;
        // La barra se vacía YA, como al agregar un producto del catálogo: lo que se escriba
        // mientras responde el servidor es del SIGUIENTE producto y no se pega a éste. Si la
        // creación falla, la barra vuelve como estaba (si nadie escribió otra cosa encima).
        var miCaptura = capturaId;
        var barra = { sel: entSelected, txt: v('entSearch'), cant: v('entCant'), um: v('entUm') };
        window.entClearSelected(true);
        el('entCant').value = '';
        function devolverBarra() {
            if (miCaptura !== capturaId || entSelected || v('entSearch') || v('entCant')) return;
            if (barra.sel) entElegir(barra.sel); else el('entSearch').value = barra.txt;
            el('entUm').value = barra.um;
            el('entCant').value = barra.cant;
        }
        // IMPORTANTE: mandamos id_almacen aunque NO haya cantidad inicial — el backend
        // (AlmacenController::storeProducto) llama a asegurarStock() que crea la fila
        // almacen_stock con CANTIDAD=0 si no existia. Sin esto, el producto creado al
        // vuelo quedaba en el catalogo pero INVISIBLE en /admin/almacen (autocomplete
        // filtra por productosEnAlmacen) y en la tabla del inventario (INNER JOIN con
        // almacen_stock). cantidad_inicial=0 explicito para que el backend no dispare
        // el check de permiso almacen.movimiento (que solo aplica cuando cant > 0).
        var idAlmacenForm = v('entAlmacen');
        var body = { NOMBRE: nombre, UM: um };
        if (categoria) body.CATEGORIA = categoria;
        if (idAlmacenForm) {
            body.id_almacen      = parseInt(idAlmacenForm, 10);
            body.cantidad_inicial = 0;
        }
        window.apiFetch(ROUTE_PROD, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest',  'Content-Type': 'application/json'},
            body: JSON.stringify(body)
        })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
        .then(function (res) {
            entCreandoProducto = false;
            // Se salió del módulo mientras tanto: esta tabla ya no está en la página.
            if (!montajeVivo()) return;
            if (!res.ok) {
                var msg = (res.b && res.b.message) || 'No se pudo registrar el producto nuevo.';
                if (res.b && res.b.errors) msg = Object.values(res.b.errors).map(function (a) { return a.join(' '); }).join(' ');
                devolverBarra();
                showErr(msg); toast(msg, 'error');
                var i = el('entSearch'); if (i) i.focus();
                return;
            }
            var p = res.b.producto || {};
            // Al catálogo en memoria, para que la próxima búsqueda lo encuentre sin esperar a
            // la copia local; CREADOS lo conserva si la lista se rehace antes de que la copia
            // lo traiga (tomarCatalogo lo suelta en cuanto llega).
            var creado = {
                ID_PRODUCTO: p.ID_PRODUCTO,
                CODIGO:      p.CODIGO || '',
                NOMBRE:      p.NOMBRE || nombre,
                UM:          p.UM || 'UND',
                CATEGORIA:   p.CATEGORIA || categoria || '',
                EQUIV: '', PARTE: '', PARTES: [], FOTO: null,
            };
            CREADOS.push(creado);
            if (PRODUCTOS_CARGADOS) PRODUCTOS.push(creado);
            // Una UM nueva pasa a la lista: la próxima vez se reconoce igual que las demás.
            UNIDADES_MEDIDA = Captura.unidades(PRODUCTOS_CARGADOS ? PRODUCTOS : CREADOS);
            var etiqueta = (p.CODIGO || '') + ' · ' + (p.NOMBRE || nombre);
            // La tabla se vació mientras tanto (Cancelar): el producto ya quedó en el
            // catálogo, pero la línea no vuelve a una tabla vaciada.
            if (miCaptura !== capturaId) {
                toast('Producto nuevo registrado en el catálogo: ' + etiqueta + '. No se agregó a la tabla porque la tabla se vació.', 'info');
                return;
            }
            // La barra ya se vació al pedirlo y puede tener el siguiente producto: no se toca.
            entInsertarLinea({
                id_producto: p.ID_PRODUCTO,
                codigo:      p.CODIGO || '',
                nombre:      p.NOMBRE || nombre,
                um:          p.UM || 'UND',
            }, cant, false);
            toast('Producto nuevo registrado: ' + etiqueta);
        })
        .catch(function () {
            entCreandoProducto = false;
            if (!montajeVivo()) return;
            devolverBarra();
            var m = 'Sin conexión: no se pudo registrar el producto nuevo. Inténtalo con internet.';
            showErr(m); toast(m, 'error');
        });
    }

    window.entAgregar = function () {
        // Guard anti doble-POST: si hay una creacion de producto al vuelo en curso
        // (entDoCreateProducto), ignoramos el trigger — sin esto, pulsar Enter dos
        // veces seguidas disparaba dos POST a almacen.productos.store. La bandera
        // entCreandoProducto se prende/apaga dentro de entDoCreateProducto.
        if (entCreandoProducto) return;
        showErr('');
        // Input ahora es type=text (stepper estilo /admin/almacen) — normaliza coma → punto.
        var raw = String(el('entCant').value || '').replace(',', '.').trim();
        var cant = parseFloat(raw);
        if (!isFinite(cant) || cant <= 0) {
            var m2 = 'Indica una cantidad mayor que cero.';
            showErr(m2); toast(m2, 'error');
            el('entCant').focus();
            return;
        }
        var texto = v('entSearch');
        // Sin el catálogo todo lo escrito parece nuevo: se registraría un duplicado.
        if (!entSelected && texto.length >= 2 && !PRODUCTOS_CARGADOS) {
            cargarProductos();
            var mc = avisoSinCatalogo();
            showErr(mc); toast(mc, 'error'); return;
        }
        // La decisión (misma UM → la línea; otra UM → la presentación existente o una nueva;
        // nombre ya registrado → ese producto; gemelos → aviso) es la de Captura.decidir.
        var d = Captura.decidir(PRODUCTOS, entSelected, texto, v('entUm'));
        if (d.linea) { entInsertarLinea(d.linea, cant); return; }
        // entDoCreateProducto normaliza nombre y UM a mayusculas (y UM vacia → UND).
        if (d.crear) { entDoCreateProducto(d.crear.nombre, cant, d.crear.um, d.crear.categoria); return; }
        var m1 = d.error || 'Escribe la descripción del producto o elige uno de la lista.';
        showErr(m1); toast(m1, 'error');
        if (!entSelected) { var inp = el('entSearch'); if (inp) inp.focus(); }
    };
    window.entRemoverLinea = function (idx) {
        if (idx < 0 || idx >= entLineas.length) return;
        entLineas.splice(idx, 1);
        entRender();
    };
    function fmtCant(n) {
        // 3 decimales max, sin ceros redundantes. Formato latino: miles con punto, decimal con coma.
        var v = parseFloat(Number(n).toFixed(3));
        if (isNaN(v)) return '0';
        return v.toLocaleString('es-ES', { maximumFractionDigits: 3 });
    }
    // Resumen del panel: cuántos productos y las cantidades sumadas POR unidad de medida
    // (en el orden en que aparecen en la tabla). Lo pinta entRender, el único punto que
    // redibuja la tabla, así que nunca se desfasa de ella.
    function entResumen() {
        var n = el('entResLineas'); if (n) n.textContent = entLineas.length;
        var box = el('entResUm'); if (!box) return;
        var porUm = {}, orden = [];
        entLineas.forEach(function (l) {
            var u = l.um || 'UND';
            if (!(u in porUm)) { porUm[u] = 0; orden.push(u); }
            porUm[u] = +(porUm[u] + l.cantidad).toFixed(3);
        });
        box.innerHTML = orden.length
            ? orden.map(function (u) { return '<span class="ent-res-chip">' + escHtml(fmtCant(porUm[u])) + ' <small>' + escHtml(u) + '</small></span>'; }).join('')
            : '—';
    }
    function entRender() {
        var tb = el('entLineasTbody');
        if (!tb) return;
        entResumen();
        // Sin líneas: el aviso de cómo agregar (#entEmpty), igual que en el modal de compra
        // directa. Se esconde en cuanto hay una.
        var vacio = el('entEmpty');
        if (vacio) vacio.hidden = entLineas.length > 0;
        if (entLineas.length === 0) { tb.innerHTML = ''; return; }
        // Columnas como la tabla del Inventario: [Nº] [Foto] [Descripción: código chico
        // encima del nombre] [Cantidad + UM] [quitar]. La foto sale del catálogo (FOTO de
        // listaAutocomplete) por el id: las líneas se arman en varios sitios y así ninguno
        // tiene que acordarse de copiarla. Un producto creado aquí mismo no tiene foto.
        tb.innerHTML = entLineas.map(function (l, idx) {
            var num = (idx + 1);
            var numPad = (num < 10 ? '0' : '') + num;
            // data-num en el código: el CSS del teléfono lo antepone ("01 · 000042"), en la
            // misma banda gris que el nombre, como la tarjeta del Inventario.
            return '<tr data-idx="' + idx + '">'
                +   '<td class="col-num">' + num + '</td>'
                +   '<td class="col-foto">' + window.AlmFoto.mini(window.AlmFoto.de(PRODUCTOS, l.id_producto), l.nombre) + '</td>'
                +   '<td class="col-desc"><span class="alm-cod-mini" data-num="' + numPad + '">' + escHtml(l.codigo) + '</span><span class="ent-list-nom">' + escHtml(l.nombre) + '</span></td>'
                +   '<td class="col-cant">' + escHtml(fmtCant(l.cantidad)) + '<span class="ent-list-meta">' + escHtml(l.um) + '</span></td>'
                +   '<td class="col-del"><button type="button" class="ent-row-del-btn" onclick="window.entRemoverLinea(' + idx + ')" title="Quitar"><i class="material-icons" style="font-size:20px;">delete</i></button></td>'
                + '</tr>';
        }).join('');
    }

    // ── Registrar: modal de los datos del documento → POST ───────────────
    // "Registrar entrada" del panel: con al menos una línea, abre el modal. El proyecto (si
    // hace falta y no se eligió) o la nota de entrega reciben el foco.
    window.entAbrirDocumento = function () {
        // Un producto nuevo todavía creándose (entDoCreateProducto) aún no está en la tabla:
        // registrar ahora lo dejaría fuera, y su aviso o su foco caerían en el modal.
        if (entCreandoProducto) return;
        showErr('');
        if (!v('entAlmacen')) { var mAlm = 'No se pudo determinar el almacén destino. Recarga la página o avisa al administrador.'; showErr(mAlm); toast(mAlm, 'error'); return; }
        if (entLineas.length === 0) {
            var mLin = 'Agrega al menos un producto antes de registrar.';
            showErr(mLin); toast(mLin, 'error');
            var inp = el('entSearch'); if (inp) inp.focus();
            return;
        }
        var o = el('entDocOverlay'); if (!o) return;
        entSuggestHide(); entUmHide();
        o.hidden = false;
        var sp = el('entProyecto');
        var foco = (sp && !sp.value) ? sp : el('entNotaEntrega');
        if (foco) setTimeout(function () { foco.focus(); }, 30);
    };
    // ✕ / Cancelar / Escape del modal: solo lo cierra; lo escrito se conserva.
    window.entCerrarDocumento = function () {
        var o = el('entDocOverlay'); if (!o || o.hidden) return;
        showErr('');
        o.hidden = true;
    };

    window.entGuardar = function () {
        showErr('');
        var idAlm = v('entAlmacen');
        // El proyecto define a que bolsa entra el material: sin el, el saldo terminaria en
        // un proyecto cualquiera. El backend lo rechaza igual; esto solo evita el viaje.
        if (entFrenteElegido() === undefined) {
            var mPro = 'Indica el proyecto que recibe el material.';
            showErr(mPro); toast(mPro, 'error');
            var sp = el('entProyecto'); if (sp) { sp.classList.add('falta'); sp.focus(); }
            return;
        }

        // Trazabilidad del lote — cada dato en SU columna del kardex (no apilados en
        // texto libre, así se ven limpios y se pueden filtrar/devolver):
        //   · Nota de entrega → `referencia` (REFERENCIA) — documento del proveedor.
        //   · Proveedor       → `motivo`     (MOTIVO)     — a quién devolver si hace falta.
        var payload = {
            tipo:       'ENTRADA',
            id_almacen: parseInt(idAlm, 10),
            // id_frente: el proyecto que recibe (si el almacen separa) o el frente implicito
            // del almacen (si no). Ver entFrenteElegido arriba.
            id_frente:  entFrenteElegido(),
            fecha:      v('entFecha') || null,
            referencia: v('entNotaEntrega')   || null,   // Nota de entrega (doc. del proveedor)
            motivo:     v('entProveedor')     || null,   // Proveedor (a quién devolver)
            lineas:     entLineas.map(function (l) {
                return { id_producto: l.id_producto, cantidad: l.cantidad };
            }),
        };

        // Candado anti doble envío: Enter repetido en el modal (es un <form>) o un doble clic
        // llamaban a esto dos veces antes de que el botón quedara deshabilitado → la misma
        // entrada dos veces en el kardex. Se suelta al responder.
        if (entGuardando) return;
        entGuardando = true;
        if (window.showPreloader) window.showPreloader();
        var btn = el('entSubmit'); if (btn) btn.disabled = true;
        var nLin = payload.lineas.length;
        // Por la BANDEJA (bandeja.js), como las salidas y auditorías de /admin/almacen: con
        // internet va al servidor de inmediato; sin él se guarda en el equipo (cifrada) y sube
        // sola al volver, en orden y sin duplicarse (X-Clave-Operacion). Mientras espera, el
        // Inventario ya la muestra encima de su copia (AlmacenLocal.stockConPendientes).
        window.Bandeja.enviar(ROUTE_ENTRADA, { method: 'POST', body: payload }, {
            titulo: 'Entrada por ODC · ' + nLin + ' producto' + (nLin === 1 ? '' : 's')
                + (payload.referencia ? ' · Nota ' + payload.referencia : '')
                + (payload.motivo ? ' · ' + payload.motivo : ''),
            tipo:   'entrada',
            datos:  {
                id_almacen: payload.id_almacen,
                // Bolsa a la que entra en un almacén que reparte por proyecto (ver stockConPendientes).
                id_frente_saldo: SEPARA_PROYECTOS ? payload.id_frente : null,
                lineas: payload.lineas,
            },
        })
        .then(function (res) {
            // El boton NUNCA navega ni recarga la pagina: ocultamos el preloader,
            // reactivamos el boton y mostramos SOLO una notificacion.
            if (window.hidePreloader) window.hidePreloader();
            if (btn) btn.disabled = false;
            // Se salió del módulo mientras tanto: el aviso sale igual, la pantalla ya no está.
            if (!montajeVivo()) {
                if (res.ok || res.enBandeja) toast(res.enBandeja ? 'Entrada guardada sin internet: se registra sola al volver la conexión.' : ((res.b && res.b.message) || 'Entrada registrada correctamente.'), 'success');
                return;
            }

            if (res.ok || res.enBandeja) {
                // Exito: cerramos el modal, vaciamos el borrador y nos quedamos en el
                // modulo, listos para la siguiente entrada (flujo tipo POS). Antes redirigia
                // a la bandeja; el cliente pidio que el boton solo notifique, sin navegar.
                window.entCerrarDocumento();
                entLimpiarTodo();
                toast(res.enBandeja
                    ? 'Entrada guardada sin internet: se registra sola al volver la conexión.'
                    : ((res.b && res.b.message) || 'Entrada registrada correctamente.'), 'success');
                return;
            }

            // Error: nos quedamos en la pagina con la captura intacta.
            var msg = (res.b && res.b.message) || 'No se pudo registrar la entrada.';
            if (res.b && res.b.errors) {
                msg = Object.values(res.b.errors).map(function (a) { return a.join(' '); }).join(' ');
            }
            // 403 = falta la clave 'almacen.movimiento'. Se notifica con un toast
            // (la notificacion pequeña), NO un modal — el usuario se queda en el
            // modulo con su captura intacta. Sin caja de error inline porque no es
            // un error de un campo del formulario.
            if (res.status === 403 || (res.b && res.b.forbidden)) {
                showErr('');
                toast(msg, 'error');
                return;
            }
            showErr(msg); toast(msg, 'error');
        })
        .catch(function () {
            if (window.hidePreloader) window.hidePreloader();
            if (btn) btn.disabled = false;
            var m = 'No se pudo guardar la entrada en este equipo. Inténtalo de nuevo.';
            showErr(m); toast(m, 'error');
        })
        .finally(function () { entGuardando = false; });
    };

    // ── Registrar y despachar (recepcion_despacho.js) ─────────────────────
    // despachoCfg se guarda: 'pantalla-al-dia' (abajo) le cambia notaSalida y la próxima
    // apertura de la nota usa los frentes/contratos nuevos (abrir() la lee cada vez).
    var despachoCfg = {
        rutaDespacho: ROUTE_DESPACHO,
        rutaPreview:  ROUTE_DESPACHO_PREVIEW,
        notaSalida:   RECE_CFG.notaSalida,
        almacen:      function () { return v('entAlmacen'); },
        lineas:       function () { return entLineas.map(function (l) { return { id_producto: l.id_producto, cantidad: l.cantidad }; }); },
        alTerminar:   function () { entLimpiarTodo(); },
    };
    var despacho = window.RecepcionDespacho.montar(despachoCfg);

    // La pantalla abre guardada (navegacion.js, PANTALLAS_LOCALES) y el servidor la pone al día
    // por detrás: el <script data-al-dia> de la vista ya dejó el RECE_CFG nuevo; aquí se toma
    // lo que el JS había leído una sola vez. Mismo reemplazo por montaje que los otros oyentes.
    if (window.__entPantallaAlDia) window.removeEventListener('pantalla-al-dia', window.__entPantallaAlDia);
    window.__entPantallaAlDia = function (e) {
        if (!e.detail || e.detail.ruta !== '/admin/almacen/recepcion/nueva' || !montajeVivo()) return;
        var nuevo = window.RECE_CFG || {};
        despachoCfg.notaSalida = nuevo.notaSalida || despachoCfg.notaSalida;
        if (!SEPARA_PROYECTOS) ID_FRENTE_DESTINO = nuevo.idFrenteDestino;
    };
    window.addEventListener('pantalla-al-dia', window.__entPantallaAlDia);
    window.entAbrirDespacho = function () {
        if (entCreandoProducto) return;
        showErr('');
        // La Nota de Entrega sale del servidor (número, PDF): sin internet no hay despacho.
        // Se dice antes de abrir la nota, no después de llenarla. La entrada sola sí se guarda.
        if (window.Bandeja && window.Bandeja.sinConexion()) {
            var mOff = 'Registrar y despachar necesita internet. Sin conexión usa «Registrar entrada»: se sube sola al volver.';
            showErr(mOff); toast(mOff, 'error');
            return;
        }
        if (!v('entAlmacen')) { var mAlm = 'No se pudo determinar el almacén destino. Recarga la página o avisa al administrador.'; showErr(mAlm); toast(mAlm, 'error'); return; }
        if (entLineas.length === 0) {
            var mLin = 'Agrega al menos un producto antes de despachar.';
            showErr(mLin); toast(mLin, 'error');
            var inp = el('entSearch'); if (inp) inp.focus();
            return;
        }
        entSuggestHide(); entUmHide();
        despacho.abrir();
    };

    // ── Limpiar el borrador completo (sin navegar ni notificar) ──
    //
    // Vacia la tabla de lineas, el panel de captura (buscador/UM/cantidad) y los
    // datos del documento del modal (proyecto/nota/proveedor/fecha). Lo reusan
    // "Cancelar" del panel y el EXITO del registro: en ambos casos el modulo NO
    // navega ni recarga, solo deja el formulario en blanco para la siguiente
    // captura. No muestra notificacion — cada quien muestra la suya.
    function entLimpiarTodo() {
        capturaId++;   // una respuesta pendiente ya no agrega a esta captura (entDoCreateProducto)
        entLineas = [];
        entRender();
        // Reset del panel de captura (buscador + badge + UM). El `true` suprime
        // la auto-apertura del dropdown de sugerencias al refocar el buscador.
        window.entClearSelected(true);
        var c = el('entCant'); if (c) c.value = '';
        // Reset de los datos del documento. El proyecto tambien vuelve a vacio: la siguiente
        // entrada puede ser de otro frente y dejarlo pegado del anterior es justo el error
        // que este campo vino a evitar.
        despacho.reiniciar();   // la próxima "Registrar y despachar" arranca con la nota en blanco
        ['entNotaEntrega', 'entProveedor'].forEach(function (id) {
            var e = el(id); if (e) e.value = '';
        });
        var pro = el('entProyecto'); if (pro) { pro.value = ''; pro.classList.add('falta'); }
        var fch = el('entFecha'); if (fch) fch.value = window.hoyISO();
        showErr('');
    }

    // ── Cancelar (panel): vacia el borrador SIN salir del modulo ──
    window.entCancelar = function () {
        var hacer = function () {
            entLimpiarTodo();
            toast('Operación cancelada. La tabla quedó vacía.', 'success');
        };
        // Sin lineas → no hay captura que confirmar; limpiamos directo.
        if (entLineas.length === 0) { hacer(); return; }

        // Hay lineas capturadas → confirmar antes de vaciar (se pierde lo cargado).
        // Modal del sistema (window.showModal), con confirm() nativo de fallback
        // por si el helper global no estuviera cargado (carga parcial / SPA bug).
        var n = entLineas.length;
        var prodWord = (n === 1 ? 'producto' : 'productos');
        var mensaje  = 'Perderás <strong>' + n + ' ' + prodWord + '</strong> capturado' + (n === 1 ? '' : 's') + '. No se puede deshacer.';

        // confirmarAccion (layout_ui.js) ya trae el respaldo al confirm() del navegador
        // para cuando el modal no está montado: no hay que repetir ese if/else aquí.
        window.confirmarAccion({
            type:        'warning',
            title:       'Cancelar operación',
            message:     mensaje,
            confirmText: 'Aceptar',
            cancelText:  'Cancelar',
        }, hacer);
    };

    // ── Init ─────────────────────────────────────────────────────────────
    var f = el('entFecha'); if (f && !f.value) f.value = window.hoyISO();
    entRender();
    // Sin foco automatico al cargar — antes le daba foco al buscador y eso
    // disparaba `onfocus="window.entSuggest()"` haciendo que la lista de
    // sugerencias apareciera desplegada al entrar al modulo. El usuario hace
    // click cuando quiere empezar a buscar.

    // Esc global: cierra el modal de los datos del documento, la vista previa (de vuelta a la
    // nota), el modal de despacho o, si nada está abierto, las sugerencias. Mismo motivo que el
    // listener de click: se reemplaza en cada montaje SPA (llama a entSuggestHide, que es local
    // de esta corrida). Va en fase de CAPTURA y corta el evento cuando lo atiende: el Escape de
    // /admin/almacen (almacen_index.js) sigue escuchando tras pasar por ese módulo y cerraría
    // TODOS los .alm-modal-overlay de esta pantalla de golpe, sin volver a la nota.
    if (window.__entDocKeydown) document.removeEventListener('keydown', window.__entDocKeydown, true);
    window.__entDocKeydown = function (e) {
        // La Nota de Entrega y su vista previa las atiende recepcion_despacho.js (preventDefault).
        if (e.key !== 'Escape' || e.defaultPrevented) return;
        if (entDocAbierto()) { e.stopPropagation(); window.entCerrarDocumento(); return; }
        var box = el('entSuggest');
        if (box && box.classList.contains('open')) { entSuggestHide(); return; }
    };
    document.addEventListener('keydown', window.__entDocKeydown, true);
})();

// Móvil: el tamaño del teclado lo decide el teléfono (no se achica por web sin perder
// el punto decimal). Para que el teclado no tape lo que se edita, al enfocar el campo
// de cantidad lo subimos a la zona visible. Mismo criterio que /admin/almacen.
(function () {
    // Este handler NO captura estado de la corrida (solo mira e.target y el ancho de la
    // ventana), así que aquí sí basta registrarlo UNA vez por pestaña: si se apilara, un
    // solo focus dispararía N scrollIntoView.
    if (window.__entFocusinBound) return;
    window.__entFocusinBound = true;

    document.addEventListener('focusin', function (e) {
        var inp = e.target;
        if (!inp || !inp.classList || !inp.classList.contains('ent-cant-input')) return;
        // Solo en móvil: en PC no hay teclado que tape nada y centrar provocaría un
        // salto de scroll innecesario al enfocar el campo (block:'center' siempre centra).
        if (window.innerWidth > 768) return;
        setTimeout(function () {
            try { inp.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
            catch (_) { try { inp.scrollIntoView(); } catch (e2) {} }
        }, 300);
    });
})();
};
