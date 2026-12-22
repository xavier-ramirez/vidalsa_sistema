/**
 * Chrome del layout, parte 2: menu movil, sistema de modales (showModal / confirm),
 * visor de PDF con sus anexos, panel de metadatos y confirmaciones de borrado.
 *
 * Movido TAL CUAL desde el <script> inline de estructura_base.blade.php (2026-08-24),
 * al mismo punto del layout, sincrono y sin defer. Eran 92 KB de JS estatico viajando
 * dentro del HTML en cada carga completa Y en cada navegacion SPA.
 *
 * LOS FLAGS DE PERMISO NO ESTAN AQUI: window.CAN_UPDATE_INFO / CAN_CREATE_EQUIPOS /
 * CAN_ASSIGN_EQUIPOS / CAN_CHANGE_STATUS / CAN_DELETE_DOCS los renderiza Blade con
 * auth()->user()->can(...), asi que se quedaron en un <script> inline de 5 lineas
 * JUSTO ANTES de este archivo en el layout. Este codigo los LEE, no los define.
 */
// Colapsa todos los grupos expandidos del menu mobile (Flota,
// Configuraciones, etc). Reusable para cuando el menu se cierra:
// antes el grupo abierto quedaba "recordando" su estado y al
// reabrir el hamburguesa seguia desplegado.
function _mobileNavCollapseAll() {
    document.querySelectorAll('.mobile-nav-group.active').forEach(g => {
        g.classList.remove('active');
    });
}

function toggleMobileMenu() {
    const menu = document.getElementById('mobileMenu');
    if (!menu) return;
    const willOpen = !menu.classList.contains('active');
    menu.classList.toggle('active');
    // Si lo estamos cerrando, colapsa todos los grupos para que el
    // proximo open no muestre estado residual.
    if (!willOpen) _mobileNavCollapseAll();
}

// Cerrar el menu movil al hacer click fuera (ni en el menu ni en el hamburger).
// Guard _mobileMenuOutsideReady evita duplicar listener en SPA re-ejecuciones.
if (!window._mobileMenuOutsideReady) {
    window._mobileMenuOutsideReady = true;
    document.addEventListener('click', function (e) {
        const menu = document.getElementById('mobileMenu');
        if (!menu || !menu.classList.contains('active')) return;
        if (e.target.closest('.mobile-menu') || e.target.closest('.menu-toggle')) return;
        menu.classList.remove('active');
        _mobileNavCollapseAll();
    });
}

// Toggle Mobile Groups (Flota, Configuraciones, etc.) — event delegation
// para que funcione con cualquier grupo sin nombrarlos uno por uno y
// para sobrevivir re-renders SPA (delegacion en document, idempotente).
if (!window._mobileNavGroupDelegated) {
    window._mobileNavGroupDelegated = true;
    document.addEventListener('click', (e) => {
        const title = e.target.closest('.mobile-nav-group-title');
        if (!title) return;
        const group = title.closest('.mobile-nav-group');
        if (!group) return;
        e.stopPropagation();
        // Acordeón: solo UN grupo desplegado a la vez. Cerramos todos y, si
        // el tocado no estaba abierto, lo abrimos → al desplegar uno se
        // recoge el otro. Clic en el que ya estaba abierto = se cierra.
        const yaAbierto = group.classList.contains('active');
        document.querySelectorAll('.mobile-nav-group.active').forEach(g => g.classList.remove('active'));
        if (!yaAbierto) group.classList.add('active');
    });
}

// Desplegables de la cabecera: en menu_cabecera.js (va en el <head>).

// Modal Logic
let modalCallback = null;
let modalAbierto = 0;   // cuál showModal está en pantalla (para el autocierre)
let modalCancelCallback = null;

/**
 * Generic Modal System
 * @param {Object} options { type, title, message, onConfirm, onCancel, confirmText, cancelText, hideCancel }
 */
// Confirmar-antes-de-actuar. Envuelve showModal con el respaldo al confirm() del
// navegador para cuando el modal aún no está montado (carga directa, error de JS).
// Vive aquí, al lado de showModal, porque cada módulo que lo necesitaba repetía
// el mismo if/else de doce líneas: recepción lo tenía cuatro veces.
//   confirmarAccion({title, message, confirmText, cancelText, type}, alConfirmar)
// `message` admite HTML (se muestra con innerHTML); en el respaldo se le quitan
// las etiquetas, que en un confirm() del sistema saldrían crudas.
window.confirmarAccion = function (opciones, alConfirmar) {
    var o = opciones || {};
    if (typeof window.showModal === 'function') {
        window.showModal({
            type:        o.type || 'warning',
            title:       o.title || 'Confirmar',
            message:     o.message || '',
            confirmText: o.confirmText || 'Continuar',
            cancelText:  o.cancelText || 'Volver',
            onConfirm:   alConfirmar,
        });
        return;
    }
    if (window.confirm(String(o.message || '').replace(/<[^>]+>/g, ''))) alConfirmar();
};

// Aviso de un solo botón con la ventana del sistema, en lugar del alert() gris del
// navegador (22-12-2026: todos los avisos con el mismo diseño). `mensaje` es TEXTO: se
// escapa, porque suele traer lo que respondió el servidor. tipo: error | warning | info | success.
window.avisar = function (mensaje, tipo, titulo) {
    var texto = String(mensaje == null ? '' : mensaje);
    if (typeof window.showModal !== 'function' || !document.getElementById('standardModal')) { alert(texto); return; }
    var t = tipo || 'error';
    window.showModal({
        type: t,
        title: titulo || ({ error: 'Error', warning: 'Atención', success: 'Listo' }[t] || 'Aviso'),
        message: texto.replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }),
        confirmText: 'Entendido',
        hideCancel: true,
        disableAutoClose: true,
    });
};

window.showModal = function (options) {
    const config = {
        type: 'info', // success, error, warning, info
        title: 'Aviso',
        message: '',
        confirmText: 'Aceptar',
        cancelText: 'Cancelar',
        hideCancel: false,
        onConfirm: null,
        onCancel: null,
        ...options
    };

    const modalEl = document.getElementById('standardModal');
    const iconEl = document.getElementById('modalIcon');
    const titleEl = document.getElementById('modalTitle');
    const messageEl = document.getElementById('modalMessage');
    const confirmBtn = document.getElementById('modalConfirmBtn');
    const cancelBtn = document.getElementById('modalCancelBtn');

    // Guard: si falta el DOM del modal, se cae al diálogo del navegador.
    //
    // Con onConfirm esto es una CONFIRMACIÓN, no un aviso, así que se PREGUNTA. Antes se
    // enseñaba un alert —que no tiene forma de decir que no— y se ejecutaba onConfirm
    // igualmente: por esta vía una acción destructiva (descartar la carga de un documento,
    // desanclar un equipo, confirmar un acta) se hacía sola, sin que nadie la aceptara. Es
    // un camino raro, pero es justo el camino en el que menos se puede dar nada por hecho.
    if (!modalEl || !titleEl || !messageEl || !confirmBtn || !cancelBtn) {
        console.warn('showModal: modal DOM elements not found, using alert fallback');
        // El mensaje puede traer HTML (<b>, <br>); en un diálogo del navegador va en texto.
        const texto = `${config.title}\n\n${String(config.message || '').replace(/<br\s*\/?>/gi, '\n').replace(/<[^>]+>/g, '')}`;
        if (config.onConfirm) {
            if (window.confirm(texto)) config.onConfirm();
            return;
        }
        if (config.type === 'error' || config.type === 'warning') alert(texto);
        return;
    }

    // Set content
    titleEl.innerText = config.title;
    messageEl.innerHTML = config.message;
    confirmBtn.innerText = config.confirmText;
    cancelBtn.innerText = config.cancelText;
    cancelBtn.style.display = config.hideCancel ? 'none' : 'block';

    // Set Icon and colors
    iconEl.className = 'material-icons modal-icon';
    confirmBtn.className = 'modal-btn modal-btn-confirm';

    // Compress modal and force blue buttons
    confirmBtn.style.backgroundColor = 'var(--maquinaria-blue, #1e293b)';
    confirmBtn.style.color = 'white';
    confirmBtn.style.border = 'none';

    switch (config.type) {
        case 'success':
            iconEl.innerText = 'check_circle';
            iconEl.classList.add('modal-icon-success');
            break;
        case 'error':
        case 'danger':
            iconEl.innerText = 'error';
            iconEl.classList.add('modal-icon-error');
            confirmBtn.style.backgroundColor = '#dc2626'; // Keep red for errors
            break;
        case 'warning':
            iconEl.innerText = 'warning';
            iconEl.classList.add('modal-icon-warning');
            break;
        default:
            iconEl.innerText = 'help_outline';
            iconEl.classList.add('modal-icon-info');
    }

    modalCallback = config.onConfirm;

    // En pantalla completa solo se ve lo que está DENTRO del elemento a pantalla completa (el
    // mapa): el modal se muda ahí al abrirse, como los avisos (showToast), y closeModal lo
    // devuelve al body para que la navegación SPA, que reemplaza el contenido, no se lo lleve.
    const raiz = window.raizVisible();
    if (modalEl.parentNode !== raiz) raiz.appendChild(modalEl);

    // Show modal
    modalEl.classList.add('active');
    const este = ++modalAbierto;

    // Auto-close success modal after 3s (unless disabled). Solo si sigue siendo ESTE modal:
    // si en esos 3 s se abrió otro (p. ej. una confirmación), no se le da a «Aceptar» por él.
    if (config.type === 'success' && !config.disableAutoClose) {
        setTimeout(() => {
            if (este === modalAbierto && modalEl.classList.contains('active')) confirmBtn.click();
        }, 3000);
    }

    // Handle confirm
    confirmBtn.onclick = () => {
        if (modalCallback) modalCallback();
        closeModal();
    };

    // Handle cancel (wired here so onCancel callback fires)
    cancelBtn.onclick = () => {
        cancelModal();
    };

    // Store cancel callback
    modalCancelCallback = config.onCancel || null;
}

window.closeModal = function () {
    const modalEl = document.getElementById('standardModal');
    if (modalEl) {
        modalEl.classList.remove('active');
        if (modalEl.parentNode !== document.body) document.body.appendChild(modalEl);
    }
    modalCallback = null;
    modalCancelCallback = null;
}

window.cancelModal = function () {
    const cb = modalCancelCallback;
    closeModal();
    if (cb) cb();
}

// Escape = «Cancelar» del modal de confirmación/aviso. En captura y cortando la propagación:
// está ENCIMA de todo, y el modal de abajo (detalles, Fallas…) no se cierra con el mismo golpe.
if (!window.__escModalEstandar) {
    window.__escModalEstandar = true;
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        const modalEl = document.getElementById('standardModal');
        if (!modalEl || !modalEl.classList.contains('active')) return;
        // Immediate: los demás Escape también escuchan en document; los que corren antes que
        // este ven la confirmación abierta y no hacen nada, los de después ni se enteran.
        e.stopImmediatePropagation();
        e.preventDefault();
        // Un aviso sin «Cancelar» (hideCancel) se cierra igual que con su único botón.
        const cancelBtn = document.getElementById('modalCancelBtn');
        if (cancelBtn && cancelBtn.style.display === 'none') document.getElementById('modalConfirmBtn').click();
        else window.cancelModal();
    }, true);
}


// --- Custom UI Components (SPA Friendly) ---
// Moved to js/maquinaria/uicomponents.js to ensure availability before other scripts


// showDetailsImproved y closeDetailsModal viven en uicomponents.js, que el layout carga
// ANTES que este archivo.

// --- PDF Preview System (Internal View) - OPTIMIZED ---

/* ── El documento y sus correcciones, en un solo archivo ────────────────────────
   Descargar e Imprimir actuan sobre el EXPEDIENTE completo: el original y todas sus
   correcciones unidos en un PDF, en ese orden. Antes cada boton se llevaba solo la
   hoja abierta, asi que con una correccion encima habia que repetir la operacion
   documento por documento (y al imprimir salia siempre el principal).

   Se une en el NAVEGADOR con pdf-lib y no en el servidor: TCPDF no sabe importar
   paginas de un PDF existente y FPDI (que si) no lee los PDF con xref comprimido
   -que son el 60% de los documentos cargados- salvo con licencia de pago. Ademas los
   archivos ya estan en la cache del navegador de haberlos visto en el visor, asi que
   unirlos no vuelve a bajar nada de Drive: es solo CPU local. */

const PDF_UNION_MAX_BYTES = 25 * 1024 * 1024;   // valvula: en un movil, mas es tumbar la pestana

/** Enlaces del expediente abierto, en orden: principal y luego sus correcciones. */
const _pdfEnlacesExpediente = function () {
    const ctx = window._pdfAnexoCtx;
    if (!ctx || !ctx.principal) return [];
    const lista = ((window._anexosPorEquipo || {})[ctx.equipoId] || {})[ctx.tipo] || [];
    return [ctx.principal].concat(lista.map((a) => a.link).filter(Boolean));
};

/**
 * Une el expediente en un Blob. Devuelve null si no hay nada que unir (documento sin
 * correcciones), y lanza si algo falla — quien llama decide el respaldo.
 */
const _pdfUnirExpediente = async function () {
    const urls = _pdfEnlacesExpediente();
    if (urls.length < 2) return null;

    await window.cargarScriptUnaVez(
        (window.lazyBaseUrl ? window.lazyBaseUrl() : '') + '/js/vendor/pdf-lib-1.17.1.min.js',
        () => !!window.PDFLib
    );

    // credentials + force-cache, igual que la descarga suelta: la URL es del proxy
    // propio (/storage/google/...), asi que sale del cache del navegador sin red.
    let total = 0;
    const contenidos = [];
    for (const url of urls) {
        const r = await fetch(url, { credentials: 'include', cache: 'force-cache' });
        if (!r.ok) throw new Error('HTTP ' + r.status + ' en ' + url);
        const buf = await r.arrayBuffer();
        total += buf.byteLength;
        if (total > PDF_UNION_MAX_BYTES) throw new Error('el expediente pesa mas de 25 MB');
        contenidos.push(buf);
    }

    const salida = await window.PDFLib.PDFDocument.create();
    for (const buf of contenidos) {
        // ignoreEncryption: muchos escaneos vienen con permisos puestos aunque no
        // pidan contrasena; sin esto pdf-lib se niega a abrirlos.
        const doc = await window.PDFLib.PDFDocument.load(buf, { ignoreEncryption: true });
        const paginas = await salida.copyPages(doc, doc.getPageIndices());
        paginas.forEach((pag) => salida.addPage(pag));
    }
    return new Blob([await salida.save()], { type: 'application/pdf' });
};

/**
 * El expediente unido, o null para seguir por el camino de siempre (un solo archivo).
 * Nunca rechaza: si la union falla, avisa y devuelve null.
 */
const _pdfPrepararUnion = function () {
    if (_pdfEnlacesExpediente().length < 2) return Promise.resolve(null);
    return _pdfUnirExpediente().catch(function (e) {
        console.warn('No se pudo unir el expediente:', e);
        if (window.toast) {
            window.toast('No se pudieron unir las correcciones; va solo el documento abierto.', 'warning');
        }
        return null;
    });
};

/** Manda un Blob a la impresora desde un iframe oculto. */
const _pdfImprimirBlob = function (blob, alTerminar) {
    const blobUrl = URL.createObjectURL(blob);
    const printFrame = document.createElement('iframe');
    printFrame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
    printFrame.src = blobUrl;
    document.body.appendChild(printFrame);
    printFrame.onload = () => {
        try {
            printFrame.contentWindow.focus();
            printFrame.contentWindow.print();
        } catch (e) {
            console.warn('print iframe error:', e);
        } finally {
            if (alTerminar) alTerminar();
            // El blobUrl + iframe se limpian un rato despues para no cancelar el
            // dialogo de impresion abierto.
            setTimeout(() => {
                URL.revokeObjectURL(blobUrl);
                if (printFrame.parentNode) printFrame.parentNode.removeChild(printFrame);
            }, 60000);
        }
    };
};

// Optimized Direct PDF Download with visual feedback
// soloEste: baja ESE archivo aunque el documento tenga correcciones (el botón de cada panel de
// la vista partida, window.pdfComparaDescargar); sin él, el expediente unido.
window.downloadPdfDirect = function (url, documentLabel, soloEste) {
    if (!url) {
        alert('No hay URL para descargar');
        return;
    }

    const downloadBtn = document.getElementById('pdfDownloadBtn');
    const pintarBoton = function (cargando) {
        if (!downloadBtn) return;
        downloadBtn.disabled = cargando;
        downloadBtn.innerHTML = cargando
            ? '<span class="material-icons" style="font-size: 16px; animation: spin 1s linear infinite;">sync</span><span class="btn-label">Descargando...</span>'
            : '<span class="material-icons" style="font-size: 16px;">download</span><span class="btn-label">Descargar</span>';
    };

    const limpio = documentLabel
        ? documentLabel.toLowerCase().replace(/\s+/g, '_').replace(/[^a-z0-9_]/g, '')
        : '';
    let filename = limpio ? limpio + '.pdf' : 'documento.pdf';

    // Descarga con un <a download> apuntando a una URL (blob o directa).
    // Baja el PDF (un Blob, o la URL directa si no se pudo traer) y devuelve el botón a
    // «Descargar» (dom_helpers.js · descargarBlob / descargarEnlace).
    const bajar = function (blobOUrl) {
        if (typeof blobOUrl === 'string') window.descargarEnlace(blobOUrl, filename);
        else window.descargarBlob(blobOUrl, filename);
        setTimeout(function () { pintarBoton(false); }, 800);
    };

    pintarBoton(true);

    (soloEste ? Promise.resolve(null) : _pdfPrepararUnion()).then(function (unido) {
        if (unido) {
            // El expediente entero: se marca en el nombre para no confundirlo con el
            // archivo suelto que pueda tener ya guardado.
            if (limpio) filename = limpio + '_completo.pdf';
            bajar(unido);
            return;
        }

        // Un solo documento. Estrategia robusta: traemos el PDF con fetch y lo
        // descargamos como BLOB. Asi SIEMPRE se DESCARGA (guarda el archivo) y NO se
        // ABRE en el visor, aunque el navegador ignore el atributo `download` (lo
        // ignora cuando la URL no es del mismo origen — p.ej. si redirige a Drive).
        // Si el fetch falla (CORS, red), caemos al enlace directo.
        // NO usa window.apiFetch a proposito: la URL puede redirigir a Drive
        // (cross-origin) y las cabeceras que apiFetch agrega (X-Requested-With)
        // convierten esto en una peticion con preflight CORS que el otro dominio
        // rechaza. Aqui va fetch pelado.
        fetch(url, { credentials: 'include', cache: 'force-cache' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.blob(); })
            .then(function (blob) { bajar(blob); })
            .catch(function () { bajar(url); });
    });
};

// Imprime SIN descargar. Con correcciones va el expediente unido; con un solo
// documento, la escalera de siempre:
//   1) iframe.contentWindow.print() directo — el visor ya lo tiene pintado.
//   2) fetch -> Blob -> iframe oculto -> print().
//   3) Fallback: abrir en pestana nueva. El usuario imprime con Ctrl+P.
window.printPdfFromPreview = function () {
    const printBtn = document.getElementById('pdfPrintBtn');
    const dlBtn = document.getElementById('pdfDownloadBtn');
    const url = dlBtn ? dlBtn.dataset.url : '';
    if (!url) {
        alert('No hay documento para imprimir.');
        return;
    }

    const setBtnLoading = (loading) => {
        if (!printBtn) return;
        printBtn.disabled = loading;
        printBtn.innerHTML = loading
            ? '<span class="material-icons" style="font-size: 16px; animation: spin 1s linear infinite;">sync</span><span class="btn-label">Preparando...</span>'
            : '<i class="material-icons" style="font-size: 16px;">print</i><span class="btn-label">Imprimir</span>';
    };

    setBtnLoading(true);

    _pdfPrepararUnion().then(function (unido) {
        if (unido) {
            _pdfImprimirBlob(unido, () => setBtnLoading(false));
            return;
        }

        // 1) El iframe abierto ya tiene el documento pintado: es lo mas rapido.
        try {
            const visibleFrame = document.getElementById('pdfPreviewFrame');
            if (visibleFrame && visibleFrame.contentWindow && visibleFrame.style.display !== 'none') {
                visibleFrame.contentWindow.focus();
                visibleFrame.contentWindow.print();
                setBtnLoading(false);
                return;
            }
        } catch (_) { /* cross-origin: cae al fetch */ }

        // 2) Fetch (usa cache HTTP si existe) -> Blob -> iframe oculto.
        // NO usa window.apiFetch, por el mismo motivo que la descarga.
        fetch(url, { credentials: 'include', cache: 'force-cache' })
            .then((r) => {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.blob();
            })
            .then((blob) => _pdfImprimirBlob(blob, () => setBtnLoading(false)))
            .catch((err) => {
                console.warn('No se pudo imprimir via fetch:', err);
                setBtnLoading(false);
                // 3) Fallback: nueva pestana — el usuario imprime con Ctrl+P
                const w = window.open(url, '_blank');
                if (!w) {
                    alert('No se pudo imprimir el PDF. El navegador bloqueo el popup. Permite popups e intenta de nuevo, o usa el boton Descargar.');
                }
            });
    });
};

/**
 * ¿Este documento se va a enseñar PARTIDO (original a la izquierda, correccion a la
 * derecha)? UN solo sitio lo decide, y lo consultan los dos que lo necesitan:
 *
 *   · la APERTURA, para pedirle al visor los parametros buenos DE ENTRADA. Antes abria
 *     siempre con los de lectura y la comparacion se los cambiaba un microtask despues:
 *     esa segunda asignacion caia encima de una carga a medias y le cortaba la descarga
 *     al PDF, que es lo que dejaba el panel izquierdo en negro.
 *   · el PINTADO, que es quien enciende la vista partida.
 *
 * Mira la lista que hay EN MEMORIA. Si todavia no se ha pedido al servidor, la apertura
 * abre en modo lectura y la comparacion tendra que renavegar — para eso esta el
 * reinicio limpio de _pdfComparaEncender.
 */
const _pdfAbrePartido = function (url, docType, equipoId, module) {
    // OJO: aqui NO se mira window._pdfComparando. Esta funcion responde "¿este documento
    // merece la vista partida?", no "¿hay que encenderla ahora?". Al reabrir el visor, la
    // comparacion de la sesion anterior sigue marcada como encendida cuando se elige el
    // src (se apaga unas lineas mas abajo, en el bloque de anexos), y mirarla aqui hacia
    // que la apertura pidiera los parametros de lectura para un documento que iba a
    // acabar partido. Quien no debe re-encender lo que ya esta encendido es el pintado,
    // y ese lo comprueba por su cuenta.
    if (typeof window._pdfAdmiteAnexos !== 'function') return false;
    if (!window._pdfAdmiteAnexos(module || 'equipo', equipoId, docType)) return false;
    if (window.innerWidth < PDF_COMPARA_ANCHO_MIN) return false;

    const lista = (((window._anexosPorEquipo || {})[equipoId]) || {})[docType] || [];
    if (!lista.length) return false;

    // Solo si lo que se abre es el ORIGINAL: entrando por una correccion no se le
    // reordena la pantalla a nadie.
    const previo = window._pdfAnexoCtx;
    const mismo  = previo && String(previo.equipoId) === String(equipoId) && previo.tipo === docType;
    return url === (mismo ? previo.principal : url);
};

/**
 * Enseña el cargador de un panel HASTA que su iframe termine de traer el documento.
 *
 * Un solo sitio para los dos lados. Antes solo avisaba el panel izquierdo, y solo desde
 * openPdfPreview: al encender la vista partida o al volver de anexar, el documento podia
 * tardar uno o dos segundos y el panel se quedaba negro sin decir nada.
 *
 * El respaldo por tiempo no sobra: si el load no llegara —pasa cuando el visor nativo no
 * se reinicia— el spinner se quedaria dando vueltas para siempre, que es peor que la
 * espera que viene a explicar.
 */
const _pdfCargadorHasta = function (idCargador, frame) {
    const cargador = document.getElementById(idCargador);
    if (!cargador || !frame) return;

    clearTimeout(_pdfCargadorTopes[idCargador]);
    cargador.style.opacity = '1';
    cargador.style.display = 'flex';

    let cerrado = false;
    const cerrar = function () {
        if (cerrado) return;
        cerrado = true;
        cargador.style.display = 'none';
    };
    frame.addEventListener('load', function alCargar() {
        frame.removeEventListener('load', alCargar);
        cerrar();
    });
    _pdfCargadorTopes[idCargador] = setTimeout(cerrar, PDF_RENDICION_MS);
};

/**
 * Cambia el documento del visor izquierdo ESTRENANDO el <iframe>.
 *
 * Cambiarle el src al de siempre no basta. El visor nativo de PDF no se reinicia de
 * forma fiable cuando el destino es el documento que ya tenia, cuando solo cambia el
 * fragmento (#zoom=100 → #view=Fit) o cuando se le encadena un about:blank: el evento
 * load llega igual, pero el panel se queda EN NEGRO. Es lo que pasaba al anexar y al
 * borrar una correccion — cerrar y volver a abrir el visor lo arreglaba justo porque
 * eso si creaba un elemento nuevo.
 *
 * Un nodo nuevo estrena plugin: una sola navegacion y pinta seguro.
 *
 * Se clona sin hijos para conservar id, clases y estilos —la opacidad y el filtro del
 * revelado viven en el atributo style—, y el onload lo vuelve a poner la proxima
 * apertura, que resuelve el iframe por id y no guarda referencias.
 *
 * Devuelve el elemento nuevo.
 */
