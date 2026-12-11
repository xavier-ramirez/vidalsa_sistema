/**
 * uicomponents.js - Shared UI Components
 * Version: 2.0 - Clean Architecture with Event Delegation
 */

// ── Mapeo único de documentos: tipo → campos del dataset/equiposData ──
// Fuente de verdad compartida entre uploadDocument, uploadDocumentFromPreview,
// saveMetadata y cualquier consumer que deba sincronizar UI tras una
// subida/edicion/borrado de PDF.
if (!window.DOC_FIELD_MAP) {
    window.DOC_FIELD_MAP = {
        propiedad:   { link: 'linkPropiedad',  autor: 'propiedadAutor',  fecha: 'propiedadFecha',  vencKey: null },
        poliza:      { link: 'linkSeguro',     autor: 'polizaAutor',     fecha: 'polizaFecha',     vencKey: 'vencSeguro' },
        rotc:        { link: 'linkRotc',       autor: 'rotcAutor',       fecha: 'rotcFecha',       vencKey: 'fechaRotc' },
        racda:       { link: 'linkRacda',      autor: 'racdaAutor',      fecha: 'racdaFecha',      vencKey: 'fechaRacda' },
        adicional:   { link: 'linkAdicional',  autor: 'adicionalAutor',  fecha: 'adicionalFecha',  vencKey: 'fechaAdicional' },
        // Compraventa (adicional_2) no tiene fecha de vencimiento -> vencKey: null.
        adicional_2: { link: 'linkAdicional2', autor: 'adicional2Autor', fecha: 'adicional2Fecha', vencKey: null },
    };
}

/**
 * ¿Este documento VENCE? Entonces su PDF no se sube sin fecha de vencimiento.
 * Equipos: los tipos con vencKey (poliza, rotc, racda, adicional = Certificado
 * Asociado). Auxiliares: el certificado. Es la misma lista que exige el servidor
 * (EquipoController::DOC_VENCIMIENTO y EquipoAuxiliarController::reglaFechaCert).
 */
if (!window.docVence) {
    window.docVence = function (module, type) {
        if (module === 'auxiliar') return type === 'certificado';
        const m = window.DOC_FIELD_MAP[type];
        return !!(m && m.vencKey);
    };
}


/**
 * Pinta el contador de CORRECCIONES ANEXAS sobre el boton de cada documento del
 * modal de detalles. Vive aqui, definido una sola vez, y no dentro de
 * showDetailsImproved, que se re-ejecuta en cada apertura.
 */
if (!window._pintarBadgesAnexos) {
    window._pintarBadgesAnexos = function (equipoId) {
        const mapa = (window._anexosPorEquipo || {})[equipoId] || {};
        document.querySelectorAll('#detailsModal .pdf-btn-container[data-doc-tipo]').forEach(cont => {
            const previo = cont.querySelector('.anexo-badge');
            if (previo) previo.remove();
            // Misma regla que el visor (_pdfAdmiteAnexos, punto unico): si un tipo ya
            // no ofrece correcciones, tampoco puede anunciar un contador que al abrir
            // el documento no lleva a ninguna parte.
            if (typeof window._pdfAdmiteAnexos === 'function'
                && !window._pdfAdmiteAnexos('equipo', equipoId, cont.dataset.docTipo)) return;
            const n = (mapa[cont.dataset.docTipo] || []).length;
            if (!n) return;
            const b = document.createElement('span');
            b.className = 'anexo-badge';
            b.textContent = '+' + n;
            b.title = n === 1 ? '1 corrección anexa' : n + ' correcciones anexas';
            b.style.cssText = 'position:absolute;top:-5px;right:-7px;background:#f59e0b;color:#fff;' +
                'font-size:9px;font-weight:800;line-height:1;padding:2px 4px;border-radius:7px;' +
                'border:1.5px solid #fff;pointer-events:none;';
            cont.appendChild(b);
        });
    };
}

/**
 * Olvida las correcciones anexas cacheadas de un equipo.
 *
 * Se llama desde applyDocUpload/clearDocFields, que es por donde pasa toda
 * subida y todo borrado de documento: al cambiar el principal, las correcciones
 * dejan de corresponderle y su marca de "vigente" la decide el servidor. Sin
 * esto seguian dandose por vigentes hasta recargar la pagina.
 */
if (!window.olvidarAnexosEquipo) {
    window.olvidarAnexosEquipo = function (equipoId) {
        if (equipoId && window._anexosPorEquipo) delete window._anexosPorEquipo[equipoId];
    };
}

/**
 * Aplica a `target` (dataset del boton o equiposData[id]) los campos devueltos
 * por el backend tras un upload exitoso. Normaliza autor numerico y acorta email.
 */
if (!window.applyDocUpload) {
    window.applyDocUpload = function (target, type, data) {
        const m = window.DOC_FIELD_MAP[type];
        if (!m || !target) return;
        window.olvidarAnexosEquipo(target.equipoId);
        const autorRaw   = data.autor != null ? String(data.autor) : '';
        const shortAutor = autorRaw.includes('@') ? autorRaw.split('@')[0] : autorRaw;
        target[m.link]  = data.link || '';
        target[m.autor] = shortAutor;
        target[m.fecha] = data.fecha || '';
        // El vencimiento viaja con el PDF (uploadDoc lo devuelve para los tipos que vencen).
        if (m.vencKey && data.vencimiento !== undefined) target[m.vencKey] = data.vencimiento || '';
    };
}

/**
 * Limpia los mismos campos en `target` al borrar un documento.
 * Incluye la fecha de vencimiento (vencKey) cuando el tipo la tenga.
 */
if (!window.clearDocFields) {
    window.clearDocFields = function (target, type) {
        const m = window.DOC_FIELD_MAP[type];
        if (!m || !target) return;
        window.olvidarAnexosEquipo(target.equipoId);
        target[m.link]  = '';
        target[m.autor] = '';
        target[m.fecha] = '';
        if (m.vencKey) target[m.vencKey] = '';
    };
}

// Global click handler for dropdowns (event delegation)
// Helper to close all dropdowns except the one passed
/**
 * Efectos de ABRIR un dropdown, en un solo sitio: limpiar el texto de busqueda que
 * quedara de una apertura anterior (si no, la lista aparece filtrada sin motivo) y
 * enfocar la caja para poder teclear directo.
 *
 * Existe porque hay DOS caminos de apertura —el manejador delegado de mas abajo y
 * window.toggleDropdown()— y antes cada uno hacia su propia version.
 */
window.prepararAperturaDropdown = function (dropdown) {
    if (!dropdown) return;
    window.ajustarListaDropdown(dropdown);
    // MISMA resolucion que selectOption: primero [data-filter-search] y si no el input del
    // .dropdown-trigger. NO vale un `input[type=text]` cualquiera del componente: hay
    // dropdowns cuyo primer input es un CAMPO DE DATOS (p.ej. #auxTipoCombo, donde es el
    // TIPO con name="TIPO"), y como aqui se BORRA el valor —no solo se enfoca— con el
    // selector amplio se perderia lo que el usuario escribio.
    const input =
        dropdown.querySelector("[data-filter-search]") ||
        dropdown.querySelector('.dropdown-trigger input[type="text"]');
    if (!input) return;
    if (input.value) {
        input.value = "";
        if (typeof window.filterDropdownOptions === "function") {
            window.filterDropdownOptions(input);
        }
    }
    setTimeout(() => input.focus(), 50);
};

/**
 * Que una lista abierta quepa en la pantalla, y SIEMPRE hacia abajo de su caja: las de los
 * dropdowns (ajustarListaDropdown) y las cajas de sugerencias de los buscadores de filtro
 * (Almacén, Movimientos, Recepción, Usuarios). Si debajo no cabe (el final de un panel, como
 * Combustible en el filtro avanzado de Equipos en teléfono, o el teclado del teléfono tapando
 * la mitad de abajo), primero se sube lo que la contiene (subirParaLista) hasta que quepa o la
 * caja llegue arriba; si aun así no cabe, se acorta a lo que queda y se desplaza por dentro.
 * Antes los dropdowns se abrían hacia ARRIBA cuando ahí había más sitio (con el teclado
 * abierto Tipo de Equipos se desplegaba sobre el encabezado) y las sugerencias seguían de
 * largo bajo el teclado. Se recalcula al aparecer/ocultarse el teclado (visualViewport).
 * Solo usa su clase (dd-acotada) y la variable --dd-max: NO toca el style propio de la lista
 * (p.ej. el max-height:none del filtro de Frente).
 *
 * lista: el elemento que se despliega. caja: lo que la ancla (por defecto su padre, el
 * contenedor posicionado del buscador). Llamarla cada vez que se muestre o se repinte; con la
 * lista oculta solo limpia.
 */
window.ajustarListaAbajo = function (lista, caja) {
    if (!lista) return;
    caja = caja || lista.parentElement;
    lista.classList.remove("dd-acotada");
    lista.style.removeProperty("--dd-max");
    const vv = window.visualViewport;
    const techo = vv ? vv.offsetTop : 0;
    const alto = vv ? vv.height + vv.offsetTop : window.innerHeight;
    const MARGEN = 8;
    // Dónde queda la lista SIN la animación de entrada (fadeInDownSmall la sube 5 px al
    // empezar): se descuenta lo que esté movida en este instante. Medida tal cual, daba por
    // buena una lista que al terminar de bajar se salía de la pantalla.
    const sitio = () => {
        const tf = getComputedStyle(lista).transform;
        const movida = tf && tf !== "none" ? new DOMMatrixReadOnly(tf).m42 : 0;
        const top = lista.getBoundingClientRect().top - movida;
        return { caja: caja.getBoundingClientRect().top, top: top, bottom: top + lista.offsetHeight };
    };
    let r = sitio();
    // Oculta: no se recuerda (guardarla retenía la pantalla que la SPA ya quitó).
    if (r.bottom === r.top) { listasAjustadas.delete(lista); return; }
    // Una lista position:fixed (la de Frente de destino de Movilización, colgada del body) no
    // acompaña a la página si se sube: con esa solo se acorta. Tampoco se recuerda: con el
    // teclado la recoloca su propio oyente (positionListBox) antes de medirla.
    const fija = getComputedStyle(lista).position === "fixed";
    if (!fija) listasAjustadas.set(lista, caja);
    if (r.bottom <= alto - MARGEN) return;   // cabe: como siempre
    if (!fija) {
        subirParaLista(caja, Math.min(r.bottom - (alto - MARGEN), r.caja - techo - MARGEN));
    }
    // Lo que aún sobre se acorta. Se vuelve a medir tras cada recorte: la lista también
    // alargaba la página, y al acortarla el navegador baja el scroll lo que ya no existe, con
    // lo que la lista vuelve a bajar unos píxeles.
    // Con box-sizing:content-box (las cajas de sugerencias) max-height no cuenta relleno ni
    // borde: se descuentan, o la lista queda esos píxeles más larga de lo pedido.
    const cs = getComputedStyle(lista);
    const extra = cs.boxSizing === "border-box" ? 0
        : parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom) + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
    for (let vuelta = 0; vuelta < 4; vuelta++) {
        r = sitio();
        const sobra = r.bottom - (alto - MARGEN);
        if (sobra <= 0.5) break;
        const max = Math.max(120, Math.floor(r.bottom - r.top - sobra - extra));
        lista.style.setProperty("--dd-max", max + "px");
        lista.classList.add("dd-acotada");
        if (max === 120) break;
    }
};
// La de un .custom-dropdown: su .dropdown-content, solo si está abierto (si no, solo limpia).
window.ajustarListaDropdown = function (dropdown) {
    const lista = dropdown && (dropdown.querySelector(":scope > .dropdown-content") || dropdown.querySelector(".dropdown-content"));
    if (!lista) return;
    if (dropdown.classList.contains("active")) { window.ajustarListaAbajo(lista, dropdown); return; }
    lista.classList.remove("dd-acotada");
    lista.style.removeProperty("--dd-max");
};
// Las listas ya ajustadas, con su caja, para recalcularlas cuando el teclado aparece o se va.
// Las que la navegación SPA quitó del documento se olvidan al pasar.
var listasAjustadas = new Map();   // var: este archivo no debe romper si se ejecuta dos veces
// Sube `px` lo que contiene a la caja: primero los paneles con su propio scroll (una
// ventana de filtros, un modal) y por último la página. Lo que no puede subir, no sube.
function subirParaLista(caja, px) {
    let falta = Math.floor(px);
    const pagina = document.scrollingElement || document.documentElement;
    for (let el = caja.parentElement; el && falta > 0; el = el.parentElement) {
        const esPagina = el === pagina || el === document.body;
        if (!esPagina) {
            if (el.scrollHeight <= el.clientHeight) continue;
            const oy = getComputedStyle(el).overflowY;
            if (oy !== "auto" && oy !== "scroll") continue;
        }
        const objetivo = esPagina ? pagina : el;
        const antes = objetivo.scrollTop;
        objetivo.scrollTop = antes + falta;
        falta -= objetivo.scrollTop - antes;
        if (esPagina) break;
    }
}
// Al cambiar de módulo se olvidan las listas que ya no están en el documento (en la PC el
// resize de abajo casi nunca salta, y el Map retenía las pantallas viejas). Una vez por pestaña.
if (!window.__listasAjustadasSpa) {
    window.__listasAjustadasSpa = true;
    window.addEventListener("spa:contentLoaded", function () {
        listasAjustadas.forEach(function (caja, lista) { if (!lista.isConnected) listasAjustadas.delete(lista); });
    });
}
if (window.visualViewport) {
    window.visualViewport.addEventListener("resize", function () {
        listasAjustadas.forEach(function (caja, lista) {
            if (!lista.isConnected) { listasAjustadas.delete(lista); return; }
            const dd = lista.closest(".custom-dropdown");
            if (dd && dd === caja) window.ajustarListaDropdown(dd);
            else window.ajustarListaAbajo(lista, caja);
        });
    });
}

