/*
 * recepcion_captura.js — las REGLAS de la captura de una entrada, en un solo sitio.
 *
 * Las usan las dos pantallas que registran lo que llega de una compra: la Entrada por ODC
 * (recepcion_entrada.js) y la "Compra directa" de la bandeja (recepcion/index). Antes cada
 * una tenía las suyas y se habían separado: la de la bandeja tomaba la primera UM que
 * CONTENÍA lo escrito («M» → AMPOLLA), guardaba «galon» como una UM nueva (GALON y no
 * GALÓN), volvía a crear un producto que ya existía si se escribía su nombre completo sin
 * elegirlo de la lista, y de un filtro con gemelos sacaba la presentación de OTRO filtro.
 *
 * Funciones puras: reciben el catálogo (forma de ProductoInventario::listaAutocomplete) y
 * no tocan la pantalla. Cada pantalla pinta sus avisos a su manera.
 */
window.RecepcionCaptura = (function () {
    'use strict';

    function norm(s) { return window.FuzzySearch.norm(s); }

    // Mismo texto para el catálogo: sin tildes ni mayúsculas, sin espacios de sobra.
    function mismoTexto(a, b) {
        var f = function (s) { return norm(String(s || '').trim().replace(/\s+/g, ' ')); };
        return f(a) === f(b);
    }

    // UMs distintas del catálogo, en orden (lo que el servidor sacaba con distinct + orderBy).
    function unidades(catalogo) {
        var vistas = {}, lista = [];
        (catalogo || []).forEach(function (p) {
            var u = String(p.UM || '').trim();
            if (u && !vistas[u]) { vistas[u] = true; lista.push(u); }
        });
        return lista.sort(function (a, b) { return a.localeCompare(b, 'es'); });
    }

    // La UM escrita, tal como la guarda el catálogo. La MISMA regla al pulsar Enter en el
    // campo y al agregar la línea: si es una UM registrada (sin mirar tildes ni mayúsculas:
    // «galon» → GALÓN) se toma esa; si no, lo escrito en mayúsculas. Nunca se completa una UM
    // a medias: «ROL» puede ser una UM nueva y no ROLLO. Para completar está la lista.
    function resolverUm(texto, unidadesRegistradas) {
        var t = String(texto || '').trim();
        if (!t) return '';
        var exacta = (unidadesRegistradas || []).filter(function (u) { return mismoTexto(u, t); })[0];
        return exacta || t.toUpperCase();
    }

    // Productos del catálogo con ese nombre y esa UM.
    function delCatalogo(catalogo, nombre, um) {
        return (catalogo || []).filter(function (p) { return mismoTexto(p.NOMBRE, nombre) && mismoTexto(p.UM, um); });
    }

    // Un nombre con gemelos (varios productos con ese nombre y la misma UM, distintos por su
    // nº de parte: los filtros, 28 «FILTRO DE ACEITE DE MOTOR») no señala a un producto: de él
    // no se deduce una presentación nueva — se reusaría la de OTRO filtro o nacería una sin nº
    // de parte. Devuelve el aviso, o '' si no tiene gemelos.
    function avisoGemelos(catalogo, nombre, umNueva) {
        var porUm = {};
        (catalogo || []).forEach(function (p) {
            if (mismoTexto(p.NOMBRE, nombre)) { var k = norm(p.UM); porUm[k] = (porUm[k] || 0) + 1; }
        });
        var conGemelos = Object.keys(porUm).filter(function (k) { return porUm[k] > 1; });
        if (!conGemelos.length) return '';
        var umGemelos = delCatalogo(catalogo, nombre, conGemelos[0])[0].UM;
        return 'Hay ' + porUm[conGemelos[0]] + ' productos «' + String(nombre).trim().toUpperCase() + '» en ' + umGemelos
            + ' (se distinguen por el nº de parte): aquí no se puede registrar en ' + umNueva
            + '. Elige el tuyo de la lista en ' + umGemelos + ' o crea la presentación desde Almacén.';
    }

    // Categoría para una presentación nueva: la del elegido; si no tiene, la de cualquier
    // presentación con el mismo nombre que sí la tenga (así no nace sin categoría).
    function categoriaHeredada(catalogo, elegido) {
        var cat = String((elegido && elegido.categoria) || '').trim();
        if (cat) return cat;
        var conCat = (catalogo || []).find(function (p) {
            return mismoTexto(p.NOMBRE, elegido.nombre) && p.CATEGORIA && String(p.CATEGORIA).trim();
        });
        return conCat ? String(conCat.CATEGORIA).trim() : '';
    }

    /**
     * Qué hacer al agregar una línea. Una sola decisión para las dos pantallas:
     *   elegido  → el producto tomado de la lista ({id_producto, codigo, nombre, um, categoria}) o null.
     *   texto    → lo escrito en el buscador (cuando no hay elegido).
     *   um       → lo escrito en el campo UM.
     * Devuelve uno de:
     *   { linea: {id_producto, codigo, nombre, um} }         → agregarla tal cual.
     *   { crear: {nombre, um, categoria} }                    → registrar el producto al vuelo.
     *   { error: 'texto' }                                    → avisar y no agregar.
     *   { falta: true }                                       → ni elegido ni texto útil.
     */
    function decidir(catalogo, elegido, texto, um) {
        var umsReg = unidades(catalogo);
        if (elegido) {
            var umNueva = resolverUm(um, umsReg) || elegido.um;   // vacío → la del producto
            // Misma UM (o el producto no tiene una): es el mismo producto.
            if (!elegido.um || mismoTexto(umNueva, elegido.um)) return { linea: elegido };
            // Otra UM = otra presentación del mismo material; el original no se toca.
            var g = avisoGemelos(catalogo, elegido.nombre, umNueva);
            if (g) return { error: g };
            var variante = delCatalogo(catalogo, elegido.nombre, umNueva)[0];
            if (variante) return { linea: { id_producto: variante.ID_PRODUCTO, codigo: variante.CODIGO || '', nombre: variante.NOMBRE || elegido.nombre, um: variante.UM || umNueva } };
            return { crear: { nombre: elegido.nombre, um: umNueva, categoria: categoriaHeredada(catalogo, elegido) } };
        }
        var t = String(texto || '').trim();
        if (t.length < 2) return { falta: true };
        var umTxt = resolverUm(um, umsReg) || 'UND';
        // Lo escrito puede ser un producto que YA existe (el nombre completo, sin elegir la
        // sugerencia) o el mismo producto nuevo por segunda vez: crearlo otra vez lo duplicaría.
        var iguales = delCatalogo(catalogo, t, umTxt);
        if (iguales.length === 1) {
            var q = iguales[0];
            return { linea: { id_producto: q.ID_PRODUCTO, codigo: q.CODIGO || '', nombre: q.NOMBRE, um: q.UM } };
        }
        if (iguales.length > 1) {
            return { error: 'Hay ' + iguales.length + ' productos «' + iguales[0].NOMBRE + '» en ' + umTxt
                + ' (se distinguen por el nº de parte): elige el tuyo de la lista.' };
        }
        // Nombre que ya existe en OTRA UM: presentación nueva, con la misma regla de los gemelos.
        var g2 = avisoGemelos(catalogo, t, umTxt);
        if (g2) return { error: g2 };
        return { crear: { nombre: t, um: umTxt, categoria: '' } };
    }

    return { mismoTexto: mismoTexto, unidades: unidades, resolverUm: resolverUm, delCatalogo: delCatalogo, avisoGemelos: avisoGemelos, decidir: decidir };
})();