const _pdfRenovarVisorIzq = function (destino) {
    const viejo = document.getElementById('pdfPreviewFrame');
    if (!viejo || !viejo.parentNode) return null;

    const nuevo = viejo.cloneNode(false);
    nuevo.removeAttribute('src');
    nuevo.removeAttribute('data-cargado');   // el nuevo aún no ha cargado (ver mismoPdf en openPdfPreview)
    viejo.parentNode.replaceChild(nuevo, viejo);

    if (destino) {
        // Visible y sin desenfoque DESDE YA. El clon hereda el atributo style del que
        // habia, y si aquel estaba a medio revelar —opacidad 0 o el blur de carga— el
        // nodo nuevo lo arrastraria para siempre: quien lo quitaba era el onload de
        // openPdfPreview, y por aqui no se pasa por ahi. El documento tarda lo que
        // tarde, pero cuando llegue se vera.
        nuevo.style.opacity = '1';
        nuevo.style.filter = PDF_SIN_BLUR;
        // Lo que dejara pendiente la apertura anterior cae sobre ESTE documento si no se
        // cancela: su aviso "el documento es grande" le cambiaba el texto a este cargador,
        // su enfoque diferido se lo apagaba antes de tiempo y su vista previa se quedaba
        // tapando el documento nuevo.
        _pdfCancelarCargaIzq();
        // Y avisa mientras llega: por aqui se pasa al encender la comparacion y al
        // volver de anexar, donde el documento puede tardar lo suyo.
        _pdfCargadorHasta('pdfViewerLoader', nuevo);
        nuevo.src = destino;
    }
    // Sin destino lo llama openPdfPreview, que le pone el suyo y monta su propio
    // revelado (opacidad 0 + desenfoque) sobre el nodo que devolvemos.
    return nuevo;
};

/**
 * Tapa el visor mientras se hace algo con el documento que tiene delante.
 *
 * Reusa la capa de la subida —mismo sitio, mismo aspecto y DENTRO del visor— en vez del
 * preloader global, que es una capa BLANCA a pantalla completa: sobre el visor en negro
 * se veia como un parpadeo raro, y encima tapaba el modal entero durante todo el viaje a
 * Drive, que en un borrado tarda lo suyo.
 *
 * Con `null` se quita y se devuelven a su sitio el porcentaje y la barra, que solo usa
 * la subida: un borrado no tiene progreso que enseñar.
 */
const _pdfTaparVisor = function (mensaje) {
    const capa = document.getElementById('pdfUploadProgressOverlay');
    if (!capa) return;
    const texto = document.getElementById('pdfUploadStatusText');
    const pct   = document.getElementById('pdfUploadPercentage');
    const barra = document.getElementById('pdfUploadProgressBar');
    const riel  = barra ? barra.parentNode : null;

    if (mensaje === null) {
        capa.style.display = 'none';
        if (pct) pct.style.display = '';
        if (riel) riel.style.display = '';
        return;
    }
    if (texto) texto.innerText = mensaje;
    if (pct) pct.style.display = 'none';
    if (riel) riel.style.display = 'none';
    // La opacidad se fuerza porque la capa es COMPARTIDA con la subida, y al terminar
    // esta se apaga con un fundido: dentro de esos 300 ms se queda en opacity:0 antes
    // de pasar a display:none. Un borrado lanzado justo ahi encendia una capa invisible
    // y el usuario se quedaba sin ver que estaba pasando.
    capa.style.opacity = '1';
    capa.style.display = 'flex';
};

// Temporizador de respaldo del visor (uno SOLO para toda la pantalla, no uno por
// apertura): ver por qué en el setTimeout de más abajo.
let _pdfLoaderTimeout = null;

// El PDF que el visor enseña ANTES de subirlo (ver pedirVencimientoEnVisor) vive en la
// memoria del navegador y hay que soltarlo. Se declara aquí, con el resto del estado del
// visor, porque closePdfPreview —más arriba en el archivo que su bloque— también lo suelta.
let _pdfBlobLocal = null;
function _pdfSoltarBlobLocal(salvo) {
    if (_pdfBlobLocal && _pdfBlobLocal !== salvo) {
        try { URL.revokeObjectURL(_pdfBlobLocal); } catch (_) { /* ya revocado */ }
        _pdfBlobLocal = null;
    }
}

/* Parametros del visor nativo en modo LECTURA (un solo documento a pantalla
   completa). Estaban escritos a mano en cada sitio que carga el iframe; con la vista
   comparada pasaron a ser dos juegos distintos y repetirlos era pedir que uno se
   quedara atras. El de comparar es PDF_PARAMS_COMPARA, mas abajo. */
const PDF_PARAMS_LECTURA = '#toolbar=0&navpanes=0&scrollbar=0&zoom=100';
// Lectura en un hueco angosto (el visor marcado data-pdf-ajuste="ancho", p. ej. con una lista a
// un lado y los datos al otro): la hoja ajustada al ancho, entera y centrada; al 100 % no cabe y
// sale recortada, pegada a la izquierda.
const PDF_PARAMS_LECTURA_ANCHO = '#toolbar=0&navpanes=0&scrollbar=0&view=FitH';
// Los de lectura que le tocan al iframe donde va a ir el PDF (todos los sitios que lo abren o lo
// recargan para leer pasan por aqui, para que ninguno vuelva al 100 % en un hueco angosto).
function _pdfParamsLectura(iframe) {
    return iframe && iframe.closest('[data-pdf-ajuste="ancho"]') ? PDF_PARAMS_LECTURA_ANCHO : PDF_PARAMS_LECTURA;
}

/* "Esto es un TELEFONO". Distinto de PDF_COMPARA_ANCHO_MIN (mas abajo), que responde
   otra pregunta: "¿caben dos hojas una al lado de la otra?". Entre los dos numeros
   —una ventana de escritorio estrecha— no cabe la vista partida pero SI se sigue
   tratando como escritorio: el panel de datos se abre y las pestañas de correcciones
   se quedan, porque sin vista partida son la unica forma de llegar a una correccion.
   Estaba escrito a mano en el panel de datos; aqui vive una sola vez para que las dos
   pantallas que preguntan "¿es telefono?" no puedan contestar cosas distintas. */
const PDF_ANCHO_TELEFONO = 768;

// Radio del desenfoque con el que se revela el PDF mientras llega. En UN solo
// sitio: lo ponen la apertura y la asignacion del src, y si los dos valores se
// separaran el documento daria un salto de nitidez al empezar a cargar.
const PDF_BLUR_CARGA = 'blur(14px)';
// Enfocado. Tiene que ser blur(0px) y NO cadena vacia ni 'none': de un blur a
// `none` no hay interpolacion posible, asi que el filtro se quitaria de golpe y se
// perderia justo la transicion que da la sensacion de "termino de llegar".
const PDF_SIN_BLUR = 'blur(0px)';

/* EL DESENFOQUE SOLO APARECE SI LA CARGA SE HACE ESPERAR.
   Igual que el visor de Google Drive: si el documento sale de una, se ve nitido y ya —
   no hay nada que disimular y meter un efecto solo retrasaria poder leerlo. El revelado
   progresivo es para la espera: cuando el archivo tarda, verlo formarse hace la espera
   mas llevadera que un hueco gris.

   Este es el umbral. Si el onload llega antes, la apertura se considera instantanea
   (documento en cache, o red rapida) y se enfoca SIN transicion: no llega a verse
   borroso. Por encima, hubo descarga de verdad y entra el revelado.

   350 ms y no otro numero: el desenfoque tarda 0.3s en entrar del todo (la transicion
   del <iframe>), asi que por debajo de eso el blur ni siquiera llego a su maximo y
   quitarlo de golpe no se nota. */
const PDF_CARGA_LENTA_MS = 350;

/* Margen que se le da al visor nativo, TRAS el onload, para pintar la primera pagina.
   Solo se aplica en la rama lenta. No hay evento que avise de que PDFium pinto: el
   onload solo dice que el archivo termino de descargar, y hasta entonces el iframe esta
   vacio. Sin este margen el enfoque arranca sobre un hueco vacio y cuando aparece el
   documento ya esta nitido — el efecto no se veia.

   Se paga solo cuando la carga ya fue lenta, o sea cuando el usuario esta esperando de
   todos modos; en la rama rapida no cuesta nada. */
const PDF_PINTADO_MS = 200;

/* Handle del enfoque diferido. Vive FUERA de openPdfPreview y cada apertura cancela el
   anterior, por el mismo motivo que _pdfLoaderTimeout: si el usuario cierra el visor
   —o abre otro documento— antes de que salte, ese temporizador caeria encima de la
   apertura SIGUIENTE y le quitaria el desenfoque cuando acababa de ponerselo. */
let _pdfEnfoqueTimeout = null;

/* Tope de cada cargador de panel (_pdfCargadorHasta), por id. Hay que poder cancelarlo: uno
   que quedara armado le apagaba el cargador a la apertura siguiente con su documento sin llegar. */
const _pdfCargadorTopes = {};

/* Los dos tiempos del respaldo del visor (ver openPdfPreview).

   AVISO: a partir de aquí el documento se considera "grande" y el cargador lo dice, pero
   NO se apaga: se sigue esperando. Son los mismos 5 s que antes destapaban el visor a
   medio cargar; ahora solo cambian el texto.

   RENDICIÓN: tope duro. Solo entonces se da por perdido el onload y se destapa. Es
   holgado a propósito, y lo marca el peso real de los documentos (medido en Drive el
   10-09-2026 sobre los 2.052 PDF del sistema): mediana 394 KB, pero 548 pasan de 600 KB,
   360 de 2 MB y el mayor son 11,4 MB. Ese, por una red de obra de 1 Mbps, son ~90 s, y
   destapar antes de que llegue es exactamente el fallo que se está corrigiendo. Pasado
   esto, seguir esperando ya no es una espera: es un cuelgue. Con la vista previa (ver
   _pdfPreviaMostrar) la espera larga ya no es a ciegas: la primera página está a la vista. */
const PDF_AVISO_LENTO_MS = 5000;
const PDF_RENDICION_MS   = 90000;

/** Handle del aviso "el documento es grande". Se cancela igual que los otros dos. */
let _pdfAvisoTimeout = null;

/** Handle del fin del fundido del cargador: no debe apagar el de una apertura nueva. */
let _pdfApagadoTimeout = null;

/** Momento (performance.now) en que se le puso el src al iframe: mide si tardo o no. */
let _pdfCargaDesde = 0;

/** Texto del cargador al empezar una carga. El aviso de "grande" lo cambia a los 5 s. */
const PDF_TEXTO_CARGANDO = 'Cargando documento...';

/* ── VISTA PREVIA, COMO EN GOOGLE DRIVE ─────────────────────────────────────────────
   El PDF llega entero o no llega: el visor nativo no pinta nada hasta tener el archivo,
   y de los 2.052 PDF del sistema 548 pasan de 600 KB y el mayor son 11,4 MB (los ROTC
   escaneados rondan los 3 MB). En el telefono en obra eso son muchos segundos mirando un
   spinner.

   Drive ya tiene hecha la imagen de la PRIMERA PAGINA de cada PDF, y el servidor la
   entrega por /storage/google/{id}?sz=... (GoogleDriveService::miniatura). Asi
   que mientras el PDF viaja se enseña eso, en dos pasos, igual que Drive:
     · BAJA (200 px, ~7-10 KB): llega casi al instante y se ve BORROSA — ya se reconoce
       que documento es.
     · ALTA (1024 px, ~120-240 KB): la misma pagina ya legible; entra enfocandose.
   Medido con el PDF de 11,4 MB: 7 KB y 124 KB. Cuando el PDF de verdad termina, la
   imagen se funde y queda el documento real, con su zoom, su texto y sus paginas.

   Es solo para documentos de Drive. Los PDF que el sistema genera al vuelo (nota de
   entrega, reporte de falla, acta de traslado) no tienen miniatura y salen como siempre.
   Si Drive no tiene la miniatura (recien subido) la imagen falla en silencio y el visor
   se comporta exactamente como antes. */
const PDF_PREVIA_BAJA = 'w200';
const PDF_PREVIA_ALTA = 'w1024';

/* La nitida NO se pide de entrada. 3 de cada 4 PDF del sistema pesan menos de 600 KB y
   con buena señal llegan antes de lo que tarda la imagen: pedirla siempre era sumarle al
   telefono hasta 230 KB mas por documento —casi otro PDF chico— compitiendo por la misma
   señal con el que si hace falta. Solo se pide si pasado este tiempo el PDF aun no llego;
   la borrosa (~10 KB) si sale siempre, porque es la que tapa la espera desde el primer
   instante. */
const PDF_PREVIA_ALTA_TRAS_MS = 600;

/* Cuanto se espera, tras el onload del PDF, para empezar a retirar la vista previa. El
   onload dice que el archivo llego, no que el visor lo haya pintado, y dibujar la primera
   pagina de un escaneo pesado le lleva a PDFium bastante mas que los 200 ms de
   PDF_PINTADO_MS (que alcanzan cuando no hay imagen delante: ahi solo se enfoca). Con la
   imagen retirandose antes de tiempo se veia borrosa -> fondo gris -> PDF nitido. */
const PDF_PREVIA_ESPERA_MS = 1200;
/* Tope de esa espera cuando es ADAPTATIVA (ver openPdfPreview). El onload no dice cuándo
   PDFium terminó de PINTAR, y un escaneo pesado tarda bastante más en dibujarse que en
   descargarse: con la espera fija de 1200 ms, si el PDF pesa, la previa se retiraba antes
   de que la página estuviera pintada y asomaba el gris del visor (borrosa -> gris ->
   nítido). Se estira la espera en proporción a lo que costó DESCARGAR (buen indicador del
   peso) hasta este tope, para que la previa —que ya parece el documento— se quede puesta
   hasta que el PDF esté listo debajo, en vez de mostrar el hueco. */
const PDF_PREVIA_ESPERA_MAX_MS = 4000;
/* Duracion del fundido de la imagen al PDF. La MISMA que la transicion de opacidad de
   .pdf-previa en estilos_globales.css: si se tocan, van juntas. Larga a proposito, para que
   si el PDF tarda un poco mas en pintar se vea un cruce y no un salto. */
const PDF_PREVIA_FUNDIDO_MS = 600;

/* Numero de apertura. Cada apertura, cierre o cambio de documento lo incrementa, y una
   imagen que llega tarde solo se pinta si sigue siendo el suyo: sin esto, la miniatura
   de un documento cerrado podia aparecer encima del siguiente. */
let _pdfPreviaTurno = 0;
/** Handle del fundido de salida: una apertura nueva lo cancela para que no la oculte. */
let _pdfPreviaFundido = null;
/** Handle de la peticion diferida de la nitida (PDF_PREVIA_ALTA_TRAS_MS). */
let _pdfPreviaAltaTimeout = null;
/** Imagenes aun descargandose: al quitar la previa se cortan para no gastar datos. */
let _pdfPreviaEnCamino = [];

/** "/storage/google/{id}" del documento, o null si no es un documento de Drive. */
const _pdfPreviaBase = function (url) {
    const m = /^(?:https?:\/\/[^/]+)?\/storage\/google\/([A-Za-z0-9_-]+)/.exec(url || '');
    return m ? '/storage/google/' + m[1] : null;
};

const _pdfPreviaMostrar = function (url) {
    _pdfPreviaQuitar(false);
    const base = _pdfPreviaBase(url);
    const capa = document.getElementById('pdfPreviaIzq');
    const img = document.getElementById('pdfPreviaImg');
    if (!base || !capa || !img) return;
    const turno = _pdfPreviaTurno;

    const pedir = function (tamano, nitida) {
        const pre = new Image();
        _pdfPreviaEnCamino.push(pre);
        pre.onload = function () {
            _pdfPreviaEnCamino = _pdfPreviaEnCamino.filter((x) => x !== pre);
            if (turno !== _pdfPreviaTurno) return;              // ya es otro documento
            // La borrosa no pisa a la nitida si por lo que sea llego despues.
            if (!nitida && capa.classList.contains('pdf-previa--nitida')) return;
            img.src = pre.src;
            if (nitida) capa.classList.add('pdf-previa--nitida');
            capa.hidden = false;
            // El cargador es texto blanco centrado: sobre una hoja blanca no se leeria.
            // Con la hoja a la vista pasa a ser una pastilla abajo.
            const cargador = document.getElementById('pdfViewerLoader');
            if (cargador) cargador.classList.add('pdf-cargador--sobre-previa');
        };
        // Si falla (sin miniatura, sin red) no se hace nada: queda el visor de siempre.
        pre.src = base + '?sz=' + tamano;
    };
    pedir(PDF_PREVIA_BAJA, false);
    _pdfPreviaAltaTimeout = setTimeout(() => pedir(PDF_PREVIA_ALTA, true), PDF_PREVIA_ALTA_TRAS_MS);
};

/**
 * Quita la vista previa. Con fundido cuando el PDF de verdad ya esta pintado debajo
 * (el paso de imagen a documento no se nota); sin el cuando se cierra o cambia de
 * documento.
 */
const _pdfPreviaQuitar = function (conFundido) {
    _pdfPreviaTurno++;                // las imagenes que sigan en camino ya no se pintan
    clearTimeout(_pdfPreviaFundido);
    clearTimeout(_pdfPreviaAltaTimeout);
    // Y las que sigan bajando se cortan: vaciar el src cancela la descarga. Llego el PDF
    // (o se cerro el visor): esa imagen ya no va a enseñarse y seria gastar datos.
    _pdfPreviaEnCamino.forEach((pre) => { pre.onload = null; pre.src = ''; });
    _pdfPreviaEnCamino = [];
    const capa = document.getElementById('pdfPreviaIzq');
    const img = document.getElementById('pdfPreviaImg');
    const cargador = document.getElementById('pdfViewerLoader');
    const recoger = function () {
        if (capa) {
            capa.hidden = true;
            capa.classList.remove('pdf-previa--nitida', 'pdf-previa--saliendo');
        }
        if (img) img.removeAttribute('src');
        // La pastilla se quita al FINAL: quitarla antes devolvia el cargador al centro
        // en mitad de su propio fundido de salida.
        if (cargador) cargador.classList.remove('pdf-cargador--sobre-previa');
    };
    if (!conFundido || !capa || capa.hidden) { recoger(); return; }
    capa.classList.add('pdf-previa--saliendo');
    _pdfPreviaFundido = setTimeout(recoger, PDF_PREVIA_FUNDIDO_MS);
};

/** ¿Hay una vista previa a la vista (y no saliendo)? */
const _pdfPreviaVisible = function () {
    const capa = document.getElementById('pdfPreviaIzq');
    return !!capa && !capa.hidden && !capa.classList.contains('pdf-previa--saliendo');
};

/**
 * Cancela TODO lo que tenga pendiente la carga del panel izquierdo: el respaldo, el
 * aviso de "grande", el enfoque diferido y la vista previa. Un solo sitio: estaba
 * repetido en la apertura, el error y el cierre, y el cambio de documento de la vista
 * partida no lo tenia — de ahi que heredara el aviso de la carga anterior.
 */
const _pdfCancelarCargaIzq = function () {
    clearTimeout(_pdfLoaderTimeout);
    clearTimeout(_pdfAvisoTimeout);
    clearTimeout(_pdfEnfoqueTimeout);
    clearTimeout(_pdfApagadoTimeout);
    clearTimeout(_pdfCargadorTopes.pdfViewerLoader);
    const texto = document.getElementById('pdfViewerLoaderTexto');
    if (texto) texto.textContent = PDF_TEXTO_CARGANDO;
    _pdfPreviaQuitar(false);
};

// Bloqueo del scroll del FONDO mientras hay una capa a pantalla (detalle de equipo/
// auxiliar, visor de PDF, el panel de alertas del menú, el Dashboard de Consumo o el
// «Modificar» de una nota del almacén). Se bloquea en html Y en body porque el scroll del
// viewport lo lleva <html> (documentElement): poner overflow:hidden solo en body no lo
// frenaba y el módulo se seguía desplazando bajo el visor.
// restaurar() solo libera cuando NINGUNA capa sigue abierta — así cerrar el PDF con el
// detalle (o las alertas) aún abiertos detrás no desbloquea el fondo antes de tiempo.
// Cada capa se identifica por su id y la clase que la marca abierta (unas usan 'active';
// el panel de alertas, el Dashboard de Consumo y los de la nota del almacén, 'open').
window._CAPAS_SCROLL = [
    { id: 'detailsModal', cls: 'active' },
    { id: 'auxDetailsModal', cls: 'active' },
    { id: 'pdfPreviewModal', cls: 'active' },
    { id: 'expiredDocsContainer', cls: 'open' },
    { id: 'consumoDashModal', cls: 'open' },
    { id: 'ajNotaModal', cls: 'open' },
    { id: 'vfModal', cls: 'open' },   // «Vincular a una ficha» (Equipos)
];
window.bloquearScrollFondo = function () {
    document.documentElement.style.overflow = 'hidden';
    document.body.style.overflow = 'hidden';
};
window.restaurarScrollFondo = function () {
    const algunaAbierta = window._CAPAS_SCROLL.some(function (c) {
        const el = document.getElementById(c.id);
        return el && el.classList.contains(c.cls);
    });
    if (!algunaAbierta) {
        document.documentElement.style.overflow = '';
        document.body.style.overflow = '';
    }
};

/**
 * El documento DIBUJADO, para teléfono y tablet: ahí el navegador no pinta un PDF dentro de un
 * <iframe> —se ve un instante y lo cambia por un botón "Abrir"—, así que se baja y se pinta en
 * <canvas> con PDF.js, igual que la previa de la Nota de Entrega (window.pintarPdfEnCanvas).
 * Si algo falla, se deja el <iframe> con su botón: peor es no tener nada.
 */
// Turno del último pedido de dibujo en el teléfono: uno anterior que acabe tarde no toca nada.
let _pdfTurnoLienzo = 0;

function _pdfDibujarEnTelefono(url, loader) {
    const capa = document.getElementById('pdfZoomScrollIzq');
    const iframe = document.getElementById('pdfPreviewFrame');
    if (!capa || typeof window.pintarPdfEnCanvas !== 'function') return;

    let lienzo = document.getElementById('pdfLienzoMovil');
    if (!lienzo) {
        lienzo = document.createElement('div');
        lienzo.id = 'pdfLienzoMovil';
        lienzo.style.cssText = 'position:absolute;inset:0;overflow:auto;box-sizing:border-box;background:#282828;';
        capa.appendChild(lienzo);
    }
    lienzo.style.display = 'block';
    if (iframe) iframe.style.display = 'none';
    // data-url = el PDF que quedó dibujado entero (openPdfPreview no lo redibuja si se vuelve a
    // pedir, ver mismoPdf). Se pone al TERMINAR y solo si este sigue siendo el último pedido.
    // Cada pedido dibuja en SU hoja: si uno anterior sigue dibujando, lo hace en la suya, que
    // ya no está en el lienzo, y no se mezclan páginas de dos documentos.
    delete lienzo.dataset.url;
    const turno = String(++_pdfTurnoLienzo);
    lienzo.dataset.pidiendo = turno;
    const esteTurno = () => lienzo.dataset.pidiendo === turno;
    lienzo.innerHTML = '';
    const hoja = document.createElement('div');
    hoja.style.cssText = 'padding:10px;box-sizing:border-box;';
    lienzo.appendChild(hoja);

    // Sin conexión ni se intenta: los PDF se leen de Drive, no están en el teléfono. Salvo
    // el que se está enseñando antes de subirlo (blob:), que sí está aquí mismo.
    if (!navigator.onLine && url.indexOf('blob:') !== 0) {
        lienzo.innerHTML = '<div style="color:#cbd5e0;text-align:center;padding:40px 20px;font-size:13px;line-height:1.5;">'
            + 'Sin conexión no se puede abrir el documento.<br>Los PDF se leen de Google Drive, no están guardados en el teléfono.</div>';
        _pdfCancelarCargaIzq();
        if (loader) loader.style.display = 'none';
        return;
    }

    // Mismo origen: el proxy de Drive necesita la sesión.
    fetch(url, { credentials: 'same-origin' })
        .then((r) => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.blob(); })
        .then((blob) => (esteTurno() ? window.pintarPdfEnCanvas(hoja, blob) : null))
        .then(() => {
            // pintarPdfEnCanvas no rechaza: si falló deja un aviso y ningún canvas.
            if (esteTurno() && hoja.querySelector('canvas')) lienzo.dataset.url = url;
        })
        .catch(() => {
            if (!esteTurno()) return;
            // Falló la descarga con conexión: se vuelve al visor del navegador (enseñará
            // su botón, pero es algo). Los fallos al DIBUJAR los avisa pintarPdfEnCanvas.
            lienzo.style.display = 'none';
            if (iframe) { iframe.style.display = 'block'; iframe.src = url + _pdfParamsLectura(iframe); }
        })
        .finally(() => {
            if (!esteTurno()) return;
            _pdfCancelarCargaIzq();
            if (loader) loader.style.display = 'none';
        });
}