window.closeAllDropdowns = function (exceptElement) {
    // Close standard .custom-dropdown components
    document
        .querySelectorAll(".custom-dropdown, .custom-multiselect")
        .forEach((el) => {
            if (el !== exceptElement) el.classList.remove("active");
        });
};

// Global click handler for dropdowns (event delegation) - ROBUST VERSION
document.addEventListener("click", function (e) {
    // 1. Identify if click is inside a dropdown trigger
    const trigger = e.target.closest(".dropdown-trigger, .multiselect-trigger");

    // If not clicking a trigger, check if clicking INSIDE an already open dropdown
    if (!trigger) {
        const isClickInside = e.target.closest(".custom-dropdown, .custom-multiselect");

        if (!isClickInside) {
            closeAllDropdowns(null); // Close everything
        }
        return;
    }

    // 2. Resolve the parent dropdown component
    const parent = trigger.closest(".custom-dropdown, .custom-multiselect");
    if (!parent) return; // If clicking a trigger without parent (like Año inline), return early (it handles itself)

    // 3. Logic: Always Toggle, but be smart about Inputs
    const isInput = e.target.tagName === "INPUT";
    const isOpen = parent.classList.contains("active");

    // GUARD: If clicking an input that is already active, DO NOTHING.
    // This prevents accidental closing or re-toggling when trying to type.
    if (isInput && isOpen) {
        return;
    }

    // Close ALL OTHER dropdowns first
    closeAllDropdowns(parent);

    // 4. Handle the Toggle
    if (isInput) {
        // If clicking the input and it's closed -> Open it
        if (!isOpen) {
            parent.classList.add("active");
            // Se limpia el filtro viejo tambien por esta via: antes solo se hacia al
            // pulsar el contenedor, asi que abriendo por la caja la lista seguia filtrada.
            window.prepararAperturaDropdown(parent);
        }
        // If it's already open and we clicked the input, DO NOTHING (let user type)
    } else {
        // Clicking the container (icon, padding, etc) -> Toggle normally
        parent.classList.toggle("active");

        // If we just opened it, focus the input if it exists
        if (parent.classList.contains("active")) {
            window.prepararAperturaDropdown(parent);
        }
    }

    e.stopPropagation();
});

// Global focus handler to open dropdowns on tab/click-focus and close others.
// Cubre los DOS tipos de componente: .dropdown-trigger (selección simple) y
// .multiselect-trigger (selección múltiple con buscador, p.ej. Frentes o Permisos del
// formulario de usuarios). Antes solo miraba el primero, así que enfocar el buscador de un
// multiselect lo abría SIN cerrar el que estuviera abierto y quedaban dos listas desplegadas.
document.addEventListener("focusin", function (e) {
    if (e.target.matches('.dropdown-trigger input[type="text"], .multiselect-trigger input[type="text"]')) {
        const parent = e.target.closest(
            ".custom-dropdown, .custom-multiselect",
        );
        if (parent) {
            // Close others
            closeAllDropdowns(parent);

            // Open this one if not active. Si la caja es un BUSCADOR ([data-filter-search]) se
            // abre con prepararAperturaDropdown, que ademas borra la busqueda vieja: al hacer
            // clic en la caja este focusin llega ANTES que el click, abre la lista, y el click
            // ya la encuentra abierta y no hace nada; asi el texto de una busqueda abandonada
            // ("gua") se quedaba y la lista reabria filtrada a una sola opcion. Solo en
            // buscadores donde se escribe: hay cajas de trigger que son el DATO (Nombre del
            // almacen, Rol del usuario) o que, de solo lectura, ensenan la opcion elegida
            // (Tipo de almacen), y borrarlas al enfocar perderia lo que muestran.
            if (!parent.classList.contains("active")) {
                parent.classList.add("active");
                if (e.target.matches("[data-filter-search]:not([readonly])")) window.prepararAperturaDropdown(parent);
                else window.ajustarListaDropdown(parent);
            }
        }
    }
});

// Manual toggle function for inline handlers (forms, etc.)
// toggleDropdown is defined below (complete version with input/label guard)

/**
 * ═══════════════════════════════════════════════════════════════════════
 * GLOBAL selectOption - ID-AGNOSTIC ARCHITECTURE (v2.0)
 * ═══════════════════════════════════════════════════════════════════════
 * Uses data attributes for all lookups. No hardcoded IDs.
 *
 * Required HTML structure:
 * <div class="custom-dropdown" id="uniqueId" data-filter-type="type" data-default-label="...">
 *     <input type="hidden" data-filter-value>
 *     <div class="dropdown-trigger">
 *         <input type="text" data-filter-search>
 *         <i data-clear-btn>close</i>
 *     </div>
 *     <div class="dropdown-content">
 *         <div class="dropdown-item" data-value="val">Label</div>
 *     </div>
 * </div>
 * ═══════════════════════════════════════════════════════════════════════
 */
window.selectOption = function (dropdownId, value, label, legacyType) {
    const dropdown = document.getElementById(dropdownId);
    if (!dropdown) {
        console.warn("[selectOption] Dropdown not found:", dropdownId);
        return;
    }

    // Determine filter type from data attribute or legacy parameter
    const type = dropdown.dataset.filterType || legacyType || dropdownId;

    // Find elements using data attributes (PRIMARY) or fallback to legacy patterns
    let hiddenInput = dropdown.querySelector("[data-filter-value]");
    let searchInput = dropdown.querySelector("[data-filter-search]");
    let labelSpan = dropdown.querySelector("[data-filter-label]");
    let clearBtn = dropdown.querySelector("[data-clear-btn]");

    // LEGACY FALLBACK: Support old structure while migrating
    if (!hiddenInput) {
        hiddenInput = dropdown.querySelector('input[type="hidden"]');
    }
    if (!searchInput) {
        searchInput = dropdown.querySelector(
            '.dropdown-trigger input[type="text"]',
        );
    }
    if (!labelSpan && legacyType) {
        // Try legacy ID pattern: #label_tipo, #label_rol, etc.
        labelSpan = document.getElementById("label_" + legacyType);
    }
    if (!clearBtn) {
        // Try to find by class pattern used in some modules
        clearBtn = dropdown.querySelector(
            ".dropdown-trigger .material-icons[data-clear-btn]",
        );
    }

    // Normalize value
    const effectiveValue =
        value === null || value === undefined ? "" : String(value);

    // Update hidden input
    if (hiddenInput) {
        hiddenInput.value = effectiveValue;
    }

    // Update search input placeholder (for filter dropdowns)
    if (searchInput) {
        searchInput.placeholder = label;
        const teniaFiltro = searchInput.value !== "";
        searchInput.value = "";
        // Vaciar la caja NO devuelve por si solo las opciones que el filtro escondio:
        // se quedaban con display:none y al reabrir el desplegable aparecia con una sola
        // linea. Quien limpia el filtro es quien debe restaurar la lista.
        if (teniaFiltro && typeof window.filterDropdownOptions === "function") {
            window.filterDropdownOptions(searchInput);
        }
    }

    // Update label span text (for form dropdowns)
    if (labelSpan) {
        labelSpan.textContent = label;
    }

    // Visual feedback on trigger. IMPORTANTE: la clase .filter-active (que pinta el
    // servidor al cargar) tiene `!important`, así que GANA sobre estos estilos inline.
    // Si no la sincronizamos aquí, al limpiar un filtro (Frente/Tipo) por AJAX el
    // dropdown se quedaba azul con `!important` aunque ya no filtre nada. La toggleamos
    // según el valor real → el resalte "filtro activo" siempre refleja el estado.
    const trigger = dropdown.querySelector(".dropdown-trigger");
    if (trigger) {
        const _activo = !!effectiveValue && effectiveValue !== "all" && effectiveValue !== "";
        trigger.classList.toggle("filter-active", _activo);
        if (_activo) {
            trigger.style.background = "#e1effa";
            trigger.style.borderColor = "#0067b1";
        } else {
            trigger.style.background = "#fbfcfd";
            trigger.style.borderColor = "#cbd5e0";
        }
    }

    // Update selected state on items
    dropdown.querySelectorAll(".dropdown-item").forEach((item) => {
        const itemValue =
            item.dataset.value !== undefined ? item.dataset.value : null;
        const isSelected =
            itemValue !== null
                ? itemValue === effectiveValue
                : item.innerText.trim() === label.trim();
        item.classList.toggle("selected", isSelected);
    });

    // Close dropdown
    dropdown.classList.remove("active");

    // Toggle clear button visibility
    if (clearBtn) {
        const conValor = effectiveValue !== "" && effectiveValue !== "all";
        clearBtn.style.display = conValor ? "block" : "none";
        // La flecha (data-flecha), si la hay, va donde no está la X.
        const flecha = dropdown.querySelector("[data-flecha]");
        if (flecha) flecha.style.display = conValor ? "none" : "block";
    }

    // En movil, soltar el foco del input del dropdown para que el teclado
    // virtual se cierre tras elegir una opcion. Sin esto el teclado quedaba
    // tapando parte de la tabla despues de filtrar.
    if (
        searchInput &&
        window.matchMedia &&
        window.matchMedia("(max-width: 768px)").matches
    ) {
        searchInput.blur();
    }

    // Dispatch custom event for module-specific reactions
    window.dispatchEvent(
        new CustomEvent("dropdown-selection", {
            detail: {
                dropdownId,
                value: effectiveValue,
                label,
                inputName: type,
            },
        }),
    );
};

/**
 * Generic clear function for any dropdown
 */
window.clearDropdownFilter = function (dropdownId) {
    const dropdown = document.getElementById(dropdownId);
    if (!dropdown) return;

    const defaultLabel = dropdown.dataset.defaultLabel || "Seleccionar...";
    window.selectOption(dropdownId, "", defaultLabel);
};

// updateSelectedCount (contador de PERMISOS[]) vive en form_logic.js — fuente
// única. Carga DESPUÉS que este archivo, así que la copia que existía aquí siempre
// quedaba pisada (código muerto). Removida para evitar la colisión global.