/** Quita el documento dibujado (al cerrar el visor o antes de abrir otro): libera memoria. */
function _pdfLimpiarLienzoMovil() {
    const lienzo = document.getElementById('pdfLienzoMovil');
    if (!lienzo) return;
    lienzo.innerHTML = '';
    lienzo.style.display = 'none';
    delete lienzo.dataset.url;
    delete lienzo.dataset.pidiendo;
    const iframe = document.getElementById('pdfPreviewFrame');
    if (iframe) iframe.style.display = 'block';
}

window.openPdfPreview = function (url, docType, label, equipoId, uploadUrl, skipMetadata, module) {
    const modal = document.getElementById('pdfPreviewModal');
    let iframe = document.getElementById('pdfPreviewFrame');
    const title = document.getElementById('pdfPreviewTitle');
    const downloadBtn = document.getElementById('pdfDownloadBtn');
    const updateInput = document.getElementById('pdfUpdateInput');
    const loader = document.getElementById('pdfViewerLoader');

    // NADA de preloader global aquí. El #preloader es una capa BLANCA OPACA a
    // z-index 1000000: mientras cargaba el PDF tapaba el modal entero, así que
    // el usuario veía una pantalla en blanco con un spinner y el visor solo
    // "aparecía" al terminar la descarga (+ el buffer de render). De ahí el
    // "el PDF sale rápido, lo que tarda es en mostrarse". Encima duplicaba la
    // espera: este modal ya trae su propio #pdfViewerLoader ("Cargando
    // documento...") justo encima del iframe, que es el que corresponde.
    //
    // El modal se abre sin fundido a propósito: pasar de display:none a flex y
    // de opacity 0 a 1 en el mismo paso no dispara la transición del CSS, y así
    // aparece en el mismo frame del clic. No "arreglar" con requestAnimationFrame
    // sin arreglar antes closePdfPreview, que solo quita .active y no limpiaría
    // un display en línea.
    // ¿El visor YA estaba abierto? (al cambiar de documento/anexo se re-llama openPdfPreview).
    // Solo se guarda el estado de scroll del fondo la PRIMERA vez, para no pisar el original.
    const _pdfYaAbierto = modal && modal.classList.contains('active');
    if (modal) modal.classList.add('active');
    // Si lo que había delante era un PDF todavía sin subir (pedirVencimientoEnVisor), aquí
    // ya deja de verse: se suelta de memoria, salvo que sea justo el que se va a abrir.
    _pdfSoltarBlobLocal(url);

    // El visor ocupa toda la pantalla: mientras está abierto, el ÚNICO scroll vertical debe
    // ser el del PDF, no el del módulo de atrás. Se guarda el estado PREVIO del fondo y se
    // bloquea; closePdfPreview lo devuelve TAL CUAL estaba. Así, tanto si el visor se abrió
    // desde una página (fondo libre) como desde un modal que ya bloqueaba (detalles, alertas,
    // devoluciones, fallas...), al cerrar el fondo vuelve exactamente a como estaba: nunca se
    // desbloquea de más (con un modal aún abierto detrás) ni queda trabado.
    if (!_pdfYaAbierto) {
        window._pdfOverflowPrev = {
            html: document.documentElement.style.overflow,
            body: document.body.style.overflow,
        };
    }
    window.bloquearScrollFondo();

    // ¿Es el MISMO PDF que ya está a la vista, con los mismos parámetros? Pasa al cambiar de
    // equipo en la lista de un documento de varios (el BL es uno solo para todo el embarque):
    // solo cambian el título y los datos del panel. Recargarlo hacía titilar la hoja, así que
    // se deja como está (sin cargador, sin iframe nuevo y sin volver a pedirlo). Sin la
    // comparación puesta (esa pinta los dos lados por su cuenta) y solo si es OTRO equipo:
    // volver a pedir el del mismo equipo es reintentar (o pasar a una corrección), y ahí se
    // recarga siempre. Además el que está tiene que haber cargado BIEN —uno trabado o fallido
    // se vuelve a pedir—: en escritorio lo marca data-cargado (hideLoaderWhenReady) y en el
    // TELÉFONO, donde va dibujado en un lienzo, data-url (_pdfDibujarEnTelefono). En escritorio,
    // si el panel de datos va a abrirse o cerrarse ahora, el hueco del PDF cambia: esa vez se
    // recarga para que la hoja encaje (pasa con el primer equipo que se toca de la lista).
    // Replica la regla del final de esta función (panelAbierto).
    const lienzoMovil = document.getElementById('pdfLienzoMovil');
    const panelDatos = document.getElementById('pdfMetadataPanel');
    const panelYaAbierto = !!panelDatos && !!panelDatos.style.width && parseFloat(panelDatos.style.width) !== 0;
    const panelCambia = panelYaAbierto !== (!skipMetadata && window.innerWidth > PDF_ANCHO_TELEFONO);
    const mismoPdf = _pdfYaAbierto && !!url && !window._pdfComparando
        && !!equipoId && String(equipoId) !== String((window.currentPdfContext || {}).equipoId)
        && ((window.pdfEsMovil && window.pdfEsMovil())
            ? !!lienzoMovil && lienzoMovil.style.display !== 'none' && lienzoMovil.dataset.url === url
            : !!iframe && iframe.dataset.cargado === '1' && !panelCambia
                && iframe.getAttribute('src') === url + (_pdfAbrePartido(url, docType, equipoId, module)
                    ? PDF_PARAMS_COMPARA
                    : _pdfParamsLectura(iframe)));

    // Show Loader
    if (loader && !mismoPdf) {
        loader.style.display = 'flex';
        loader.style.opacity = '1';
    }

    if (!mismoPdf) _pdfLimpiarLienzoMovil();
    if (iframe && !mismoPdf) {
        // ELEMENTO NUEVO, no el de antes. Reciclar el iframe obligaba a encadenarle un
        // about:blank y despues el documento, y el visor nativo no siempre se reinicia
        // con eso: cuando el destino era el documento que ya tenia puesto se quedaba en
        // negro aunque el load llegara (ver _pdfRenovarVisorIzq). Estrenandolo, la
        // primera navegacion del elemento es ya la buena.
        iframe = _pdfRenovarVisorIzq(null) || iframe;
        iframe.style.opacity = '0';
        // Sin resetear, la apertura SIGUIENTE arrancaria ya enfocada y se perderia el
        // revelado progresivo.
        iframe.style.filter = PDF_BLUR_CARGA;
    }

    // Set Content
    if (title) title.innerText = label || 'Documento';
    const printBtn = document.getElementById('pdfPrintBtn');
    const showActions = !!url && url.length >= 5;
    if (downloadBtn) {
        downloadBtn.dataset.url = url;
        downloadBtn.dataset.label = label || 'documento';
        downloadBtn.style.display = showActions ? 'flex' : 'none';
    }
    if (printBtn) {
        printBtn.style.display = showActions ? 'flex' : 'none';
    }

    // Botones "Subir/reemplazar" (pdfUpdateLabel) y "Eliminar" (pdfDeleteBtn):
    // pertenecen al flujo de gestion documental de equipos (Drive + BD). NO aplican
    // a PDFs que el backend genera en vivo con TCPDF (Nota de Entrega del almacen,
    // Reporte de Fallas, etc.). Deteccion: si NO viene un uploadUrl NI un equipoId,
    // este preview es "solo lectura" -> ocultamos ambos. El gate por permisos del
    // Blade (la directiva can/super.admin) ya pudo no haberlos renderizado; aqui
    // solo nos aseguramos de no mostrarlos cuando el documento no es gestionable.
    // El BL del embarque se abre con su equipo (para tener panel de datos), pero no se sube
    // ni se borra desde aqui: lo pone la carga masiva y es de todo el embarque.
    const docGestionable = (!!uploadUrl || !!equipoId) && docType !== 'embarque';
    const updateLabel = document.getElementById('pdfUpdateLabel');
    const deleteBtn   = document.getElementById('pdfDeleteBtn');
    if (updateLabel) updateLabel.style.display = docGestionable ? 'flex' : 'none';
    if (deleteBtn)   deleteBtn.style.display   = docGestionable ? 'flex' : 'none';

    // El boton "Datos" de la cabecera es SOLO del telefono y solo tiene sentido si este
    // documento trae panel que editar. Sin panel —una Nota de Entrega, un reporte de fallas— al pulsarlo salia "El vehiculo asociado a este documento fue eliminado
    // de la base de datos", que es mentira y asusta.
    //
    // OJO: la condicion NO es skipMetadata. Ese solo dice "no abras el panel tu solo al arrancar",
    // y hay tres sitios que lo mandan con un documento de equipo que SI tiene panel (cambiar de
    // pestana de correcciones, salir de la comparacion y reabrir el principal tras borrar una
    // correccion). Lo que decide de verdad es lo mismo que mira loadMetadata: un equipo y un
    // modulo con tabla detras.
    const tieneDatos = !!equipoId && ((module || 'equipo') === 'equipo' || module === 'auxiliar');
    const btnDatos = document.getElementById('pdfBtnDatos');
    if (btnDatos) btnDatos.classList.toggle('pdf-sin-datos', !tieneDatos);

    // Lo que sigue CARGA el documento; con el mismo PDF ya a la vista no hay nada que cargar.
    if (!mismoPdf) {
        // Respaldo por si el onload del PDF no llega NUNCA.
        //
        // El handle vive FUERA de esta función y cada apertura cancela el anterior.
        // Siendo local, una apertura que quedaba a medias —el usuario cierra el modal
        // antes de que cargue, o el documento no tiene URL— dejaba su temporizador
        // armado, y caía encima de la apertura SIGUIENTE: le apagaba el
        // "Cargando documento..." y destapaba su iframe a medio cargar.
        //
        // ANTES ESTE RESPALDO MENTÍA. Saltaba a los 5 s y, pasara lo que pasara, apagaba
        // el spinner y destapaba el visor. Con un PDF que tarda más de 5 s —uno de 1,8 MB
        // en el teléfono en obra es de lo más normal— el usuario se quedaba mirando un
        // visor vacío SIN spinner, creyendo que se había colgado. Justamente el caso que
        // el respaldo pretendía cubrir era el raro (un onload que no llega), y se lo
        // estaba aplicando al caso común (un documento grande que sigue bajando).
        //
        // Ahora son dos tiempos y solo el segundo destapa:
        //   · AVISO: el documento tarda → se lo decimos y SEGUIMOS esperando, con el
        //     spinner puesto. Sin esto, "tarda" era indistinguible de "se rompió".
        //   · RENDICIÓN: pasado el tope duro damos por perdido el onload y destapamos,
        //     porque dejar el documento borroso para siempre sí sería peor.
        // Incluye el enfoque diferido de una apertura anterior, que si no le quitaria el
        // desenfoque a ESTA en cuanto saltara, y su vista previa.
        _pdfCancelarCargaIzq();
        const textoLoader = document.getElementById('pdfViewerLoaderTexto');
        _pdfAvisoTimeout = setTimeout(() => {
            if (textoLoader) textoLoader.textContent = 'El documento es grande, sigue cargando...';
        }, PDF_AVISO_LENTO_MS);
        _pdfLoaderTimeout = setTimeout(() => {
            if (loader) loader.style.display = 'none';
            // Tambien enfoca: si no, un onload que no llega dejaria el documento
            // borroso para siempre, que es peor que la espera que este respaldo evita.
            if (iframe) { iframe.style.opacity = '1'; iframe.style.filter = PDF_SIN_BLUR; }
            // Y retira la vista previa: si el documento SI se pinto y lo que falto fue el
            // onload, la imagen lo estaria tapando para siempre.
            _pdfPreviaQuitar(true);
        }, PDF_RENDICION_MS);

        // Apaga el loader y destapa el PDF. Se llama una sola vez, desde el onload
        // del iframe.
        //
        // No apaga de golpe: le baja la opacidad y lo quita 200 ms despues, para que no
        // desaparezca de un tiron.
        //
        // OJO con el motivo: aqui decia que durante ese fundido "el loader sigue
        // TAPANDO el iframe". No es cierto, y no lo era antes tampoco —
        // #pdfViewerLoader es un spinner con texto, SIN fondo: nunca tapo nada. Lo
        // que cubria el hueco que el visor nativo necesita para pintar la primera
        // pagina era el propio iframe, subiendo de opacity 0 a 1 con su transicion.
        // Hoy ese colchon es la transicion del DESENFOQUE (0.5s): el documento ya se
        // ve, y termina de enfocarse mientras el visor acaba de pintar.
        //
        // Aquí hubo además un "mínimo que el loader permanece visible" de 250 ms.
        // Se quitó porque NO podía ejecutarse: se medía desde el inicio de la
        // apertura, y con la espera fija de por medio el mínimo ya estaba cumplido
        // siempre. El suelo real contra el parpadeo es el fundido de 200 ms.
        const hideLoaderWhenReady = () => {
            clearTimeout(_pdfLoaderTimeout);
            clearTimeout(_pdfAvisoTimeout);
            // Cargó bien: otro equipo con este mismo PDF ya no lo recarga (ver mismoPdf). Solo si
            // llegó un PDF de verdad: una página de error (sesión vencida, fallo de Drive) también
            // dispara el load, y esa se tiene que volver a pedir. Es del mismo sitio (proxy
            // /storage/google), así que su tipo se puede leer; si no se puede, no se marca.
            try {
                if (iframe && iframe.contentDocument && iframe.contentDocument.contentType === 'application/pdf') {
                    iframe.dataset.cargado = '1';
                }
            } catch (e) { /* otro origen: sin marca, se recarga como siempre */ }

            const apagarLoader = () => {
                if (!loader) return;
                loader.style.opacity = '0';
                _pdfApagadoTimeout = setTimeout(() => { if (loader) loader.style.display = 'none'; }, 200);
            };

            // ── ¿Salio de una, o hubo que esperarlo? ────────────────────────────────
            const tardo = performance.now() - _pdfCargaDesde;

            if (tardo < PDF_CARGA_LENTA_MS) {
                // INSTANTANEO. No hay espera que disimular, asi que el documento se enseña
                // nitido cuanto antes: se quita el desenfoque SIN transicion —apagandola un
                // instante— para que no se vea aclararse. Con el blur a medio entrar (0.3s)
                // el corte es imperceptible, y se ahorran el margen y la transicion enteros.
                apagarLoader();
                // A esta velocidad la vista previa casi nunca llega a salir; si salio, se va
                // sin fundido, igual que el desenfoque.
                _pdfPreviaQuitar(false);
                if (!iframe) return;
                const suave = iframe.style.transition;
                iframe.style.transition = 'none';
                iframe.style.opacity = '1';
                iframe.style.filter = PDF_SIN_BLUR;
                void iframe.offsetHeight;              // aplica el corte antes de devolverle la transicion
                iframe.style.transition = suave;
                return;
            }

            // LENTO: el usuario ya estuvo esperando. Aqui si compensa el revelado — ver el
            // documento formandose hace la espera mas llevadera que un hueco gris.
            //
            // Se le da a PDFium su margen antes de tocar nada: el onload dice que el archivo
            // llego, no que la pagina este pintada, y desenfocar un hueco vacio no se ve. Sin
            // esto el enfoque corria sobre el vacio y el documento aparecia ya nitido.
            //
            // El spinner se apaga tambien ahi, no antes: quitarlo con el iframe todavia vacio
            // deja "modal abierto + sin spinner + gris", un fallo que ya paso.
            clearTimeout(_pdfEnfoqueTimeout);
            // Con la vista previa a la vista se espera MAS: la imagen tapa el visor, y si se
            // retira antes de que PDFium pinte, entre la imagen y el PDF asoma el fondo gris
            // del visor (se veia: borrosa -> gris -> nitido). Ver PDF_PREVIA_ESPERA_MS.
            const conPrevia = _pdfPreviaVisible();
            // Espera ADAPTATIVA: con la previa a la vista, se le da a PDFium más margen para
            // pintar cuanto más pesado fue el PDF (aprox. por `tardo`, lo que costó descargar).
            // Un PDF liviano se revela pronto; uno pesado mantiene la previa hasta ~4 s en vez
            // de mostrar el gris entre la imagen y el documento. Sin previa no hay nada que
            // tapar el hueco, así que solo se enfoca tras PDF_PINTADO_MS.
            const espera = conPrevia
                ? Math.min(PDF_PREVIA_ESPERA_MS + tardo, PDF_PREVIA_ESPERA_MAX_MS)
                : PDF_PINTADO_MS;
            _pdfEnfoqueTimeout = setTimeout(() => {
                apagarLoader();
                // La primera pagina en imagen se funde y queda el documento de verdad, que
                // termina de enfocarse debajo en el mismo tiempo.
                _pdfPreviaQuitar(true);
                if (!iframe) return;
                iframe.style.opacity = '1';
                // Enfoca lo que ya se esta viendo borroso. La transicion del CSS es la que da
                // la sensacion de "termino de llegar".
                iframe.style.filter = PDF_SIN_BLUR;
            }, espera);
        };

        // Set source and setup load listener
        if (iframe) {
            iframe.onload = function () {
                // FILTRO ANTI-SPURIOUS: un load de about:blank NO es el del documento.
                // La apertura ya no encadena about:blank —estrena el iframe—, pero siguen
                // llegando por otras vias: el cierre del visor lo vacia, y tambien la rama
                // de "documento sin URL". Sin este filtro el handler se ejecutaria ahi y
                // apagaria el spinner antes de que el PDF empezara siquiera a cargar.
                const src = this.src || '';
                if (!src || src === 'about:blank' || src.indexOf('about:blank') !== -1) {
                    return;
                }

                // El onload llega cuando el RECURSO termino de descargar, no cuando el
                // visor nativo pinto la pagina. Ese hueco lo gestiona
                // hideLoaderWhenReady con PDF_PINTADO_MS: aqui no se espera nada, para
                // que la espera viva en UN solo sitio y no se sumen dos.
                // (_pdfLoaderTimeout, los 5 s de respaldo, sigue cubriendo el caso
                // de que onload no llegue nunca.)
                hideLoaderWhenReady();
            };

            iframe.onerror = function () {
                delete iframe.dataset.cargado;
                _pdfCancelarCargaIzq();
                if (loader) loader.style.display = 'none';
                // Volver a taparlo. Desde que la carga se revela desenfocada, el iframe
                // esta VISIBLE en cuanto se le pone el src: si falla, sin esto quedaria
                // una mancha borrosa detras del modal de error. Antes no hacia falta
                // porque seguia en opacity:0 hasta el onload.
                iframe.style.opacity = '0';
                iframe.style.filter = '';
                showModal({
                    type: 'error',
                    title: 'Error',
                    message: 'No se pudo cargar la vista previa del documento.',
                    confirmText: 'Cerrar',
                    hideCancel: true
                });
            };

            if (url && url.length > 5) {
                iframe.style.display = 'block';
                // REVELADO PROGRESIVO. Antes el iframe estaba en opacity:0 hasta el
                // onload, asi que el usuario miraba gris + spinner y el documento
                // aparecia de golpe al final. Ahora se destapa DESDE YA, desenfocado:
                // el visor nativo pinta la primera pagina progresivamente y esa mancha
                // que se va formando se ve mucho antes que el documento terminado.
                // No carga mas rapido — se PERCIBE mas rapido, que era lo pedido.
                //
                // El desenfoque no es decorativo: tapa el estado a medio pintar (media
                // pagina, texto sin fuentes) que de otro modo se veria como un fallo.
                // El spinner sigue encima hasta el onload, ahora sobre el documento
                // formandose en vez de sobre un gris vacio.
                iframe.style.filter = PDF_BLUR_CARGA;
                iframe.style.opacity = '1';

                // Desde aqui se mide cuanto tarda la carga, que es lo que decide si el
                // desenfoque llega a verse o el documento sale nitido de una
                // (ver PDF_CARGA_LENTA_MS).
                _pdfCargaDesde = performance.now();
                // La primera pagina en imagen mientras llega el PDF (solo documentos de Drive).
                _pdfPreviaMostrar(url);
                // Con los parametros que le tocan ya de entrada: si este documento se va a
                // enseñar partido, se pide encajado (view=Fit) y no al 100%, para que la
                // comparacion no tenga que renavegar encima de la carga.
                if (window.pdfEsMovil && window.pdfEsMovil()) {
                    _pdfDibujarEnTelefono(url, loader);
                } else {
                    iframe.src = url + (_pdfAbrePartido(url, docType, equipoId, module)
                        ? PDF_PARAMS_COMPARA
                        : _pdfParamsLectura(iframe));
                }
            } else {
                iframe.style.display = 'block';
                iframe.src = 'about:blank';
                if (loader) loader.style.display = 'none';
            }
        }
    }

    // Setup Update Input
    if (updateInput) {
        updateInput.onchange = function () {
            uploadDocumentFromPreview(this, docType, equipoId, label);
        };
    }

    // Store current context for metadata panel
    // module: 'equipo' (el de por defecto) | 'auxiliar' son los DOS que tienen panel de datos;
    // deciden si load/save metadata pegan a /admin/equipos/.. o a /admin/equipos-auxiliares/..
    // Por aqui pasan ademas 'movilizaciones', 'almacen' y 'falla': cualquier otro valor es un
    // documento de SOLO LECTURA, sin panel y sin gestion.
    // sinDatos lo mira pdfAlternarDatos: asi el dato vive en el contexto y no se lee de una clase
    // del CSS, que seria la unica fuente de verdad de algo que es del documento, no del estilo.
    window.currentPdfContext = { equipoId, docType, label, uploadUrl, module: module || 'equipo', sinDatos: !tieneDatos };

    // Pestanas de correcciones anexas (ver bloque _pdfPintarAnexos).
    // Va DESPUES de currentPdfContext y de haber decidido que botones se
    // ven: viendo una correccion esconde Reemplazar (no hay endpoint para
    // sustituirla) y deja Eliminar, que ahi borra ESA correccion.
    if (typeof window._pdfAdmiteAnexos === 'function') {
        window._pdfAnexarInit();
        if (window._pdfAdmiteAnexos(module, equipoId, docType)) {
            // Si lo que se abre NO es el mismo equipo+tipo que hay pintado, la barra
            // de antes deja de valer YA, no cuando vuelva el fetch. Sin esto quedaba
            // una ventana —real, porque cargarAnexosEquipo sale a la red cuando el
            // equipo no esta en cache— en la que la barra seguia mostrando las
            // pestanas del documento ANTERIOR y _pdfAnexoCtx seguia apuntando a su
            // equipo y su tipo, con el boton "Anexar correccion" ya enganchado por
            // _pdfAnexarInit(): pulsarlo ahi subia la correccion al equipo
            // equivocado y al tipo de documento equivocado.
            // _pdfOcultarAnexos() deja _pdfAnexoCtx en null, y el handler del boton
            // sale con `if (!file || !ctx) return;`, asi que durante la espera no se
            // puede anexar a nada.
            //
            // La guarda de "mismo equipo+tipo" NO es opcional: pinchar una pestana de
            // correccion vuelve a entrar por aqui con el mismo equipo y tipo, y limpiar
            // tambien en ese caso romperia la herencia deliberada del principal
            // (ver _pdfPintarAnexos) — el principal pasaria a ser la correccion abierta.
            // Es el mismo test que usa _pdfPintarAnexos para decidir si hereda.
            const _ctxPrevio = window._pdfAnexoCtx;
            const _mismoDoc  = _ctxPrevio
                && String(_ctxPrevio.equipoId) === String(equipoId)
                && _ctxPrevio.tipo === docType;
            if (!_mismoDoc) {
                window._pdfOcultarAnexos();
                // Y se rearma YA con ESTE documento, sin esperar al fetch. Antes el
                // contexto se quedaba en null durante la espera y el boton "Anexar
                // correccion" no se pintaba hasta que volvia la lista del servidor:
                // salia un instante despues que Descargar e Imprimir, que se deciden
                // aqui mismo. Rearmandolo, el boton puede salir con los otros dos y, si
                // alguien lo pulsa durante la espera, la correccion va al equipo y al
                // tipo correctos — que es justo lo que protegia dejarlo en null.
                //
                // _pdfPintarAnexos lo reescribe cuando llega la lista y hereda de este
                // el principal (para el es "el mismo documento"), o sea el que se acaba
                // de abrir.
                window._pdfAnexoCtx = { equipoId, tipo: docType, label, principal: url, activo: url };
            }

            // El boton no espera al servidor: que el documento admita correcciones ya se
            // sabe aqui, y _pdfAdmiteAnexos no consulta nada.
            const _zonaAnexar = document.getElementById('pdfAnexarZona');
            if (_zonaAnexar) _zonaAnexar.style.display = 'flex';

            // usarCache: el detalle ya las refresco al abrirse; aqui no
            // hace falta otra ida al servidor.
            window.cargarAnexosEquipo(equipoId, true)
                  .then(() => {
                      // La respuesta puede llegar TARDE, cuando el visor ya esta enseñando
                      // otro documento: cargarAnexosEquipo sale a la red siempre que el
                      // equipo no este en cache (en /admin/historial-documentos no lo esta
                      // nunca). Abrir la poliza del equipo A, cerrar y abrir enseguida la
                      // propiedad del B hacia que, si la de A contestaba despues, se
                      // pintaran las pestañas de A encima del PDF de B — y _pdfPintarAnexos
                      // deja _pdfAnexoCtx apuntando a A, asi que "Anexar correccion" subia
                      // el archivo AL EQUIPO EQUIVOCADO. El _pdfOcultarAnexos() de arriba
                      // solo tapa la ventana ANTES de la respuesta, no esta.
                      //
                      // currentPdfContext es el documento que se esta viendo AHORA: lo
                      // reescribe cada openPdfPreview (incluido el de pinchar una pestaña,
                      // que reentra con el mismo equipo y tipo, de modo que ese caso sigue
                      // pasando el guard). Si ya no coincide, esta respuesta es de un visor
                      // que el usuario dejo atras y no debe pintar nada.
                      const ctx = window.currentPdfContext;
                      if (!ctx
                          || String(ctx.equipoId) !== String(equipoId)
                          || ctx.docType !== docType) return;
                      window._pdfPintarAnexos(url, docType, equipoId, label);
                  });
        } else {
            window._pdfOcultarAnexos();
        }
    }

    // Auto-open metadata panel on desktop only (no ocultar el PDF en móviles)
    // Si skipMetadata=true (modulos no equipos como auxiliares), el panel
    // queda colapsado y no se llama loadMetadata para evitar mostrar campos
    // de la tabla equivocada.
    const panel = document.getElementById('pdfMetadataPanel');
    // Con el panel YA abierto (se pasa de un documento con datos a otro, como de un equipo a
    // otro en la lista de un PDF de varias) se queda abierto y solo cambian los datos: cerrarlo
    // y volverlo a sacar hacía que se recogiera y saliera de nuevo en cada cambio.
    const panelAbierto = _pdfYaAbierto && !!panel && !!panel.style.width && parseFloat(panel.style.width) !== 0;
    window._pdfDatosCargados = false;
    if (panel && !skipMetadata && panelAbierto && window.innerWidth > PDF_ANCHO_TELEFONO) {
        window._pdfDatosCargados = true;
        loadMetadata();
    } else if (panel) {
        panel.style.width = '0';
        if (!skipMetadata) {
            setTimeout(() => {
                const isMobile = window.innerWidth <= PDF_ANCHO_TELEFONO;
                if (!isMobile) {
                    panel.style.width = 'var(--pdf-panel-datos)';   // el ancho, en estilos_globales.css
                    window._pdfDatosCargados = true;
                    loadMetadata();
                }
            }, 400);
        }
    }
};


/* ── CORRECCIONES ANEXAS ────────────────────────────────────────────
   Un documento y sus correcciones estan los DOS vigentes: no es un
   historial de versiones. Por eso salen en pestanas a la vista dentro
   del propio visor y no en un panel aparte ni en otro modal encima
   (el sistema ya arrastra bastantes modales apilados).

   Cambiar de pestana vuelve a entrar por openPdfPreview con el enlace
   de la correccion: asi se reaprovechan tal cual el loader, el
   desenfoque de carga y el respaldo de los 5 s (es el MISMO equipo, asi
   que siempre recarga: el atajo de mismoPdf es solo entre equipos), y los botones de
   Descargar e Imprimir siguen al documento que se esta viendo sin una
   linea de codigo extra. */

// Anexos ya traidos, por equipo. Se refrescan al abrir el detalle.
window._anexosPorEquipo = window._anexosPorEquipo || {};

// Que se esta viendo ahora: de que documento principal cuelgan las
// pestanas y cual esta activa. Sin esto, al pinchar una correccion se
// perderia cual era el principal y la pestana no sabria volver.
window._pdfAnexoCtx = null;

// apiFetch (dom_helpers.js) mete la sesion y el manejo de 419. El
// respaldo va envuelto a proposito: `window.fetch` suelto pierde su
// `this` y revienta con "Illegal invocation".
const _pedirAnexos = (url, opts) =>
    (window.apiFetch ? window.apiFetch(url, opts) : fetch(url, opts));

const _escAnexo = (v) => (window.escapeHtml ? window.escapeHtml(v) : String(v == null ? '' : v));

// Los tipos de documento que ADMITEN correcciones anexas. La lista MANDA EL SERVIDOR
// (EquipoController::TIPOS_CON_ANEXOS) y el layout la publica en window; aqui solo se
// recoge, con el mismo valor de respaldo por si el visor se abriera desde una pagina
// que no la haya publicado. Estaba escrita a mano en los dos sitios, que es pedir que
// un dia se separen y el front ofrezca anexar donde el servidor lo rechaza.
//
// No son los 6 que acepta DOC_COLUMNAS: solo Propiedad y Poliza se corrigen en la
// practica; los demas se reemplazan enteros cuando cambian.
//
// Otras vistas abren el visor con claves suyas ('nota_entrega', 'falla',
// 'creacion'...): ahi tampoco hay nada que anexar.
const _TIPOS_CON_ANEXOS = window.TIPOS_CON_ANEXOS || ['propiedad', 'poliza'];

// Como se llama una correccion en pantalla. Mismo trato y por el mismo motivo: lo dice
// el servidor (EquipoController::ROTULO_ANEXO) y el layout lo publica. Aqui se recoge
// UNA vez; antes la frase estaba escrita a mano en los dos respaldos de este archivo y
// en el titulo del panel derecho, y el dia que se cambiara en el servidor esas copias
// se habrian quedado diciendo lo de antes.
const _ROTULO_ANEXO = window.ROTULO_ANEXO || 'Anexo de corrección';

/**
 * Si este documento admite correcciones anexas. UN solo sitio lo decide,
 * y lo consultan tanto la apertura del visor como el pintado.
 *
 * El modulo importa: los AUXILIARES abren el visor pasando su propio id
 * en el hueco del equipo, y 156 de los 168 auxiliares tienen un id que
 * tambien existe como ID_EQUIPO. Sin este filtro se pedian —y se
 * ofrecia anexar a— las correcciones de otro equipo distinto.
 */
window._pdfAdmiteAnexos = (module, equipoId, docType) =>
    (module || 'equipo') === 'equipo' &&
    !!equipoId && !!docType && _TIPOS_CON_ANEXOS.indexOf(docType) !== -1;

/**
 * La corrección que se está viendo ahora mismo, o null si es el documento principal.
 *
 * Se deduce de _pdfAnexoCtx —'activo' lo reescribe _pdfPintarAnexos en cada cambio de
 * pestaña— en vez de llevar una variable aparte: dos estados que digan lo mismo acaban
 * descompasados el dia que alguien abra el visor por un camino nuevo.
 */
window._pdfCorreccionAbierta = function () {
    const ctx = window._pdfAnexoCtx;
    if (!ctx || !ctx.activo || ctx.activo === ctx.principal) return null;

    const lista = ((window._anexosPorEquipo[ctx.equipoId] || {})[ctx.tipo]) || [];
    return lista.find(a => a.link === ctx.activo) || null;
};

/* ── VISTA COMPARADA ─────────────────────────────────────────────────────────────
   Original a la izquierda y la corrección elegida a la derecha, para no tener que ir
   y venir entre pestañas comprobando qué cambió.

   Se ofrece SOLO cuando hay al menos una corrección (sin ella no hay nada que
   comparar) y SOLO desde 900 px de ancho: partir una pantalla estrecha en dos deja
   dos documentos ilegibles en vez de uno legible.

   El iframe de la derecha nace sin src y se vacía al apagar: un PDF cargado ocupa
   memoria aunque su panel esté oculto. */
const PDF_COMPARA_ANCHO_MIN = 900;

/* Parametros del visor nativo para la vista comparada.
   'view=Fit' encaja la HOJA ENTERA en el panel; con el zoom=100 del visor normal, en
   media pantalla solo se veria la esquina superior del documento y compararlos exigiria
   hacer scroll en los dos a la vez, que es peor que las pestañas que esto vino a
   quitar. Es el punto de partida de los dos lados; desde ahi la lupa acerca el suyo
   (ver PDF_COMPARA_ZOOMS). */
const PDF_PARAMS_COMPARA = '#toolbar=0&navpanes=0&scrollbar=0&view=Fit';

/* En una comparación de SOLO LECTURA (openPdfComparado: la Nota de Entrega original y la
   corregida) cada hoja va AJUSTADA AL ANCHO de su mitad ('view=FitH') y se baja con la
   rueda: a hoja entera la cantidad corregida no se leía, y el gris a los lados separaba las
   dos hojas. Una póliza sigue entrando entera (arriba). */
const PDF_PARAMS_COMPARA_ANCHO = '#toolbar=0&navpanes=0&view=FitH';
const _pdfParamsCompara = () =>
    (window._pdfAnexoCtx && window._pdfAnexoCtx.soloLectura) ? PDF_PARAMS_COMPARA_ANCHO : PDF_PARAMS_COMPARA;

/** El anexo que se ve a la DERECHA (lo fija _pdfComparaMostrar). Entero y no solo su
    enlace: el boton de borrar de ese panel necesita ademas su id y su etiqueta. */
window._pdfComparaAnexoDer = null;

window._pdfComparando = false;

/**
 * Decide si la barra de pestañas se ve. UN SOLO SITIO: lo llaman el pintado, el
 * encendido y el apagado de la comparacion, y el desmontaje.
 *
 * Hace falta cuando hay algo que ELEGIR:
 *   · sin correcciones no hay nada que elegir;
 *   · comparando con UNA correccion tampoco: los dos documentos ya estan en pantalla
 *     y cada hoja lleva su rotulo, asi que la barra repetiria los mismos dos nombres;
 *   · comparando con DOS O MAS si: es la unica forma de mandar otra correccion al
 *     panel derecho, y de pulsar "Original" para volver a ver un solo documento.
 *     Escondiendola siempre, la segunda correccion no se podia abrir de ninguna
 *     manera y tampoco habia salida de la vista partida.
 *
 * Se mira la LISTA y no las pestañas pintadas: al cambiar de documento las de antes
 * siguen en el DOM hasta que llega la respuesta del servidor, y contarlas hacia
 * asomar por un momento las pestañas del documento anterior.
 *
 * Y NUNCA en TELEFONO (PDF_ANCHO_TELEFONO). Alli no hay vista partida, asi que la
 * condicion "!_pdfComparando" se cumplia siempre y la barra salia en cuanto el
 * documento tuviera una correccion: aparecian las dos pestañas —"Original" y la
 * correccion— comiendose la cabecera del visor. El expediente completo se lee por
 * Descargar e Imprimir, que lo bajan unido en un solo PDF (ver _pdfPrepararUnion).
 *
 * OJO, el corte NO es el de la vista partida: en una ventana de escritorio estrecha
 * tampoco cabe la comparacion, pero ahi las pestañas son la UNICA forma de abrir una
 * correccion y se quedan. Solo el telefono las pierde.
 */
/**
 * Abre o cierra el panel "Editar Datos del Documento". Es para el TELÉFONO: en escritorio el
 * panel ya se abre solo al abrir el visor (ver openPdfPreview). Los datos se piden la primera
 * vez que se abre; después solo se muestra y se esconde.
 */
window.pdfAlternarDatos = function () {
    const panel = document.getElementById('pdfMetadataPanel');
    if (!panel) return;
    // Cinturón: el botón ya se esconde con los documentos sin panel (ver openPdfPreview), pero
    // esta función también se llama desde código (pedirVencimientoEnVisor) y abrir el panel de
    // un documento que no tiene datos solo pintaría un mensaje que no viene a cuento.
    if (window.currentPdfContext && window.currentPdfContext.sinDatos) return;
    const cerrado = !panel.style.width || panel.style.width === '0' || panel.style.width === '0px';
    panel.style.width = cerrado ? 'var(--pdf-panel-datos)' : '0';
    if (cerrado && !window._pdfDatosCargados && typeof window.loadMetadata === 'function') {
        window._pdfDatosCargados = true;
        window.loadMetadata();
    }
};

window._pdfSincronizarBarraPestanas = function () {
    const barra = document.getElementById('pdfAnexosBar');
    if (!barra) return;
    const ctx   = window._pdfAnexoCtx;
    const lista = ctx
        ? ((((window._anexosPorEquipo || {})[ctx.equipoId]) || {})[ctx.tipo] || [])
        : [];
    const esTelefono = window.innerWidth <= PDF_ANCHO_TELEFONO;
    // Una comparación de SOLO LECTURA (openPdfComparado) no tiene pestañas que pintar.
    const haceFalta = !esTelefono && lista.length > 0 && !ctx.soloLectura
        && (!window._pdfComparando || lista.length > 1);

    // Un solo sitio que escribe el display, y solo cuando CAMBIA: esto corre ahora en
    // cada evento de resize, y en el telefono el resize salta al esconderse la barra
    // del navegador al desplazarse. Reasignar el mismo valor marcaria el nodo para
    // recalculo de estilo en cada uno de esos eventos.
    const destino = haceFalta ? 'flex' : 'none';
    if (barra.style.display !== destino) barra.style.display = destino;
};

/** Resalta en las pestañas cuál se está viendo a cada lado. */
const _pdfComparaMarcarChips = function (linkDerecha) {
    const ctx = window._pdfAnexoCtx;
    if (!ctx) return;
    document.querySelectorAll('#pdfAnexosTabs [data-anexo-link]').forEach(b => {
        const link = b.getAttribute('data-anexo-link');
        const esIzq = link === ctx.principal;
        const esDer = link === linkDerecha;
        b.style.borderColor = (esIzq || esDer) ? '#3b82f6' : '#374151';
        b.style.background  = (esIzq || esDer) ? '#1e3a5f' : 'transparent';
        b.style.color       = (esIzq || esDer) ? '#fff' : '#9ca3af';
    });
};

/**
 * Estrena el <iframe> del panel derecho, como _pdfRenovarVisorIzq con el izquierdo: cambiarle
 * el src dejaba un paso en el historial, el history.back() con que navegacion.js quita el
 * paso del visor se gastaba en ese marco, y el siguiente Atrás de verdad cambiaba la URL sin
 * cambiar de módulo. Devuelve el elemento nuevo (o null si no está en la página).
 */
const _pdfRenovarFrameCompara = function () {
    const viejo = document.getElementById('pdfComparaFrame');
    if (!viejo || !viejo.parentNode) return null;
    const nuevo = viejo.cloneNode(false);
    nuevo.removeAttribute('src');
    viejo.parentNode.replaceChild(nuevo, viejo);
    return nuevo;
};

/** Carga una corrección en el panel derecho. */
window._pdfComparaMostrar = function (anexo) {
    const panel = document.getElementById('pdfComparaPanel');
    const frame = _pdfRenovarFrameCompara();
    // El TEXTO, no la barra: la barra lleva ademas la lupa, y escribirle textContent
    // se la llevaria por delante.
    const rotDer = document.getElementById('pdfComparaTituloDer');
    if (!panel || !frame || !anexo) return;

    if (rotDer) rotDer.textContent = anexo.etiqueta || _ROTULO_ANEXO;
    _pdfCargadorHasta('pdfComparaLoader', frame);
    frame.src = anexo.link + _pdfParamsCompara();
    _pdfComparaMarcarChips(anexo.link);

    // El enlace LIMPIO del lado derecho: la lupa rearma la URL entera desde aqui para
    // cambiarle el zoom, y frame.src ya vendria con los parametros pegados.
    window._pdfComparaAnexoDer = anexo;
    // Documento nuevo a la derecha: vuelve al tamaño natural (estado Y css).
    _pdfComparaResetZoom(true);
    window._pdfComparaSincronizarLupas();
};

/**
 * Enciende la vista comparada con la corrección indicada. NO recarga el lado izquierdo:
 * se llama cuando el principal ya está puesto ahí.
 */
window._pdfComparaEncender = function (anexo) {
    const panel  = document.getElementById('pdfComparaPanel');
    const rotIzq = document.getElementById('pdfComparaEtiquetaIzq');
    const ctx    = window._pdfAnexoCtx;
    if (!panel || !anexo || !ctx) return;

    window._pdfComparando = true;
    panel.style.display = 'block';
    if (rotIzq) rotIzq.style.display = 'flex';

    // Con UNA correccion las pestañas sobran —cada hoja ya lleva su rotulo encima— y la
    // barra se esconde entera, porque es su unico contenido y dejarla puesta solo aporta
    // una franja vacia. Con dos o mas se queda: es la unica forma de elegir cual va a la
    // derecha. Lo decide _pdfSincronizarBarraPestanas.
    window._pdfSincronizarBarraPestanas();

    // Los botones de CADA PANEL dependen de qué se compara. Con las correcciones de un equipo,
    // borrar (cada uno la suya). En una comparación de solo lectura (openPdfComparado) no hay
    // nada que borrar —apuntarían a otro documento—, y en su lugar cada lado se descarga solo.
    ['pdfComparaBorrarIzq', 'pdfComparaBorrarDer'].forEach(function (id) {
        const b = document.getElementById(id);
        if (b) b.style.display = ctx.soloLectura ? 'none' : '';
    });
    ['pdfComparaDescargarIzq', 'pdfComparaDescargarDer'].forEach(function (id) {
        const b = document.getElementById(id);
        if (b) b.style.display = ctx.soloLectura ? '' : 'none';
    });

    // Y se esconden acciones de la CABECERA que con dos documentos en pantalla no dicen a
    // cuál se refieren:
    //   · borrar: borraba el original aunque se estuviera leyendo la corrección. Cada panel
    //     tiene ya el suyo, que sí dice cuál es.
    //   · descargar, en solo lectura: bajaba los dos unidos, y allí cada uno se baja desde
    //     su panel. (Con las pólizas se queda: el expediente unido es lo que se quiere.)
    // Se guarda como marca en el propio nodo para poder devolverlo al apagar sin adivinar
    // si estaba visible o si el documento no lo ofrecía.
    ['pdfDeleteBtn'].concat(ctx.soloLectura ? ['pdfDownloadBtn'] : []).forEach(function (id) {
        const b = document.getElementById(id);
        if (!b || b.dataset.ocultoPorCompara === '1') return;
        b.dataset.ocultoPorCompara = b.style.display === 'none' ? 'no' : '1';
        if (b.dataset.ocultoPorCompara === '1') b.style.display = 'none';
    });

    // El izquierdo se abrio al 100% de zoom (el modo lectura de un solo documento).
    // Comparando hace falta otro encaje (la hoja entera, o al ancho en solo lectura: ver
    // _pdfParamsCompara), asi que se le cambian los parametros. Es
    // una re-navegacion, pero el archivo acaba de descargarse y sale del cache del
    // navegador: no hay segunda descarga.
    // getAttribute y no .src: la propiedad devuelve la URL ABSOLUTA ya resuelta, asi
    // que compararla contra una ruta relativa da SIEMPRE distinto y re-navegaria de
    // balde cada vez que se repinte la barra.
    const izq = document.getElementById('pdfPreviewFrame');
    const destinoIzq = ctx.principal + _pdfParamsCompara();
    if (izq && izq.getAttribute('src') !== destinoIzq) {
        // Elemento nuevo y no un src a secas: lo que suele cambiar es SOLO el fragmento
        // (#zoom=100 → #view=Fit), y eso no reinicia el visor — se quedaria en negro.
        // Con openPdfPreview eligiendo bien los parametros de entrada, aqui se llega
        // sobre todo al anexar, que no reabre el visor.
        _pdfRenovarVisorIzq(destinoIzq);
    }

    window._pdfComparaMostrar(anexo);
    // La comparacion arranca con los DOS lados a tamaño natural.
    _pdfComparaResetZoom();
    window._pdfComparaSincronizarLupas();
};

/* Niveles de la lupa, como FACTOR de escala: 1 es el tamaño con el que se abre la
   comparacion (la hoja entera, view=Fit) y de ahi se acerca.

   La lista NO da la vuelta: cada lado tiene su boton de alejar y el de acercar, asi
   que se topa en el primero y en el ultimo y el boton correspondiente se apaga. Antes
   era un boton unico que ciclaba, y para retroceder un nivel habia que recorrer la
   escala entera.

   Son factores porque el zoom se aplica multiplicando el tamaño del iframe, no
   pidiendoselo al visor por la URL (ver pdfComparaZoom). */
const PDF_COMPARA_ZOOMS = [1, 1.25, 1.5, 2, 2.5, 3];

/** Nivel actual de cada lado (indice dentro de PDF_COMPARA_ZOOMS). */
window._pdfComparaZoom = { izq: 0, der: 0 };

/* Tamaño del hueco de cada lado MEDIDO A TAMAÑO NATURAL, o sea sin barras de
   desplazamiento. Es el tamaño que conserva el iframe en todos los niveles: si se
   remidiera en cada acercamiento, las barras ya puestas descontarian sus 12 px, el
   iframe encogeria un poco y el visor nativo recompondria la hoja — justo el salto
   que se vino a quitar. Se borra al volver a 1 y al cambiar el tamaño de la ventana. */
const _pdfZoomBase = { izq: null, der: null };

/** El iframe y la capa con barras de cada lado. */
const _pdfComparaFrameDe = (lado) => document.getElementById(
    lado === 'izq' ? 'pdfPreviewFrame' : 'pdfComparaFrame'
);
const _pdfComparaScrollDe = (lado) => document.getElementById(
    lado === 'izq' ? 'pdfZoomScrollIzq' : 'pdfZoomScrollDer'
);

/**
 * Acerca o aleja el documento DE SU PROPIO LADO, un nivel por pulsacion.
 * direccion: 1 acerca, -1 aleja. En los topes no hace nada (el boton ya esta apagado).
 *
 * Antes esta lupa escondia el panel de enfrente para dejar una sola hoja a todo el ancho,
 * y desde fuera se leia como "cambiar de un PDF al otro" en vez de como acercar: los dos
 * documentos siguen a la vista y solo cambia el tamaño del suyo.
 *
 * EL ZOOM LO HACE EL VISOR, NO EL CSS: el iframe se AGRANDA y el visor nativo vuelve a
 * encajar la hoja (view=Fit) en el hueco nuevo, o sea que la redibuja a resolucion real.
 *
 * Los dos intentos anteriores fueron por CSS y los dos fallaron. Encoger el iframe a
 * 1/escala y escalarlo con transform desde la esquina recolocaba la hoja hacia el centro
 * (al cambiar el ancho de maquetacion el visor recompone) y el documento pegaba un salto.
 * Escalarlo desde el centro sin tocarle el tamano quitaba el salto pero lo dejaba BORROSO:
 * el visor seguia dibujando al tamano chico y el compositor estiraba ese mapa de bits.
 *
 * Agrandandolo no hay transform de por medio: el plugin dibuja de nuevo, nitido, y la capa
 * .pdf-zoom-scroll pone las barras para recorrer lo que ya no cabe. Que el visor re-encaja
 * al cambiar de tamano se ve cada vez que se enciende la comparacion: el mismo iframe pasa
 * a la mitad de ancho y la hoja se re-ajusta sola.
 */
window.pdfComparaZoom = function (lado, direccion) {
    if (!window._pdfComparando) return;

    const paso = direccion < 0 ? -1 : 1;
    const destino = (window._pdfComparaZoom[lado] || 0) + paso;
    if (destino < 0 || destino >= PDF_COMPARA_ZOOMS.length) return;

    window._pdfComparaZoom[lado] = destino;
    _pdfComparaAplicarZoom(lado, PDF_COMPARA_ZOOMS[destino]);

    window._pdfComparaSincronizarLupas();
};

/**
 * Devuelve los dos lados a tamaño natural: el estado Y el CSS.
 *
 * Las dos cosas juntas a proposito. Poner el contador a 0 sin limpiar el transform dejaba
 * el iframe escalado con la lupa diciendo que estaba al 100%, y el acercamiento se
 * arrastraba a la comparacion siguiente o al documento nuevo de la derecha.
 */
const _pdfComparaResetZoom = function (soloDerecha) {
    const lados = soloDerecha ? ['der'] : ['izq', 'der'];
    lados.forEach((lado) => {
        window._pdfComparaZoom[lado] = 0;
        _pdfComparaAplicarZoom(lado, 1);
    });
};

/**
 * Acerca un lado agrandando su iframe, y deja el punto de mira donde estaba.
 *
 * El tamano base es el hueco del panel medido SIN barras; a partir de ahi cada nivel es
 * base x escala. La capa .pdf-zoom-scroll se encarga del desplazamiento.
 */
const _pdfComparaAplicarZoom = function (lado, escala) {
    const frame = _pdfComparaFrameDe(lado);
    const capa  = _pdfComparaScrollDe(lado);
    if (!frame || !capa) return;

    // Donde estaba mirando, en proporcion del documento (0..1), ANTES de tocar nada:
    // asi el acercamiento sale del centro de lo que se ve y no del principio de la hoja.
    const anchoPrevio = frame.offsetWidth  || capa.clientWidth  || 1;
    const altoPrevio  = frame.offsetHeight || capa.clientHeight || 1;
    const mirandoX = (capa.scrollLeft + capa.clientWidth  / 2) / anchoPrevio;
    const mirandoY = (capa.scrollTop  + capa.clientHeight / 2) / altoPrevio;

    if (escala === 1) {
        _pdfZoomBase[lado] = null;
        // '100%' explicito y NO cadena vacia: el tamano del iframe viene de su style en
        // linea, asi que vaciarlo lo dejaria en el tamano por defecto de un <iframe>.
        frame.style.width = '100%';
        frame.style.height = '100%';
        capa.scrollLeft = 0;
        capa.scrollTop = 0;
        return;
    }

    // Se mide una sola vez por acercamiento, estando aun a tamano natural (sin barras).
    if (!_pdfZoomBase[lado]) {
        _pdfZoomBase[lado] = { w: capa.clientWidth, h: capa.clientHeight };
    }
    const base = _pdfZoomBase[lado];
    if (!base.w || !base.h) return;

    const anchoNuevo = Math.round(base.w * escala);
    const altoNuevo  = Math.round(base.h * escala);
    frame.style.width = anchoNuevo + 'px';
    frame.style.height = altoNuevo + 'px';

    capa.scrollLeft = Math.max(0, mirandoX * anchoNuevo - capa.clientWidth / 2);
    capa.scrollTop  = Math.max(0, mirandoY * altoNuevo  - capa.clientHeight / 2);
};