// Manual toggle function for inline handlers (forms, etc.) - CONSOLIDATED & ROBUST
window.toggleDropdown = function (dropdownId, event) {
    if (event) event.stopPropagation();

    const dropdown = document.getElementById(dropdownId);
    if (!dropdown) return;

    // Prevent closing if clicking an input/label inside an open dropdown (e.g., Search Frentes)
    const e = event || window.event;
    if (
        e &&
        e.target &&
        (e.target.tagName === "INPUT" || e.target.tagName === "LABEL") &&
        dropdown.classList.contains("active")
    ) {
        return;
    }

    // Close all other dropdowns first using the CENTRAL helper
    closeAllDropdowns(dropdown);

    // Toggle this one
    dropdown.classList.toggle("active");

    // Limpiar el filtro viejo + enfocar: mismo helper que usa el manejador delegado.
    if (dropdown.classList.contains("active")) {
        window.prepararAperturaDropdown(dropdown);
    }
};

window.filterDropdownOptions = function (input) {
    const dropdown = input.closest(".custom-dropdown");
    if (!dropdown) return;

    // Filtro en el navegador de las listas (Frente, Tipo…). normalize: solo para saber si hay
    // algo escrito (el filtrado lo hace FuzzySearch.filtrar, más abajo).
    const normalize = (str) => {
        return str
            .toLowerCase()
            .normalize("NFD")
            .replace(/[\u0300-\u036f]/g, "");
    };

    const filter = normalize(input.value);
    const items = dropdown.querySelectorAll(
        ".dropdown-item, .filter-option-item",
    );
    // Respeta el filtrado dependiente por frente del modulo Equipos: un item marcado como
    // oculto por frente (clase 'eq-tipo-oculto', la pone eqSyncTiposFrente) NO se re-muestra
    // aunque coincida con el texto buscado. Otros dropdowns no usan esa clase.
    const elegibles = Array.prototype.filter.call(
        items,
        (i) => !i.classList.contains("eq-tipo-oculto"),
    );
    // Cada palabra escrita, en cualquier orden, primero sin margen y si nada sale con una
    // letra de margen (FuzzySearch.filtrar, la regla de todas las listas). Antes era el texto
    // tal cual y en el mismo orden: «tramo i veladero» no traía TUBERÍA DE 30'' VELADERO
    // TRAMO I. textContent y no innerText: innerText fuerza un reflow por item en cada tecla.
    // FuzzySearch va en el layout, como en los demás buscadores de frentes.
    const visibles = new Set(window.FuzzySearch.filtrar(elegibles, input.value, (i) => i.textContent));

    items.forEach((item) => {
        const shouldShow = visibles.has(item);

        // Use setProperty to override any potential CSS conflicts
        item.style.setProperty(
            "display",
            shouldShow ? "block" : "none",
            "important",
        );
    });

    // ORDEN POR RELEVANCIA (opt-in con data-fuzzy en el .custom-dropdown).
    // Sin ese atributo se filtra como arriba (filtrar) y queda el orden del HTML. Con el
    // atributo, ademas se reordenan los visibles para que el
    // mejor resultado quede arriba y se toleran erratas ("barcelna" -> BARCELONA), usando
    // el MISMO window.FuzzySearch que el resto del proyecto. Es opt-in a proposito: hay
    // ~30 dropdowns usando esta funcion y en listas cortas el orden del HTML es preferible.
    if (filter.length > 0 && dropdown.dataset.fuzzy !== undefined) {
        const rank = window.FuzzySearch.rank(elegibles, input.value, (i) => {
            const t = i.textContent.trim();
            return { label: t, haystack: t };
        });
        const enRank = new Set(rank);
        elegibles.forEach((i) =>
            i.style.setProperty("display", enRank.has(i) ? "block" : "none", "important"),
        );
        // Reordenar: el contenedor real puede ser .dropdown-item-list (algunos modulos lo
        // usan para el scroll) o el propio .dropdown-content.
        if (rank.length) {
            const lista = rank[0].parentNode;
            // Guardar la posicion original UNA vez, antes de mover nada. Sin esto, mover
            // los nodos era permanente: al borrar la busqueda la lista seguia con los
            // resultados de la ultima consulta al final, fuera de su orden alfabetico.
            if (!lista.dataset.ordenGuardado) {
                Array.prototype.forEach.call(lista.children, (n, idx) => {
                    n.dataset.ordenOriginal = idx;
                });
                lista.dataset.ordenGuardado = "1";
            }
            rank.forEach((i) => lista.appendChild(i));
        }
    }

    // Sin texto de busqueda se devuelve la lista a su orden original (ver arriba).
    if (filter.length === 0 && dropdown.dataset.fuzzy !== undefined) {
        const lista = dropdown.querySelector(".dropdown-item-list") ||
                      dropdown.querySelector(".dropdown-content");
        if (lista && lista.dataset.ordenGuardado) {
            Array.prototype.slice
                .call(lista.children)
                .sort((a, b) => (a.dataset.ordenOriginal || 0) - (b.dataset.ordenOriginal || 0))
                .forEach((n) => lista.appendChild(n));
        }
    }

    // Reset scroll position to top to ensure results are seen
    const content =
        dropdown.querySelector(".dropdown-content") ||
        dropdown.querySelector(".dropdown-item-list");
    if (content) content.scrollTop = 0;

    if (filter.length > 0) {
        dropdown.classList.add("active");
    }
};

// EQUIPOS: «Limpiar» del panel Filtros Avanzados (onclick en admin/equipos/index.blade.php).
window.clearAdvancedFilters = function () {
    if (window.searchTimeout) clearTimeout(window.searchTimeout);

    // Clear all Custom Dropdown Advanced Filters
    const advFilters = [
        'modeloAdvFilter', 'marcaAdvFilter', 'anioAdvFilter',
        'categoriaAdvFilter', 'estadoAdvFilter', 'gpsAdvFilter',
        'colorAdvFilter', 'confirmadoAdvFilter', 'combustibleAdvFilter',
    ];
    advFilters.forEach(id => {
        if (document.getElementById(id) && typeof window.clearDropdownFilter === 'function') {
            window.clearDropdownFilter(id);
        }
    });

    // Detalle (Patio/Subdivisión) es un input oculto controlado por el panel lateral, no un dropdown.
    const detalleUbic = document.getElementById('detalleUbicacionFilter');
    if (detalleUbic) detalleUbic.value = '';
    // «Detalle», «Titular» y «Aseguradora» (sin recargar: la recarga va al final).
    if (window.eqTextosLimpiar) window.eqTextosLimpiar();

    // Clear Doc Filters (Equipos + Auxiliares). 'chk_adicional' (Certificado) es compartido.
    ["chk_propiedad", "chk_poliza", "chk_rotc", "chk_racda", "chk_adicional", "chk_adicional_2"].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.checked = false;
    });
    // Sin documentos tildados, el lado "Con / Sin / Todos" del Consolidado vuelve a su valor
    // de siempre (si no, esta recarga todavía mandaba doc_presence=sin).
    window.__equiposDocPresence = 'con';

    if (document.getElementById('equiposTableBody') && typeof window.loadEquipos === 'function') {
        window.loadEquipos();
    }
};


// Register with Module Manager
// Since we use Event Delegation now, we don't need to re-attach listeners on navigation!
// This makes the app much lighter and faster.
if (typeof ModuleManager !== 'undefined') {
    ModuleManager.register(
        "uicomponents",
        () => false, // Return false prevents re-initialization since it's now globally handled
        () => { }, // No-op initializer
    );
}

/**
 * ═══════════════════════════════════════════════════════════════════════
 * GLOBAL DETAILS MODAL LOGIC (IMPROVED)
 * ═══════════════════════════════════════════════════════════════════════
 */