/** Estado de los cuatro botones segun el nivel al que este cada lado. */
window._pdfComparaSincronizarLupas = function () {
    [['izq', 'pdfZoomMenosIzq', 'pdfZoomMasIzq'],
     ['der', 'pdfZoomMenosDer', 'pdfZoomMasDer']].forEach(([lado, idMenos, idMas]) => {
        const idx = window._pdfComparaZoom[lado] || 0;
        const pct = Math.round(PDF_COMPARA_ZOOMS[idx] * 100) + '%';
        const menos = document.getElementById(idMenos);
        const mas   = document.getElementById(idMas);

        if (menos) {
            menos.disabled = idx === 0;
            menos.title = idx === 0
                ? 'Ya está al tamaño normal'
                : 'Alejar este documento (ahora al ' + pct + ')';
        }
        if (mas) {
            const tope = idx === PDF_COMPARA_ZOOMS.length - 1;
            mas.disabled = tope;
            mas.title = tope
                ? 'Máximo acercamiento (' + pct + ')'
                : 'Acercar este documento' + (idx ? ' (ahora al ' + pct + ')' : '');
        }
    });
};

window.pdfCompararToggle = function () {
    const ctx = window._pdfAnexoCtx;
    const panel = document.getElementById('pdfComparaPanel');
    if (!ctx || !panel) return;

    // ── Apagar ── (el desmontaje vive en _pdfComparaApagar, que usan tambien el
    // cierre del visor y el cambio de documento; aqui solo se repintan las pestañas)
    if (window._pdfComparando) {
        window._pdfComparaApagar();
        _pdfComparaMarcarChips(ctx.activo);

        // Vuelve al modo lectura de un solo documento (con los parametros de lectura que le
        // tocan, como lo abre openPdfPreview). Solo aqui: apagar por cierre del visor o por cambio de
        // documento ya reemplaza el iframe, y re-navegarlo seria trabajo de balde.
        //
        // ESTRENANDO el iframe: de comparar a leer solo cambia el fragmento
        // (#view=Fit → #zoom=100) y eso no reinicia el visor nativo — el panel se
        // quedaria en negro (ver _pdfRenovarVisorIzq).
        const izqLectura = document.getElementById('pdfPreviewFrame');
        const destinoLectura = ctx.principal + _pdfParamsLectura(izqLectura);
        if (izqLectura && izqLectura.getAttribute('src') !== destinoLectura) {
            _pdfRenovarVisorIzq(destinoLectura);
        }
        return;
    }

    // ── Encender ──
    const lista = ((window._anexosPorEquipo[ctx.equipoId] || {})[ctx.tipo]) || [];
    if (!lista.length) return;

    // A la izquierda SIEMPRE el original: comparar dos correcciones entre si dejaria
    // el rotulo "Original" mintiendo. Si se estaba viendo una correccion se recarga el
    // principal, y al volver por _pdfPintarAnexos la comparacion se enciende sola con
    // ESTA misma correccion, que la recuerda de ctx.activo.
    const correccion = lista.find(a => a.link === ctx.activo) || lista[0];

    if (ctx.activo !== ctx.principal) {
        window.openPdfPreview(ctx.principal, ctx.tipo, ctx.label, ctx.equipoId, null, true, 'equipo');
        return;
    }

    window._pdfComparaEncender(correccion);
};

/**
 * Vista comparada de DOS documentos cualesquiera, en el MISMO visor que una póliza con su
 * corrección: original a la izquierda, el otro a la derecha, lupa en cada lado. La usa la
 * Nota de Entrega corregida (ajuste_nota.js): la original con la corrección en rojo y la
 * corregida.
 *
 * No son correcciones de un equipo, así que el contexto va marcado soloLectura: sin
 * pestañas, sin "Anexar" y sin borrar; cada panel lleva su propio Descargar
 * (pdfComparaDescargar) y el de la cabecera, que bajaría los dos unidos, se esconde.
 * Imprimir sí imprime los dos (_pdfPrepararUnion). La lista vive en _anexosPorEquipo bajo
 * una clave propia ('cmp:' + url), que ningún ID de equipo puede tener.
 *
 * Por debajo de PDF_COMPARA_ANCHO_MIN (teléfono, ventana estrecha) no se parte, igual que
 * con las pólizas: se ve el de la izquierda y Descargar trae los dos unidos. Tampoco en una
 * tableta (pdfEsMovil): ahí openPdfPreview dibuja el izquierdo en <canvas>, no en el iframe
 * que la vista partida reacomoda.
 *
 * Cada hoja entra ajustada al ancho de su mitad (PDF_PARAMS_COMPARA_ANCHO).
 */
window.openPdfComparado = function (urlIzq, der, titulo, docType, module) {
    window.openPdfPreview(urlIzq, docType, titulo, 0, '', true, module);
    const clave = 'cmp:' + urlIzq;
    window._anexosPorEquipo[clave] = { [docType]: [der] };
    window._pdfAnexoCtx = { equipoId: clave, tipo: docType, label: titulo, principal: urlIzq, activo: urlIzq, soloLectura: true };
    if (window.innerWidth >= PDF_COMPARA_ANCHO_MIN && !(window.pdfEsMovil && window.pdfEsMovil())) {
        window._pdfComparaEncender(der);
    }
};

/**
 * Descarga SOLO el documento de un lado de la vista partida ('izq' | 'der'). Es el botón de
 * cada panel en una comparación de solo lectura (ver _pdfComparaEncender); el nombre del
 * archivo lleva el rótulo del lado para no confundir los dos.
 */
window.pdfComparaDescargar = function (lado) {
    const ctx = window._pdfAnexoCtx;
    const der = window._pdfComparaAnexoDer;
    if (!ctx) return;
    if (lado === 'izq') {
        window.downloadPdfDirect(ctx.principal, ctx.label + ' original', true);
    } else if (der) {
        window.downloadPdfDirect(der.link, ctx.label + ' ' + (der.etiqueta || _ROTULO_ANEXO), true);
    }
};

/** Al cerrar el visor o abrir otro documento, la comparación no sobrevive. */
window._pdfComparaApagar = function () {
    if (!window._pdfComparando) return;
    window._pdfComparando = false;

    // Los niveles vuelven a cero —estado y css— para que la proxima comparacion no
    // herede el acercamiento de la anterior.
    _pdfComparaResetZoom();
    // Y el anexo del panel derecho: si no, su boton de borrar seguiria apuntando a una
    // correccion que ya no esta en pantalla.
    window._pdfComparaAnexoDer = null;
    // El visor izquierdo se repone SIEMPRE. Ya no hay nada que lo esconda —la lupa dejo
    // de tapar el panel de enfrente— pero dejarlo aqui cuesta una linea y cubre que
    // alguien lo haya ocultado por otra via; sin esto el documento siguiente se abriria
    // sobre una pantalla en blanco.
    const izqPanel = document.getElementById('pdfVisorIzq');
    if (izqPanel) izqPanel.style.display = 'flex';
    const panel = document.getElementById('pdfComparaPanel');
    const rotIzq = document.getElementById('pdfComparaEtiquetaIzq');
    if (panel) panel.style.display = 'none';
    // El cargador del panel derecho se apaga con el: con el documento aun en camino, su
    // load ya no va a apagarlo.
    const cargDer = document.getElementById('pdfComparaLoader');
    if (cargDer) cargDer.style.display = 'none';
    // Un marco nuevo y vacío, no src = 'about:blank' (ver _pdfRenovarFrameCompara).
    _pdfRenovarFrameCompara();
    if (rotIzq) rotIzq.style.display = 'none';

    // Vuelve la barra con sus pestañas: fuera de la comparacion son la unica forma de
    // saltar de una correccion a otra.
    window._pdfSincronizarBarraPestanas();

    // Y los botones de la cabecera vuelven SOLO si los escondio el encendido: si ya estaban
    // ocultos porque el documento no los ofrecia, se quedan como estaban.
    ['pdfDeleteBtn', 'pdfDownloadBtn'].forEach(function (id) {
        const b = document.getElementById(id);
        if (!b) return;
        if (b.dataset.ocultoPorCompara === '1') b.style.display = 'flex';
        delete b.dataset.ocultoPorCompara;
    });
};

// Encoger la ventana por debajo del minimo con la comparacion puesta dejaria dos
// documentos ilegibles: se apaga sola y el boton desaparece hasta que vuelva a caber.
if (!window._pdfComparaResizeBound) {
    window._pdfComparaResizeBound = true;
    let _pdfComparaResizeTimer = null;
    window.addEventListener('resize', function () {
        // La barra de pestañas depende del ANCHO (ver _pdfSincronizarBarraPestanas), asi
        // que se re-evalua siempre y ANTES del corte de abajo. Sin esto, estrechar la
        // ventana hasta tamaño telefono con el visor abierto y la comparacion apagada
        // salia por el return y la barra se quedaba puesta con sus dos pestañas.
        if (window._pdfSincronizarBarraPestanas) window._pdfSincronizarBarraPestanas();
        if (!window._pdfComparando) return;
        if (window.innerWidth < PDF_COMPARA_ANCHO_MIN) {
            window._pdfComparaApagar();
            return;
        }
        // Los paneles cambiaron de tamaño, asi que la medida base del zoom quedo vieja
        // y el iframe con el tamaño de antes. Se vuelve a tamaño natural —que borra la
        // medida— y se re-aplica el nivel de cada lado, que la toma de nuevo.
        clearTimeout(_pdfComparaResizeTimer);
        _pdfComparaResizeTimer = setTimeout(function () {
            ['izq', 'der'].forEach(function (lado) {
                const idx = window._pdfComparaZoom[lado] || 0;
                if (!idx) return;
                _pdfComparaAplicarZoom(lado, 1);
                _pdfComparaAplicarZoom(lado, PDF_COMPARA_ZOOMS[idx]);
            });
        }, 120);
    });
}

window._pdfOcultarAnexos = function () {
    // El contexto y las pestañas se van PRIMERO. Al reves, el apagado de la comparacion
    // volvia a mostrar la barra con las pestañas del documento ANTERIOR, que seguian en
    // el DOM: al abrir otro documento asomaban por un momento hasta que llegaba la
    // respuesta del servidor.
    window._pdfAnexoCtx = null;
    const tabs = document.getElementById('pdfAnexosTabs');
    if (tabs) tabs.innerHTML = '';

    // El boton de anexar ya no vive en la barra sino en la cabecera, asi que hay que
    // apagarlo aparte: un PDF generado al vuelo (nota de entrega, reporte) no admite
    // correcciones y ofrecerlo seria prometer un 422.
    const zona = document.getElementById('pdfAnexarZona');
    if (zona) zona.style.display = 'none';

    if (window._pdfComparaApagar) window._pdfComparaApagar();
    window._pdfSincronizarBarraPestanas();
};

window.cargarAnexosEquipo = function (equipoId, usarCache) {
    if (!equipoId) return Promise.resolve({});
    if (usarCache && window._anexosPorEquipo[equipoId]) {
        return Promise.resolve(window._anexosPorEquipo[equipoId]);
    }
    return _pedirAnexos('/admin/equipos/' + equipoId + '/anexos', {
            headers: { 'Accept': 'application/json' }
        })
        .then(r => r.json())
        .then(d => {
            const mapa = (d && d.success && d.anexos) ? d.anexos : {};
            window._anexosPorEquipo[equipoId] = mapa;
            return mapa;
        })
        .catch(() => ({}));   // sin anexos el visor se ve como siempre
};

window._pdfPintarAnexos = function (url, docType, equipoId, label) {
    const barra = document.getElementById('pdfAnexosBar');
    const tabs  = document.getElementById('pdfAnexosTabs');
    if (!barra || !tabs) return;

    // Lo que hay delante es un documento SIN CARGAR (pedirVencimientoEnVisor): sus pestañas
    // llevarían al documento viejo y al volver dejarían la espera pidiendo la fecha de un
    // papel que ya no se ve. Las correcciones se pintan cuando el documento esté arriba.
    if (window._pdfVencPendiente) {
        window._pdfOcultarAnexos();
        return;
    }

    // Documentos no gestionables (PDF generados al vuelo: nota de
    // entrega, reporte de fallas...) no admiten correcciones.
    // Mismo guardia que arriba: aqui el modulo ya se dio por 'equipo'
    // porque solo se llega desde la rama que lo comprobo.
    if (!window._pdfAdmiteAnexos('equipo', equipoId, docType)) {
        window._pdfOcultarAnexos();
        return;
    }

    const lista = ((window._anexosPorEquipo[equipoId] || {})[docType]) || [];

    // Si ya estabamos en este documento, el principal se conserva: la
    // llamada viene de pinchar una pestana, no de abrir otro PDF.
    const previo = window._pdfAnexoCtx;
    const mismo  = previo && String(previo.equipoId) === String(equipoId) && previo.tipo === docType;
    const principal = mismo ? previo.principal : url;

    // Otro documento distinto: la comparacion no se arrastra. Sin esto el panel
    // derecho seguiria enseñando la correccion del documento ANTERIOR al lado del
    // nuevo, que es la peor forma posible de equivocarse en una pantalla de papeles.
    if (!mismo && window._pdfComparaApagar) window._pdfComparaApagar();

    window._pdfAnexoCtx = { equipoId, tipo: docType, label, principal, activo: url };

    // El boton de anexar (cabecera) se enciende en cuanto el documento admite
    // correcciones, haya o no alguna todavia.
    const zonaAnexar = document.getElementById('pdfAnexarZona');
    if (zonaAnexar) zonaAnexar.style.display = 'flex';

    // ── Se abre YA PARTIDO ──────────────────────────────────────────────────────
    // Un documento con correccion se enseña con los dos PDFs a la vista SIN PULSAR NADA:
    // es la unica forma de entrar a la comparacion, porque el boton que la encendia se
    // quito — si hay dos documentos, comparar es lo que se quiere hacer con ellos.
    //
    // Para volver a ver uno solo se pulsa la pestaña "Original", que esta a la vista
    // cuando hay DOS O MAS correcciones (ver _pdfSincronizarBarraPestanas). Con una
    // sola, la barra sobra y no se pinta: de esa vista se sale cerrando el visor.
    //
    // Solo cuando lo que se muestra es el ORIGINAL —que es como se abre siempre—: si
    // alguien entro directo a una correccion, no se le reordena la pantalla sola.
    //
    // La correccion elegida es la que se estaba viendo si venimos de ella, y si no, la
    // primera de la lista.
    if (!window._pdfComparando && _pdfAbrePartido(url, docType, equipoId, 'equipo')) {
        const previaAbierta = (mismo && previo && previo.activo !== previo.principal)
            ? lista.find(a => a.link === previo.activo)
            : null;
        window._pdfComparaEncender(previaAbierta || lista[0]);
    }


    // Todo lo interpolado va escapado: la etiqueta y el autor los
    // escribe el usuario y acaban dentro de innerHTML y de atributos.
    const chip = (link, texto, titulo, avisar, idAnexo) =>
        '<button type="button" data-anexo-link="' + _escAnexo(link) + '"' +
        (idAnexo ? ' data-anexo-id="' + _escAnexo(idAnexo) + '"' : '') +
        ' title="' + _escAnexo(titulo) + '" ' +
        'style="flex-shrink:0;border:1px solid ' + (link === url ? '#3b82f6' : '#374151') + ';' +
        'background:' + (link === url ? '#1e3a5f' : 'transparent') + ';' +
        'color:' + (link === url ? '#fff' : '#9ca3af') + ';' +
        'padding:4px 11px;border-radius:6px;font-size:12px;font-weight:600;' +
        'display:flex;align-items:center;gap:5px;cursor:pointer;white-space:nowrap;">' +
        (avisar ? '<i class="material-icons" style="font-size:13px;color:#f59e0b;">error_outline</i>' : '') +
        _escAnexo(texto) + '</button>';

    // 'Original' y no la etiqueta del documento: esa ya la rotula el titulo del
    // header (#pdfPreviewTitle), y con la barra a la vista salia dos veces, una
    // encima de otra. La pestana solo tiene que decir cual es el documento sin
    // corregir para poder volver a el desde una correccion.
    let html = chip(principal, 'Original', 'Documento principal', false);

    lista.forEach(a => {
        // Una correccion de un principal que ya se sustituyo sigue
        // guardada, pero se marca: no corrige al documento de ahora.
        const tit = a.vigente
            ? ('Corrección anexa · ' + (a.autor || '') + ' · ' + (a.fecha || ''))
            : 'Corrección del documento anterior (el principal fue reemplazado)';
        html += chip(a.link, a.etiqueta, tit, !a.vigente, a.id);
    });

    tabs.innerHTML = html;
    tabs.querySelectorAll('[data-anexo-link]').forEach(b => {
        b.addEventListener('click', () => {
            const destino = b.getAttribute('data-anexo-link');

            // Comparando, el izquierdo se queda con el original y la pestaña elige
            // que correccion va a la derecha. Pulsar "Original" apaga la comparacion:
            // es pedir ver solo ese.
            if (window._pdfComparando) {
                const ctxC = window._pdfAnexoCtx;
                if (destino === (ctxC && ctxC.principal)) {
                    window.pdfCompararToggle();
                } else {
                    const listaC = ((window._anexosPorEquipo[ctxC.equipoId] || {})[ctxC.tipo]) || [];
                    const anexoC = listaC.find(a => a.link === destino);
                    if (anexoC) window._pdfComparaMostrar(anexoC);
                }
                return;
            }
            // Se compara contra `url` del cierre, no contra window._pdfAnexoCtx.activo:
            // son el mismo valor —_pdfPintarAnexos guarda activo: url— pero `url` es el
            // documento para el que se pintaron ESTAS pestanas (el mismo con el que se
            // decide cual va resaltada, mas arriba), y sobre todo no puede ser null.
            // El contexto global si puede quedarse en null entre repintados, y entonces
            // leerle .activo tiraba un TypeError que se comia el clic en silencio.
            if (destino && destino !== url) {
                window.openPdfPreview(destino, docType, label, equipoId, null, true);
            }
        });
    });

    // Reemplazar sigue actuando sobre el PRINCIPAL, asi que viendo una correccion se
    // esconde: subir ahi pisaria un documento que no es el que se tiene delante, y no
    // existe endpoint para sustituir una correccion (anexarDoc solo AÑADE).
    //
    // Eliminar SI se queda: deletePdfFromPreview mira que pestaña esta abierta y borra
    // la correccion que se ve, sin tocar el principal. Estuvo escondido mientras ese
    // boton solo sabia borrar el principal; ahora esconderlo dejaria las correcciones
    // sin forma de deshacerse.
    // Y con las pestañas ya puestas y la comparacion decidida, la barra: la regla vive
    // en _pdfSincronizarBarraPestanas y aqui solo se le pregunta.
    window._pdfSincronizarBarraPestanas();

    const viendoAnexo = (url !== principal);
    const btnUpd = document.getElementById('pdfUpdateLabel');
    const btnDel = document.getElementById('pdfDeleteBtn');
    if (btnUpd && btnUpd.style.display !== 'none' && viendoAnexo) btnUpd.style.display = 'none';
    if (btnDel) {
        btnDel.title = viendoAnexo
            ? 'Eliminar esta corrección (el documento principal no se toca)'
            : 'Eliminar Documento (Drive + BD)';
    }
};

const _avisoAnexo = (msg, tipo) => {
    if (typeof window.showToast === 'function') window.showToast(msg, tipo);
    else alert(msg);
};

// Subir una correccion. Endpoint aparte del de sustituir: este solo
// ANADE, nunca borra el archivo anterior de Drive.
window._pdfAnexarInit = function () {
    const btn   = document.getElementById('pdfAnexarBtn');
    const input = document.getElementById('pdfAnexarInput');
    // Los controles viven en el layout y sobreviven a la navegacion
    // SPA, que re-ejecuta este <script>: sin el candado se apilaria un
    // listener por visita.
    if (!btn || !input || btn._anexoBound) return;
    btn._anexoBound = true;

    btn.addEventListener('click', () => input.click());

    input.onchange = function () {
        const file = this.files && this.files[0];
        const ctx  = window._pdfAnexoCtx;
        this.value = '';
        if (!file || !ctx) return;
        // Defensa en profundidad, igual que uploadDocumentFromPreview: el Blade ya no
        // pinta la zona sin 'user.edit', pero CAN_UPDATE_INFO es ese mismo permiso y
        // cortar aqui evita subir un PDF entero para que el servidor lo rechace con un
        // 403 (anexarDoc valida igual del otro lado; esto solo ahorra el viaje).
        if (!window.CAN_UPDATE_INFO) {
            _avisoAnexo('No tienes permisos para anexar correcciones.', 'error');
            return;
        }

        const fd = new FormData();
        fd.append('file', file);
        fd.append('doc_type', ctx.tipo);

        const ov = document.getElementById('pdfUploadProgressOverlay');
        const tx = document.getElementById('pdfUploadStatusText');
        if (ov) ov.style.display = 'flex';
        if (tx) tx.textContent = 'Anexando corrección';

        _pedirAnexos('/admin/equipos/' + ctx.equipoId + '/anexar-doc', {
            method: 'POST',
            body: fd,
            headers: { 'Accept': 'application/json' }
        })
        .then(r => r.json())
        .then(d => {
            if (ov) ov.style.display = 'none';
            if (!d || !d.success) {
                _avisoAnexo((d && d.message) || 'No se pudo anexar la corrección.', 'error');
                return;
            }
            // Se relee del servidor: es el unico sitio que sabe si el
            // anexo quedo vigente respecto del principal de ahora.
            window.cargarAnexosEquipo(ctx.equipoId).then(() => {
                // NO se reabre el visor: ya estamos dentro de ese documento y todo lo
                // que monta openPdfPreview —titulo, botones, panel de datos— sigue en su
                // sitio. Lo unico que cambio son las correcciones, asi que se repintan y
                // la vista partida se enciende sola.
                //
                // Reabrir mandaba al iframe izquierdo dos navegaciones seguidas —el
                // documento con los parametros de lectura y, un microtask despues, los de
                // comparar— sobre un PDF que tarda un segundo o dos en llegar. Asi solo
                // hay UNA: la que hace la comparacion al estrenar el iframe.
                //
                // 'activo' apunta a la recien subida para que la comparacion la elija a
                // ella y no a la primera de la lista (mismo mecanismo que usa volver de
                // una pestaña).
                if (window._pdfAnexoCtx) window._pdfAnexoCtx.activo = d.anexo.link;
                window._pdfPintarAnexos(ctx.principal, ctx.tipo, ctx.equipoId, ctx.label);
                if (typeof window._pintarBadgesAnexos === 'function') window._pintarBadgesAnexos(ctx.equipoId);
                _avisoAnexo(d.message || 'Corrección anexada correctamente', 'success');
            });
        })
        .catch(err => {
            if (ov) ov.style.display = 'none';
            _avisoAnexo('Error al anexar la corrección: ' + err, 'error');
        });
    };
};

// --- Metadata Side Panel Logic ---

/**
 * Pone los campos en el panel y avisa de que ya están pintados. Único punto de salida de
 * loadMetadata —equipos y auxiliares— porque hay quien espera ese aviso para trabajar
 * sobre los campos: Control de Auditoría → Documentos escribe bajo cada uno lo que dice el
 * documento, y el visor engancha ahí la petición del vencimiento cuando hay un PDF sin
 * cargar. El panel de auxiliares salía por su lado sin avisar, y esa espera se quedaba
 * colgada con el visor bloqueado.
 */
/** ¿El visor ya está en otro documento distinto del que pidió estos datos? */
function _metaOtroDocumento(ctx) {
    const ahora = window.currentPdfContext || {};
    return String(ahora.equipoId) !== String(ctx.equipoId)
        || ahora.docType !== ctx.docType
        || (ahora.module || 'equipo') !== (ctx.module || 'equipo');
}

function _metaPintar(container, html, ctx) {
    container.innerHTML = html;
    document.dispatchEvent(new CustomEvent('vidalsa:metadata-pintada', {
        detail: { equipoId: ctx.equipoId, docType: ctx.docType, module: ctx.module || 'equipo' },
    }));
}

window.loadMetadata = async function () {
    const ctx = window.currentPdfContext;
    if (!ctx) return;

    const container = document.getElementById('metaFieldsContainer');
    const loader = document.getElementById('metaPanelLoader');
    const form = document.getElementById('pdfMetadataForm');

    if (!ctx.equipoId) {
        if (loader) loader.style.display = 'none';
        if (container) {
            container.innerHTML = '<div style="padding: 15px; background: rgba(255,255,255,0.05); border-radius: 8px; border: 1px dashed #555;"><p style="color: #cbd5e0; font-size: 13px; text-align: center; margin: 0;">El vehículo asociado a este documento fue eliminado de la base de datos.</p></div>';
        }
        return;
    }

    if (loader) loader.style.display = 'flex';
    if (form) form.style.opacity = '0.5';
    try {
        const baseUrl = ctx.module === 'auxiliar'
            ? `/admin/equipos-auxiliares/${ctx.equipoId}/metadata`
            : `/admin/equipos/${ctx.equipoId}/metadata`;
        const res = await window.apiFetch(`${baseUrl}?type=${ctx.docType}`);
        const data = await res.json();
        // Mientras esto venía de la red se pudo abrir OTRO documento: la respuesta vieja no
        // pinta nada. El mismo guard que usa openPdfPreview para las correcciones anexas.
        // Sin él, con la red lenta, los datos del documento anterior caían encima del panel
        // del nuevo — y si el nuevo estaba esperando su fecha de vencimiento, el repintado
        // se llevaba por delante su campo y cancelaba la subida (ver _pdfPedirVencEnPanel).
        if (_metaOtroDocumento(ctx)) return;
        if (data.success) {
            const info = data.data;
            let html = '';
            const commonInputStyle = "background: #282828; border: 1px solid #555; color: white; padding: 6px 8px; border-radius: 4px; width: 100%; box-sizing: border-box; font-size: 13px; height: 32px;";
            const labelStyle = "display: block; font-size: 12px; color: #cbd5e0; margin-bottom: 4px; font-weight: 600;";
            const containerStyle = "margin-bottom: 12px;";
            const disabledAttr = !window.CAN_UPDATE_INFO ? `disabled style="${commonInputStyle} opacity: 0.7; cursor: not-allowed;"` : `style="${commonInputStyle}"`;
            // Todas las fechas de este panel son de documentos que vencen: con PDF
            // cargado no se guardan vacias (lo exige tambien updateMetadata).
            const fechaReq = window.CAN_UPDATE_INFO ? 'required' : '';
            // Para lo que llega de la ficha o del PDF y va dentro de un value="...".
            const esc = window.escapeHtml;
            // Modulo auxiliares: campos propios del aux (no hay tabla
            // documentacion paralela). Propiedad => datos basicos;
            // certificado => fecha de vencimiento + datos basicos.
            if (ctx.module === 'auxiliar') {
                if (ctx.docType === 'propiedad') {
                    html += `
                    <div style="${containerStyle}"><label style="${labelStyle}">Serial</label><input type="text" name="serial" value="${esc(info.serial)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Código Interno</label><input type="text" name="codigo" value="${esc(info.codigo)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Tipo</label><input type="text" name="tipo" value="${esc(info.tipo)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Marca</label><input type="text" name="marca" value="${esc(info.marca)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Modelo</label><input type="text" name="modelo" value="${esc(info.modelo)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Capacidad</label><input type="text" name="capacidad" value="${esc(info.capacidad)}" ${disabledAttr} autocomplete="off"></div>
                    <div style="${containerStyle}"><label style="${labelStyle}">Año</label><input type="number" name="anio" value="${esc(info.anio)}" ${disabledAttr} autocomplete="off"></div>
                `;
                } else if (ctx.docType === 'certificado') {
                    html += `
                    <div style="${containerStyle}"><label style="${labelStyle}">Fecha Vencimiento</label><input type="date" name="fecha_vencimiento" value="${esc(info.fecha_vencimiento)}" ${disabledAttr} ${fechaReq} autocomplete="off"></div>
                `;
                }
                _metaPintar(container, html, ctx);
                return;
            }

            // De aqui abajo, documentos de EQUIPO. Los que VENCEN dejan su fecha para el final,
            // junto a la de emisión y en el orden en que ocurren (ver más abajo); los otros dos no
            // la tienen: la compraventa (adicional_2) no vence y el título de propiedad tampoco.
            // Antes el Certificado (adicional) solo la mostraba con categoría FLOTA LIVIANA y los
            // de FLOTA PESADA quedaban con el panel vacío; esa restricción ya no está.
            // La lista la dice el SERVIDOR (DocumentacionDeEquipo::VENCIMIENTO, publicada por el
            // layout), igual que TIPOS_CON_ANEXOS: escrita a mano aquí era una segunda copia de
            // algo que ya existe, y el día que allá se añada un documento que vence, esta se
            // quedaría diciendo lo de antes.
            const TIPOS_QUE_VENCEN = window.TIPOS_QUE_VENCEN || ['poliza', 'rotc', 'racda', 'adicional'];
            const vencimientoAlFinal = TIPOS_QUE_VENCEN.indexOf(ctx.docType) !== -1;
            // Póliza, ROTC, RACDA y BL: placa y serial de la ficha, para cotejarlos con el PDF.
            // Solo lectura y SIN name: no viajan al guardar ni los toman las pistas de Control
            // de Auditoría (se editan en el título).
            const verStyle = `${commonInputStyle} opacity: 0.7; cursor: default;`;
            const vehiculo = !info.vehiculo ? '' : `
                <div style="${containerStyle}"><label for="meta_ver_placa_${ctx.equipoId}" style="${labelStyle}">Placa</label><input type="text" id="meta_ver_placa_${ctx.equipoId}" value="${esc(info.vehiculo.placa)}" readonly tabindex="-1" style="${verStyle}"></div>
                <div style="${containerStyle}"><label for="meta_ver_chasis_${ctx.equipoId}" style="${labelStyle}">Serial Chasis</label><input type="text" id="meta_ver_chasis_${ctx.equipoId}" value="${esc(info.vehiculo.serial_chasis)}" readonly tabindex="-1" style="${verStyle}"></div>
            `;

            if (ctx.docType === 'embarque') {
                // Datos del BL. Salen del texto del PDF: van escapados (nunca como HTML).
                if (!('nro_bl' in info)) {
                    _metaPintar(container, '<p style="color:#cbd5e0;font-size:13px;text-align:center;margin:0;">Este equipo ya no tiene documento de embarque.</p>', ctx);
                    return;
                }
                const campo = (nombre, rotulo, tipo, extra) =>
                    `<div style="${containerStyle}"><label for="meta_${nombre}_${ctx.equipoId}" style="${labelStyle}">${rotulo}</label><input type="${tipo}" id="meta_${nombre}_${ctx.equipoId}" name="${nombre}" value="${esc(info[nombre])}" ${extra || ''} ${disabledAttr} autocomplete="off"></div>`;
                // Certificado de origen guardado como embarque: es de UN equipo y no tiene buque
                // ni unidades; esos campos no se muestran (el guardado solo toca los que llegan).
                html += info.certificado ? `
                ${vehiculo}
                ${campo('nro_bl', 'Nro. de control', 'text', 'maxlength="40"')}
                ${campo('fecha_embarque', 'Fecha de emisión', 'date')}
                ${campo('vin', 'Serial de este equipo', 'text', 'maxlength="40"')}
            ` : `
                <p style="color:#94a3b8;font-size:12px;margin:0 0 12px;">Datos de todo el embarque: lo que se guarde vale para sus ${esc(info.equipos)} equipo(s). El VIN es solo de este.</p>
                ${vehiculo}
                ${campo('nro_bl', 'Nro. BL', 'text', 'maxlength="40"')}
                ${campo('buque', 'Buque', 'text', 'maxlength="120"')}
                ${campo('fecha_embarque', 'Fecha del Embarque', 'date')}
                ${campo('unidades', 'Unidades', 'number', 'min="0" step="1"')}
                ${campo('vin', 'VIN de este equipo', 'text', 'maxlength="40"')}
            `;
                _metaPintar(container, html, ctx);
                return;
            }

            if (ctx.docType === 'propiedad') {
                html += `
                <div style="${containerStyle}"><label for="meta_nro_doc_${ctx.equipoId}" style="${labelStyle}">Nro. Documento</label><input type="text" id="meta_nro_doc_${ctx.equipoId}" name="nro_documento" value="${esc(info.nro_documento)}" ${disabledAttr} maxlength="100" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_titular_${ctx.equipoId}" style="${labelStyle}">Titular</label><input type="text" id="meta_titular_${ctx.equipoId}" name="titular" value="${esc(info.titular)}" ${disabledAttr} maxlength="150" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_placa_${ctx.equipoId}" style="${labelStyle}">Placa</label><input type="text" id="meta_placa_${ctx.equipoId}" name="placa" value="${esc(info.placa)}" ${disabledAttr} maxlength="20" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_marca_${ctx.equipoId}" style="${labelStyle}">Marca</label><input type="text" id="meta_marca_${ctx.equipoId}" name="marca" value="${esc(info.marca)}" ${disabledAttr} maxlength="50" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_modelo_${ctx.equipoId}" style="${labelStyle}">Modelo</label><input type="text" id="meta_modelo_${ctx.equipoId}" name="modelo" value="${esc(info.modelo)}" ${disabledAttr} maxlength="50" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_chasis_${ctx.equipoId}" style="${labelStyle}">Serial Chasis</label><input type="text" id="meta_chasis_${ctx.equipoId}" name="serial_chasis" value="${esc(info.serial_chasis)}" ${disabledAttr} maxlength="100" autocomplete="off"></div>
                <div style="${containerStyle}"><label for="meta_motor_${ctx.equipoId}" style="${labelStyle}">Serial Motor</label><input type="text" id="meta_motor_${ctx.equipoId}" name="serial_motor" value="${esc(info.serial_motor)}" ${disabledAttr} maxlength="100" autocomplete="off"></div>
            `;
            } else if (ctx.docType === 'poliza') {
                let datalistOptions = '';
                let currentInsurerName = '';
                if (info.insurers) {
                    info.insurers.forEach(ins => {
                        datalistOptions += `<option value="${esc(ins.NOMBRE_ASEGURADORA)}">`;
                        if (ins.ID_SEGURO == info.id_seguro) currentInsurerName = ins.NOMBRE_ASEGURADORA;
                    });
                }
                // La aseguradora va ARRIBA (pedido del cliente): es de quién es la póliza, el dato
                // que se busca primero. Las fechas van al final, con el resto, en su orden natural.
                html += `
                <div style="${containerStyle}">
                    <label for="meta_aseguradora_${ctx.equipoId}" style="${labelStyle}">Aseguradora <small style="color:#94a3b8;font-weight:400;">(Seleccionar o escribir nueva)</small></label>
                    <input type="text" id="meta_aseguradora_${ctx.equipoId}" name="nombre_aseguradora" list="insurersList_${ctx.equipoId}" value="${esc(currentInsurerName)}" placeholder="Escriba o seleccione..." ${disabledAttr} autocomplete="off">
                    <datalist id="insurersList_${ctx.equipoId}">${datalistOptions}</datalist>
                </div>
            `;
            }
            // La placa y el serial (vehiculo, arriba), debajo de la aseguradora y antes de las fechas.
            html += vehiculo;
            // Las FECHAS, al final y en el orden en que ocurren: primero se emite el documento y
            // después vence. Estaban al revés —vencimiento arriba del todo y emisión al final,
            // con la aseguradora en medio— y se leía dando saltos (pedido del cliente).
            //
            // La de emisión la manda el servidor solo para los documentos que la tienen (título,
            // póliza, ROTC y RACDA). Siempre a la vista, para ponerla a mano si la verificación no
            // la sacó del PDF. Opcional: no toda hoja la trae.
            if ('fecha_emision' in info) {
                html += `<div style="${containerStyle}"><label for="meta_fec_emi_${ctx.equipoId}" style="${labelStyle}">Fecha de Emisión</label><input type="date" id="meta_fec_emi_${ctx.equipoId}" name="fecha_emision" value="${esc(info.fecha_emision)}" ${disabledAttr} autocomplete="off"></div>`;
            }
            if (vencimientoAlFinal) {
                html += `<div style="${containerStyle}"><label for="meta_fec_venc_${ctx.equipoId}" style="${labelStyle}">Fecha Vencimiento</label><input type="date" id="meta_fec_venc_${ctx.equipoId}" name="fecha_vencimiento" value="${esc(info.fecha_vencimiento)}" ${disabledAttr} ${fechaReq} autocomplete="off"></div>`;
            }
            _metaPintar(container, html, ctx);
        }
    } catch (e) {
        console.error(e);
        // Un fallo de la petición VIEJA tampoco pisa el panel del documento que hay ahora.
        if (!_metaOtroDocumento(ctx)) container.innerHTML = '<span style="color:#fc8181;">Error al cargar datos.</span>';
    } finally {
        // Ni le apaga el cargador: el panel de ahora puede seguir esperando el suyo.
        if (!_metaOtroDocumento(ctx)) {
            if (loader) loader.style.display = 'none';
            if (form) form.style.opacity = '1';
        }
    }
};

window.saveMetadata = async function (e) {
    e.preventDefault();
    if (!window.CAN_UPDATE_INFO) {
        window.toast('No tienes permisos para actualizar', 'error');
        return;
    }
    // Con un documento esperando su fecha, este mismo botón es el que lo CARGA: sube el PDF
    // y su vencimiento de una vez. Si falta la fecha, avisa y no manda nada. Guardar los
    // datos por su cuenta no tendría sentido aquí: serían los del documento que se va a
    // reemplazar (ver _pdfPedirVencEnPanel).
    if (_pdfGuardarCargaPendiente()) return;
    // Hay un PDF subiendo desde el visor: el panel todavía es el del documento VIEJO y
    // guardar ahora le escribiría la fecha NUEVA a él (si la subida falla, se quedaría así).
    // Esta guarda cubre el botón y el Enter del teclado hasta que termine (_pdfFinDeSubida).
    if (_pdfSubidaEnCurso) {
        window.toast('Espera a que termine de subir el documento.', 'info');
        return;
    }
    const ctx = window.currentPdfContext;
    const btn = document.getElementById('btnSaveMeta');
    const originalHTML = btn.innerHTML;
    // Un spinner que gira mientras dura TODO el guardado, también lo que quien escuche
    // 'vidalsa:metadata-guardada' haga después (ver `esperar` abajo).
    btn.innerHTML = '<span class="spinner-circle" style="width:14px;height:14px;margin:0;border-width:2px;border-color:rgba(255,255,255,.35);border-top-color:#fff;"></span> Guardando...';
    btn.disabled = true;
    try {
        const formData = new FormData(e.target);
        formData.append('doc_type', ctx.docType);
        // El BL es de todo el embarque: van solo los campos que se tocaron (defaultValue es lo
        // que se pinto al abrir), para no devolverle a su valor viejo lo que otro corrigio.
        if (ctx.docType === 'embarque') {
            Array.from(e.target.elements).forEach(el => {
                if (el.name && el.value === el.defaultValue) formData.delete(el.name);
            });
        }
        const saveUrl = ctx.module === 'auxiliar'
            ? `/admin/equipos-auxiliares/${ctx.equipoId}/update-metadata`
            : `/admin/equipos/${ctx.equipoId}/update-metadata`;
        const res = await window.apiFetch(saveUrl, {
            method: 'POST',
            body: formData
        });
        const data = await res.json();
        if (data.success) {
            // Aviso de "guardado", igual que el de pintado (ver loadMetadata). Se puede CANCELAR:
            // quien lo escuche y se haga cargo (la revision a mano de Control de Auditoria, que
            // da su propio aviso al terminar) llama a preventDefault y aqui no se repite otro.
            // Dos avisos seguidos, uno encima del otro, se veian saltar.
            // `esperar(promesa)`: quien siga trabajando tras el guardado (la revision a mano marca
            // la fila como revisada en otra peticion) deja el boton girando hasta que termine.
            // Sin esto el boton volvia a "Guardar" y el visor se quedaba quieto un buen rato
            // sin decir nada: parecia que no guardaba.
            // `sinCambios`: la ficha ya decia eso (p. ej. en la revision a mano se dejo la opcion
            // de la ficha). Tambien se avisa: la revision da la fila por revisada igual.
            const espera = [];
            const seguir = document.dispatchEvent(new CustomEvent('vidalsa:metadata-guardada', {
                cancelable: true,
                detail: { equipoId: ctx.equipoId, docType: ctx.docType, module: ctx.module || 'equipo',
                          sinCambios: !!data.sin_cambios, esperar: (p) => espera.push(p) },
            }));
            if (data.sin_cambios) {
                if (seguir) window.toast(data.message, 'info');
                if (espera.length) await Promise.allSettled(espera);
                return;
            }
            if (seguir) window.toast('Datos actualizados correctamente', 'success');
            // Modulo auxiliares: refresca la tabla y termina (no aplica el
            // flujo de showDetailsImproved/activeEquipoButton del modulo equipos).
            if (ctx.module === 'auxiliar') {
                if (typeof window.cargarAuxiliares === 'function') window.cargarAuxiliares();
                return;
            }
            // Solo si ese boton SIGUE en la pagina. activeEquipoButton es global y sobrevive
            // a la navegacion sin recarga: si se viene de Equipos y el visor se abre desde
            // otro sitio (Control de Auditoria -> Documentos), apunta a un boton que ya no
            // existe, showDetailsImproved revienta y el catch de abajo avisaba "No se
            // pudieron guardar los cambios" cuando SI se habian guardado. Es el mismo
            // guardia que ya usa la subida de documentos (btnFPAlive).
            const btnVivo = window.activeEquipoButton && document.body.contains(window.activeEquipoButton);
            if (btnVivo) {
                const d = window.activeEquipoButton.dataset;
                const eqId = d.equipoId;
                const cache = (window.equiposData && eqId) ? window.equiposData[eqId] : null;
                // showDetailsImproved hace d = {...dataset, ...equiposData[id]} y equiposData
                // PISA al dataset. Por eso aplicamos los cambios a AMBOS: si solo tocáramos el
                // dataset, la fecha nueva quedaría tapada por la vieja del cache (síntoma: había
                // que recargar la página — se notaba sobre todo en el Certificado/adicional).
                const aplicar = (obj) => {
                    if (!obj) return;
                    if (ctx.docType === 'propiedad') {
                        obj.nroDoc = formData.get('nro_documento'); obj.titular = formData.get('titular');
                        obj.placa = formData.get('placa'); obj.marca = formData.get('marca');
                        obj.modelo = formData.get('modelo'); obj.chasis = formData.get('serial_chasis');
                        obj.motorSerial = formData.get('serial_motor');
                    } else {
                        // Misma fuente de verdad (DOC_FIELD_MAP.vencKey) que subida/borrado.
                        const vk = (window.DOC_FIELD_MAP && window.DOC_FIELD_MAP[ctx.docType]) ? window.DOC_FIELD_MAP[ctx.docType].vencKey : null;
                        if (vk) obj[vk] = formData.get('fecha_vencimiento');
                        if (ctx.docType === 'poliza') obj.seguro = formData.get('nombre_aseguradora');
                    }
                };
                aplicar(d);
                aplicar(cache);
                showDetailsImproved(window.activeEquipoButton);
            }
            if (typeof window.refreshDashboardAlerts === 'function') window.refreshDashboardAlerts();
            if (espera.length) await Promise.allSettled(espera);
        } else {
            // El motivo que da el servidor (p.ej. "La fecha de vencimiento es obligatoria."),
            // no uno generico que no dice que corregir.
            window.toast(data.message || 'Error: No se pudieron guardar los cambios', 'error');
        }
    } catch (error) {
        console.error(error);
        window.toast('Error: No se pudieron guardar los cambios', 'error');
    } finally {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
    }
};

window.closePdfPreview = function () {
    // Hay un documento elegido esperando su fecha: cerrar el visor es DESISTIR. Se cancela
    // la carga —no se sube nada— y vuelve a la pantalla el documento que había. Esa es la
    // forma de echarse atrás desde que el panel usa el botón de guardar de siempre y ya no
    // tiene un "Cancelar" propio (ver _pdfPedirVencEnPanel). Sin fecha nunca se sube nada,
    // ni por aquí ni por ningún otro lado.
    if (window._pdfVencPendiente) {
        // NO se cierra sin más. El documento que vence NECESITA su fecha, y cerrar de un clic
        // hacía perder la carga sin que se notara — el aviso pasaba desapercibido y el usuario
        // creía que el PDF había quedado subido. Ahora hay que decidirlo a propósito: o se pone
        // la fecha, o se dice expresamente que se descarta.
        // MISMO criterio que _pdfGuardarCargaPendiente: mientras el panel no se haya
        // repintado, lo que se ve es el documento ANTERIOR con SU fecha. Sin esta guarda,
        // reemplazar un documento que ya tenía fecha y cerrar enseguida leía esa fecha vieja,
        // daba por hecho que estaba todo puesto y descartaba la carga SIN preguntar — justo
        // lo que este bloque existe para evitar. Si el panel no está listo tampoco se cierra:
        // se avisa de que espere. Que el panel no llegue NUNCA lo cubre el reloj de
        // PDF_VENC_ESPERA_PANEL_MS (15 s), que suelta la espera solo y avisa; aquí no hace
        // falta prever ese caso.
        const panelListo = !!window._pdfVencPendiente.panelListo;
        const campo = panelListo
            ? document.querySelector('#metaFieldsContainer input[name="fecha_vencimiento"]')
            : null;
        if (!panelListo || (campo && !campo.value)) {
            // SIN FECHA NO SE CIERRA. Antes esto salía por window.confirm() —el cuadro gris
            // del navegador, con su "127.0.0.1:8000 dice"— y su botón Aceptar descartaba el
            // documento de un clic. Un aviso del sistema no puede pedirse con el diálogo del
            // navegador: ni se parece al resto, ni se puede leer con calma, y el botón que
            // destruye la carga es el que está puesto por defecto.
            // Primer intento de cerrar: solo el aviso, el visor se queda donde está.
            // Puede no haber campo todavía: el panel con los datos llega un instante después.
            if (!window._pdfVencPendiente.insistio) {
                // Solo cuenta como "ya avisado" si el aviso fue el de la FECHA. Mientras el
                // panel no esta, lo que se dice es "espera", y eso no puede gastar el turno:
                // si lo gastara, el primer clic con el campo ya a la vista saltaria directo
                // al modal de descartar sin haber avisado nunca de lo que falta.
                if (campo) {
                    window._pdfVencPendiente.insistio = true;
                    _pdfAvisarFaltaVencimiento(campo);
                } else {
                    window.toast('Espera a que se abran los datos del documento.', 'info');
                }
                return;
            }
            // Ya avisado: se vuelve a señalar el campo antes de ofrecer descartar.
            _pdfAvisarFaltaVencimiento(campo);
            // Si insiste, se le ofrece descartar — con el modal del SISTEMA, no el del
            // navegador, y con el botón de destruir nombrado por lo que hace. Es la salida
            // del caso normal: el panel llegó, el campo está ahí y el usuario NO quiere poner
            // la fecha (eligió el documento por error, o no la tiene a mano).
            window.confirmarAccion({
                type:        'warning',
                title:       'Falta la fecha de vencimiento',
                message:     'Sin la fecha, este documento <b>no se puede cargar</b>.<br><br>'
                           + '¿Descartas el documento y cierras el visor?',
                confirmText: 'Descartar',
                cancelText:  'Poner fecha',
            }, function () {
                window.toast('Carga cancelada: el documento no se subió.', 'info');
                _pdfCerrarPendiente(null);
            });
            return;
        }
        window.toast('Carga cancelada: el documento no se subió.', 'info');
        _pdfCerrarPendiente(null);
        return;
    }
    const modal = document.getElementById('pdfPreviewModal');
    _pdfSoltarBlobLocal(null);
    _pdfLimpiarLienzoMovil();
    const iframe = document.getElementById('pdfPreviewFrame');
    if (modal) modal.classList.remove('active');
    // Para quien haya dejado algo colgado del visor abierto (ver 'vidalsa:metadata-pintada').
    document.dispatchEvent(new CustomEvent('vidalsa:pdf-cerrado'));
    if (iframe) {
        // Un iframe NUEVO y vacío (_pdfRenovarVisorIzq) en vez de iframe.src = 'about:blank':
        // el viejo sale de la página y con él la memoria del PDF, sin dejar un paso en el
        // historial. Cambiarle el src contaba como una navegación más, y en el teléfono el
        // gesto Atrás se gastaba en deshacerla sin que se viera nada ("Atrás no funciona").
        // Si no se puede reemplazar, 'about:blank' y no '': la cadena vacía se resolvería
        // contra la URL de la página y el iframe se pondría a cargarla entera.
        const vacio = _pdfRenovarVisorIzq(null);
        if (!vacio) iframe.src = 'about:blank';
        // El desenfoque se limpia aqui tambien: cerrar a mitad de carga dejaba
        // el filtro puesto sobre un iframe que ya no se ve, y lo heredaba la
        // apertura siguiente antes de que su propio reset entrara.
        (vacio || iframe).style.filter = '';
        (vacio || iframe).style.opacity = '0';
    }
    // Y los temporizadores y la vista previa de la carga, que si no seguirían vivos
    // sobre un visor ya cerrado.
    _pdfCancelarCargaIzq();
    // La barra de correcciones tambien se cierra: dejaba _pdfAnexoCtx apuntando al
    // ultimo equipo+tipo visto, y ese contexto sobrevivia al cierre. Es la otra mitad
    // del guard de openPdfPreview — con el visor cerrado no hay documento delante, asi
    // que no debe quedar ningun destino al que anexar.
    if (typeof window._pdfOcultarAnexos === 'function') window._pdfOcultarAnexos();

    // Devolver el fondo EXACTAMENTE a como estaba antes de abrir el visor (ver openPdfPreview):
    // bloqueado si se abrió desde un modal/alertas que sigue abierto detrás, o libre si se
    // abrió desde una página. Fallback a restaurarScrollFondo si por algo no se guardó.
    if (window._pdfOverflowPrev) {
        document.documentElement.style.overflow = window._pdfOverflowPrev.html;
        document.body.style.overflow = window._pdfOverflowPrev.body;
        window._pdfOverflowPrev = null;
    } else {
        window.restaurarScrollFondo();
    }
};