window.showDetailsImproved = function (target, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }

    if (!target || !target.dataset) {
        console.error("showDetailsImproved called without valid target");
        return;
    }
    
    let d = { ...target.dataset };
    if (!d.equipoId) {
        console.error("showDetailsImproved called without equipoId");
        return;
    }

    if (window.equiposData && window.equiposData[d.equipoId]) {
        d = { ...d, ...window.equiposData[d.equipoId] };
    }



    const modal = document.getElementById("detailsModal");

    // Reset Accordions (Close all sections so they are closed by default)
    if (modal) {
        // Movilizaciones oculta la ficha (visibility) y la devuelve tras su fundido; si se
        // reabre antes, se quita aqui para que no quede invisible comiendose los clics.
        // Con Movilizaciones ABIERTO no: esta funcion tambien re-pinta la ficha (p. ej. al
        // terminar una subida de PDF) y la volveria a mostrar detras.
        const movAbierto = document.getElementById("movilizacionesModal");
        if (!movAbierto || !movAbierto.classList.contains("active")) modal.style.visibility = "";
        modal
            .querySelectorAll("details")
            .forEach((det) => det.removeAttribute("open"));
        // Desde Alertas de Documentos (data-solo-documentos en el botón): solo la
        // Documentación Legal, ya abierta. Desde cualquier otro sitio, la ficha completa.
        const soloDocs = target.dataset.soloDocumentos === "1";
        modal.classList.toggle("solo-documentos", soloDocs);
        const docs = document.getElementById("docs_accordion");
        if (soloDocs && docs) docs.setAttribute("open", "");
    }

    // Helper to identify empty values (also rejects the string "null" emitted by PHP when value is null)
    const isValid = (val) => val && val !== "N/A" && val !== "" && val !== "null" && val !== "undefined";

    // Helper to set text
    const set = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.innerText = val || "N/A";
    };

    // Helper to format date YYYY-MM-DD -> DD/MM/YYYY
    // El formateo vive en dom_helpers.js (window.formatearFecha), que el layout carga en
    // el <head>: lo comparten esta ficha y la del auxiliar, que antes tenia su propia
    // copia. Aqui se conserva el nombre local para no tocar los cuatro sitios que lo usan.
    const formatDate = window.formatearFecha;

    // ── Título y subtítulo del modal
    // FORCE UPDATE title with Type
    const typeText = target.getAttribute("data-tipo") || d.tipo || "Equipo";
    const titleVal =
        typeText !== "undefined" && typeText !== "null" ? typeText : "Equipo";
    set("modal_equipo_title", titleVal);
    const titleEl = document.getElementById("modal_equipo_title");
    if (titleEl) titleEl.style.textTransform = "uppercase";

    // Botón "confirmar en sitio" del header: sincroniza id + estado del equipo abierto
    // (lo togglea window.toggleConfirmacionSitio). Solo existe con permiso equipos.edit.
    const confBtn = document.getElementById("btn_confirmar_sitio_modal");
    if (confBtn) {
        const conf = String(d.confirmado) === "1";
        confBtn.dataset.equipoId = d.equipoId;
        confBtn.dataset.confirmado = conf ? "1" : "0";
        const ci = confBtn.querySelector(".material-icons");
        if (ci) ci.textContent = conf ? "check_circle" : "radio_button_unchecked";
        confBtn.style.color = conf ? "#4ade80" : "white";
        confBtn.title = conf ? "Confirmado en sitio (click para quitar)" : "Confirmar presencia en sitio";
    }

    // Boton "Movilizaciones" del cuerpo: solo se le pasa el id del equipo abierto.
    // NO se piden datos aqui — el historial se trae al pulsar (ver #movilizacionesModal
    // al final de este archivo), no cada vez que alguien abre un detalle.
    const movBtn = document.getElementById("btn_ver_movilizaciones");
    if (movBtn) movBtn.dataset.equipoId = d.equipoId;

    // Encabezado: solo el serial de chasis (la PLACA se quitó del header por
    // solicitud del usuario; sigue visible en el cuerpo del modal — #d_placa).
    const subtitleParts = [];
    if (d.chasis && d.chasis !== "N/A")
        subtitleParts.push(`Serial: ${d.chasis}`);
    set("modal_equipo_subtitle", subtitleParts.join(" - "));

    // GPS Button
    const gpsBtn = document.getElementById("modal_gps_btn");
    if (gpsBtn) {
        const rawGps = (d.linkGps || "").trim();
        // Solo un enlace de verdad: hay fichas con texto suelto en LINK_GPS (p. ej. "VEHICULO CEDIDO").
        if (isValid(rawGps) && /^https?:\/\//i.test(rawGps)) {
            // El modal pide los datos por el id (MapaController::equipoGps), no por este enlace.
            // data-url se sigue poniendo por si hace falta el enlace crudo, pero hoy no lo lee
            // nadie: los botones que lo abrían se quitaron del modal (28-09-2026).
            gpsBtn.dataset.equipoId = d.equipoId || '';
            gpsBtn.dataset.url = rawGps;

            // Limpiar si el dato guardado en base de datos ya trae la palabra "Placa:" o "Serial:" adentro
            let rawPlaca = d.placa ? d.placa.toString().replace(/^(placa|serial)[\:\s\-]+/i, '').trim() : '';
            let rawChasis = d.chasis ? d.chasis.toString().replace(/^(placa|serial)[\:\s\-]+/i, '').trim() : '';

            let strPlaca = (isValid(rawPlaca) && rawPlaca !== "N/A") ? rawPlaca : "Sin Placa";
            let strChasis = isValid(rawChasis) ? rawChasis : "Sin Chasis";

            gpsBtn.dataset.equipoName   = strPlaca;
            gpsBtn.dataset.equipoSerial = strChasis;
            gpsBtn.dataset.equipoTipo   = (d.tipo && d.tipo !== 'null' && d.tipo !== 'undefined') ? d.tipo : '';

            gpsBtn.style.display = "inline-flex";
        } else {
            gpsBtn.style.display = "none";
        }
    }


    // General Info (d_marca, d_modelo, d_motor_serial ocultos — ya aparecen en la tabla principal)
    set("d_anio", d.anio);
    set("d_categoria", d.categoria);
    set("d_combustible", d.combustible);
    set("d_consumo", d.consumo);
    // Serial del brazo: la fila solo existe para los equipos con brazo o grúa
    // (Equipo::toDetailsPayload manda null en los demás; viejos data-* sin el dato, undefined).
    const brazoRow = document.getElementById("d_serial_brazo_row");
    if (brazoRow) {
        const conBrazo = d.serialBrazo != null;
        brazoRow.style.display = conBrazo ? "flex" : "none";
        if (conBrazo) set("d_serial_brazo", d.serialBrazo);
    }

    // ID del equipo activo: usado por saveResponsable y otros flujos del modal
    window._quickEditEquipoId = d.equipoId || '';

    // Docs
    set("d_titular", d.titular);
    set("d_placa", d.placa);
    set("d_nro_doc", d.nroDoc);

    const vencSeguroEl = document.getElementById("d_venc_seguro");
    if (vencSeguroEl) {
        vencSeguroEl.innerText = formatDate(d.vencSeguro);
        // Add color logic if needed for expiration
    }

    set("d_fecha_rotc", formatDate(d.fechaRotc));
    set("d_fecha_racda", formatDate(d.fechaRacda));
    set("d_fecha_adicional", formatDate(d.fechaAdicional));
    // d_fecha_adicional_2 eliminado: Compraventa no tiene fecha de vencimiento

    // Document Action Buttons Generator
    const createDocBtn = (containerId, type, link, label, equipoId) => {
        const container = document.getElementById(containerId);
        if (!container) return;

        if (isValid(link)) {
            // PDF existe — solo botón de Ver
            container.innerHTML = `
                <div class="pdf-btn-container" data-doc-tipo="${type}" style="display:flex; align-items:center; position:relative;">
                    <button type="button" class="pdf-doc-btn"
                        onclick="event.stopPropagation(); openPdfPreview('${link}', '${type}', '${label}', '${equipoId}')"
                        title="Ver documento: ${label}">
                        <i class="material-icons">description</i>
                    </button>
                </div>
            `;
        } else {
            // Sin PDF — mostrar botón de carga solo si tiene permiso
            if (typeof window.CAN_UPDATE_INFO !== "undefined" && window.CAN_UPDATE_INFO === false) {
                container.innerHTML = `<span style="color: #94a3b8; font-size: 12px; font-style: italic; display: flex; align-items: center; justify-content: flex-end; height: 36px;">Sin Documento</span>`;
                return;
            }

            const inputId = `input_upload_${type}_${equipoId}`;
            container.innerHTML = `
                <div style="position: relative; width: 30px; height: 30px;">
                    <input type="file" id="${inputId}" accept="application/pdf" style="display: none;" onchange="uploadDocument(this, '${type}', '${equipoId}', '${containerId}', '${label}')">
                    <label for="${inputId}"
                        style="display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; background: #fbfcfd; color: #3b82f6; border: 1px dashed #3b82f6; border-radius: 6px; transition: 0.2s; cursor: default;"
                        onmouseover="this.style.background='#eff6ff'"
                        onmouseout="this.style.background='#fbfcfd'"
                        title="Cargar ${label}">
                        <i class="material-icons" style="font-size: 18px;">cloud_upload</i>
                    </label>
                </div>
            `;
        }

    };

    const eqId = d.equipoId;
    createDocBtn("d_btn_propiedad", "propiedad", d.linkPropiedad, "Propiedad", eqId);
    createDocBtn("d_btn_poliza", "poliza", d.linkSeguro, "Póliza", eqId);
    createDocBtn("d_btn_rotc", "rotc", d.linkRotc, "ROTC", eqId);
    createDocBtn("d_btn_racda", "racda", d.linkRacda, "RACDA", eqId);
    // "Certificado Asociado" y "Compraventa" se ven siempre, con su rótulo fijo en la vista.
    createDocBtn("d_btn_adicional", "adicional", d.linkAdicional, 'Certificado Asociado', eqId);
    createDocBtn("d_btn_adicional_2", "adicional_2", d.linkAdicional2, 'Compraventa', eqId);

    // Documento de EMBARQUE (BL). Tampoco viaja en el dataset (mismo motivo que los anexos,
    // abajo): se pide al abrir el detalle y la fila solo aparece si el equipo tiene uno.
    const rowEmbarque = document.getElementById('d_row_embarque');
    // Se BORRA lo del equipo anterior SIEMPRE, aunque luego no se vaya a preguntar por este: si
    // el reset viviera dentro del if, un equipo sin id dejaria en pantalla la fila del anterior
    // —visible y con su boton armado— y abriria el BL de otro.
    if (rowEmbarque) {
        // hidden y no style.display: en el teléfono .detail-row-doc lleva display:flex !important
        // y le ganaba al display:none (la fila salía con el botón aunque no hubiera BL).
        rowEmbarque.hidden = true;
        const btnEmbarque = document.getElementById('d_btn_embarque');
        if (btnEmbarque) btnEmbarque.onclick = null;
    }
    if (rowEmbarque && eqId) {
        fetch('/admin/equipos/' + eqId + '/embarque', { headers: { 'Accept': 'application/json' } })
            .then(r => (r.ok ? r.json() : null))
            .then(res => {
                const emb = res && res.embarque;
                // Otro equipo abierto mientras llegaba la respuesta: no se pinta aqui.
                if (!emb || String(window._quickEditEquipoId || '') !== String(eqId)) return;
                // textContent: el buque sale del texto del PDF, asi que nunca como HTML.
                // El rotulo de la fila dice que papel es ("Embarque BL" o "Certificado de origen").
                const rotulo = emb.rotulo || 'Embarque BL';
                const rotuloEl = document.getElementById('d_embarque_rotulo');
                if (rotuloEl) rotuloEl.textContent = rotulo;
                // En la fila, solo el nombre del barco y la fecha (pedido del cliente 13-11-2026;
                // el lector del BL ya guarda el buque sin el viaje). Sin buque, el numero del
                // documento. El numero y lo demas estan en el globo y en el visor.
                const txt = document.getElementById('d_embarque_txt');
                txt.textContent = (emb.buque || emb.nro || 's/n') + (emb.fecha ? ' · ' + emb.fecha : '');
                txt.title = [emb.nro && 'BL ' + emb.nro, emb.buque].filter(Boolean).join(' · ');
                const btn = document.getElementById('d_btn_embarque');
                btn.title = 'Ver ' + rotulo.toLowerCase() + (emb.buque ? ' (' + emb.buque + ')' : '');
                // El MISMO visor que el resto de los documentos, con su panel de datos (los del
                // BL, que se editan con el permiso de siempre). No se sube ni se borra desde
                // aqui —lo pone la carga masiva y es de todo el embarque—: openPdfPreview
                // esconde "Subir" y "Eliminar" para el tipo 'embarque'.
                btn.onclick = function (ev) {
                    ev.stopPropagation();
                    if (typeof window.openPdfPreview !== 'function') return;
                    window.openPdfPreview(emb.link, 'embarque',
                        rotulo + ' ' + (emb.nro || '') + (emb.buque ? ' · ' + emb.buque : ''),
                        eqId, '', false);
                };

                // Siempre debajo del titulo de propiedad (su sitio en la vista).
                rowEmbarque.hidden = false;
            })
            .catch(() => {});   // sin embarque la ficha se ve como siempre
    }

    // Contador de CORRECCIONES ANEXAS sobre el boton del documento.
    // Los anexos no viajan en el dataset de cada fila: la tabla trae ~1.200
    // equipos y engordaria el HTML de todas para un dato que solo mira quien abre
    // el detalle. Se piden aqui, una vez por equipo, y se pintan encima.
    if (typeof window.cargarAnexosEquipo === 'function' && eqId) {
        window.cargarAnexosEquipo(eqId).then(() => {   // sin cache: siempre fresco
            // El usuario pudo cerrar el detalle o abrir otro equipo mientras
            // llegaba la respuesta: sin esto, las correcciones de un equipo se
            // pintarian sobre los botones de otro.
            if (String(window._quickEditEquipoId || '') === String(eqId)) {
                window._pintarBadgesAnexos(eqId);
            }
        });
    }

    // Show Modal
    if (modal) {
        // Elevar z-index para que el modal de detalles siempre quede
        // encima del panel de alertas (z-index: 9500) u otros overlays.
        modal.style.zIndex = '10000';
        modal.style.display = "flex";
        // Bloquear el scroll del módulo de atrás mientras el detalle está abierto (igual
        // que el modal de auxiliares). closeDetailsModal lo restaura. Sin esto, la página
        // se desplazaba detrás del detalle y del visor de PDF abierto desde aquí.
        // Fuente única: window.bloquearScrollFondo (layout_ui.js) bloquea html + body.
        window.bloquearScrollFondo();
        // El cambio de display debe aplicarse ANTES de poner .active, o la transición de
        // opacidad no arranca. Antes se forzaba con `void modal.offsetWidth`, pero leer
        // offsetWidth obliga al navegador a RECALCULAR EL DISEÑO COMPLETO en ese instante,
        // y esta pantalla lleva ~1.200 filas de tabla: ese recálculo síncrono es justo lo
        // que hacía que el modal tardara en aparecer. requestAnimationFrame consigue lo
        // mismo aprovechando el frame que el navegador iba a pintar igual.
        // Se guarda el handle para poder cancelarlo si se cierra antes de que llegue el frame.
        modal._rafAbrir = requestAnimationFrame(function () {
            modal._rafAbrir = null;
            modal.classList.add("active");
        });
    }

    window.activeEquipoButton = target;

    // ── Equipo Anclado (REMOLCADOR/REMOLCABLE) ───────────────
    // Solo se muestra si d.anchorId es valido (el equipo esta anclado a otro).
    const anclajeAccordion = document.getElementById('anclaje_accordion');
    const anclajeCard      = document.getElementById('anclaje_card');
    const hasAnchor = isValid(d.anchorId);
    if (anclajeAccordion && anclajeCard) {
        if (hasAnchor && d.anchorOtroFrente) {
            // Anclado a un equipo de un frente que el usuario no tiene asignado: se dice que
            // está anclado, pero sin la placa, el serial ni la foto de ese equipo.
            anclajeCard.innerHTML = `
                <div style="width:48px;height:48px;border-radius:8px;background:#f1f5f9;color:#64748b;display:flex;align-items:center;justify-content:center;flex-shrink:0;border:1px solid #cbd5e0;"><i class="material-icons" style="font-size:22px;">lock</i></div>
                <div style="flex:1;min-width:0;">
                    <strong style="font-size:13px;color:#000;text-transform:uppercase;letter-spacing:0.3px;">Equipo de otro frente</strong>
                    <div style="font-size:12px;color:#000;margin-top:3px;">Anclado a un equipo de un frente que no tienes asignado.</div>
                </div>
                <i class="material-icons" style="color:#10b981;font-size:18px;flex-shrink:0;" title="Anclado">link</i>
            `;
            anclajeAccordion.style.display = 'block';
        } else if (hasAnchor) {
            // Datos del equipo (serial, placa, marca, rol...): se pintan escapados.
            const esc = window.escapeHtml;
            const anchorTipo   = d.anchorTipoNombre || 'Equipo';
            const anchorMarca  = d.anchorMarca || '';
            const anchorPlaca  = (d.anchorPlaca && d.anchorPlaca !== 'N/A') ? d.anchorPlaca : '';
            const anchorSerial = (d.anchorSerial && d.anchorSerial !== 'N/A') ? d.anchorSerial : '';
            const anchorCode   = d.anchorCode || '';
            const anchorRol    = d.anchorRol || '';
            const anchorFoto   = d.anchorFoto || '';
            const idPrincipal  = anchorPlaca || anchorSerial || anchorCode || ('#' + d.anchorId);
            const idLabel      = anchorPlaca ? 'Placa' : (anchorSerial ? 'Chasis' : (anchorCode ? 'Código' : 'ID'));
            const rolBadge = anchorRol
                ? `<span style="background:#e0e7ff;color:#3730a3;font-size:9.5px;font-weight:800;padding:2px 8px;border-radius:999px;text-transform:uppercase;letter-spacing:0.4px;">${esc(anchorRol)}</span>`
                : '';
            const fotoHtml = isValid(anchorFoto)
                ? `<img src="${esc(anchorFoto)}" alt="" style="width:48px;height:48px;border-radius:8px;object-fit:contain;background:white;border:1px solid #cbd5e0;flex-shrink:0;" onerror="this.outerHTML='<div style=&quot;width:48px;height:48px;border-radius:8px;background:#eff6ff;color:#1e40af;display:flex;align-items:center;justify-content:center;flex-shrink:0;border:1px solid #cbd5e0;&quot;><i class=&quot;material-icons&quot; style=&quot;font-size:22px;&quot;>directions_car</i></div>'">`
                : `<div style="width:48px;height:48px;border-radius:8px;background:#eff6ff;color:#1e40af;display:flex;align-items:center;justify-content:center;flex-shrink:0;border:1px solid #cbd5e0;"><i class="material-icons" style="font-size:22px;">directions_car</i></div>`;
            anclajeCard.innerHTML = `
                ${fotoHtml}
                <div style="flex:1;min-width:0;">
                    <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;flex-wrap:wrap;">
                        <strong style="font-size:13px;color:#000;text-transform:uppercase;letter-spacing:0.3px;">${esc(anchorTipo)}</strong>
                        ${rolBadge}
                    </div>
                    <!-- Datos en NEGRO (antes #475569 y #64748b, gris): costaba leerlos.
                         "Sin marca" se queda gris a propósito — es la AUSENCIA de un dato y
                         en negro se leería como si el equipo tuviera esa marca. -->
                    <div style="font-size:12px;color:#000;font-weight:600;">${esc(anchorMarca) || '<em style=\"color:#94a3b8;font-weight:400;\">Sin marca</em>'}</div>
                    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:4px;font-size:11px;color:#000;">
                        <span style="display:flex;align-items:center;gap:3px;"><i class="material-icons" style="font-size:11px;">${anchorPlaca?'featured_play_list':(anchorSerial?'fingerprint':'tag')}</i><strong style="color:#000;">${idLabel}:</strong> ${esc(idPrincipal)}</span>
                        ${anchorCode && idLabel !== 'Código' ? `<span style="display:flex;align-items:center;gap:3px;"><i class="material-icons" style="font-size:11px;">qr_code_2</i>${esc(anchorCode)}</span>` : ''}
                    </div>
                </div>
                <i class="material-icons" style="color:#10b981;font-size:18px;flex-shrink:0;" title="Anclado">link</i>
            `;
            anclajeAccordion.style.display = 'block';
        } else {
            anclajeAccordion.style.display = 'none';
            anclajeCard.innerHTML = '';
        }
    }

    // ── Cargar Sub-activos vinculados ────────────────────────
    const saAccordion = document.getElementById('sa_accordion');
    const saList      = document.getElementById('sa_list');
    const saBadge     = document.getElementById('sa_count_badge');
    const subCount = parseInt(d.subCount || "0", 10);

    if (saAccordion && saList && eqId) {
        if (subCount > 0) {
            saAccordion.style.display = 'block';
            saList.innerHTML = '<p style="color:#94a3b8;font-size:12px;text-align:center;padding:8px;">Cargando...</p>';
            if (saBadge) saBadge.textContent = subCount;

            // Tipos alineados con el nuevo modulo Equipos Auxiliares (App\Models\EquipoAuxiliar).
            const SA_TIPO_CFG = {
                MAQUINA_DE_SOLDAR: { icon: 'flash_on',    color: '#f59e0b', bg: '#fff7ed', label: 'Máq. Soldar'   },
                LUMINARIA:        { icon: 'lightbulb',    color: '#eab308', bg: '#fefce8', label: 'Luminaria'     },
                COMPRESOR:        { icon: 'compress',     color: '#0ea5e9', bg: '#f0f9ff', label: 'Compresor'     },
                PLANTA_ELECTRICA: { icon: 'bolt',         color: '#eab308', bg: '#fefce8', label: 'Planta Eléc.'  },
                CONTAINER:        { icon: 'inventory_2',  color: '#6366f1', bg: '#eef2ff', label: 'Contenedor'    },
                OTRO:             { icon: 'build',        color: '#64748b', bg: '#f1f5f9', label: 'Otro'          },
            };
            // Cache en memoria 30s para evitar fetches duplicados al reabrir el mismo modal
            window._byHostCache = window._byHostCache || new Map();
            const cacheKey = String(eqId);
            const cached   = window._byHostCache.get(cacheKey);
            const now      = Date.now();
            const cachedPromise = (cached && (now - cached.t) < 30000)
                ? Promise.resolve(cached.data)
                : window.apiFetch(`/admin/equipos-auxiliares/by-host/${eqId}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(r => r.json())
                    .then(data => {
                        window._byHostCache.set(cacheKey, { data, t: Date.now() });
                        return data;
                    });
            cachedPromise
            .then(json => {
                if (!json.ok || json.data.length === 0) {
                    saList.innerHTML = '<p style="color:#94a3b8;font-size:12px;text-align:center;padding:8px;">No hay equipos auxiliares vinculados.</p>';
                    return;
                }
                saAccordion.style.display = 'block';
                if (saBadge) saBadge.textContent = json.data.length;
                
                const esc = window.escapeHtml;
                saList.innerHTML = json.data.map(sa => {
                    const tc = SA_TIPO_CFG[sa.tipo] || SA_TIPO_CFG.OTRO;
                    const estadoColor = sa.estado === 'OPERATIVO' ? '#16a34a' : (sa.estado === 'INOPERATIVO' ? '#dc2626' : '#64748b');

                    // Foto: si el auxiliar tiene foto propia se muestra (object-fit:cover
                    // para llenar el cuadrado 44x44); si no, placeholder gris con icono
                    // del tipo. onerror cae al placeholder si la URL falla.
                    const foto = sa.foto
                        ? `<div style="width:44px;height:44px;border-radius:9px;overflow:hidden;border:1px solid #cbd5e0;flex-shrink:0;background:#f1f5f9;">
                                <img src="${esc(sa.foto)}" alt="" style="width:100%;height:100%;object-fit:cover;display:block;"
                                     onerror="this.outerHTML='<span class=&quot;material-icons&quot; style=&quot;font-size:22px;color:#94a3b8;display:flex;align-items:center;justify-content:center;width:100%;height:100%;&quot;>${tc.icon}</span>'">
                           </div>`
                        : `<div style="width:44px;height:44px;border-radius:9px;background:#f1f5f9;display:flex;align-items:center;justify-content:center;border:1px solid #cbd5e0;flex-shrink:0;">
                                <span class="material-icons" style="font-size:22px;color:#94a3b8;">${tc.icon}</span>
                           </div>`;

                    // Mismo layout que la tarjeta "Vinculación" (hostCard) del modal del auxiliar
                    // para que se vean IGUALES: 3 líneas → (TIPO · MARCA · MODELO) gris / serial /
                    // estado con ícono. Sin badge a la derecha.
                    const marcaModelo = esc([sa.marca, sa.modelo].filter(Boolean).join(' · '));
                    // Si el tipo cae al fallback OTRO (sea "OTRO" real o un tipo sin config
                    // propia, p.ej. HIDROJET o MONTACARGA) NO se antepone la palabra "Otro"
                    // (no aporta y molesta): se muestra solo la marca/modelo. Para tipos con
                    // config propia sí va "TIPO · MARCA · MODELO".
                    const esOtro = (tc === SA_TIPO_CFG.OTRO);
                    const tipoMarcaLine = esOtro
                        ? (marcaModelo.toUpperCase() || tc.label)
                        : (marcaModelo
                            ? `${tc.label} <span style="color:#cbd5e1;font-weight:600;">·</span> ${marcaModelo.toUpperCase()}`
                            : tc.label);
                    const estadoIcon = sa.estado === 'OPERATIVO' ? 'check_circle' : (sa.estado === 'INOPERATIVO' ? 'cancel' : 'help');
                    const estadoLine = `<span style="font-size:11px;color:${estadoColor};font-weight:700;display:inline-flex;align-items:center;gap:3px;margin-top:1px;"><i class="material-icons" style="font-size:13px;">${estadoIcon}</i>${esc(String(sa.estado || '').replace('_',' '))}</span>`;

                    // Fila de documento del auxiliar — mismo estilo que los docs propios (nombre
                    // en gris + botón-ícono para ver el PDF, o "No cargado"). Abre el visor
                    // solo-lectura sin salir del modal (equipoId=0 + skipMetadata=true).
                    const docRow = (label, link, docType) => `
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;padding:3px 0;border-bottom:1px dashed #f1f5f9;">
                            <span style="color:#64748b;font-size:12px;">${label}</span>
                            ${link
                                ? `<button class="pdf-doc-btn" type="button" title="Ver PDF" onclick="event.stopPropagation(); window.openPdfPreview('${window.escapeAttrJs(link)}','${docType}','${label}',0,'',true,'auxiliar');" ><i class="material-icons">description</i></button>`
                                : `<span style="color:#94a3b8;font-size:12px;">No cargado</span>`}
                        </div>`;

                    // <summary> con el MISMO layout que la tarjeta "Vinculación" (hostCard): foto +
                    // 3 líneas (tipo·marca·modelo / serial / estado) + chevron. Panel con SOLO los
                    // PDFs (el serial ya va en el summary; el Cód. interno se omite por redundante).
                    return `<details style="background:#f8fafc;border-radius:10px;border:1px solid #e2e8f0;overflow:hidden;">
                        <summary style="display:flex;align-items:center;gap:10px;padding:8px 10px;cursor:default;list-style:none;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='transparent'">
                            ${foto}
                            <div style="display:flex;flex-direction:column;flex:1;min-width:0;gap:2px;">
                                <!-- Tipo·marca·modelo y serial en NEGRO (antes #94a3b8 y
                                     #1e293b): son los datos que identifican al auxiliar y en
                                     gris claro se perdían sobre el fondo #f8fafc de la tarjeta. -->
                                <span style="font-size:10px;font-weight:700;color:#000;text-transform:uppercase;letter-spacing:0.4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${tipoMarcaLine}</span>
                                <span style="font-size:11px;font-weight:700;color:#000;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;line-height:1.25;">${esc(sa.serial) || '—'}</span>
                                ${estadoLine}
                            </div>
                            <i class="material-icons" style="font-size:18px;color:#94a3b8;flex-shrink:0;" title="Ver documentos">expand_more</i>
                        </summary>
                        <div style="padding:1px 14px 4px;border-top:1px dashed #e2e8f0;background:#fff;">
                            ${docRow('Propiedad', sa.link_doc_propiedad, 'propiedad')}
                            ${docRow('Certificado', sa.link_certificado, 'certificado')}
                        </div>
                    </details>`;
                }).join('');
            })
            .catch(() => { 
                saList.innerHTML = '<p style="color:#dc2626;font-size:12px;text-align:center;padding:8px;">Error al cargar.</p>'; 
            });
        } else {
            saAccordion.style.display = 'none';
        }
    }

    // ── Cargar Responsables Asignados ────────────────────────
    const respAccordion = document.getElementById('responsable_accordion');
    if (respAccordion && eqId) {
        respAccordion.style.display = 'block';
        window.loadResponsables(eqId);
    }
};

window.closeDetailsModal = function (event) {
    if (event) event.preventDefault();

    // Auto-save responsable si hay texto en los campos
    const respCedula = document.getElementById('resp_cedula');
    const respNombre = document.getElementById('resp_nombre');
    if (respCedula && respNombre && (respCedula.value.trim() !== '' || respNombre.value.trim() !== '')) {
        if (typeof window.saveResponsable === "function") {
            window.saveResponsable(true); // true = autoSave al cerrar
        }
    }

    const modal = document.getElementById("detailsModal");
    if (modal) {
        // Si quedaba pendiente el rAF que abre (abrir y cerrar en el mismo frame), se cancela:
        // si no, el modal volvería a hacerse visible justo después de haberlo cerrado.
        if (modal._rafAbrir) { cancelAnimationFrame(modal._rafAbrir); modal._rafAbrir = null; }
        modal.classList.remove("active");
        // Ocultar DESPUÉS del fundido. La duración se LEE del CSS en vez de repetirla aquí:
        // estaba fija en 300 ms y al cambiar la transición de .modal-overlay el overlay se
        // quedaba invisible pero tapando los clics durante la diferencia.
        // Number.isFinite y no `|| 0.18`: con la transición en 0s (p. ej. si algún día se
        // respeta prefers-reduced-motion) parseFloat da 0, que es falsy, y el modal se
        // quedaría 180 ms invisible comiéndose los clics. 0 es un valor válido.
        const dur = parseFloat(getComputedStyle(modal).transitionDuration);
        const ms  = Number.isFinite(dur) ? dur * 1000 : 180;
        setTimeout(() => {
            // Si se REABRIO durante el fundido, no ocultar (mismo cuidado que Movilizaciones).
            // _rafAbrir: reabierto y esperando el frame que le pone .active.
            if (!modal.classList.contains("active") && !modal._rafAbrir) modal.style.display = "none";
        }, ms);
    }

    // Restaurar el scroll del fondo. restaurarScrollFondo (layout_ui.js) solo libera si NO
    // queda ninguna otra capa abierta —el visor de PDF, o el panel de alertas del menú
    // (expiredDocsContainer), que también bloquea el fondo—; si alguna sigue abierta,
    // mantiene el bloqueo.
    window.restaurarScrollFondo();
};

window.loadResponsables = (function () {
    // Guard: evita llamadas simultáneas al mismo equipo
    // (el SPA puede registrar el listener varias veces al recargar scripts)
    let _inFlight = null;

    return function loadResponsables(equipoId) {
        // Si ya hay una petición activa para este mismo equipo, ignorar
        if (_inFlight === String(equipoId)) return;
        _inFlight = String(equipoId);

        const list = document.getElementById('responsable_list');

        const formContainer = document.getElementById('responsable_form_container');
        const inputCed = document.getElementById('resp_cedula');
        const inputNom = document.getElementById('resp_nombre');

        if (formContainer && inputCed && inputNom) {
            // Siempre arrancar con form oculto; lo mostramos solo si no hay
            // responsables o si el usuario toca el lapiz.
            formContainer.style.display = 'none';
            inputCed.value = '';
            inputNom.value = '';
        }

        if (!list) { _inFlight = null; return; }

        list.innerHTML = '<p style="color:#94a3b8;font-size:12px;text-align:center;padding:8px;">Cargando responsables...</p>';

        // El boton lapiz para mostrar el form esta ahora en el header del
        // accordion (ver equipment_details_modal.blade.php #responsable_edit_pencil_header).
        // Aqui ya no inyectamos ninguno al final de la lista.

        window.apiFetch(`/admin/equipos/${equipoId}/responsables`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(r => r.json())
        .then(res => {
            // Regla UX:
            // - Sin responsables -> mostrar el form para que el usuario capture el primero.
            // - Con responsables -> ocultar form, mostrar lista compacta + boton lapiz.
            //   Al tocar el lapiz aparece el form para anexar uno nuevo (el backend
            //   rota el mas viejo manteniendo solo 2 en historial).
            if (!res.success || res.data.length === 0) {
                list.innerHTML = '';
                if (formContainer) formContainer.style.display = 'flex';
                return;
            }

            list.innerHTML = res.data.map((r, index) => {
                const isCurrent = index === 0;
                const bg     = isCurrent ? '#f0fdf4' : '#f8fafc';
                const border = isCurrent ? '#bbf7d0' : '#e2e8f0';
                // Badge "Actual" / "Anterior" para que el usuario entienda el orden
                // sin necesidad de un boton edit (form siempre visible abajo).
                const statusBadge = isCurrent
                    ? '<span style="background:#dcfce7;color:#166534;font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;white-space:nowrap;">Actual</span>'
                    : '<span style="background:#e2e8f0;color:#475569;font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;white-space:nowrap;">Anterior</span>';

                const f = new Date(r.FECHA_ASIGNACION);
                const dStr = isNaN(f.getTime()) ? r.FECHA_ASIGNACION : f.toLocaleDateString('es-VE');

                return `
                <div style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:${bg};border-radius:10px;border:1px solid ${border};transition:background .15s;">
                    <div style="width:36px;height:36px;border-radius:50%;background:#e2e8f0;display:flex;align-items:center;justify-content:center;color:#64748b;font-weight:700;font-size:14px;">
                        ${window.escapeHtml(r.PERSONA_ASIGNADA.charAt(0).toUpperCase())}
                    </div>
                    <div style="flex:1;min-width:0;">
                        <div style="display:flex;align-items:center;gap:6px;">
                            <span style="font-size:13px;font-weight:700;color:#1e293b;word-wrap:break-word;overflow-wrap:break-word;line-height:1.2;">${window.escapeHtml(r.PERSONA_ASIGNADA)}</span>
                        </div>
                        <div style="font-size:11px;color:#64748b;margin-top:2px;">
                            C.I. ${window.escapeHtml(r.CEDULA_RESPONSABLE)} &nbsp;&bull;&nbsp; Asignado el ${window.escapeHtml(dStr)}
                        </div>
                    </div>
                    ${statusBadge}
                </div>`;
            }).join('');
        })
        .catch(() => {
            list.innerHTML = '<p style="color:#dc2626;font-size:12px;text-align:center;padding:8px;">Error al cargar responsables.</p>';
        })
        .finally(() => {
            // Liberar el guard cuando la petición termina
            _inFlight = null;
        });
    };
})();

window.saveResponsable = function(isAutoSave = false) {
    const equipoId = window._quickEditEquipoId;
    if (!equipoId) return;

    const cedulaInput = document.getElementById('resp_cedula');
    const nombreInput = document.getElementById('resp_nombre');
    if (!cedulaInput || !nombreInput) return;

    const cedula = cedulaInput.value.trim();
    const nombre = nombreInput.value.trim();

    if (!cedula || !nombre) {
        if (isAutoSave && (cedula || nombre)) {
            window.toast('No se guardó el responsable: Cédula y nombre son obligatorios.', 'warning');
        } else if (!isAutoSave) {
            window.toast('La cédula y el nombre son obligatorios.', 'error');
        }
        return;
    }

    // Al guardar al cerrar, la lista puede que no sea visible, pero mostramos un toast
    window.apiFetch(`/admin/equipos/${equipoId}/responsables`, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            CEDULA_RESPONSABLE: cedula,
            PERSONA_ASIGNADA: nombre
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            cedulaInput.value = '';
            nombreInput.value = '';
            window.toast('Responsable asignado con éxito.', 'success');
            // Recargamos historial en caso de que el modal siga vivo (ej. guardado manual si se volviera a agregar el botón)
            window.loadResponsables(equipoId); 
        } else {
            window.toast(res.message || 'Error al guardar responsable', 'error');
        }
    })
    .catch(err => {
        console.error(err);
        window.toast('Error de conexión al guardar responsable', 'error');
    });
};

window.uploadDocument = function (input, type, equipoId, containerId, label) {
    // PERMISSION CHECK (Defense in depth)
    if (
        typeof window.CAN_UPDATE_INFO !== "undefined" &&
        window.CAN_UPDATE_INFO === false
    ) {
        input.value = ""; // Clear input
        if (window.showToast) {
            window.showToast("No tienes permisos para cargar documentos.", "error");
        } else {
            alert("Acceso Denegado: No tienes permisos.");
        }
        return;
    }

    if (!input.files || !input.files[0]) return;
    const file = input.files[0];

    // Solo se aceptan PDF: validacion en el navegador para avisar al instante
    // (sin subir el archivo) si el usuario elige una foto u otro formato.
    const esPdf = /\.pdf$/i.test(file.name) &&
        (file.type === "application/pdf" || file.type === "");
    if (!esPdf) {
        input.value = "";
        if (window.showToast) {
            window.showToast("Solo se aceptan archivos en formato PDF.", "error");
        } else {
            alert("Solo se aceptan archivos en formato PDF.");
        }
        return;
    }

    // IMPORTANTE: Limpiamos el input enseguida para permitir reelección del MISMO archivo en caso de fallo
    input.value = "";

    // Documento que vence: el PDF elegido se abre en el visor y su fecha se escribe en el
    // campo "Fecha Vencimiento" del panel de datos, leyéndola del documento que se ve.
    // Cancelar = no se sube nada (ver pedirVencimientoEnVisor, layout_ui.js).
    if (window.docVence("equipo", type)) {
        window.pedirVencimientoEnVisor(file, { type: type, label: label, equipoId: equipoId, module: "equipo" })
            .then(function (fecha) {
                if (fecha) enviarDocumento(file, type, equipoId, label, fecha);
            });
        return;
    }
    enviarDocumento(file, type, equipoId, label, null);
};

// La subida en si de uploadDocument, ya con el archivo validado y, si el documento
// vence, con su fecha (expiration_date, obligatoria en el servidor para esos tipos).
function enviarDocumento(file, type, equipoId, label, vencimiento) {
    if (window.showPreloader) window.showPreloader();

    const formData = new FormData();
    formData.append("file", file);
    formData.append("doc_type", type);
    if (vencimiento) formData.append("expiration_date", vencimiento);

    const xhr = new XMLHttpRequest();
    xhr.open("POST", `/admin/equipos/${equipoId}/upload-doc`, true);
    // CSRF (helper central dom_helpers.js)
    xhr.setRequestHeader("X-CSRF-TOKEN", window.getCsrf());
    xhr.setRequestHeader("Accept", "application/json");

    xhr.onload = function () {
        if (xhr.status === 200) {
            try {
                const data = JSON.parse(xhr.responseText);
                if (data.success) {
                    // Guard de race: si el boton activo ya no esta en el DOM (navegacion SPA,
                    // modal cerrado, pagina recargada), solo refrescamos alertas y salimos
                    // sin reabrir el modal detalles sobre un contexto viejo.
                    const btn = window.activeEquipoButton;
                    const btnAlive = btn && document.body.contains(btn);

                    if (btnAlive) {
                        // Sincroniza dataset del boton + cache equiposData via helper unico.
                        window.applyDocUpload(btn.dataset, type, data);
                        if (window.equiposData && btn.dataset.equipoId && window.equiposData[btn.dataset.equipoId]) {
                            window.applyDocUpload(window.equiposData[btn.dataset.equipoId], type, data);
                        }

                        // Re-render del modal SOLO si sigue abierto (evita reabrirlo si el
                        // usuario lo cerro mientras la subida estaba en vuelo).
                        const modal = document.getElementById('detailsModal');
                        const modalOpen = modal && modal.classList.contains('active');
                        if (modalOpen && typeof window.showDetailsImproved === 'function') {
                            try { window.showDetailsImproved(btn); } catch (_) { /* noop */ }
                        }
                    }

                    if (typeof window.refreshDashboardAlerts === "function") {
                        window.refreshDashboardAlerts();
                    }

                    // Antes de reabrir el visor: _pdfFinDeSubida devuelve a su sitio los
                    // botones que la espera escondió, y así openPdfPreview —que decide
                    // cuáles van según el documento— tiene la última palabra.
                    if (window._pdfFinDeSubida) window._pdfFinDeSubida(true);

                    if (typeof window.openPdfPreview === "function") {
                        // Directo y sin esperas. Los dos setTimeout (50 ms + 150 ms) que
                        // había aquí solo servían para no pisarse con el preloader global
                        // que openPdfPreview encendía por su cuenta; ya no lo enciende, así
                        // que el visor abre en el mismo frame y el hide de aquí solo cierra
                        // el preloader que ESTA función abrió al empezar la subida.
                        window.openPdfPreview(data.link, type, label, equipoId);
                        if (window.hidePreloader) window.hidePreloader();
                    } else {
                        if (window.hidePreloader) window.hidePreloader();
                    }
                } else {
                    if (window.hidePreloader) window.hidePreloader();
                    if (window._pdfFinDeSubida) window._pdfFinDeSubida(false);
                    if (window.showToast) {
                        window.showToast(data.message || "Error al procesar el archivo.", "error");
                    }
                }
            } catch (e) {
                console.error("Error interpretando respuesta del servidor:", e);
                if (window.hidePreloader) window.hidePreloader();
                if (window.showToast) {
                    window.showToast("Error subiendo el PDF. El archivo podría ser demasiado pesado.", "error");
                }
                if (window._pdfFinDeSubida) window._pdfFinDeSubida(false);
            }
        } else {
            // Manejar errores como 413 Payload Too Large, 422 validacion u otros
            if (window.hidePreloader) window.hidePreloader();
            if (window._pdfFinDeSubida) window._pdfFinDeSubida(false);
            if (window.showToast) {
                let msgError;
                if (xhr.status === 413) {
                    msgError = "Error: El archivo pesa más del límite permitido.";
                } else if (xhr.status === 422) {
                    // Validacion fallida: mostramos el mensaje exacto del servidor
                    // (p.ej. "Solo se aceptan archivos en formato PDF.").
                    let serverMsg = "";
                    try {
                        const err = JSON.parse(xhr.responseText);
                        serverMsg = (err.errors && err.errors.file && err.errors.file[0]) || err.message || "";
                    } catch (_) { /* respuesta no-JSON */ }
                    msgError = serverMsg || "Solo se aceptan archivos en formato PDF.";
                } else {
                    msgError = `Error del servidor (Código: ${xhr.status}). Verifique su archivo.`;
                }
                window.showToast(msgError, "error");
            }
        }
    };

    xhr.onerror = function () {
        if (window.hidePreloader) window.hidePreloader();
        if (window.showToast) {
            window.showToast("Error de conexión.", "error");
        }
        if (window._pdfFinDeSubida) window._pdfFinDeSubida(false);
    };

    xhr.send(formData);
}

/**
 * Global Preloader Management
 * NOTE: showPreloader / hidePreloader are defined authoritatively in
 * preloader.js (salieron del inline de estructura_base.blade.php el 2026-08-24)
 * and wrapped by navegacion.js anti-freeze guard.
 * Do NOT redefine them here — that would break the guard.
 */
// (showPreloader and hidePreloader intentionally NOT redefined here)

/**
 * showToast - Lightweight notification system
 * @param {string} message
 * @param {string} type - success, error, info (default: info)
 */
window.showToast = function (message, type = "info") {
    // 1. Create or get container
    //
    // El PADRE se recalcula en cada aviso: raizVisible() devuelve el elemento en pantalla
    // completa cuando lo hay (el porque, en su docblock). appendChild MUEVE el nodo si ya
    // existia, asi que el contenedor sigue al modo pantalla completa al entrar y al salir
    // sin necesidad de escuchar fullscreenchange.
    const raiz = window.raizVisible();   // helper central (dom_helpers.js)
    let container = document.querySelector(".toast-container");
    if (!container) {
        container = document.createElement("div");
        container.className = "toast-container";
    }
    if (container.parentNode !== raiz) raiz.appendChild(container);

    // 2. Create toast element
    const toast = document.createElement("div");
    toast.className = `toast-notification ${type}`;

    // Icon mapping
    const icons = {
        success: "check_circle",
        error: "error",
        warning: "warning",
        info: "info",
    };
    const icon = icons[type] || "info";

    // El icono es nuestro; el MENSAJE va por textContent y nunca como HTML. Muchos avisos
    // arrastran texto de fuera —el motivo que manda el servidor, el nombre de un archivo que
    // eligio el usuario, lo que el lector saco de un PDF—, y con innerHTML un '<' ahi dentro
    // se interpretaba como marcado.
    toast.textContent = '';
    const ico = document.createElement('i');
    ico.className = 'material-icons';
    ico.textContent = icon;
    const txt = document.createElement('span');
    txt.textContent = message;
    toast.append(ico, txt);

    // 3. Add to container
    container.appendChild(toast);

    // 4. Auto-remove
    setTimeout(() => {
        toast.classList.add("fade-out");
        setTimeout(() => {
            toast.remove();
            // Remove container if empty
            if (container.children.length === 0) {
                container.remove();
            }
        }, 300);
    }, 4000);
};
/**
 * Quick Edit de Ubicación en el modal de detalles: REMOVIDO por solicitud del usuario.
 * El endpoint PATCH /admin/equipos/{id}/ubicacion sigue vivo (lo usa el centro de
 * notificaciones al confirmar recepción).
 */

/**
 * Confirmación "en sitio" de EQUIPOS AUXILIARES (espejo de toggleConfirmacionSitio
 * de equipos, definida en equipos_index.js). Vive aquí porque uicomponents.js es
 * GLOBAL: el chip de auxiliares aparece en las filas de auxiliares de /admin/equipos.
 * Repinta .confirm-sitio-chip-aux por data-aux-id.
 */
window._pintarConfirmSitioAux = function (id, confirmado) {
    document.querySelectorAll('.confirm-sitio-chip-aux[data-aux-id="' + id + '"]').forEach(function (el) {
        el.dataset.confirmado = confirmado ? '1' : '0';
        el.style.color = confirmado ? '#16a34a' : '#cbd5e0';
        el.textContent = confirmado ? 'check_circle' : 'radio_button_unchecked';
        el.title = confirmado ? 'Confirmado en sitio (click para quitar)' : 'Sin confirmar (click para confirmar)';
    });
    // Sincronizar el botón del modal de detalles (si está abierto para este auxiliar)
    var mb = document.getElementById('btn_confirmar_sitio_aux_modal');
    if (mb && mb.dataset.auxId === String(id)) {
        mb.dataset.confirmado = confirmado ? '1' : '0';
        var ic = mb.querySelector('.material-icons');
        if (ic) ic.textContent = confirmado ? 'check_circle' : 'radio_button_unchecked';
        mb.style.color = confirmado ? '#4ade80' : 'white';
        mb.title = confirmado ? 'Confirmado en sitio (click para quitar)' : 'Confirmar presencia en sitio';
    }
};

window.toggleConfirmacionSitioAux = function (el) {
    var id = (el && el.dataset) ? el.dataset.auxId : null;
    if (!id) return;
    var actual = el.dataset.confirmado === '1';
    var nuevo = !actual;
    window._pintarConfirmSitioAux(id, nuevo); // optimista

    window.apiFetch('/admin/equipos-auxiliares/' + id + '/confirmar-sitio', {
        method: 'PATCH',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({ confirmado: nuevo ? 1 : 0 })
    })
    .then(function (r) { return r.json().then(function (b) { return { status: r.status, body: b }; }); })
    .then(function (res) {
        if (res.status === 200 && res.body && res.body.success) {
            window._pintarConfirmSitioAux(id, res.body.confirmado === 1);
            window.toast(res.body.confirmado === 1 ? 'Confirmado en sitio.' : 'Marcado como sin confirmar.', 'success');
            return;
        }
        throw new Error((res.body && res.body.message) || 'Error desconocido');
    })
    .catch(function (err) {
        window._pintarConfirmSitioAux(id, actual); // revertir
        window.toast('No se pudo actualizar la confirmación: ' + err.message, 'error');
    });
};

/* ═══════════════════════════════════════════════════════════════════════════════
   MODAL "MOVILIZACIONES DEL EQUIPO"  (#movilizacionesModal)

   Lo abre el boton "Movilizaciones" del modal de detalles del equipo o del auxiliar.
   Vive aqui, junto a showDetailsImproved/closeDetailsModal, y no en un archivo aparte cargado en
   perezoso: es parte del mismo flujo, y traerlo al pulsar solo anadiria un viaje de
   red JUSTO cuando el usuario acaba de hacer clic y esta mirando el spinner.

   Las filas salen de la copia local de Movilizaciones (copia-local.js, dominio
   'movilizaciones'), la misma que pinta /admin/movilizaciones: con o sin internet y sin
   tope. Al abrir se pinta lo que hay y la copia pregunta al servidor; si llega algo
   nuevo con el modal abierto, se repinta.

   SPA: la navegacion reemplaza el DOM de la vista, asi que #movilizacionesModal y sus
   botones son nodos NUEVOS en cada entrada. Por eso los listeners van DELEGADOS en
   document (se enlazan una sola vez y sobreviven al reemplazo) en vez de colgados de
   los nodos, que se perderian. Los elementos se buscan frescos en cada uso.
   ═══════════════════════════════════════════════════════════════════════════════ */
(function () {
    'use strict';

    // uicomponents.js es un <script src> del layout: se ejecuta una vez por carga real.
    // El guard cubre que alguien lo inyecte dos veces, lo que duplicaria los listeners
    // delegados y dispararia la peticion por partida doble.
    if (window.__movModalBound) return;
    window.__movModalBound = true;

    var ID_MODAL = 'movilizacionesModal';

    // Turno de la apertura: abrir otro equipo (o cerrar) mientras la copia aun se abre
    // descarta lo que llegue tarde, para no pintar el historial equivocado.
    var turno = 0;
    var ultimo = null;   // { campo, id } de lo abierto: lo reusan "Reintentar" y el repintado

    function $(id) { return document.getElementById(id); }

    /** Deja visible SOLO uno de los cuatro estados del cuerpo; los otros tres, ocultos. */
    function mostrarEstado(visible) {
        ['mov_cargando', 'mov_error', 'mov_vacio', 'mov_lista'].forEach(function (id) {
            var el = $(id);
            if (el) el.style.display = (id === visible) ? 'flex' : 'none';
        });
    }

    /* Tarjeta de un movimiento, con TODO centrado (pedido del cliente).
       Ya no se pinta el TIPO_MOVIMIENTO: la etiqueta decia "Despacho" en el 62% de las
       filas que en realidad son ACT. —movimientos registrados sin generar acta— porque
       se daba por Despacho todo lo que no fuera RECEPCION_DIRECTA. Antes que arreglar un
       rotulo que el cliente no queria ver, se quita: el codigo ya distingue los casos
       (MV-000NN cuando hay acta, "R.D." cuando no). */
    function pintarLista(filas) {
        var cont = $('mov_lista');
        if (!cont) return;
        var esc = window.escapeHtml;   // helper central (dom_helpers.js)

        // Tipografia UNIFICADA en toda la fila. Antes convivian 11, 12, 13 y 16px con
        // cuatro grises distintos, y el bloque parecia escrito con varias letras.
        // Ahora hay DOS tamanos y solo por jerarquia: 11px para los rotulos
        // (ORIGEN/DESTINO, que son etiquetas) y 13px para todo lo que es dato.
        var ROTULO = 'font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.3px;';
        var DATO   = 'font-size:13px;line-height:1.25;';

        // Un frente por columna, igual que el trayecto de /admin/movilizaciones:
        // rotulo encima y el nombre debajo, cada uno con SU color. Origen en gris y
        // destino en azul deja ver de un vistazo hacia donde se movio el equipo.
        function trayecto(nombre, esDestino) {
            return '<div style="display:flex;flex-direction:column;align-items:center;max-width:160px;text-align:center;gap:1px;">'
                 +     '<span style="' + ROTULO + 'color:' + (esDestino ? '#0067b1' : '#64748b') + ';">'
                 +         (esDestino ? 'Destino' : 'Origen')
                 +     '</span>'
                 +     '<span style="' + DATO + 'font-weight:' + (esDestino ? '700' : '600') + ';'
                 +         'color:' + (esDestino ? 'var(--maquinaria-dark-blue)' : '#4a5568') + ';">'
                 +         esc(nombre || '-')
                 +     '</span>'
                 + '</div>';
        }

        cont.innerHTML = filas.map(function (m) {
            return '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:9px 12px;text-align:center;">'
                + '<div style="display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:6px;flex-wrap:wrap;">'
                    // El codigo solo viaja cuando hay acta; sin ella no se pinta hueco ni
                    // rotulo inventado, igual que en el listado de /admin/movilizaciones.
                    + (m.codigo
                        // El codigo del acta en el AZUL de la casa (--maquinaria-blue), no en
                        // el gris casi negro de antes: es el unico dato de la fila que
                        // identifica un documento, y el color lo separa del resto de un vistazo.
                        ? '<span style="' + DATO + 'font-weight:700;color:var(--maquinaria-blue);">' + esc(m.codigo) + '</span>'
                        : '')
                    + '<span style="' + DATO + 'color:#64748b;white-space:nowrap;">' + esc(m.fecha || 'Sin fecha') + '</span>'
                + '</div>'
                + '<div style="display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap;">'
                    + trayecto(m.origen, false)
                    // Misma flecha que el listado (east), no arrow_forward: alli ya se
                    // eligio esta y las dos pantallas cuentan lo mismo.
                    + '<i class="material-icons" style="font-size:18px;color:#cbd5e0;flex-shrink:0;">east</i>'
                    + trayecto(m.destino, true)
                + '</div>'
                + (m.detalle
                    ? '<div style="margin-top:6px;' + DATO + 'color:#64748b;">Ubicación: ' + esc(m.detalle) + '</div>'
                    : '')
                // NOMBRE de quien registro, no su correo: lo resuelve el servidor.
                + (m.usuario
                    ? '<div style="margin-top:6px;' + DATO + 'color:#64748b;">Registró: ' + esc(m.usuario) + '</div>'
                    : '')
                + '</div>';
        }).join('');
        mostrarEstado('mov_lista');
    }
    function pintarError(mensaje) {
        var txt = $('mov_error_texto');
        if (txt) txt.textContent = mensaje;
        mostrarEstado('mov_error');
    }

    // Fecha del acta como dd/mm/aaaa (la copia la trae 'Y-m-d H:i:s').
    function fechaCorta(f) {
        return f ? f.slice(8, 10) + '/' + f.slice(5, 7) + '/' + f.slice(0, 4) : null;
    }

    /** Las del equipo o auxiliar, la mas reciente primero (mismo orden que /admin/movilizaciones). */
    function pintarDesdeCopia(vista, quien) {
        if (!vista.estado.listo) {
            pintarError('No hay copia de las movilizaciones en este equipo. Conéctate a internet una vez para bajarla.');
            return;
        }
        var id = Number(quien.id);
        var filas = vista.filas('movilizaciones')
            .filter(function (m) { return m[quien.campo] === id; })
            .sort(function (x, y) { return x.fecha === y.fecha ? y.id - x.id : (x.fecha < y.fecha ? 1 : -1); });
        if (!filas.length) { mostrarEstado('mov_vacio'); return; }
        pintarLista(filas.map(function (m) {
            return {
                // MV-000NN si hay acta, el codigo tal cual si no trae numeros, "R.D." si es
                // una recepcion directa sin codigo (Movilizacion::formatted_codigo_control).
                codigo:  m.mv || m.codigo || (m.tipoMov === 'RECEPCION_DIRECTA' ? 'R.D.' : null),
                fecha:   fechaCorta(m.fecha),
                origen:  m.origen,
                destino: m.destino,
                detalle: m.detalle,
                usuario: m.usuario,
            };
        }));
    }

    /** Abre la copia y pinta. Separada de abrir() para que "Reintentar" la reuse. */
    function cargar(quien) {
        if (!quien.id) { pintarError('No se pudo identificar el equipo.'); return; }

        var miTurno = ++turno;
        mostrarEstado('mov_cargando');
        // Recién movilizado: se espera a que la copia traiga ese movimiento (alDia).
        window.CopiaLocal.usar('movilizaciones')
            .then(function (vista) { return window.CopiaLocal.alDia('movilizaciones').then(function () { return vista; }); })
            // Segundo argumento de then y no .catch: solo cuenta como «no se pudo abrir» un
            // fallo de la copia, no un error al pintar.
            .then(function (vista) { if (miTurno === turno) pintarDesdeCopia(vista, quien); },
                  function (err) {
                      console.error(err);
                      if (miTurno === turno) pintarError('No se pudo abrir la copia de movilizaciones.');
                  });
    }

    // Llegaron movilizaciones nuevas con el modal abierto: se repinta.
    window.addEventListener('copia-local', function (e) {
        var modal = $(ID_MODAL);
        if (e.detail.dominio !== 'movilizaciones' || !e.detail.cambio || !modal || !modal.classList.contains('active')) return;
        window.CopiaLocal.usar('movilizaciones')
            .then(function (vista) { pintarDesdeCopia(vista, ultimo); })
            .catch(function (err) { console.error(err); });
    });

    var fichaOculta = null;   // modal de detalles oculto mientras este esta abierto

    function abrir(quien, idTitulo) {
        var modal = $(ID_MODAL);
        if (!modal) return;

        ultimo = quien;

        // Subtitulo: el nombre de lo abierto. Se LEE del modal de detalles en vez de
        // guardarlo aparte, para que no haya dos sitios que puedan discrepar.
        var titulo = $(idTitulo);
        var sub = $('mov_subtitulo');
        if (sub) sub.textContent = titulo ? (titulo.textContent || '').trim() : '';

        // La ficha de detalles NO se ve detras mientras esta abierto este modal (pedido
        // 09-12-2026): se oculta y al cerrar con la X o Escape se cierra tambien.
        // Se oculta cuando Movilizaciones YA aparecio (tras su fundido): ocultarla en el
        // mismo frame dejaba ver la tabla sin fondo mientras el overlay subia de opacidad.
        var ficha = titulo && titulo.closest ? titulo.closest('.modal-overlay') : null;
        fichaOculta = (ficha && ficha !== modal) ? ficha : null;

        // MISMO patron de apertura que #detailsModal (mas arriba en este archivo): el
        // display tiene que aplicarse ANTES de .active o la transicion de opacidad no
        // arranca —.modal-overlay nace en opacity:0— y el modal aparece de golpe mientras
        // todos los demas hacen fundido. Se usa requestAnimationFrame y no `void
        // offsetWidth` para no forzar un recalculo de diseno completo, que con la tabla de
        // ~1.200 filas detras es justo lo que se nota.
        modal.style.display = 'flex';
        if (modal._rafAbrir) cancelAnimationFrame(modal._rafAbrir);
        modal._rafAbrir = requestAnimationFrame(function () {
            modal._rafAbrir = null;
            modal.classList.add('active');
            // Ocultar la ficha al terminar el fundido (se arma aqui, ya con .active, para
            // que funcione aunque la transicion dure 0 s). Si entretanto se cerro, no.
            if (!fichaOculta) return;
            var ficha = fichaOculta;
            var durA = parseFloat(getComputedStyle(modal).transitionDuration);
            setTimeout(function () {
                if (fichaOculta === ficha) ficha.style.visibility = 'hidden';
            }, Number.isFinite(durA) ? durA * 1000 : 180);
        });

        cargar(quien);
    }

    window.abrirMovilizacionesEquipo = function (equipoId) {
        abrir({ campo: 'idEquipo', id: equipoId }, 'modal_equipo_title');
    };

    window.abrirMovilizacionesAuxiliar = function (auxId) {
        abrir({ campo: 'idAuxiliar', id: auxId }, 'auxDetailsTitle');
    };

    window.cerrarMovilizacionesEquipo = function () {
        var modal = $(ID_MODAL);
        if (modal) {
            // Abrir y cerrar dentro del mismo frame: se cancela el rAF pendiente o el modal
            // volveria a hacerse visible justo despues de haberlo cerrado.
            if (modal._rafAbrir) { cancelAnimationFrame(modal._rafAbrir); modal._rafAbrir = null; }
            modal.classList.remove('active');

            // Ocultar DESPUES del fundido, leyendo la duracion del CSS en vez de repetirla
            // aqui. Number.isFinite y no `|| 180`: con la transicion en 0s parseFloat da 0,
            // que es falsy, y el overlay se quedaria 180 ms invisible comiendose los clics.
            var dur = parseFloat(getComputedStyle(modal).transitionDuration);
            var ms  = Number.isFinite(dur) ? dur * 1000 : 180;
            setTimeout(function () {
                // Si se REABRIO durante el fundido, no ocultar: el display inline gana sobre
                // el display:flex de .active y dejaria el modal activo pero invisible.
                if (!modal.classList.contains('active')) modal.style.display = 'none';
            }, ms);
        }
        // Al cerrar se vuelve al MODULO, no a la ficha (pedido 09-12-2026): la ficha que se
        // oculto al abrir se cierra con su propia funcion (guarda el responsable, etc.) y
        // recupera la visibilidad cuando ya esta en display:none, para la proxima vez.
        if (fichaOculta) {
            var ficha = fichaOculta;
            fichaOculta = null;
            try {
                if (ficha.id === 'auxDetailsModal' && window.closeAuxDetailsModal) window.closeAuxDetailsModal();
                else if (ficha.id === 'detailsModal' && window.closeDetailsModal) window.closeDetailsModal();
                else { ficha.classList.remove('active'); ficha.style.display = 'none'; }
            } catch (err) { console.error(err); }
            // Tras SU fundido (duracion leida del CSS, como el resto del archivo) y solo si no
            // se volvio a ocultar entretanto (cerrar y reabrir rapido).
            var durF = parseFloat(getComputedStyle(ficha).transitionDuration);
            var msF  = (Number.isFinite(durF) ? durF * 1000 : 180) + 50;
            setTimeout(function () { if (fichaOculta !== ficha) ficha.style.visibility = ''; }, msF);
        }
        // Lo que siga abriendose ya no se pinta: el usuario ya no lo esta mirando.
        turno++;
    };

    // ── Listeners DELEGADOS (ver cabecera: el DOM de la vista se reemplaza en SPA) ──
    document.addEventListener('click', function (e) {
        var modal = $(ID_MODAL);
        if (!modal || !modal.classList.contains('active')) return;

        // Un clic en el fondo NO lo cierra: solo la X (pedido 01-10-2026).

        if (e.target.closest && e.target.closest('#mov_reintentar')) {
            cargar(ultimo);
        }
    });

    // Captura (true) y stopPropagation: Escape cierra los dos (Movilizaciones y la ficha,
    // pedido 09-12-2026) a traves de cerrarMovilizacionesEquipo; stopPropagation solo evita
    // que los Escape propios de la ficha la cierren por segunda vez.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        // Una confirmacion encima (standardModal) se cierra primero: la atiende layout_ui.js.
        var conf = document.getElementById('standardModal');
        if (conf && conf.classList.contains('active')) return;
        var modal = $(ID_MODAL);
        if (modal && modal.classList.contains('active')) {
            e.stopPropagation();
            window.cerrarMovilizacionesEquipo();
        }
    }, true);
})();