// Borrado de PDF desde el modal de preview. Borra del Google Drive Y de la BD.
// Por ahora solo soporta el modulo 'equipo'; auxiliares no implementado todavia.
// OJO: sigue usando confirm() del navegador. El motivo que habia escrito aqui —que
// #standardModal queda detras del visor— NO es cierto: el visor es .modal-overlay-front
// (z-index 10001) y #standardModal va a 1000001, por encima a proposito (lo dice
// estilos_globales.css y lo usa ya closePdfPreview para preguntar por la fecha). Queda
// pendiente migrarlo a confirmarAccion para que las dos acciones destructivas de esta
// misma cabecera no salgan con cuadros distintos.
/**
 * Borra el documento del visor.
 *
 * @param {string} [cual] Cual de los dos, cuando hay dos a la vista:
 *   'principal'  — el de la izquierda (el documento sin corregir)
 *   'correccion' — la correccion que se esta viendo a la derecha
 *   sin valor    — se deduce de lo que hay abierto (el boton de la cabecera)
 *
 * El parametro existe porque comparando NO se puede deducir: los dos documentos estan en
 * pantalla al mismo tiempo, y hasta ahora el unico boton miraba cual estaba "activo" —que
 * comparando es siempre el principal—, asi que pulsarlo con una correccion delante borraba
 * el documento bueno. Cada panel tiene ahora su propio boton y dice cual es el suyo.
 */
window.deletePdfFromPreview = async function (cual) {
    if (!window.CAN_DELETE_DOCS) {
        window.toast('No tienes permisos para eliminar documentos.', 'error');
        return;
    }
    // Con un documento sin cargar delante, este botón borraría el documento REAL del equipo
    // mientras el usuario cree estar mirando el nuevo. Su botón ya se esconde durante la
    // espera (_pdfAccionesVisor); esto cubre cualquier otra forma de llegar aquí.
    if (window._pdfVencPendiente) {
        window.toast('Termina de cargar el documento nuevo (o cancélalo) antes de borrar.', 'info');
        return;
    }
    const ctx = window.currentPdfContext;
    if (!ctx || !ctx.equipoId || !ctx.docType) {
        window.toast('Contexto de documento no disponible.', 'error');
        return;
    }

    // Estando en una corrección, el botón borra LA CORRECCIÓN, no el documento
    // principal. Antes borraba siempre el principal —solo miraba currentPdfContext,
    // que no cambia al saltar de pestaña—, así que quien quisiera deshacer una
    // corrección se llevaba por delante el documento bueno.
    let correccion = null;
    if (cual === 'correccion') {
        // Panel derecho: la correccion que ese panel esta mostrando.
        correccion = window._pdfComparaAnexoDer || null;
    } else if (cual !== 'principal') {
        correccion = window._pdfCorreccionAbierta ? window._pdfCorreccionAbierta() : null;
    }
    if (correccion) {
        if (!window.confirm('¿Eliminar el anexo "' + (correccion.etiqueta || _ROTULO_ANEXO) +
            '"?\n\nEl documento principal NO se toca. Esta acción no se puede deshacer.')) return;

        const btnC = document.getElementById('pdfDeleteBtn');
        if (btnC) btnC.disabled = true;
        _pdfTaparVisor('Eliminando corrección...');
        try {
            const r = await window.apiFetch('/admin/equipos/' + ctx.equipoId + '/anexos/' + correccion.id, {
                method: 'DELETE',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            });
            const d = await r.json().catch(() => ({}));
            if (r.ok && d.success) {
                window.toast(d.message || 'Corrección eliminada.', 'success');
                // Del mapa en memoria se quita SOLO la correccion borrada, en vez de
                // tirar la entrada entera. Asi la reapertura sabe —sin esperar al
                // servidor— si todavia quedan correcciones, y puede pedirle al visor los
                // parametros de la vista partida de entrada (ver _pdfAbrePartido). Con el
                // mapa vacio abria en modo lectura y la comparacion llegaba despues a
                // renavegar encima de la carga, que es lo que dejaba el original en negro.
                const mapaEq = window._anexosPorEquipo[ctx.equipoId];
                if (mapaEq && Array.isArray(mapaEq[ctx.docType])) {
                    mapaEq[ctx.docType] = mapaEq[ctx.docType].filter(a => String(a.id) !== String(correccion.id));
                }
                const principal = window._pdfAnexoCtx ? window._pdfAnexoCtx.principal : null;
                if (principal) {
                    window._pdfAnexoCtx = null;   // que _pdfPintarAnexos lo rearme desde cero
                    // Sin rodeos: openPdfPreview estrena el iframe, asi que reabrir el
                    // mismo documento que ya estaba puesto vuelve a pintarlo igual (es el
                    // mismo equipo: el atajo de mismoPdf, solo entre equipos, no aplica).
                    window.openPdfPreview(principal, ctx.docType, ctx.label, ctx.equipoId, null, true, 'equipo');
                } else {
                    window.closePdfPreview();
                }
            } else {
                window.toast(d.message || 'No se pudo eliminar la corrección.', 'error');
            }
        } catch (e) {
            window.toast('Error de red al eliminar la corrección.', 'error');
        } finally {
            if (btnC) btnC.disabled = false;
            _pdfTaparVisor(null);
        }
        return;
    }
    // Borrando el PRINCIPAL: si tiene correcciones, no. Borrarlo las dejaria sin forma de
    // abrirse —el visor entra por el enlace del documento— y desde fuera pareceria que se
    // borraron las dos. El servidor lo rechaza igual (409); esto ahorra el viaje, y sobre
    // todo el confirm() de una accion que no se va a hacer.
    //
    // Se pregunta ANTES por _pdfAdmiteAnexos y no se mira el mapa a pelo: los AUXILIARES
    // abren el visor pasando su id en el hueco del equipo, y 156 de los 168 comparten id
    // con un ID_EQUIPO real. Sin este filtro, borrar el documento de un auxiliar se
    // bloquearia por las correcciones de OTRO equipo que nada tiene que ver.
    const _admiteCorr = typeof window._pdfAdmiteAnexos === 'function'
        && window._pdfAdmiteAnexos(ctx.module, ctx.equipoId, ctx.docType);
    const _listaCorr = _admiteCorr
        ? ((((window._anexosPorEquipo || {})[ctx.equipoId]) || {})[ctx.docType] || [])
        : [];
    if (_listaCorr.length) {
        window.toast(
            _listaCorr.length === 1
                ? 'Este documento tiene 1 corrección anexa. Elimínala primero (con su propio botón, en su panel) y después el documento.'
                : 'Este documento tiene ' + _listaCorr.length + ' correcciones anexas. Elimínalas primero (cada una con su propio botón, en su panel) y después el documento.',
            'error'
        );
        return;
    }

    if (ctx.module === 'auxiliar') {
        if (!window.confirm('¿Eliminar este documento?\n\nEsta acción NO se puede deshacer.')) return;
        const btnAux = document.getElementById('pdfDeleteBtn');
        if (btnAux) btnAux.disabled = true;
        _pdfTaparVisor('Eliminando documento...');
        try {
            const r = await window.apiFetch(`/admin/equipos-auxiliares/${ctx.equipoId}/delete-doc?doc_type=${encodeURIComponent(ctx.docType)}`, {
                method: 'DELETE',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            });
            const d = await r.json().catch(() => ({}));
            if (r.ok && d.success) {
                window.toast(d.message || 'Documento eliminado.', 'success');
                // Actualizar la cache + icono del modal de detalles (a "Subir"/cloud_upload)
                // EN VIVO: el modal de detalles queda abierto detrás del visor, así que al
                // cerrar el visor ya muestra el estado correcto sin recargar la página.
                if (typeof window.syncAuxDocCache === 'function') window.syncAuxDocCache(ctx.equipoId, ctx.docType, null);
                const modal = document.getElementById('pdfPreviewModal');
                if (modal) modal.classList.remove('active');
                if (typeof window.cargarAuxiliares === 'function') window.cargarAuxiliares(); // refresca la lista
            } else {
                window.toast(d.message || 'No se pudo eliminar el documento.', 'error');
            }
        } catch (e) {
            window.toast('Error de red al eliminar el documento.', 'error');
        } finally {
            _pdfTaparVisor(null);
            if (btnAux) btnAux.disabled = false;
        }
        return;
    }

    const confirmed = window.confirm(
        '¿Eliminar este documento del Google Drive y de la base de datos?\n\nEsta acción NO se puede deshacer.'
    );
    if (!confirmed) return;

    const btn = document.getElementById('pdfDeleteBtn');
    if (btn) btn.disabled = true;
    // Este borrado es el mas largo de los tres: ademas de la fila, quita el archivo del
    // Drive. Se tapa el VISOR, que es donde esta mirando el usuario, en vez de la
    // pantalla entera con el preloader blanco.
    _pdfTaparVisor('Eliminando documento...');

    try {
        // getCsrf() ya cubre el <meta> y el input _token de un form Blade;
        // solo si NINGUNO existe no hay con que firmar el DELETE.
        const csrfTok = window.getCsrf();
        if (!csrfTok) {
            window.toast('Token CSRF no disponible. Recarga la página.', 'error');
            return;
        }
        // doc_type como query param: la ruta es DELETE, asi que enviamos
        // los datos en la URL para evitar problemas con bodies en DELETE
        // (algunos middlewares y proxies los strippean).
        const res = await window.apiFetch(`/admin/equipos/${ctx.equipoId}/delete-doc?doc_type=${encodeURIComponent(ctx.docType)}`, {
            method: 'DELETE',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        });
        const data = await res.json().catch(() => ({}));

        if (res.ok && data.success) {
            window.toast(data.message || 'Documento eliminado.', 'success');

            // ── Sincronizar la UI in-memory para que NO haya que recargar la pagina ──
            // 1) Limpiar campos en el dataset del boton del listado (icono de PDF cargado).
            // 2) Limpiar campos en window.equiposData[id] (cache JS de la tabla, lo usa el AJAX paginado).
            // 3) Re-renderizar el modal de detalles si esta abierto.
            const equipoIdNum = ctx.equipoId;
            const activeBtn = window.activeEquipoButton;
            if (typeof window.clearDocFields === 'function') {
                if (activeBtn && activeBtn.dataset) {
                    window.clearDocFields(activeBtn.dataset, ctx.docType);
                }
                if (window.equiposData && window.equiposData[equipoIdNum]) {
                    window.clearDocFields(window.equiposData[equipoIdNum], ctx.docType);
                }
            }
            // La purga de la cache de anexos va SUELTA, por el mismo motivo que en
            // uploadDocumentFromPreview: clearDocFields la hace de paso, pero solo corre
            // dentro de los dos if de arriba, y el visor tambien se abre desde
            // /admin/historial-documentos y desde las alertas del tablero, donde no hay
            // boton activo ni entrada en equiposData. Sin esto, _anexosPorEquipo se
            // quedaba con las correcciones marcadas vigente:true colgando de un principal
            // que acaba de dejar de existir.
            if (equipoIdNum && typeof window.olvidarAnexosEquipo === 'function') {
                window.olvidarAnexosEquipo(equipoIdNum);
            }

            window.closePdfPreview();

            // Si el modal de detalles esta abierto, re-renderizarlo con los datos
            // ya limpiados para que el icono "PDF cargado" desaparezca al instante.
            const detailsModal = document.getElementById('detailsModal');
            const detailsOpen = detailsModal && detailsModal.classList.contains('active');
            if (detailsOpen && activeBtn && typeof window.showDetailsImproved === 'function') {
                try { window.showDetailsImproved(activeBtn); } catch (_) { /* noop */ }
            }

            // Refrescar el resto de vistas que pueden estar mostrando el documento.
            if (typeof window.refreshDashboardAlerts === 'function') window.refreshDashboardAlerts();
            if (typeof window.loadHistorialDocumentos === 'function') window.loadHistorialDocumentos();
        } else {
            const msg = (data && data.message) ? data.message : `Error HTTP ${res.status}`;
            window.toast(msg, 'error');
            console.error('deletePdfFromPreview: backend rechazo', res.status, data);
        }
    } catch (e) {
        console.error('deletePdfFromPreview: excepcion de red', e);
        window.toast('Error de red al eliminar el documento.', 'error');
    } finally {
        if (btn) btn.disabled = false;
        _pdfTaparVisor(null);
    }
};

// ── El vencimiento se pide DENTRO del visor ─────────────────────────────────────────────
// Un documento que vence no se sube sin su fecha. Antes esa fecha se pedía en un cuadrito
// aparte, encima del visor, repitiendo el campo "Fecha Vencimiento" que el panel "Editar
// Datos del Documento" ya tiene al lado. Ahora el PDF elegido se abre en el visor y la fecha
// se escribe EN ESE campo, copiándola del documento que se está viendo. Manda el formulario
// de siempre: el botón azul pasa a decir "Cargar documento" y, si se pulsa sin fecha, avisa
// y no manda nada. Cerrar el visor cancela la carga (ver closePdfPreview).
//
// _pdfVencPendiente es el estado de esa espera: la promesa a resolver, el PDF local que se
// está enseñando, el rótulo limpio del documento y a qué volver si se cancela.
window._pdfVencPendiente = null;

// Lo que hace falta para deshacer la pantalla si la subida que salió de esa espera falla.
// Se llena al confirmar la fecha y lo consume _pdfFinDeSubida.
let _pdfSubidaEnCurso = null;

// Tope de espera a que el panel de datos pinte su campo de fecha. Generoso a propósito: el
// panel sale a la red a buscar los datos del documento, y en obra esa consulta tarda.
const PDF_VENC_ESPERA_PANEL_MS = 15000;

/** El rótulo que lleva la cabecera mientras el documento está a la vista pero sin subir. */
const _pdfRotuloSinCargar = (label) => (label || 'Documento') + ' · SIN CARGAR';

/**
 * Enseña en el visor el PDF que se acaba de elegir y espera a que escriban su vencimiento
 * en el campo del panel de datos.
 *
 * @param {File}   file  El PDF elegido, todavía sin subir.
 * @param {Object} opts  { type, label, equipoId, module, uploadUrl }
 * @returns {Promise<string|null>} aaaa-mm-dd, o null si se canceló (no se sube nada).
 */
window.pedirVencimientoEnVisor = function (file, opts) {
    return new Promise(function (resolve) {
        const modal    = document.getElementById('pdfPreviewModal');
        const descarga = document.getElementById('pdfDownloadBtn');

        // Elegir OTRO archivo sin haber cerrado la espera anterior: la de antes se suelta
        // aquí (su promesa se resuelve sin subir nada) y esta hereda lo suyo. Sin esto la
        // primera promesa quedaba viva para siempre, y el "documento al que volver" pasaba a
        // ser el PDF local de la anterior —ya soltado de memoria—, así que cancelar dejaba
        // el visor en blanco.
        const anterior = window._pdfVencPendiente;
        if (anterior) _pdfSoltarEspera(anterior, null);

        // A qué documento volver si se cancela: el que estuviera a la vista. Sin esto,
        // cancelar un reemplazo dejaba en pantalla el PDF local que ya no va a subirse.
        const previo = anterior ? anterior.previo
            : ((modal && modal.classList.contains('active') && descarga && descarga.dataset.url)
                ? { url: descarga.dataset.url, ctx: Object.assign({}, window.currentPdfContext) }
                : null);
        // El rótulo LIMPIO, sin el "· SIN CARGAR" de una vuelta anterior: viaja al contexto
        // del visor, al nombre del archivo que descarga y a la pestaña del documento.
        const label = (anterior && anterior.label) || opts.label || 'Documento';

        const blobUrl = URL.createObjectURL(file);
        _pdfSoltarBlobLocal(blobUrl);
        _pdfBlobLocal = blobUrl;
        const pendiente = { resolve: resolve, blobUrl: blobUrl, previo: previo, label: label,
                            nombre: file.name, resuelto: false };
        window._pdfVencPendiente = pendiente;

        // Las redes de seguridad se arman ANTES de abrir: si openPdfPreview reventara a
        // mitad, el visor se quedaría cerrado con llave y sin nada que lo suelte.
        // 1) En el teléfono el panel de datos no se despliega solo (openPdfPreview solo lo
        //    abre en escritorio, a los 400 ms). Aquí hace falta siempre: es donde está el
        //    campo. Y de paso la cabecera dice que ese documento todavía no está cargado.
        setTimeout(function () {
            if (window._pdfVencPendiente !== pendiente) return;
            const titulo = document.getElementById('pdfPreviewTitle');
            if (titulo) titulo.innerText = _pdfRotuloSinCargar(label);
            const panel = document.getElementById('pdfMetadataPanel');
            const cerrado = panel && (!panel.style.width || panel.style.width === '0' || panel.style.width === '0px');
            if (cerrado && typeof window.pdfAlternarDatos === 'function') window.pdfAlternarDatos();
        }, 450);
        // 2) Si el panel no llega a pintarse (se cayó la red, el equipo ya no existe), se
        //    suelta la espera SIN subir nada. Mira SU propia espera, no "la que haya": si ya
        //    se resolvió y empezó otra, el reloj de la anterior no se la lleva por delante.
        setTimeout(function () {
            if (window._pdfVencPendiente !== pendiente) return;
            // Si el campo ya está pedido (el panel se pintó para ESTE documento), no hay nada
            // que rescatar. No basta con que exista un campo de fecha: al reemplazar desde el
            // visor el panel del documento anterior ya tiene uno.
            if (pendiente.panelListo) return;
            window.toast('No se pudieron abrir los datos del documento. Vuelve a intentarlo.', 'error');
            _pdfCerrarPendiente(null);
        }, PDF_VENC_ESPERA_PANEL_MS);

        try {
            window.openPdfPreview(blobUrl, opts.type, label, opts.equipoId,
                opts.uploadUrl || '', false, opts.module || 'equipo');
        } catch (e) {
            console.error('pedirVencimientoEnVisor: no se pudo abrir el visor', e);
            window.toast('No se pudo abrir el documento para cargarlo.', 'error');
            _pdfCerrarPendiente(null);
        }
    });
};

/**
 * Apaga o enciende las acciones de la cabecera del visor mientras hay un documento sin
 * cargar delante. Solo las esconde y las devuelve a como estaban: quién puede verlas lo
 * deciden openPdfPreview (según el documento) y los permisos del Blade, y eso no se toca.
 */
function _pdfAccionesVisor(encender) {
    ['pdfDownloadBtn', 'pdfPrintBtn', 'pdfUpdateLabel', 'pdfDeleteBtn', 'pdfAnexarZona', 'pdfAnexosBar']
        .forEach(function (id) {
            const el = document.getElementById(id);
            if (!el) return;
            if (!encender) {
                if (el.dataset.displayPrevio === undefined) el.dataset.displayPrevio = el.style.display || '';
                el.style.display = 'none';
            } else if (el.dataset.displayPrevio !== undefined) {
                el.style.display = el.dataset.displayPrevio;
                delete el.dataset.displayPrevio;
            }
        });
}

// El campo solo existe cuando loadMetadata termina de pintar el panel, y openPdfPreview lo
// vuelve a pintar en cada apertura: se engancha a su aviso en vez de adivinar el momento.
document.addEventListener('vidalsa:metadata-pintada', function () {
    if (window._pdfVencPendiente) _pdfPedirVencEnPanel();
});

// Deja el panel pidiendo el vencimiento del documento que se acaba de elegir: el campo,
// vacío y enfocado, y el botón azul de siempre ("Guardar Cambios") como el que carga.
//
// SIN cartel de aviso ni botones propios: el usuario pidió que fuera el formulario de
// siempre. Si se pulsa Guardar sin fecha salta _pdfAvisarFaltaVencimiento y no se sube
// nada; para desistir se cierra el visor, que pide confirmación y cancela la carga.
function _pdfPedirVencEnPanel() {
    const pend = window._pdfVencPendiente;
    const cont = document.getElementById('metaFieldsContainer');
    if (!pend || !cont) return;

    const campo = cont.querySelector('input[name="fecha_vencimiento"]');
    // El panel se pintó pero sin campo de fecha (el equipo ya no existe, o el documento no
    // es de los que vencen): no hay dónde escribirla, y el servidor rechazaría la subida
    // igualmente. Se cancela avisando, en vez de dejar el visor trabado.
    if (!campo) {
        window.toast('Este documento no tiene campo de vencimiento: no se puede cargar así.', 'error');
        _pdfCerrarPendiente(null);
        return;
    }

    // Vacío a propósito: la fecha es la del documento NUEVO, y heredar la del anterior sin
    // mirarlo es justo el error que este paso evita.
    campo.value = '';
    campo.disabled = false;
    campo.style.borderColor = '#f6ad55';
    // Desde aquí el campo es el del documento NUEVO (ver _pdfGuardarCargaPendiente).
    pend.panelListo = true;

    // Las acciones de la cabecera sí se esconden: lo que hay delante es un PDF que todavía
    // no existe en el sistema, pero esos botones actúan sobre el documento REAL del equipo
    // ("Eliminar" borraría el que está cargado, "Anexar corrección" le colgaría una
    // corrección, las pestañas cambiarían de documento). Descargar e Imprimir, igual:
    // sacarían un archivo que aún no está guardado.
    _pdfAccionesVisor(false);

    // El botón de siempre pasa a decir "Cargar documento" mientras dura la espera: es la
    // misma acción de guardar, pero sube el PDF además de la fecha. El texto vuelve solo
    // (_pdfCerrarPendiente) en cuanto se resuelve.
    const guardar = document.getElementById('btnSaveMeta');
    if (guardar) {
        if (!guardar.dataset.textoNormal) guardar.dataset.textoNormal = guardar.innerHTML;
        guardar.innerHTML = '<i class="material-icons" style="font-size:16px;">save</i> Cargar documento';
        guardar.style.display = '';
    }

    campo.addEventListener('input', function () {
        campo.style.borderColor = '#f6ad55';
        // En cuanto toca la fecha, el aviso de cerrar vuelve a empezar por el toast: quien
        // esta rellenando no deberia encontrarse de golpe con el modal de descartar
        // (ver closePdfPreview).
        if (window._pdfVencPendiente) window._pdfVencPendiente.insistio = false;
    });
    setTimeout(function () { campo.focus(); }, 0);
}

/**
 * "Falta la fecha de vencimiento", en UN solo sitio: mismo color, mismo texto y el mismo
 * gesto (marcar, enfocar y abrir el calendario) vengan de donde vengan.
 *
 * Estaba copiado en dos: al pulsar Guardar salia borde rosa con un texto y al pulsar la X
 * borde rojo con otro, para exactamente el mismo fallo del mismo campo. El naranja
 * (#f6ad55) es el de "pendiente" que pone _pdfPedirVencEnPanel al abrir; este rojo es el de
 * "lo intentaste y falta", que es otra cosa y por eso se distingue.
 */
function _pdfAvisarFaltaVencimiento(campo) {
    if (campo) {
        campo.style.borderColor = '#e53e3e';
        campo.focus();
        if (typeof campo.showPicker === 'function') { try { campo.showPicker(); } catch (e) {} }
    }
    window.toast('Agrega la FECHA DE VENCIMIENTO para cargar el documento.', 'error');
}

/**
 * El botón azul del panel, cuando hay un documento esperando su fecha. Devuelve true si se
 * ocupó del clic (haya cargado o haya avisado de que falta la fecha) para que saveMetadata
 * no siga con el guardado normal.
 */
function _pdfGuardarCargaPendiente() {
    if (!window._pdfVencPendiente) return false;
    // El panel aún no se repintó: lo que se ve es el del documento anterior, con SU fecha.
    // Subir con ella es justo el error que este paso evita (ver _pdfPedirVencEnPanel).
    if (!window._pdfVencPendiente.panelListo) {
        window.toast('Espera a que se abran los datos del documento.', 'info');
        return true;
    }
    const campo = document.querySelector('#metaFieldsContainer input[name="fecha_vencimiento"]');
    if (!campo || !campo.value) {
        _pdfAvisarFaltaVencimiento(campo);
        return true;
    }
    _pdfCerrarPendiente(campo.value);
    return true;
}

/**
 * Suelta la espera SIN tocar lo que hay en pantalla: quita el aviso del panel y resuelve la
 * promesa. Aparte de _pdfCerrarPendiente lo usa el relevo de una espera por otra, donde el
 * visor NO debe moverse porque el documento nuevo se está abriendo justo encima.
 */
function _pdfSoltarEspera(pend, fecha) {
    if (!pend || pend.resuelto) return;
    pend.resuelto = true;
    if (window._pdfVencPendiente === pend) window._pdfVencPendiente = null;
    // El boton azul vuelve a decir "Guardar Cambios".
    const guardar = document.getElementById('btnSaveMeta');
    if (guardar && guardar.dataset.textoNormal) {
        guardar.innerHTML = guardar.dataset.textoNormal;
        delete guardar.dataset.textoNormal;
    }
    pend.resolve(fecha || null);
}

// Cierra la espera y devuelve el visor a su sitio: con fecha sigue la subida; con null se
// cancela y vuelve a la pantalla el documento que había (o se cierra el visor, si se abrió
// solo para esto).
function _pdfCerrarPendiente(fecha) {
    const pend = window._pdfVencPendiente;
    if (!pend || pend.resuelto) return;
    _pdfSoltarEspera(pend, fecha);

    const titulo = document.getElementById('pdfPreviewTitle');
    const guardar = document.getElementById('btnSaveMeta');

    if (!fecha) {
        _pdfAccionesVisor(true);
        if (titulo) titulo.innerText = pend.label;
        if (pend.previo) {
            const c = pend.previo.ctx || {};
            window.openPdfPreview(pend.previo.url, c.docType, c.label, c.equipoId, c.uploadUrl, false, c.module);
        } else {
            window.closePdfPreview();
        }
        return;
    }

    // Se confirmó: empieza la subida. Las acciones de la cabecera siguen capadas hasta que
    // termine (lo destapa _pdfFinDeSubida): "Eliminar" borraría el documento viejo con el
    // archivo nuevo aún en camino. La cabecera sigue avisando de que no está cargado.
    _pdfSubidaEnCurso = { previo: pend.previo, label: pend.label };
    if (titulo) titulo.innerText = _pdfRotuloSinCargar(pend.label);
}

/**
 * Fin de la subida que arrancó en el visor. Devuelve el panel y la cabecera a la normalidad
 * y, si falló, quita de la pantalla el PDF que no llegó a subirse: dejarlo delante hace
 * creer que quedó cargado, y desde ahí se podría descargar o imprimir un archivo que no
 * está en el sistema. La llaman los dos caminos de subida (enviarDocumento en
 * uicomponents.js y _subirDesdeVisor aquí), en éxito y en error.
 */
window._pdfFinDeSubida = function (ok) {
    const ctx = _pdfSubidaEnCurso;
    _pdfSubidaEnCurso = null;
    if (!ctx) return;

    const guardar = document.getElementById('btnSaveMeta');
    if (guardar) guardar.style.display = '';
    _pdfAccionesVisor(true);

    const titulo = document.getElementById('pdfPreviewTitle');
    if (ok) {
        if (titulo) titulo.innerText = ctx.label;   // ya está cargado: se le quita el aviso
        return;
    }
    // Falló: fuera el PDF que no se subió.
    const modal = document.getElementById('pdfPreviewModal');
    if (!modal || !modal.classList.contains('active')) { _pdfSoltarBlobLocal(null); return; }
    if (ctx.previo) {
        const c = ctx.previo.ctx || {};
        window.openPdfPreview(ctx.previo.url, c.docType, c.label, c.equipoId, c.uploadUrl, false, c.module);
    } else {
        window.closePdfPreview();
    }
};

// Special Upload Handler for Preview Modal (XMLHttpRequest for Progress)
window.uploadDocumentFromPreview = function (input, type, equipoId, label) {
    // PERMISSION CHECK
    if (!window.CAN_UPDATE_INFO) {
        input.value = ''; // Clear input
        window.toast('No tienes permisos para actualizar documentos', 'error');
        return;
    }

    if (!input.files || !input.files[0]) return;
    const file = input.files[0];
    // Se vacia ya: si se cancela la fecha, elegir el MISMO archivo otra vez debe volver a
    // disparar el change.
    input.value = '';

    // Documento que vence: el visor pasa a enseñar el PDF NUEVO y la fecha se escribe en el
    // campo del panel de datos, mirándola en el documento. Cancelar = no se sube nada y
    // vuelve a la pantalla el documento de ahora, tal cual.
    const ctx = window.currentPdfContext || {};
    const module = ctx.module || 'equipo';
    if (window.docVence(module, type)) {
        window.pedirVencimientoEnVisor(file, { type: type, label: label, equipoId: equipoId,
                                               module: module, uploadUrl: ctx.uploadUrl })
            .then(function (fecha) {
                if (fecha) _subirDesdeVisor(file, type, equipoId, label, module, fecha);
            });
        return;
    }
    _subirDesdeVisor(file, type, equipoId, label, module, null);
};

// La subida en si de uploadDocumentFromPreview. El nombre del campo de la fecha es el
// de cada endpoint: expiration_date (equipos) / fecha_vencimiento_cert (auxiliares).
function _subirDesdeVisor(file, type, equipoId, label, module, vencimiento) {
    // Show upload progress overlay
    const progressOverlay = document.getElementById('pdfUploadProgressOverlay');
    const progressBar = document.getElementById('pdfUploadProgressBar');
    const progressPercentage = document.getElementById('pdfUploadPercentage');

    if (progressOverlay) progressOverlay.style.display = 'flex';
    if (progressBar) progressBar.style.width = '0%';
    if (progressPercentage) progressPercentage.innerText = '0%';

    const formData = new FormData();
    formData.append('file', file);
    formData.append('doc_type', type);
    if (vencimiento) {
        formData.append(module === 'auxiliar' ? 'fecha_vencimiento_cert' : 'expiration_date', vencimiento);
    }

    const xhr = new XMLHttpRequest();
    // uploadUrl override desde window.currentPdfContext (otros modulos
    // como aux pueden inyectar su propio endpoint). Si no, fallback a
    // /admin/equipos/{id}/upload-doc.
    const targetUrl = (window.currentPdfContext && window.currentPdfContext.uploadUrl)
        ? window.currentPdfContext.uploadUrl
        : `/admin/equipos/${equipoId}/upload-doc`;
    xhr.open('POST', targetUrl, true);
    xhr.setRequestHeader('X-CSRF-TOKEN', window.getCsrf());
    xhr.setRequestHeader('Accept', 'application/json');

    xhr.upload.onprogress = function (e) {
        if (e.lengthComputable) {
            const percentComplete = Math.round((e.loaded / e.total) * 100);
            if (progressBar) progressBar.style.width = percentComplete + '%';

            const statusText = document.getElementById('pdfUploadStatusText');
            if (percentComplete === 100) {
                if (statusText) statusText.innerText = 'Guardando...';
                if (progressPercentage) progressPercentage.innerText = 'Procesando...';
            } else {
                if (statusText) statusText.innerText = 'Subiendo documento';
                if (progressPercentage) progressPercentage.innerText = percentComplete + '%';
            }
        }
    };

    xhr.onload = function () {
        if (xhr.status === 200) {
            try {
                const data = JSON.parse(xhr.responseText);

                if (data.success) {
                    // Update status text while iframe loads
                    const statusText = document.getElementById('pdfUploadStatusText');
                    if (statusText) statusText.innerText = 'Abriendo vista previa...';
                    if (progressPercentage) progressPercentage.innerText = 'Listo';

                    // Iframe NUEVO, como en el resto del visor: aqui la URL siempre
                    // cambia (lleva ?upd=<timestamp>), asi que recargaria igual, pero se
                    // estrena por la misma regla — que nadie reutilice el elemento del
                    // documento anterior (ver _pdfRenovarVisorIzq).
                    //
                    // Y la carga del documento ANTERIOR se da por terminada: si seguia bajando
                    // (PDF grande, red lenta) su vista previa, su cargador y sus temporizadores
                    // se quedaban encima del nuevo hasta el tope de 90 s. El cargador lo tapa la
                    // capa de subida, que ya dice lo que pasa.
                    _pdfCancelarCargaIzq();
                    const cargadorVisor = document.getElementById('pdfViewerLoader');
                    if (cargadorVisor) cargadorVisor.style.display = 'none';
                    const iframe = _pdfRenovarVisorIzq(null);

                    // Update iframe to show new PDF
                    if (iframe) {
                        iframe.style.opacity = '0';
                        // El clon hereda el desenfoque de carga del anterior, y aqui nadie
                        // se lo quitaria: este onload solo toca la opacidad.
                        iframe.style.filter = PDF_SIN_BLUR;

                        // Setup load handler for new PDF to hide overlay ONLY when ready
                        iframe.onload = function () {
                            if (progressOverlay) {
                                progressOverlay.style.opacity = '0';
                                setTimeout(() => {
                                    progressOverlay.style.display = 'none';
                                    progressOverlay.style.opacity = '1';
                                }, 300);
                            }
                            iframe.style.opacity = '1';

                            // Reset status text for next time
                            if (statusText) statusText.innerText = 'Subiendo documento';
                        };

                        // Load new PDF with force-refresh since file changed.
                        // data.link YA trae ?v=<timestamp> del backend (uploadDoc) — concatenar
                        // "?upd=" producia una URL con DOS '?' (invalida) y el iframe NO cargaba
                        // el PDF nuevo ("no se ve que cargue"). Usamos '&' si ya hay query string.
                        var _sep = data.link.indexOf('?') > -1 ? '&' : '?';
                        iframe.src = data.link + _sep + 'upd=' + new Date().getTime() + _pdfParamsLectura(iframe);
                        // El documento ya está arriba: el PDF local que se estuvo mirando
                        // para copiar la fecha se suelta de memoria (aquí no se pasa por
                        // openPdfPreview, que es quien lo hace en el resto de los casos), y
                        // la cabecera y el panel vuelven a la normalidad.
                        _pdfSoltarBlobLocal(null);
                        window._pdfFinDeSubida(true);
                    }

                    // Update Download Button
                    const downloadBtn = document.getElementById('pdfDownloadBtn');
                    if (downloadBtn) downloadBtn.dataset.url = data.link;

                    // La fecha nueva se guardo con el PDF: el panel de datos se relee para
                    // no seguir enseñando la del documento anterior.
                    if (vencimiento && typeof window.loadMetadata === 'function') window.loadMetadata();

                    // Sincroniza dataset + equiposData usando el helper unico (DOC_FIELD_MAP).
                    // Solo re-renderiza el modal detalles si sigue abierto debajo del preview;
                    // asi evitamos reabrirlo por encima del preview y manejamos race conditions
                    // (nodo muerto, SPA nav) gracias al guard de activeEquipoButton.
                    // SOLO para EQUIPOS. Sin este guard, al reemplazar un doc de un
                    // AUXILIAR la rama de equipos igual corría (activeEquipoButton no se
                    // resetea al abrir un aux) y escribía el link del doc del AUX en el
                    // dataset/caché del EQUIPO → el equipo mostraba el PDF equivocado.
                    const _esAux = window.currentPdfContext && window.currentPdfContext.module === 'auxiliar';
                    const btnFP = window.activeEquipoButton;
                    const btnFPAlive = btnFP && document.body.contains(btnFP);
                    if (!_esAux && btnFPAlive && typeof window.applyDocUpload === 'function') {
                        window.applyDocUpload(btnFP.dataset, type, data);
                        if (window.equiposData && btnFP.dataset.equipoId && window.equiposData[btnFP.dataset.equipoId]) {
                            window.applyDocUpload(window.equiposData[btnFP.dataset.equipoId], type, data);
                        }
                        const detailsModal = document.getElementById('detailsModal');
                        const detailsOpen  = detailsModal && detailsModal.classList.contains('active');
                        if (detailsOpen && typeof window.showDetailsImproved === 'function') {
                            try { window.showDetailsImproved(btnFP); } catch (_) { /* noop */ }
                        }
                    }

                    // El PRINCIPAL acaba de cambiar, y uploadDoc BORRA el archivo viejo de
                    // Drive (GoogleDriveService::borrarTrasResponder). Aqui solo se cambio el src del
                    // iframe, asi que la barra de correcciones se quedaba con el estado de
                    // antes y eso dejaba DOS cosas rotas:
                    //   · _pdfAnexoCtx.principal es PEGAJOSO a proposito —_pdfPintarAnexos lo
                    //     hereda mientras no cambien equipo+tipo, para que pinchar una
                    //     correccion no mueva cual es el principal—, de modo que seguia
                    //     apuntando al enlace ya borrado: la pestana "Documento principal"
                    //     abria un archivo que ya no existe en Drive.
                    //   · El servidor ya marco las correcciones como NO vigentes (corrigen al
                    //     documento anterior), pero se seguian pintando como vigentes.
                    //
                    // Va FUERA del if de activeEquipoButton de arriba —que es quien llamaba a
                    // olvidarAnexosEquipo via applyDocUpload—: el visor tambien se abre desde
                    // /admin/historial-documentos y desde las alertas del tablero, y ahi no hay
                    // boton activo, con lo que la cache no se invalidaba nunca.
                    //
                    // El orden importa: applyDocUpload (arriba) es SINCRONO, asi que su purga
                    // ocurre antes de que resuelva el fetch de aqui y no pisa lo recien traido.
                    if (!_esAux && equipoId && typeof window.olvidarAnexosEquipo === 'function') {
                        window.olvidarAnexosEquipo(equipoId);
                        if (typeof window._pdfAdmiteAnexos === 'function'
                            && typeof window.cargarAnexosEquipo === 'function'
                            && window._pdfAdmiteAnexos('equipo', equipoId, type)) {
                            // _pdfOcultarAnexos() y NO un `_pdfAnexoCtx = null` suelto.
                            // Anular el contexto es lo que corta la herencia del principal
                            // viejo (con ctx nulo, _pdfPintarAnexos toma como principal la
                            // url que se le pasa, que es el documento nuevo), pero dejando
                            // la barra a la vista quedaban sus pestañas —con sus listeners
                            // ya enganchados— clicables durante la espera, y ese handler lee
                            // window._pdfAnexoCtx.activo: pinchar una en ese hueco reventaba
                            // con "Cannot read properties of null". Y el hueco es SEGURO
                            // aqui, no hipotetico: olvidarAnexosEquipo() acaba de vaciar la
                            // cache, asi que el cargarAnexosEquipo de abajo SIEMPRE sale a la
                            // red. Escondiendo la barra no hay nada que pinchar; el propio
                            // _pdfPintarAnexos la vuelve a mostrar al repintar.
                            window._pdfOcultarAnexos();
                            window.cargarAnexosEquipo(equipoId)
                                .then(function () { window._pdfPintarAnexos(data.link, type, equipoId, label); })
                                .catch(function () { /* sin barra el visor se ve como siempre */ });
                        }
                    }

                    // AUXILIARES: el bloque de arriba solo refresca el modal de EQUIPOS.
                    // Para aux, traemos el detalle FRESCO de /details, actualizamos su
                    // cache (auxDetailsMap) y re-renderizamos el modal si sigue abierto,
                    // para que el documento recien subido se refleje al instante (antes
                    // quedaba con el estado viejo). NOTA: openAuxDetailsModal espera un
                    // BOTON (btn.dataset.auxId), no un id, por eso el refetch va directo.
                    if (window.currentPdfContext && window.currentPdfContext.module === 'auxiliar') {
                        var _auxId = window.currentPdfContext.equipoId;
                        var _auxModal = document.getElementById('auxDetailsModal');
                        if (_auxId && _auxModal && _auxModal.classList.contains('active')
                            && typeof window.renderAuxDetailsModal === 'function') {
                            window.apiFetch('/admin/equipos-auxiliares/' + _auxId + '/details', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                            .then(function (r) { return r.ok ? r.json() : null; })
                            .then(function (d) {
                                if (!d) return;
                                (window.auxDetailsMap = window.auxDetailsMap || {})[_auxId] = d;
                                window.renderAuxDetailsModal(d);
                            })
                            .catch(function () { /* silencioso: el toast de exito ya salio */ });
                        }
                    }

                    window.toast('Documento actualizado exitosamente', 'success');

                    // Refresh Dashboard Alerts if function exists
                    if (typeof window.refreshDashboardAlerts === 'function') {
                        window.refreshDashboardAlerts();
                    }
                } else {
                    throw new Error(data.message);
                }
            } catch (error) {
                console.error(error);
                if (progressOverlay) progressOverlay.style.display = 'none';
                window.toast('Error: Respuesta inválida del servidor', 'error');
                window._pdfFinDeSubida(false);
            }
        } else {
            if (progressOverlay) progressOverlay.style.display = 'none';
            // El servidor explica por que no lo acepto: PDF invalido o sin fecha (422), sin
            // permiso (403), el documento ya tiene correcciones (409). Se enseña SU mensaje,
            // que dice que hacer; "Error al cargar documento" a secas no dice nada.
            let msg = 'Error al cargar documento';
            if ([422, 403, 409].includes(xhr.status)) {
                try { msg = JSON.parse(xhr.responseText).message || msg; } catch (_) { /* respuesta no-JSON */ }
            }
            window.toast(msg, 'error');
            window._pdfFinDeSubida(false);
        }
    };

    xhr.onerror = function () {
        const progressOverlay = document.getElementById('pdfUploadProgressOverlay');
        if (progressOverlay) progressOverlay.style.display = 'none';
        window.toast('Error de red', 'error');
        window._pdfFinDeSubida(false);
    };

    xhr.send(formData);
}

// filterDropdownOptions se define UNA sola vez en uicomponents.js (versión que
// normaliza acentos y respeta el filtrado por frente 'eq-tipo-oculto' de Equipos).
// Antes se redefinía aquí una versión más pobre (solo toUpperCase, sin acentos ni
// eq-tipo-oculto) que, al cargar DESPUÉS del <script src>, PISABA a la buena — el
// filtro de Tipo de equipos re-mostraba tipos que el frente había ocultado.


// showPreloader / hidePreloader viven en preloader.js (contador de referencias); navegacion.js
// les monta encima el watchdog anti-spinner-congelado.



// Calendario al hacer clic en CUALQUIER parte de un campo de fecha (no solo en el icono):
// el visor de PDF, las fichas de equipos y cualquier otro <input type="date"> del sistema.
// Uno solo, delegado en document: sirve también para los campos que se pintan después
// (el panel del visor se arma con JS). Los que ya lo hacían con onclick quedan igual
// (showPicker con el calendario ya abierto no hace nada).
if (!window.__fechaAbreCalendario) {
    window.__fechaAbreCalendario = true;
    document.addEventListener('click', function (e) {
        var campo = e.target && e.target.closest ? e.target.closest('input[type="date"]') : null;
        if (!campo || campo.disabled || campo.readOnly) return;
        if (typeof campo.showPicker === 'function') { try { campo.showPicker(); } catch (err) {} }
    });
}

// Foto en el teléfono: al tocar cualquier campo de imagen sale «Tomar foto» o «Elegir de la
// galería» (sin esto, algunos Android abren la cámara directo). Un solo manejador para todo el
// sistema, en captura: corta el selector, muestra la hoja y luego vuelve a hacer click() en el
// mismo input con `capture` puesto o quitado. En la PC (puntero fino) no cambia nada.
// El aspecto, .foto-origen-* en estilos_globales.css.
if (!window.__fotoCamaraOGaleria) {
    window.__fotoCamaraOGaleria = true;
    (function () {
        function cerrarHoja() {
            var h = document.getElementById('fotoOrigenHoja');
            if (h) h.remove();
        }

        function abrirSelector(campo, origen) {
            var accept = campo.getAttribute('accept');
            var capture = campo.getAttribute('capture');
            if (origen === 'camara') campo.setAttribute('capture', 'environment');
            else { campo.removeAttribute('capture'); campo.setAttribute('accept', 'image/*'); }
            // El Catálogo saca su input del DOM al segundo de pedir la foto: si ya no está, se
            // pone oculto mientras dura el selector y se vuelve a quitar al elegir o cancelar.
            if (!campo.isConnected) {
                campo.hidden = true;
                document.body.appendChild(campo);
                var quitar = function () {
                    campo.removeEventListener('change', quitar);
                    campo.removeEventListener('cancel', quitar);
                    setTimeout(function () { campo.remove(); }, 0);
                };
                campo.addEventListener('change', quitar);
                campo.addEventListener('cancel', quitar);
            }
            campo.__fotoOrigenListo = true;
            campo.click();
            // El click() pasa en el acto: si no llegó al manejador (input deshabilitado entretanto),
            // la marca no debe saltarse la hoja del próximo toque.
            campo.__fotoOrigenListo = false;
            // El selector ya leyó los atributos: el input vuelve a quedar como estaba.
            setTimeout(function () {
                if (capture === null) campo.removeAttribute('capture'); else campo.setAttribute('capture', capture);
                if (accept === null) campo.removeAttribute('accept'); else campo.setAttribute('accept', accept);
            }, 0);
        }

        document.addEventListener('click', function (e) {
            var campo = e.target;
            if (!campo || campo.tagName !== 'INPUT' || campo.type !== 'file' || campo.disabled) return;
            if (!/image/i.test(campo.getAttribute('accept') || '')) return;
            if (!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) return;
            // Segunda pasada: el click() que hace abrirSelector sigue de largo al selector.
            if (campo.__fotoOrigenListo) return;
            e.preventDefault();
            cerrarHoja();
            var hoja = document.createElement('div');
            hoja.id = 'fotoOrigenHoja';
            hoja.className = 'foto-origen-fondo';
            hoja.innerHTML =
                '<div class="foto-origen-hoja" role="dialog" aria-label="Subir foto">' +
                '<button type="button" data-origen="camara"><i class="material-icons">photo_camera</i>Tomar foto</button>' +
                '<button type="button" data-origen="galeria"><i class="material-icons">photo_library</i>Elegir de la galería</button>' +
                '<button type="button" class="foto-origen-cancelar">Cancelar</button>' +
                '</div>';
            // Un botón elige; el fondo oscuro cancela; el hueco entre botones no hace nada.
            hoja.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var b = ev.target.closest('button');
                if (!b && ev.target !== hoja) return;
                cerrarHoja();
                var origen = b && b.getAttribute('data-origen');
                if (origen) abrirSelector(campo, origen);
            });
            document.body.appendChild(hoja);
        }, true);

        // El botón Atrás del teléfono cierra la hoja: si no, quedaba encima de la otra pantalla
        // atada a la foto del módulo que se dejó.
        window.addEventListener('popstate', cerrarHoja);
    })();
}

/**
 * Aviso breve con el aspecto del modal de sesión (#sessionTimeoutModal): tarjeta blanca,
 * título oscuro, texto gris, barra azul. Sin botón «Entendido»: X para cerrar y se quita
 * solo a los `segundos` (pedido 09-12-2026). Escape o clic en el fondo también lo cierran.
 * Un solo aviso a la vez: uno nuevo reemplaza al anterior.
 *   window.avisoBreve({ titulo, texto, segundos = 4 })
 */
window.avisoBreve = function (o) {
    o = o || {};
    const ms = Math.max(1, Number(o.segundos) || 4) * 1000;
    const previo = document.getElementById('avisoBreve');
    // Si reemplaza a otro aviso, hereda SU foco previo (no la X del aviso que se va).
    const focoPrevio = previo ? previo._focoPrevio : document.activeElement;
    if (previo) previo._cerrar(true);

    const capa = document.createElement('div');
    capa.id = 'avisoBreve';
    capa.className = 'modal-overlay';
    capa.style.cssText = 'display:flex;z-index:1000002;';
    capa.innerHTML =
        '<div role="alertdialog" aria-modal="true" style="position:relative;width:90%;max-width:320px;box-sizing:border-box;padding:22px 22px 18px;border-radius:16px;overflow:hidden;background:#fff;margin:auto;box-shadow:0 20px 45px -12px rgba(15,23,42,0.30);border:1px solid #e2e8f0;text-align:center;">'
        + '<button type="button" data-cerrar title="Cerrar" aria-label="Cerrar" style="position:absolute;top:8px;right:8px;width:28px;height:28px;border:none;background:transparent;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;color:#64748b;padding:0;outline:none;">'
        +   '<i class="material-icons" style="font-size:20px;">close</i>'
        + '</button>'
        + '<h3 style="margin:0 24px;color:#0f172a;font-size:15px;font-weight:800;line-height:1.3;"></h3>'
        + '<p style="margin:6px 0 14px;color:#64748b;font-size:13px;line-height:1.4;"></p>'
        + '<div style="background:#e2e8f0;height:4px;border-radius:999px;overflow:hidden;">'
        +   '<div data-barra style="height:100%;width:100%;background:linear-gradient(90deg,#00004d 0%,#0067b1 100%);border-radius:999px;transition:width ' + ms + 'ms linear;"></div>'
        + '</div>'
        + '</div>';
    // textContent: el texto nunca se interpreta como HTML.
    capa.querySelector('h3').textContent = o.titulo || 'Aviso';
    capa.querySelector('p').textContent = o.texto || '';

    let reloj = null;
    function alEscape(e) {
        if (e.key !== 'Escape') return;
        e.stopImmediatePropagation();
        cerrar();
    }
    function cerrar(alInstante) {
        clearTimeout(reloj);
        document.removeEventListener('keydown', alEscape, true);
        if (capa.id) capa.removeAttribute('id');   // ya no es «el» aviso abierto
        capa.classList.remove('active');
        // Foco de vuelta a donde estaba (si el foco sigue dentro del aviso que se va).
        if (capa.contains(document.activeElement) && focoPrevio && focoPrevio.focus && document.contains(focoPrevio)) {
            try { focoPrevio.focus({ preventScroll: true }); } catch (e) { /* noop */ }
        }
        if (alInstante) { capa.remove(); return; }
        setTimeout(function () { capa.remove(); }, 200);   // tras el fundido de .modal-overlay (0.18s)
    }
    capa._cerrar = cerrar;
    capa._focoPrevio = focoPrevio;
    capa.addEventListener('click', function (e) {
        if (e.target === capa || (e.target.closest && e.target.closest('[data-cerrar]'))) cerrar();
    });
    document.addEventListener('keydown', alEscape, true);

    (window.raizVisible ? window.raizVisible() : document.body).appendChild(capa);
    // Foco en la X: así Enter/Espacio cierran el aviso en vez de volver a pulsar «Exportar».
    try { capa.querySelector('[data-cerrar]').focus({ preventScroll: true }); } catch (e) { /* noop */ }
    // Doble rAF: el primer frame pinta el estado inicial (opacidad 0, barra llena); así el
    // fundido y la barra que se vacía SÍ arrancan su transición.
    requestAnimationFrame(function () {
        requestAnimationFrame(function () {
            capa.classList.add('active');
            capa.querySelector('[data-barra]').style.width = '0%';
        });
    });
    reloj = setTimeout(function () { cerrar(); }, ms);
};
