/* spa-nav.js - Handle dynamic content loading with progress bar */
document.addEventListener('DOMContentLoaded', () => {
    const mainViewport = document.querySelector('.main-viewport');

    // Los <script src> que YA corrieron en esta pestaña. Al cargar la página los ejecutó el
    // navegador (también los que venían dentro del contenido del módulo), y los que llegan
    // después los apunta executeScripts. Hace falta porque el <script src> de un módulo que
    // vive en SU vista desaparece del DOM al navegar a otro: sin esta lista, F5 en el módulo,
    // salir y volver lo ejecutaba OTRA VEZ, duplicando sus listeners globales (un "Guardar"
    // que se enviaba dos veces). Con ella cada archivo corre UNA vez por pestaña, igual que
    // si viniera en el layout.
    const srcEjecutados = new Set(Array.from(document.querySelectorAll('script[src]'), (s) => s.src));

    // Cabeceras de toda petición de navegación SPA. Fuente ÚNICA: las usan loadPage() y
    // la precarga al pasar el mouse — deben ser IDÉNTICAS o el servidor podría responder
    // distinto a la copia precargada que a la que pide el clic.
    //   · Cache-Control/Pragma + cache:'no-store' → SIEMPRE el HTML actualizado, nunca una
    //     copia vieja del navegador con código roto.
    //   · X-SPA-Navigate: marca propia para que el Service Worker trate esto como
    //     navegación → la cachea (network-first) y, SIN internet, sirve la copia cacheada
    //     para poder moverse entre módulos offline. Es una cabecera CUSTOM a propósito (no
    //     'Accept: text/html'): así NO cambia el expectsJson() de Laravel y el manejo online
    //     de errores/permisos (403) queda IDÉNTICO.
    const CABECERAS_SPA = {
        'X-Requested-With': 'XMLHttpRequest',
        'X-SPA-Navigate': '1',
        'Cache-Control': 'no-cache, no-store, must-revalidate',
        'Pragma': 'no-cache',
        // Accept: text/html es OBLIGATORIO aquí y no es decorativo. La SPA pide la
        // PÁGINA (el HTML que se inyecta en el contenedor), y varios controladores
        // —EquipoController, EquipoAuxiliarController…—
        // hacen `if ($request->wantsJson())` para devolver solo las filas de la
        // tabla en JSON. Sin este Accept, window.apiFetch pone su
        // 'application/json' por defecto, wantsJson() da true y la navegación
        // recibe JSON en vez de la página: loadPage no puede inyectarlo y cae a
        // recarga completa (spinner, recarga, y recién ahí el módulo).
        'Accept': 'text/html, application/xhtml+xml',
        // De quién es esta pestaña (su <meta usuario-id>, que la SPA no cambia). Si la sesión
        // ya es de otro (salió en otra pestaña y entró otra persona), el servidor contesta 401
        // en vez de la pantalla del otro (UsuarioEsperado): no se pinta ni se guarda como suya.
        'X-Usuario-Esperado': (document.querySelector('meta[name="usuario-id"]') || {}).content || ''
    };

    // ¿Este <a> lo maneja la navegación SPA? Fuente ÚNICA de la regla: la usan el
    // handler de clic y la PRECARGA al pasar el mouse (más abajo). Si las dos listas de
    // exclusiones vivieran por separado, la precarga podría hacer un GET a una ruta que
    // el clic descarta (ej. un <a href="#" onclick="exportar()">) → 405 en el servidor
    // por un simple hover.
    function esNavegableSPA(link) {
        if (!link || !link.href) return false;

        // Skip if link has target="_blank"
        if (link.target === '_blank') return false;

        // Only internal links, ignore logout or external
        let url;
        try { url = new URL(link.href); } catch (_) { return false; }

        // Skip blob, data, and javascript URLs
        if (url.protocol === 'blob:' || url.protocol === 'data:' || url.protocol === 'javascript:') {
            return false;
        }

        if (url.origin !== window.location.origin || link.hasAttribute('data-no-spa') || link.href.includes('logout')) {
            return false;
        }

        // Saltar links que NO son navegación de página — los maneja su propio JS
        // (onclick) o el navegador. Sin esto, en un <a href="#" onclick="accion()">
        // el onclick corre pero su `return false` NO detiene la propagación, así que
        // este listener global del SPA igual se dispara y hace un GET extra a la URL
        // del href; si esa ruta no acepta GET → "405 Method Not Allowed". Cubre las
        // acciones tipo Export/Crear (<a href="#" onclick=...>) y las descargas.
        // (Los href "javascript:" ya se descartaron arriba por protocolo.)
        const rawHref = (link.getAttribute('href') || '').trim();
        if (rawHref === '' || rawHref.charAt(0) === '#'
            || link.hasAttribute('onclick')
            || link.hasAttribute('download')) {
            return false;
        }

        return true;
    }

    // Intercept clicks on links
    document.addEventListener('click', async (e) => {
        const link = e.target.closest('a');

        // No es un clic primario limpio (botón central, Ctrl/Cmd para abrir en pestaña
        // nueva, etc.) → que lo maneje el navegador.
        if (e.button !== 0 || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;

        // Otro manejador YA se ocupo de este clic (los paginadores AJAX de fallas, usuarios,
        // movilizaciones, historial... recargan su tabla conservando los filtros). Navegar
        // ademas reemplazaba la pagina por la del enlace, sin filtros.
        if (e.defaultPrevented) return;

        if (!esNavegableSPA(link)) return;

        e.preventDefault();
        navigateTo(link.href);
    });

    // ── PANTALLAS GUARDADAS (Menú, Equipos, Historial, Fallas, Almacén…) ─────────
    // Equipos, Historial, Fallas y Almacén pintan sus datos desde la copia local, que copia-local.js
    // mantiene al día en segundo plano. Lo que todavía se pedía al servidor en cada clic era la
    // pantalla (su HTML). Ahora se guarda por usuario y por versión de las vistas, y se abre
    // desde aquí:
    //   · un despliegue cambia version-vistas → la clave es otra y se vuelve a pedir; lo mismo
    //     si le cambian permisos o frentes al usuario (usuario-acceso);
    //   · sus filtros salen de la BD (frentes, tipos, marcas): cuando la copia de ese dominio
    //     trae cambios, la pantalla se vuelve a pedir en segundo plano para la próxima vez;
    //   · solo la URL limpia, sin ?...
    //   · lo que la pantalla trae del servidor va marcado con data-en-vivo (los números del
    //     Menú, las notas por recibir de Almacén): al abrirla desde aquí esas partes se piden
    //     en segundo plano y se cambian solas;
    //   · las que no tienen copia local (null) se vuelven a pedir en segundo plano cada vez
    //     que se abren, para la próxima.
    // NO entran los módulos que pintan sus filas y contadores en el servidor (Usuarios,
    // Documentos, la bandeja de Recepción, Catálogo): su pantalla guardada mostraría datos
    // viejos. La Entrada por ODC (recepcion/nueva) sí: es un formulario vacío y su catálogo
    // sale de la copia local; el menú enlaza directo a ella (RecepcionDelUsuario::urlMenu).
    // Frentes (frentes/create) también: es el formulario vacío y su única lista de la BD es la del
    // buscador, que se pone al día como un filtro (los frentes van en el dominio equipos); al
    // guardar o eliminar un frente, frentes_spa.js la olvida (window.olvidarPantalla).
    // En este orden se guardan tras un despliegue: primero las que más se abren.
    const PANTALLAS_LOCALES = {
        '/admin/equipos': 'equipos',
        '/admin/almacen': 'almacen',
        '/menu': 'equipos',
        '/admin/movilizaciones': 'movilizaciones',
        '/admin/fallas': 'fallas',
        '/admin/almacen/movimientos': 'almacen',
        '/admin/almacen/recepcion/nueva': 'almacen',
        '/admin/frentes/create': 'equipos',
        // Registrar equipo (22-12-2026): formulario vacío que ya guarda por la bandeja sin internet;
        // sus listas (tipos, marcas, frentes) se ponen al día con la copia de equipos, como Frentes.
        // Antes solo lo guardaba el SW y sin red esperaba su tope antes de abrir.
        '/admin/equipos/create': 'equipos',
        '/admin/consumibles/graficos': null,
        '/mapa': null,
    };
    // Sin el prefijo 'vidalsa-': el service worker borra esas cachés al cambiar de versión.
    const CACHE_PANTALLAS = 'pantallas-guardadas';
    const leerMeta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const versionDe = (html) => ((html || '').match(/name="version-vistas" content="([^"]*)"/) || [])[1];

    function clavePantalla(url) {
        let u;
        try { u = new URL(url, window.location.origin); } catch (_) { return null; }
        const ruta = u.pathname.replace(/\/+$/, '');
        const usuario = leerMeta('usuario-id');
        const version = leerMeta('version-vistas');
        if (u.origin !== window.location.origin || u.search || !(ruta in PANTALLAS_LOCALES) || !usuario || !version) return null;
        return window.location.origin + '/__pantalla' + ruta + '?u=' + encodeURIComponent(usuario) + '&v=' + encodeURIComponent(version)
            + '&a=' + encodeURIComponent(leerMeta('usuario-acceso'));
    }

    async function respuestaGuardada(url) {
        const clave = clavePantalla(url);
        if (!clave || !window.caches) return null;
        try { return (await (await caches.open(CACHE_PANTALLAS)).match(clave)) || null; } catch (_) { return null; }
    }

    async function pantallaGuardada(url) {
        const r = await respuestaGuardada(url);
        try { return r ? await r.text() : null; } catch (_) { return null; }
    }

    // Solo la respuesta corta de la SPA y de la MISMA versión que esta pestaña: si el servidor
    // ya sirve otra, la que decide es loadPage (recarga completa). `inicio` = cuándo se pidió: lo
    // pedido ANTES de olvidarla (una precarga o una carga en vuelo) ya no se guarda.
    const olvidadaEn = {};
    function guardarPantalla(url, html, inicio) {
        const clave = clavePantalla(url);
        if (!clave || !window.caches || !html || !html.includes('respuesta-spa') || !html.includes('main-viewport')) return;
        if (versionDe(html) !== leerMeta('version-vistas')) return;
        const olvido = olvidadaEn[rutaDe(url)];
        if (olvido && !(inicio >= olvido)) return;
        caches.open(CACHE_PANTALLAS)
            .then((c) => c.put(clave, new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'X-Guardada': String(Date.now()) } })))
            .catch(() => {});
    }

    // Un módulo cambió lo que su propia pantalla guardada lista (Frentes: crear, renombrar o
    // eliminar un frente): se borra la guardada y se pide otra en segundo plano. Si no llega,
    // la próxima apertura va al servidor; nunca se abre la vieja (ni la precarga en memoria).
    window.olvidarPantalla = function (ruta) {
        const clave = clavePantalla(ruta);
        if (!clave || !window.caches) return;
        olvidadaEn[rutaDe(ruta)] = Date.now();
        Array.from(prefetchStore.keys()).forEach((u) => { if (rutaDe(u) === rutaDe(ruta)) prefetchStore.delete(u); });
        caches.open(CACHE_PANTALLAS)
            .then((c) => c.delete(clave))
            .then(() => refrescarPantalla(ruta))
            .catch(() => {});
    };

    // La pide en segundo plano y la guarda: sin spinner ni avisos. Devuelve el HTML (o null).
    function refrescarPantalla(url) {
        if (navigator.onLine === false) return Promise.resolve(null);
        const inicio = Date.now();
        return window.apiFetch(url, { headers: CABECERAS_SPA, cache: 'no-store' })
            .then((r) => (r.ok && !r.redirected && r.headers.get('X-Vidalsa-Desde-Cache') !== '1' ? r.text() : null))
            .then((html) => { guardarPantalla(url, html, inicio); return html; })
            .catch(() => null);
    }

    const rutaDe = (url) => { try { return new URL(url, window.location.origin).pathname.replace(/\/+$/, ''); } catch (_) { return ''; } };

    // La pantalla a la vista y la huella del HTML con que se pintó: contra ella se ve qué
    // listas trae cambiadas el servidor (las del DOM ya las tocó el JS: ocultas, elegidas).
    let vistaBase = null;
    const aLaVista = (ruta) => !!vistaBase && vistaBase.ruta === ruta && rutaDe(window.location.href) === ruta;

    // Las listas que el servidor saca de la BD: las opciones de los desplegables, los
    // datalist/select con id y lo marcado con data-al-dia (con id). Clave → elemento.
    const LISTAS = '.custom-dropdown[id] .dropdown-item-list, datalist[id], select[id], [data-al-dia][id]:not(script)';
    function listasDe(raiz) {
        const m = new Map();
        raiz.querySelectorAll(LISTAS).forEach((el) => {
            const k = el.matches('.dropdown-item-list') && !el.matches('[data-al-dia][id]')
                ? el.closest('.custom-dropdown[id]').id + ' lista' : '#' + el.id;
            if (!m.has(k)) m.set(k, el);
        });
        return m;
    }
    const scriptsAlDia = (raiz) => Array.from(raiz.querySelectorAll('script[data-al-dia]'), (s) => s.textContent).join('\n');
    // Lo que se compara de un .main-viewport del servidor: el HTML de cada lista y sus scripts.
    const huella = (ruta, raiz) => ({
        ruta,
        listas: new Map(Array.from(listasDe(raiz), ([k, el]) => [k, el.innerHTML])),
        scripts: scriptsAlDia(raiz),
    });

    // Cambia las opciones y conserva lo del usuario: lo elegido (y su resalte), lo marcado o
    // escrito en los input con id, el scroll y, si el desplegable está abierto, su búsqueda.
    function cambiarLista(el, nuevo) {
        const valor = el.tagName === 'SELECT' ? el.value : null;
        const previos = new Map(Array.from(el.querySelectorAll('input[id]'), (i) => [i.id, i]));
        const caja = el.parentElement;
        const scroll = [el.scrollTop, caja ? caja.scrollTop : 0];
        el.innerHTML = nuevo.innerHTML;
        delete el.dataset.ordenGuardado;
        if (valor !== null && Array.from(el.options).some((o) => o.value === valor)) el.value = valor;
        el.querySelectorAll('input[id]').forEach((i) => {
            const p = previos.get(i.id);
            if (!p) return;
            if (i.type === 'checkbox' || i.type === 'radio') i.checked = p.checked;
            else i.value = p.value;
        });
        const dd = el.closest('.custom-dropdown');
        if (dd) {
            // Sin valor (''), el resalte es el del servidor (el «TODOS» de la URL limpia).
            const elegido = dd.querySelector('[data-filter-value]') || dd.querySelector('input[type="hidden"]');
            if (elegido && elegido.value) el.querySelectorAll('.dropdown-item[data-value]').forEach((it) => it.classList.toggle('selected', it.dataset.value === elegido.value));
            // Cerrado no: filterDropdownOptions lo abre, y al abrirlo se borra la búsqueda.
            const busca = dd.querySelector('[data-filter-search]') || dd.querySelector('.dropdown-trigger input[type="text"]');
            if (busca && busca.value && dd.classList.contains('active') && window.filterDropdownOptions) window.filterDropdownOptions(busca);
        }
        el.scrollTop = scroll[0];
        if (caja) caja.scrollTop = scroll[1];
    }

    // La pantalla a la vista se pide de nuevo (y se guarda) y se cambia solo lo que el servidor
    // trae distinto: sus partes data-en-vivo, enteras (con sus colores y su title), y las
    // listas de los filtros (un frente, almacén o tipo creado, renombrado o cerrado desde otro
    // equipo). Lo demás —lo escrito, lo abierto, la tabla— no se toca. Por eso esas partes no
    // llevan listeners puestos por JS: solo onclick en el HTML. Si cambió alguna lista o algún
    // <script data-al-dia> (los mapas de los filtros dependientes, la configuración con datos),
    // esos scripts se vuelven a correr con window.__pantallaAlDia puesto (no cambian lo
    // elegido). Evento 'pantalla-al-dia' { ruta, doc } para lo que el módulo ponga por su
    // cuenta (Alertas del Menú, los datos de Almacén).
    //
    // Si el servidor ya sirve OTRA versión (hubo un despliegue) no se mezcla nada: se anota
    // (window.__versionNueva, ver el aviso de versión al final) y, si la pantalla se acaba de
    // abrir desde la guardada (alAbrir), se recarga entera como hace loadPage con las que no
    // se guardan. Si no, el aviso «Hay cambios nuevos»: puede haber algo a medio escribir.
    function ponerAlDia(url, alAbrir) {
        const ruta = rutaDe(url);
        const base = vistaBase;
        const nav = _navSeq;   // si arranca otra navegación, esta pantalla ya se va
        if (!aLaVista(ruta) || _navHecha !== nav) return;
        refrescarPantalla(ruta).then((html) => {
            if (!html || vistaBase !== base || nav !== _navSeq || !aLaVista(ruta)) return;
            const v = versionDe(html);
            if (v && v !== leerMeta('version-vistas')) {
                window.__versionNueva = true;
                if (alAbrir && !(window.__hdCargaMasiva && window.__hdCargaMasiva.corriendo)) window.location.reload();
                else if (window.mostrarAvisoVersion) window.mostrarAvisoVersion();
                return;
            }
            if (v !== leerMeta('version-vistas')) return;
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const nueva = doc.querySelector('.main-viewport');
            if (!nueva) return;
            mainViewport.querySelectorAll('[data-en-vivo]').forEach((el) => {
                const nuevo = doc.querySelector('[data-en-vivo="' + el.dataset.enVivo + '"]');
                if (nuevo && nuevo.outerHTML !== el.outerHTML) el.replaceWith(document.importNode(nuevo, true));
            });
            const despues = listasDe(nueva);
            let cambio = false;
            listasDe(mainViewport).forEach((el, k) => {
                const nuevo = despues.get(k);
                if (!base.listas.has(k) || !nuevo || base.listas.get(k) === nuevo.innerHTML) return;
                cambiarLista(el, nuevo);
                cambio = true;
            });
            if (cambio || scriptsAlDia(nueva) !== base.scripts) {
                window.__pantallaAlDia = true;
                try {
                    nueva.querySelectorAll('script[data-al-dia]').forEach((viejo) => {
                        const s = document.createElement('script');
                        s.textContent = viejo.textContent;
                        document.body.appendChild(s).remove();
                    });
                } finally { window.__pantallaAlDia = false; }
            }
            vistaBase = huella(ruta, nueva);
            window.dispatchEvent(new CustomEvent('pantalla-al-dia', { detail: { ruta, doc } }));
        }).catch((e) => console.warn('SPA: no se pudo poner al día la pantalla', e));
    }

    // Recién abierta desde la guardada, que puede ser de hace horas: se pone al día. Si se
    // guardó hace menos de 30 s (ir y volver entre módulos) no se pide otra vez, salvo que la
    // copia local haya avisado después de un cambio que la toca (cambioEn, abajo).
    function trasAbrirGuardada(url) {
        const ruta = rutaDe(url);
        const desde = cambioEn[ruta];
        clearTimeout(esperaAlDia[ruta]);
        delete esperaAlDia[ruta];
        delete cambioEn[ruta];
        respuestaGuardada(ruta).then((g) => {
            const guardada = g ? Number(g.headers.get('X-Guardada')) : 0;
            if (!g || Date.now() - guardada > 30000 || (desde && guardada < desde)) ponerAlDia(ruta, true);
        });
    }

    // Al cargar: se borran las de otra versión u otro usuario y se guardan las que falten de
    // los módulos del menú (sin permiso no hay enlace), así hasta el primer clic es inmediato.
    setTimeout(() => {
        if (!window.caches || !leerMeta('usuario-id')) return;
        const rutas = Object.keys(PANTALLAS_LOCALES);
        const vigentes = new Set(rutas.map(clavePantalla));
        const enMenu = new Set(Array.from(document.querySelectorAll('a[href]'), (a) => rutaDe(a.href)));
        // Registrar equipo no tiene <a>: lo abre el botón de Equipos (equipos_index.js · CREATE_URL).
        // Se guarda igual si el usuario tiene el permiso (sin él daría 403 y no se guardaría).
        if (window.CAN_CREATE_EQUIPOS) enMenu.add('/admin/equipos/create');
        caches.open(CACHE_PANTALLAS).then((c) => c.keys()
            .then((reqs) => Promise.all(reqs.filter((q) => !vigentes.has(q.url)).map((q) => c.delete(q))))
            .then(() => rutas.filter((r) => enMenu.has(r)).reduce((p, r) => p
                .then(() => c.match(clavePantalla(r)))
                .then((hay) => hay || refrescarPantalla(r)), Promise.resolve())))
            .then(() => baseDeLaCargaCompleta())
            .catch(() => {});
    }, 1500);

    // Abierta con carga completa (F5, login) no hay HTML con que comparar: el DOM ya lo tocó el
    // JS. Sirve la pantalla guardada; si es más vieja, ponerAlDia cambia de más listas que ya
    // estaban bien, nunca de menos.
    function baseDeLaCargaCompleta() {
        const ruta = rutaDe(window.location.href);
        if (vistaBase || _navSeq !== 0 || !(ruta in PANTALLAS_LOCALES)) return;
        return pantallaGuardada(ruta).then((html) => {
            const vista = html && new DOMParser().parseFromString(html, 'text/html').querySelector('.main-viewport');
            if (vista && !vistaBase && _navSeq === 0 && rutaDe(window.location.href) === ruta) vistaBase = huella(ruta, vista);
        });
    }

    // Campos de la copia local que el servidor NO usa en la pantalla (ni en sus listas ni en
    // data-en-vivo): si solo cambió eso, no se le pide la pantalla (~400 KB y medio segundo de
    // servidor por cambio y por usuario). Lo que no está aquí —o una fila nueva o borrada, o
    // un catálogo— sí se pide. El Menú no entra: sus números (data-en-vivo) salen del estado.
    const DOCUMENTOS = /^(link|fecha|venc|anchor)|(Autor|Fecha)$/;
    const NO_PINTA = {
        '/admin/equipos': {
            equipos: (k) => DOCUMENTOS.test(k) || ['estado', 'confirmado', 'falla', 'foto', 'fotoId', 'etiqueta', 'capacidad',
                'codigo', 'chasis', 'motorSerial', 'serialBrazo', 'serialBrazoReal', 'consumo', 'placa', 'placaReal', 'titular', 'titularReal', 'nroDoc',
                'seguro', 'aseguradoraReal', 'certificadoraReal', 'subCount'].includes(k),
            auxiliares: (k) => ['estado', 'confirmado', 'fotoId', 'serial', 'codigo', 'capacidad', 'propiedad', 'certificado', 'certificadora'].includes(k),
        },
        // Frentes solo lista frentes: nada de los equipos ni de los auxiliares (true = la tabla entera).
        '/admin/frentes/create': { equipos: true, auxiliares: true },
    };
    function tocaPantalla(ruta, campos) {
        const fuera = NO_PINTA[ruta];
        if (!fuera || !campos) return true;
        return Object.keys(campos).some((t) => fuera[t] !== true
            && (campos[t] === '*' || !fuera[t] || campos[t].some((k) => !fuera[t](k))));
    }

    // Cambiaron los datos de un dominio y tocan una pantalla: la que está a la vista se pone
    // al día (ponerAlDia) cuando paran los cambios (1,5 s), y solo si la guardada es MÁS VIEJA
    // que el cambio (la primera descarga de la copia llega justo cuando se acaba de guardar).
    // Las que no están a la vista solo se anotan (cambioEn): se piden al abrirlas
    // (trasAbrirGuardada), no en segundo plano cada vez que cambia algo.
    const cambioEn = {};
    const esperaAlDia = {};
    window.addEventListener('copia-local', (e) => {
        if (!e.detail || !e.detail.cambio) return;
        const cuando = Date.now();
        Object.keys(PANTALLAS_LOCALES).forEach((r) => {
            if (PANTALLAS_LOCALES[r] !== e.detail.dominio || !tocaPantalla(r, e.detail.campos)) return;
            cambioEn[r] = cuando;   // el último: si la guardada es de después, ya los trae todos
            if (!aLaVista(r)) return;
            clearTimeout(esperaAlDia[r]);
            esperaAlDia[r] = setTimeout(() => {
                delete esperaAlDia[r];
                if (!aLaVista(r)) return;   // se fue: queda anotada para cuando se abra
                const desde = cambioEn[r];
                delete cambioEn[r];
                respuestaGuardada(r).then((g) => {
                    if (!g || Number(g.headers.get('X-Guardada')) < desde) ponerAlDia(r);
                });
            }, 1500);
        });
    });

    // ── PRECARGA AL PASAR EL MOUSE ───────────────────────────────────────────────
    // Al apuntar a un link del menú se pide su HTML por adelantado. Cuando el usuario
    // hace clic (normalmente 300-600 ms después) la respuesta ya llegó y el módulo abre
    // sin espera. Es la MISMA petición que haría el clic, solo que arrancada antes.
    //
    // NO es un caché de datos: la copia se usa UNA sola vez, en el clic inmediato, y se
    // borra al usarla. Además vence a los PREFETCH_TTL_MS — si el usuario apunta y no
    // hace clic, se descarta y el clic pide de nuevo. Así nunca se pinta un módulo con
    // información que se quedó vieja esperando.
    //
    // El hover solo sirve donde hay puntero de verdad: en táctil el navegador lo emula EN el
    // toque, así que por ahí no se adelanta nada. El teléfono tiene su propio disparador, el
    // 'touchstart' (más abajo), que aprovecha el tiempo del gesto.
    // Cuanto vale lo precargado. Eran 5 s, y se quedaban cortos: entre que el puntero pasa
    // por el menu y el usuario decide, pasa mas tiempo que eso, y el trabajo se tiraba para
    // volver a pedir lo mismo. 30 s es lo que tarda un modulo en quedarse viejo de verdad
    // —los datos los trae la copia local, que se pone al día sola en segundo plano—.
    const PREFETCH_TTL_MS = 30000;
    const prefetchStore   = new Map(); // url -> { html, ts }
    let   prefetchEnVuelo = null;      // evita disparar dos veces por el mismo link

    const hayPunteroReal = () => !window.matchMedia || window.matchMedia('(hover: hover)').matches;

    // Devuelve el HTML precargado de `url` si sigue vigente, y lo CONSUME (un solo uso).
    // Si venció, lo borra igual: una entrada caduca no debe sobrevivir a la siguiente vuelta.
    function tomarPrefetch(url) {
        const hit = prefetchStore.get(url);
        if (!hit) return null;
        prefetchStore.delete(url);
        return (Date.now() - hit.ts) < PREFETCH_TTL_MS ? hit.html : null;
    }

    /** Precarga por hover: solo donde hay puntero de verdad (en táctil el hover no existe). */
    function precargar(url) {
        if (!hayPunteroReal()) return;
        precargarEnTactil(url);
    }

    /** La precarga en sí. La llaman el hover (arriba) y el primer toque en el teléfono. */
    function precargarEnTactil(url) {
        if (prefetchEnVuelo === url || prefetchStore.has(url)) return;
        prefetchEnVuelo = url;
        const inicio = Date.now();
        window.apiFetch(url, { headers: CABECERAS_SPA, cache: 'no-store' })
            .then((r) => {
                // Solo se guarda una página completa, sana y DE ESTA MISMA URL. Un 403 o un
                // PDF se descartan porque tienen su propio manejo en loadPage (toast de
                // permiso, navegación normal…) y hay que dejar que corra cuando el usuario
                // clique.
                //
                // !r.redirected es imprescindible: fetch SIGUE los redirects solo, así que un
                // 302 llega aquí como un 200 del destino. Guardarlo bajo la URL de origen
                // pintaría el contenido de una página con la dirección de otra. Pasa de
                // verdad en esta app: /admin/almacen y /admin/almacen/recepcion redirigen al
                // menú cuando el usuario no tiene almacenes visibles (AlmacenController:119,
                // TraspasoController:81) — sin este guard, apuntar al módulo y entrar dejaba
                // el menú pintado con la URL del módulo y sin el toast que explica por qué.
                const ct = r.headers.get('Content-Type') || '';
                // Una copia de la caché (sin red, ver resources/sw.js) no se precarga: el clic
                // la pedirá igual y así sabe que viene de la caché.
                return (r.ok && !r.redirected && ct.includes('text/html') && r.headers.get('X-Vidalsa-Desde-Cache') !== '1') ? r.text() : null;
            })
            .then((html) => {
                if (!html) return;
                const olvido = olvidadaEn[rutaDe(url)];
                if (olvido && inicio < olvido) return;   // pedida antes de olvidarla: vieja
                prefetchStore.set(url, { html: html, ts: Date.now() });
                guardarPantalla(url, html, inicio);
            })
            .catch(() => { /* silencioso: si falla, el clic hará la petición normal */ })
            .finally(() => { if (prefetchEnVuelo === url) prefetchEnVuelo = null; });
    }

    // `mouseover` burbujea: pasar el mouse por un link con hijos (<i>, <span>…) lo dispara
    // una vez por cada hijo. Recordar el último <a> evaluado evita repetir el trabajo de
    // esNavegableSPA —que construye un `new URL()`— en uno de los eventos más frecuentes
    // del DOM. El de verdad caro (el fetch) ya estaba cubierto dentro de precargar().
    let ultimoHover = null;
    document.addEventListener('mouseover', (e) => {
        const link = e.target.closest('a');
        if (!link) { ultimoHover = null; return; }
        if (link === ultimoHover) return;
        ultimoHover = link;
        if (!esNavegableSPA(link)) return;
        if (link.href === window.location.href) return; // ya estamos ahí
        precargar(link.href);
    });

    // En el TELEFONO no hay hover, pero sí hay un hueco aprovechable: entre que el dedo toca
    // y el navegador dispara el clic pasan del orden de 100-300 ms (el tiempo del gesto), y
    // ahí ya se sabe a dónde va. Se empieza a traer el módulo en el 'touchstart' y para
    // cuando llega el clic suele estar listo. Si el usuario arrastra en vez de pulsar, lo
    // único que se pierde es una petición que caduca sola.
    document.addEventListener('touchstart', (e) => {
        const link = e.target.closest('a');
        if (!link || !esNavegableSPA(link)) return;
        if (link.href === window.location.href) return;
        precargarEnTactil(link.href);
    }, { passive: true });

    // ── Atrás cierra el visor de PDF ──
    // En el teléfono (y más en la app instalada, sin barra del navegador) el gesto Atrás es
    // la forma de cerrar una ventana. Con el visor abierto cambiaba la página de DETRÁS sin
    // que se viera —o salía de la app si no había página anterior— y el visor seguía encima.
    // Al abrirse se añade un paso al historial (misma URL, estado {visorPdf}): Atrás lo quita
    // y cierra el visor. Cerrarlo con la X consume ese paso, para no dejar un Atrás que no
    // hace nada. Se vigila la clase 'active' del visor (layout_ui.js la pone y la quita), así
    // no hace falta tocar openPdfPreview/closePdfPreview.
    const visorPdf = document.getElementById('pdfPreviewModal');
    let pasoDelVisor = false;     // el paso {visorPdf} está en el historial y es el actual
    let atrasPropio = false;      // un history.back() nuestro en camino: su popstate no navega
    const visorAbierto = () => !!visorPdf && visorPdf.classList.contains('active');
    function ponerPasoDelVisor() {
        if (atrasPropio || pasoDelVisor) return;   // si hay un Atrás en camino, se pone al llegar
        history.pushState({ visorPdf: true }, '', window.location.href);
        pasoDelVisor = true;
    }
    if (visorPdf && 'MutationObserver' in window) {
        new MutationObserver(() => {
            if (visorAbierto()) { ponerPasoDelVisor(); return; }
            if (!pasoDelVisor) return;
            pasoDelVisor = false;
            // Cerrado con la X: si su paso sigue siendo el actual, se quita. (Si se navegó con
            // el visor abierto ya hay otra página encima y ese paso se queda atrás.)
            if (history.state && history.state.visorPdf) { atrasPropio = true; history.back(); }
        }).observe(visorPdf, { attributes: true, attributeFilter: ['class'] });
    }

    // Una capa del módulo anterior que bloqueaba el scroll del fondo (el detalle de un equipo,
    // las alertas del menú, un modal) se va con él sin cerrarse cuando se navega con ella
    // abierta —o con el botón Atrás— y dejaba html/body en overflow:hidden: el módulo nuevo no
    // se podía desplazar. Se libera al cambiar de módulo, antes de montar el nuevo. El visor de
    // PDF vive en el layout y sigue abierto: si guardó cómo estaba el fondo al abrirse
    // (_pdfOverflowPrev, layout_ui.js) conserva su bloqueo, pero lo de detrás ya no está, así
    // que al cerrarlo el fondo tiene que quedar libre.
    function liberarScrollDelFondo() {
        if (visorAbierto() && window._pdfOverflowPrev) {
            window._pdfOverflowPrev = { html: '', body: '' };
            return;
        }
        document.documentElement.style.overflow = '';
        document.body.style.overflow = '';
    }

    // La dirección de lo que está PINTADO en el contenido. Se mueve solo al pintar una pantalla
    // (loadPage) o al corregir la barra; la usa el 403 de Atrás/Adelante para devolverla.
    let urlPintada = window.location.href;

    // Handle back/forward buttons
    window.addEventListener('popstate', () => {
        if (atrasPropio) {
            atrasPropio = false;
            if (visorAbierto()) ponerPasoDelVisor();   // se abrió otro documento mientras tanto
            return;
        }
        if (pasoDelVisor && visorAbierto()) {
            pasoDelVisor = false;
            if (typeof window.closePdfPreview === 'function') window.closePdfPreview();
            // El visor puede seguir abierto después de este cierre: con un documento nuevo
            // esperando su fecha, cerrar cancela esa carga y VUELVE al documento anterior
            // (layout_ui.js), así que la ventana no se va. Como su paso del historial ya se
            // gastó, hay que devolvérselo; si no, el Atrás siguiente se llevaría la página
            // entera con el visor todavía encima.
            if (visorAbierto()) ponerPasoDelVisor();
            return;
        }
        loadPage(window.location.href, false);
    });

    function normalizarRuta(r) { try { r = decodeURI(r); } catch (_) {} return r.replace(/\/+$/, '') || '/'; }

    // Abrir la app de cero (F5, icono de la PWA) en un modulo al que se habia llegado por la
    // SPA devuelve el MENU guardado: de ese modulo solo hay la copia corta (resources/sw.js).
    // El <main> dice de que direccion es (data-ruta); si no es la de la barra, se carga la
    // copia del modulo como en cualquier navegacion SPA. Con el servidor al dia nunca difieren.
    //
    // SOLO si esa copia existe. Sin ella, pedirla por la SPA con el servidor colgado acababa en
    // el tope de 12 s -> recarga -> otra vez el menu -> otra vez aqui: un bucle. Entonces se
    // deja el menu, la direccion pasa a decir la verdad y se avisa.
    if (mainViewport && mainViewport.dataset.ruta
        && normalizarRuta(mainViewport.dataset.ruta) !== normalizarRuta(window.location.pathname)) {
        copiaGuardada(window.location.href).then((copia) => {
            // Se pinta la copia tal cual, sin pedirla a la red (que puede estar colgada), y se
            // avisa de que es una copia: lo que se ve es de la ultima vez que se abrio, no lo
            // que hay ahora en el servidor (el texto lo elige avisarDeLaCopia).
            if (copia) {
                loadPage(window.location.href, false, { html: copia, desdeCache: true });
                avisarDeLaCopia('conCopia', 'info');
                return;
            }
            // Sin copia: se deja el menu y la direccion pasa a decir la verdad.
            history.replaceState(null, '', mainViewport.dataset.ruta);
            urlPintada = window.location.href;
            avisarDeLaCopia('sinCopia');
        });
    }

    async function navigateTo(url) {
        await loadPage(url, true);
    }
    window.navigateTo = navigateTo;

    // Re-ejecuta los scripts del contenido inyectado via innerHTML, EN ORDEN.
    // El browser NO ejecuta scripts insertados por innerHTML (seguridad).
    // Scripts externos (src) se cargan secuencialmente esperando el evento load
    // para garantizar que las dependencias (ej: Chart.js) estén disponibles
    // antes de ejecutar los scripts inline de inicialización.
    async function executeScripts(container) {
        const scripts = Array.from(container.querySelectorAll('script'));

        // Detecta si el contenido parece HTML y no JavaScript
        function looksLikeHTML(text) {
            if (!text) return false;
            const t = text.trim();
            // Empieza con etiqueta HTML o comentario HTML
            if (/^<[a-z!\/]/i.test(t)) return true;
            // Solo espacios y comentarios HTML
            if (/^<!--[\s\S]*-->$/.test(t)) return true;
            return false;
        }

        for (const oldScript of scripts) {
            // Otra navegación ya cambió el contenido (dos clics seguidos mientras bajaba un
            // archivo de esta): lo que falta de ESTA pantalla no corre sobre la nueva.
            if (!oldScript.isConnected) break;
            await new Promise(resolve => {
                try {
                    const newScript = document.createElement('script');

                    // Copiar atributos (src, type, etc.)
                    Array.from(oldScript.attributes).forEach(attr => {
                        newScript.setAttribute(attr.name, attr.value);
                    });

                    if (newScript.src) {
                        // Script externo (CDN / asset): si YA está cargado no se duplica.
                        //
                        // "Ya cargado" = hay un <script> con ese mismo src FUERA del contenido
                        // que se acaba de montar. Los <script src> que vienen dentro del HTML
                        // del módulo están en el DOM pero NO se han ejecutado —el navegador no
                        // ejecuta lo insertado por innerHTML, que es justo la razón de ser de
                        // esta función—, así que mirarlos era darse por satisfecho con un
                        // script muerto: un módulo que trajera su JavaScript en un archivo
                        // propio no arrancaba nunca al entrar por la SPA (sí al recargar la
                        // página, y de ahí lo despistante del caso).
                        const yaCargado = srcEjecutados.has(newScript.src)
                            || Array.from(document.querySelectorAll(`script[src="${newScript.src}"]`))
                                .some((s) => !container.contains(s));
                        if (yaCargado) {
                            resolve();
                            return;
                        }
                        // Esperar a que cargue o falle antes de continuar con el siguiente
                        newScript.onload  = () => { srcEjecutados.add(newScript.src); resolve(); };
                        // Continuar aunque falle, pero SIN dejar la etiqueta: su presencia en el
                        // <head> es lo que mira yaCargado, y un archivo que no llegó (red que va y
                        // viene) dejaba el módulo sin su JS hasta F5. Así la próxima visita lo
                        // vuelve a pedir.
                        newScript.onerror = () => { newScript.remove(); resolve(); };
                        document.head.appendChild(newScript);
                    } else {
                        // Script inline: se ejecuta de forma síncrona al añadirse
                        const content = oldScript.textContent ? oldScript.textContent.trim() : '';

                        // Guard: saltar scripts que contengan markup HTML (artefactos de Blade)
                        if (!content || looksLikeHTML(content)) {
                            resolve();
                            return;
                        }

                        newScript.textContent = content;

                        // Resolver ANTES de append: si el script falla, no bloquea el loop
                        resolve();

                        try {
                            document.head.appendChild(newScript);
                            // Y fuera del DOM: el script ya CORRIO (los inline son clasicos y
                            // se ejecutan sincronos al insertarse), asi que quitar el nodo no
                            // deshace nada — lo que definio en window y los listeners que
                            // registro siguen ahi. Sin esto el <head> crecia sin limite: cada
                            // navegacion a Inventario dejaba ~191 KB de texto de script muerto,
                            // y ~113 KB la de auxiliares. Ir y volver entre modulos unas cuantas
                            // veces acumulaba megas de nodos inertes (se notaba en el telefono).
                            //
                            // OJO: SOLO los inline. Los <script src> de arriba NO se remueven:
                            // su presencia en el DOM es lo que consulta el guard alreadyLoaded
                            // de esta misma funcion, la deteccion de version de loadPage
                            // (document.querySelectorAll('script[src]')) y el check de
                            // cropper.min.js del modulo de catalogo.
                            newScript.remove();
                        } catch (appendErr) {
                            // Script con contenido inválido — se descarta sin romper el flujo
                            console.warn('SPA: inline script descartado (contenido inválido):', appendErr.message.substring(0, 120));
                        }
                    }
                } catch (outerErr) {
                    // Salvaguarda global: ningún script individual puede romper el loop
                    console.warn('SPA: error procesando script, se continúa:', outerErr.message);
                    resolve();
                }
            });
        }
    }

    // Numero de orden de la navegacion en curso. Sube en cada loadPage(). Sirve para que
    // una navegacion vieja no toque el spinner de la nueva: si el usuario pincha dos enlaces
    // seguidos, el apagado diferido de la PRIMERA (espera a que su modulo se dibuje) podia
    // llegar tarde y restarle una referencia a la SEGUNDA, que aun estaba cargando; el
    // spinner se iba antes de tiempo y la pantalla quedaba destapada a medio cargar.
    let _navSeq = 0;
    // La última navegación que terminó (bien, mal o abandonada): si es menor que _navSeq, hay
    // una en camino y la pantalla a la vista está por irse (ponerAlDia no la toca).
    let _navHecha = 0;

    // Los avisos de "no se pudo traer la página del servidor", escritos UNA vez.
    //
    // Son dos situaciones —hay copia guardada de ese módulo o no la hay— por dos causas: el
    // equipo está sin red, o la red va bien y el que no contesta es el servidor. Cuatro textos.
    // Estaban sueltos en los cuatro puntos del archivo que avisan, y cada uno los redactaba a
    // su manera: el MISMO hecho salía como "Sin conexión…", "El servidor no respondió a
    // tiempo…" y "El servidor no responde…" según por dónde se pasara, y un comentario llegó a
    // decir "mismo aviso que el de abajo" de dos textos que no coincidían.
    //
    // La causa se decide por navigator.onLine y no por el sitio del código: el service worker
    // sirve la copia guardada tanto sin red como con el servidor VIVO pero lento (resources/
    // sw.js, TOPE_RED_MS), así que ningún punto de este archivo puede dar por hecho el motivo.
    // Los textos van DENTRO de la función, y la función es una declaración: así también sirve
    // al bloque de arranque de más arriba, que corre antes de llegar a esta línea.
    function avisarDeLaCopia(situacion, tipo) {
        const AVISOS = {
            conCopia: {
                sinRed:   'Sin conexión: se muestra la copia guardada en este equipo.',
                servidor: 'El servidor no responde: se muestra la copia guardada en este equipo.',
            },
            sinCopia: {
                sinRed:   'Sin conexión: este módulo todavía no está guardado en este equipo. Ábrelo una vez con internet y después funcionará sin conexión.',
                servidor: 'El servidor no responde y este módulo no está guardado en este equipo. Inténtalo de nuevo.',
            },
        };
        if (typeof window.showToast !== 'function') return;
        window.showToast(AVISOS[situacion][navigator.onLine ? 'servidor' : 'sinRed'], tipo || 'error');
    }

    // La copia guardada de un módulo en la caché del service worker (la corta de la SPA o la
    // página completa), leída DIRECTAMENTE: sin volver a pedirla a una red que no contesta.
    // Solo si es de verdad una pantalla de la app (trae .main-viewport): nunca el login.
    async function copiaGuardada(url) {
        if (!window.caches) return null;
        try {
            const spa = new URL(url, window.location.origin);
            spa.searchParams.set('__spa', '1');
            const r = (await caches.match(spa.toString())) || (await caches.match(url));
            if (!r) return null;
            const html = await r.text();
            return html.includes('main-viewport') ? html : null;
        } catch (_) { return null; }
    }

    // Tope de una pantalla: para que el servidor conteste y, ya contestando, de silencio de la descarga.
    const ESPERA_PANTALLA_MS = 12000;
    // opciones.html: pintar ESE html sin pedir nada (una copia guardada); opciones.desdeCache:
    // es de la caché, así que no se compara su versión (ver más abajo).
    async function loadPage(url, pushHistory = true, opciones = {}) {
        const _miNav = ++_navSeq;
        const _inicio = Date.now();   // para guardarPantalla (ver olvidarPantalla)
        // ── Timeout de 12s: si el servidor no responde, no dejamos el spinner eternamente ──
        const controller = new AbortController();
        const timeoutId  = setTimeout(() => controller.abort(), ESPERA_PANTALLA_MS);

        // Flag para evitar que el bloque finally oculte el preloader
        // si el bloque try ya lo manejó correctamente.
        let handledCleanup = false;

        // HANDOFF de spinner desde un flujo que redirige (guardar→navegar). Esos
        // flujos (equipos_form, catalogo_create, form_logic) dejan el spinner ENCENDIDO
        // a propósito vía window.__vidalsaRedirecting y NO hacen su propio hidePreloader.
        // Como el preloader ahora está CONTADO POR REFERENCIAS (ver preloader.js),
        // ese show quedaría "huérfano" (+1 sin su -1) y colgaría el spinner en el destino.
        // Solución: si venimos de un redirect, HEREDAMOS ese show (no sumamos otro) y el
        // único hide de esta navegación lo balancea. El flag se libera en el finally.
        const _inheritSpinner = (window.__vidalsaRedirecting === true);

        // El spinner sale SIEMPRE al empezar y se va cuando el modulo ya esta dibujado,
        // sin tiempo minimo: antes quedaba 280 ms aunque el modulo estuviera listo mucho
        // antes (medido 13-09-2026: 13 de 15 modulos listos a 65-160 ms, esperando al reloj).

        // PUNTO UNICO de apagado del spinner para esta navegacion. Solo apaga si la
        // navegacion sigue siendo la actual: si el usuario ya pincho otro enlace, el spinner
        // que se ve pertenece a la nueva y restarle una referencia la destaparia a medio
        // cargar. Todos los caminos de salida de loadPage (exito, 403, error, finally) pasan
        // por aqui para que la regla viva en un solo sitio.
        const _apagarSiSigueSiendoMia = () => {
            if (_miNav !== _navSeq) return;
            if (window.hidePreloader) window.hidePreloader();
        };
        // ¿El usuario ya pidió OTRA página mientras llegaba esta? Entonces esta se abandona
        // sin tocar nada: ni pinta, ni cambia la dirección, ni redirige, ni avisa errores.
        // Sin esto, una respuesta lenta llegaba DESPUÉS de la nueva y la tapaba (medido:
        // tocar Catálogo y a los 40 ms Usuarios terminaba mostrando Catálogo).
        const _yaNoEsLaActual = () => _miNav !== _navSeq;

        try {
            // Si NO heredamos el spinner de un redirect, lo encendemos nosotros.
            //
            // Antes de encenderlo se BORRA lo que dejara la pantalla anterior. El preloader
            // lleva un contador de referencias y ese contador NO se reinicia al cambiar de
            // modulo (esto es una SPA: no hay recarga). Asi que si una pantalla se guardaba
            // un +1 sin su -1 --por un fetch a medias, un listener duplicado o un formulario
            // que encendia el spinner por su cuenta-- la deuda viajaba con el usuario y era
            // el modulo SIGUIENTE el que salia con el spinner girando encima, hasta que a
            // los 8s lo mataba el watchdog. De ahi el "abro equipos y tarda burda": el fallo
            // no estaba en equipos, estaba en la pantalla de la que se venia.
            //
            // Al empezar una navegacion nada de lo anterior sigue vivo: el DOM se reemplaza
            // entero. Cualquier referencia pendiente es basura, y se tira aqui. Asi cada
            // modulo arranca en 0 y una fuga se paga como mucho en su propia pantalla, nunca
            // en la de al lado. (Con _inheritSpinner NO se toca: ahi el +1 es de un
            // guardar-redirigir en curso y lo balancea el hide de esta misma navegacion.)
            if (!_inheritSpinner) {
                if (window.hidePreloader) window.hidePreloader(true);
                if (window.showPreloader) window.showPreloader();
            }

            // ¿El hover ya trajo esta página? (ver "PRECARGA AL PASAR EL MOUSE"). Se
            // CONSUME: la copia se usa una vez y desaparece. Solo se guardan respuestas
            // 200 text/html, así que por esta vía nunca llega un 403, un redirect ni un
            // PDF — sus comprobaciones siguen viviendo en la rama de red, que es la única
            // que puede producirlos.
            let html = opciones.html != null ? opciones.html : tomarPrefetch(url);
            // A DONDE LLEVO DE VERDAD la respuesta. fetch sigue los redirects sin avisar, asi
            // que si el servidor mando a otro sitio, `url` ya no es donde estamos: lo dice
            // response.url. Se usa abajo cuando lo que llego no es una pagina de la app.
            let urlFinal = url;
            // ¿La página llegó de la caché del service worker (sin red)? Entonces es la
            // versión de cuando se guardó, y compararla con la de esta pestaña no dice nada.
            let desdeCache = !!opciones.desdeCache;

            // Las de PANTALLAS_LOCALES: la pantalla guardada, sin preguntar al servidor. Salvo
            // que ya se sepa de un despliegue (window.__versionNueva): la guardada es de la
            // versión vieja; la del servidor trae la nueva y abajo provoca la recarga completa.
            let deGuardada = false;
            if (html === null && !window.__versionNueva) {
                html = await pantallaGuardada(url);
                deGuardada = html !== null;
                if (_yaNoEsLaActual()) { handledCleanup = true; return; }
            }

            if (html !== null) {
                clearTimeout(timeoutId);
            } else {
                const response = await window.apiFetch(url, {
                    signal: controller.signal,
                    headers: CABECERAS_SPA,
                    cache: 'no-store'
                });
                clearTimeout(timeoutId);
                if (_yaNoEsLaActual()) { handledCleanup = true; return; }
                if (response.redirected && response.url) urlFinal = response.url;
                desdeCache = response.headers.get('X-Vidalsa-Desde-Cache') === '1';

                // 403 de AuthorizationException: servidor devuelve JSON con
                // {success:false, message, forbidden:true}. Mostrar toast y
                // ABORTAR la navegacion (no reload, o caeriamos en bucle: el
                // destino seguira devolviendo 403 al no tener el permiso).
                if (response.status === 403) {
                    handledCleanup = true;
                    _apagarSiSigueSiendoMia();
                    let msg = 'No tienes permiso para acceder a esa sección.';
                    try {
                        const body = await response.json();
                        if (body && body.message) msg = body.message;
                    } catch (_) { /* sin body JSON, usar default */ }
                    // Con Atrás/Adelante la barra YA dice el módulo prohibido y la pantalla sigue
                    // siendo la anterior: la dirección vuelve a la que se ve (un F5 ahí daba el 403).
                    if (!pushHistory) history.replaceState(null, '', urlPintada);
                    if (typeof window.showToast === 'function') {
                        window.showToast(msg, 'error');
                    } else if (typeof window.showModal === 'function') {
                        window.showModal({ type: 'error', title: 'Acceso Denegado', message: msg, confirmText: 'Entendido', hideCancel: true });
                    }
                    return;
                }

                // Respuesta HTTP con error → navegación normal
                if (!response.ok) {
                    handledCleanup = true;
                    window.location.href = url;
                    return;
                }

                // Si la respuesta no es HTML (PDF, JSON, archivo) → navegación normal
                const contentType = response.headers.get('Content-Type') || '';
                if (!contentType.includes('text/html')) {
                    handledCleanup = true;
                    _apagarSiSigueSiendoMia();
                    window.location.href = url;
                    return;
                }

                // Ya llegó la respuesta (el reloj de 12 s se apagó): si la descarga se queda a
                // medias (teléfono), 12 s sin datos cuentan como el mismo tiempo agotado.
                html = await window.textoConTope(response, ESPERA_PANTALLA_MS, controller);
                if (_yaNoEsLaActual()) { handledCleanup = true; return; }
                if (!desdeCache && !response.redirected) guardarPantalla(url, html, _inicio);
            }

            // Extraer contenido del viewport
            const parser = new DOMParser();
            const doc    = parser.parseFromString(html, 'text/html');

            // ¿Hubo un despliegue? Entonces recarga completa, en vez de mezclar el HTML nuevo
            // con el JS viejo de esta pestaña. Lo dicen dos cosas: la huella version-vistas
            // (vistas + JS + CSS, ver VersionVistas: la respuesta corta de la SPA ya no trae
            // los <script> del layout) y, por si esa huella faltara, el ?v= de los <script src>
            // que SÍ trae el contenido del módulo.
            const newScripts     = Array.from(doc.querySelectorAll('script[src]'));
            const currentScripts = Array.from(document.querySelectorAll('script[src]'));
            let versionChanged   = false;

            // Sin red la página sale de la caché, guardada en otra versión: esa diferencia
            // no es un despliegue, y la recarga forzada llevaba al menú en vez del módulo.
            for (let i = 0; !desdeCache && i < newScripts.length; i++) {
                const ns = newScripts[i];
                if (!ns.src.includes(window.location.origin)) continue; // externos

                const basePath = ns.src.split('?')[0];

                const matchingCurrent = currentScripts.find(cs => cs.src.split('?')[0] === basePath);
                // Tambien contra lo YA ejecutado: el <script src> de un modulo que vive en su
                // vista ya no esta en el DOM cuando se vuelve a el, pero su version vieja si
                // corrio en esta pestaña. Sin esto, un despliegue que solo cambia ese archivo
                // no se detectaba y la version nueva corria ENCIMA de la vieja.
                const yaEjecutado = Array.from(srcEjecutados).find(u => u.split('?')[0] === basePath);
                if ((matchingCurrent && matchingCurrent.src !== ns.src) || (yaEjecutado && yaEjecutado !== ns.src)) {
                    versionChanged = true;
                    console.log(`Nueva versión detectada para: ${basePath}. Requiriendo recarga completa.`);
                    break;
                }
            }

            // Código DENTRO de las vistas: los módulos lo inician una sola vez por pestaña y, al
            // volver, reusan el de la primera carga. Si el servidor ya sirve otras vistas (hubo
            // una actualización), recarga completa en vez de mezclar el HTML nuevo con ese JS
            // viejo. El <head> no lo cambia la SPA, así que el meta actual es el de la carga
            // completa. Sin conexión no se compara: las páginas guardadas pueden ser de otra
            // versión y cada navegación recargaría.
            if (!versionChanged && !desdeCache && navigator.onLine !== false) {
                const vNueva  = (doc.querySelector('meta[name="version-vistas"]') || {}).content;
                const vActual = (document.querySelector('meta[name="version-vistas"]') || {}).content;
                if (vNueva && vActual && vNueva !== vActual) {
                    versionChanged = true;
                    console.log('Vistas actualizadas en el servidor. Requiriendo recarga completa.');
                }
            }

            // (Ya no hay cambio de CSS "en caliente": un despliegue que toca public/css cambia la
            // huella version-vistas y recarga entero, y las hojas del módulo llegan con su ?v=.)

            // Con una carga masiva subiendo en segundo plano, recargar la cortaría a medias (pasó
            // el 20-10-2026: un despliegue dejó sin subir las últimas pólizas). Se sigue por la
            // SPA; la primera navegación después de que termine recarga como siempre.
            if (versionChanged && window.__hdCargaMasiva && window.__hdCargaMasiva.corriendo) {
                versionChanged = false;
            }

            if (versionChanged) {
                handledCleanup = true;
                window.location.href = url;
                return;
            }

            const newContent = doc.querySelector('.main-viewport');

            if (!newContent) {
                handledCleanup = true;
                // ¿Vino de la CACHÉ? Entonces la sesión no tiene nada que ver: el service
                // worker sirvió una copia guardada (el servidor no contestó a tiempo, o no
                // hay red) y da la casualidad de que esa copia es el login, guardado con la
                // clave de este módulo por un fallo antiguo. Recargar aquí era lo que
                // provocaba el "abro un módulo, me sale el login y acabo en el menú": la
                // recarga volvía a caer en la misma copia. Se avisa y se deja al usuario
                // donde está, con su pantalla intacta.
                if (desdeCache) {
                    // La copia que hay no sirve, asi que para el usuario es como no tenerla:
                    // mismo aviso que el catch de abajo, y se queda donde estaba para reintentar.
                    avisarDeLaCopia('sinCopia');
                    console.warn('SPA: la copia guardada de este módulo no sirve (es el login). No se recarga.');
                    return;
                }
                // urlFinal y NO url. Lo que llega sin .main-viewport es casi siempre el LOGIN:
                // el servidor cerro la sesion y redirigio a /?aviso=<motivo>. Navegar a la url
                // PEDIDA tiraba ese motivo: la sesion ya estaba muerta, esa peticion daba 401 y
                // el interceptor la traducia a "Tu sesion expiro por seguridad". Asi, a quien
                // lo habian sacado porque le cambiaron la clave se le decia que su sesion caduco.
                window.location.href = urlFinal;
                return;
            }

            // Solo modificar historial después de confirmar que es contenido válido. Con la
            // dirección FINAL si el servidor redirigió dentro de la app (Recepción → Entrada
            // por ODC para el almacén general): la barra decía la pedida y no lo que se ve.
            const destino = (urlFinal !== url && new URL(urlFinal, window.location.origin).origin === window.location.origin)
                ? urlFinal : url;
            if (pushHistory) {
                history.pushState(null, '', destino);
                pasoDelVisor = false;   // el paso del visor, si lo había, queda debajo de esta página
            } else if (destino !== url) {
                // Atrás/Adelante a una dirección que el servidor redirige: se corrige la entrada
                // del historial en la que ya estamos, sin sumar otra.
                history.replaceState(null, '', destino);
            }
            urlPintada = window.location.href;

            const titleEl = doc.querySelector('title');
            document.title = titleEl ? titleEl.innerText : document.title;
            mainViewport.innerHTML = newContent.innerHTML;
            liberarScrollDelFondo();

            // Las hojas de estilo del modulo (public/css/vistas, antes <style> en la vista)
            // llegan como <link> y el navegador las carga EN PARALELO: sin esperar, el modulo
            // se veria un instante sin estilo. Se espera a que carguen (normalmente de la cache,
            // milisegundos), con tope de 4 s por si una no llega. El spinner sigue encima.
            const hojas = Array.from(mainViewport.querySelectorAll('link[rel="stylesheet"]')).filter((l) => !l.sheet);
            if (hojas.length) {
                await Promise.race([
                    Promise.all(hojas.map((l) => new Promise((ok) => {
                        l.addEventListener('load', ok, { once: true });
                        l.addEventListener('error', ok, { once: true });
                    }))),
                    new Promise((ok) => setTimeout(ok, 4000)),
                ]);
                if (_yaNoEsLaActual()) { handledCleanup = true; return; }
            }

            // Re-ejecutar scripts del contenido inyectado EN ORDEN y esperando
            // cada externo (CDN) antes de continuar — crítico para Chart.js, etc.
            await executeScripts(mainViewport);
            // Mientras bajaba un archivo de esta pantalla pudo abrirse otra: entonces la huella,
            // el enlace activo del menú, el aviso spa:contentLoaded y el scroll son de aquella.
            if (_yaNoEsLaActual()) { handledCleanup = true; return; }

            vistaBase = rutaDe(destino) in PANTALLAS_LOCALES ? huella(rutaDe(destino), newContent) : null;
            updateActiveLinks(destino);
            window.dispatchEvent(new CustomEvent('spa:contentLoaded'));
            _navHecha = Math.max(_navHecha, _miNav);   // ya está dibujada (ver ponerAlDia)
            if (deGuardada) trasAbrirGuardada(url);

            // Marcar como manejado ANTES de ocultar, para que el bloque finally
            // no ejecute un segundo hidePreloader (race condition fix).
            handledCleanup = true;
            // El spinner se va cuando el modulo YA ESTA DIBUJADO, no al terminar de
            // montarlo. `innerHTML =` y executeScripts solo tocan el DOM: el navegador
            // pinta en un frame POSTERIOR. Apagar aqui a secas destapaba la pantalla con
            // el modulo a medio dibujar.
            //
            // Doble rAF: el primer callback corre ANTES del paint pendiente, el segundo ya
            // DESPUES de commitearlo. Mismo patron, y por el mismo motivo, que el .finally
            // de loadEquipos ("fila visible -> spinner se va"). Si el modulo pidio sus
            // propios datos al montar, el contador del preloader lo mantiene hasta que
            // esos datos tambien esten pintados.
            requestAnimationFrame(() => requestAnimationFrame(_apagarSiSigueSiendoMia));
            window.scrollTo({ top: 0, behavior: 'smooth' });

            // Cerrar menú mobile si está abierto. Además colapsar los grupos (Flota,
            // Almacén…): sin esto, al navegar desde un módulo de la lista el menú se
            // cerraba pero el grupo quedaba desplegado y reaparecía abierto al reabrir.
            // Reusamos _mobileNavCollapseAll (definido en el layout) para no duplicar.
            const mobileMenu = document.getElementById('mobileMenu');
            if (mobileMenu && mobileMenu.classList.contains('active')) {
                mobileMenu.classList.remove('active');
                if (typeof window._mobileNavCollapseAll === 'function') window._mobileNavCollapseAll();
            }

        } catch (error) {
            clearTimeout(timeoutId);
            handledCleanup = true;
            if (_yaNoEsLaActual()) return;   // falló una página que ya nadie espera: silencio
            _apagarSiSigueSiendoMia();

            // Sin conexion (navigator.onLine === false) o TypeError ("Failed to fetch"
            // tipico cuando la red esta caida o el servidor no responde): NO hacer
            // window.location.href porque tambien fallaria — solo mostrar toast y
            // dejar al usuario en la pagina actual para que reintente cuando vuelva.
            if (!navigator.onLine || error instanceof TypeError) {
                // El banner "Sin conexión" ya lo sacó el interceptor global de fetch
                // (fetch_interceptor.js), que ve fallar ESTA misma petición. Aquí solo queda el
                // aviso propio de la navegación: que la página no cambió y se puede reintentar.
                // Sin red solo abren los módulos que ya se abrieron con conexión en este
                // equipo (el service worker guarda cada uno al abrirlo).
                avisarDeLaCopia('sinCopia');
                console.warn('SPA: navegacion abortada — sin conexion o servidor inalcanzable.', error);
                return;
            }

            if (error.name === 'AbortError') {
                // El servidor no contestó en 12 s. Si este módulo está guardado, se pinta esa
                // copia (avisando) en vez de recargar: con el servidor colgado, la recarga
                // volvía a esperar y podía acabar en un bucle.
                const copia = await copiaGuardada(url);
                if (copia && !_yaNoEsLaActual()) {
                    avisarDeLaCopia('conCopia', 'info');
                    loadPage(url, pushHistory, { html: copia, desdeCache: true });
                    return;
                }
                console.warn('SPA: tiempo de espera agotado (12s), recargando normalmente.');
            } else {
                console.error('SPA: Error cargando página:', error);
            }

            // Otros errores: intentar carga normal del navegador (puede recuperarse)
            window.location.href = url;

        } finally {
            // Liberar el flag de "redirigiendo" UNA sola vez por navegación, cubriendo
            // TODOS los caminos (éxito y error). Punto único de propiedad: si quedara
            // colgado en true, la siguiente navegación heredaría un spinner inexistente
            // y se ocultaría antes de tiempo. (Antes se limpiaba en spa:contentLoaded,
            // que solo cubre el camino de éxito.)
            window.__vidalsaRedirecting = false;
            _navHecha = Math.max(_navHecha, _miNav);

            // Solo ocultar el spinner aquí si el try/catch NO lo manejó.
            // Previene el race condition donde finally ejecuta antes
            // de que el bloque try termine su limpieza.
            if (!handledCleanup) {
                _apagarSiSigueSiendoMia();
            }
        }
    }

    // ── GUARD ANTI-SPINNER-CONGELADO ─────────────────────────────────────────
    // Cuando el usuario regresa a la pestaña después de tenerla en segundo plano,
    // el browser puede haber "pausado" las animaciones y el spinner puede quedar
    // visualmente atascado. Este handler lo limpia automáticamente si el preloader
    // lleva más de 8 segundos visible al momento de regresar a la pestaña.
    let _preloaderShownAt = 0;
    const _origShow = window.showPreloader;
    const _origHide = window.hidePreloader;

    if (_origShow) {
        window.showPreloader = function () {
            _preloaderShownAt = Date.now();
            _origShow.apply(this, arguments);
        };
    }
    if (_origHide) {
        window.hidePreloader = function () {
            _origHide.apply(this, arguments);
            // El preloader base ahora está CONTADO POR REFERENCIAS: un hide()
            // intermedio (con operaciones aún en vuelo) NO oculta el spinner y NO
            // le añade la clase 'fade-out'. Solo limpiamos el timestamp del watchdog
            // cuando el spinner se ocultó de verdad; si no, el guard de 8s perdería
            // su referencia de tiempo y no podría destrabar un spinner congelado.
            const _pl = document.getElementById('preloader');
            if (!_pl || _pl.classList.contains('fade-out')) _preloaderShownAt = 0;
        };
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            // Si el spinner lleva más de 8s visible al regresar a la pestaña → forzar ocultar
            if (_preloaderShownAt > 0 && (Date.now() - _preloaderShownAt) > 8000) {
                console.warn('SPA: Spinner detectado como posiblemente congelado al volver a la pestaña. Ocultando.');
                // force=true: resetea el contador de referencias y oculta sí o sí
                // (un decremento normal no bastaría si quedó algún show() colgado).
                if (window.hidePreloader) window.hidePreloader(true);
                _preloaderShownAt = 0;
            }

            // Safety net adicional: si el preloader tiene display:flex pero NO hay
            // una navegación activa (no hay flag de loadPage en progreso), forzar ocultar.
            // Cubre el caso donde el fetch quedó cancelado pero el spinner no se limpió.
            setTimeout(function () {
                const preloader = document.getElementById('preloader');
                if (preloader &&
                    preloader.style.display === 'flex' &&
                    _preloaderShownAt === 0) {
                    console.warn('SPA: Safety net — preloader visible sin navegación activa. Ocultando.');
                    if (window.hidePreloader) window.hidePreloader(true);
                }
            }, 500);
        }
    });


    // Lo mismo que pinta el layout con request()->is() en una carga completa. Antes solo se
    // marcaba el enlace con la URL EXACTA y entre los de primer nivel: entrando por la SPA a
    // Frentes, Usuarios o Equipos no quedaba marcado ni el enlace del desplegable ni su
    // sección («Configuraciones», «Flota»…), y el de la pantalla anterior seguía encendido.
    // Gana el enlace de ruta más larga que contenga a la actual (/admin/frentes/5/edit →
    // «Frentes»; /admin/almacen/recepcion → «Recepción», no «Almacén»).
    function updateActiveLinks(url) {
        const actual = new URL(url, window.location.origin).pathname.replace(/\/+$/, '') || '/';
        const enlaces = document.querySelectorAll('.nav-link, .nav-dropdown-link, .mobile-nav-link');
        const base = (link) => {
            const h = link.getAttribute('href');
            if (!h || h === '#') return null;
            return new URL(link.href).pathname.replace(/\/create$/, '').replace(/\/+$/, '') || '/';
        };
        const largo = {};
        enlaces.forEach((link) => {
            const b = base(link);
            const contiene = b && (actual === b || (b !== '/menu' && actual.startsWith(b + '/')));
            const grupo = link.classList.contains('mobile-nav-link') ? 'movil' : 'escritorio';
            if (contiene && b.length > (largo[grupo] || 0)) largo[grupo] = b.length;
        });
        enlaces.forEach((link) => {
            const b = base(link);
            const grupo = link.classList.contains('mobile-nav-link') ? 'movil' : 'escritorio';
            const contiene = b && (actual === b || (b !== '/menu' && actual.startsWith(b + '/')));
            link.classList.toggle('active', !!contiene && b.length === largo[grupo]);
        });
        // La sección (enlace "#" que abre el desplegable) va encendida si lo está uno de los suyos.
        document.querySelectorAll('.nav-dropdown').forEach((dd) => {
            const cabeza = dd.querySelector(':scope > .nav-link');
            if (cabeza) cabeza.classList.toggle('active', !!dd.querySelector('.nav-dropdown-link.active'));
        });

        // Add dynamic visibility for the "Inicio" (Menu) button in SPA transitions
        const navInicioBtn = document.getElementById('nav-inicio-btn');
        if (navInicioBtn) {
            try {
                const urlObj = new URL(url, window.location.origin);
                if (urlObj.pathname === '/menu' || urlObj.pathname.endsWith('/menu')) {
                    navInicioBtn.style.setProperty('display', 'none', 'important');
                } else {
                    navInicioBtn.style.setProperty('display', 'flex', 'important');
                }
            } catch (e) {
                console.error("Error updating nav-inicio button", e);
            }
        }
    }
});


/**
 * AVISO DE VERSIÓN NUEVA (pestaña que se queda abierta).
 *
 * La comparación de `version-vistas` de arriba solo corre al NAVEGAR por SPA: quien se queda
 * mirando la misma pantalla mientras se despliega un cambio seguía viendo la página vieja y
 * parecía que el cambio no se había hecho. Aquí se le pregunta al servidor cada tanto —solo
 * con la pestaña a la vista— y, si las vistas cambiaron, aparece un aviso para recargar.
 *
 * NO recarga solo: puede haber un formulario a medio llenar. El usuario decide cuándo.
 */
(function () {
    if (window.__avisoVersionInit) return;      // una sola vez por pestaña (la SPA no recarga el <head>)
    window.__avisoVersionInit = true;

    var CADA_MS = 60000;                        // cada minuto con la pestaña visible
    var meta = document.querySelector('meta[name="version-vistas"]');
    var versionInicial = meta ? meta.content : '';
    if (!versionInicial) return;                // sin huella no hay nada que comparar
    // Permisos y frentes con que se pintó esta pestaña (Usuario::huellaAcceso). Si un
    // administrador se los cambia, el <head> no se entera solo (la SPA no lo recarga): los
    // botones, los permisos que lee el JS y la clave de las pantallas guardadas seguirían
    // siendo los viejos. Se trata igual que un despliegue.
    var metaAcceso = document.querySelector('meta[name="usuario-acceso"]');
    var accesoInicial = metaAcceso ? metaAcceso.content : '';

    var avisando = false, pidiendo = false;

    function mostrarAviso(texto) {
        if (avisando || document.getElementById('avisoVersionNueva')) return;
        avisando = true;
        var caja = document.createElement('div');
        caja.id = 'avisoVersionNueva';
        caja.setAttribute('role', 'status');
        caja.style.cssText = 'position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:2147483000;' +
            'display:flex;align-items:center;gap:10px;background:#1e293b;color:#fff;border-radius:12px;' +
            'padding:10px 12px 10px 14px;box-shadow:0 12px 28px rgba(15,23,42,.35);' +
            'font-family:Nunito,"Segoe UI",system-ui,sans-serif;font-size:13px;max-width:calc(100vw - 24px);white-space:nowrap;';
        caja.innerHTML =
            '<span style="display:flex;align-items:center;gap:8px;">' +
                '<i class="material-icons" style="font-size:19px;color:#60a5fa;">system_update_alt</i>' +
                // En el teléfono, corto: el largo empujaba el botón fuera ("Actuali…").
                (typeof texto === 'string' ? texto
                    : window.matchMedia('(max-width: 768px)').matches ? 'Hay cambios nuevos' : 'Hay cambios nuevos en el sistema') +
            '</span>' +
            '<button type="button" id="avisoVersionRecargar" style="font:inherit;font-weight:700;cursor:pointer;' +
                'background:#0067b1;color:#fff;border:none;border-radius:8px;padding:6px 12px;">Actualizar</button>';
        document.body.appendChild(caja);
        document.getElementById('avisoVersionRecargar').onclick = actualizar;
    }

    // "Actualizar": el aviso "Actualizando aplicación…" sale en el acto (pwa-update-overlay.js) y
    // se recarga cuando el SW nuevo ya bajó los cambios (sw.js hace skipWaiting: se activa solo).
    // Sin SW nuevo (o con un tope, por si el internet no deja terminar) se recarga igual.
    function actualizar() {
        var hecho = false;
        var recargar = function () { if (!hecho) { hecho = true; window.location.reload(); } };
        if (window.pwaMostrarActualizando) window.pwaMostrarActualizando();
        if (!('serviceWorker' in navigator)) return recargar();
        setTimeout(recargar, 15000);
        // Lo imprescindible de la versión nueva ya llegó (sw.js · install): se recarga sin
        // esperar a que el SW termine de guardar las páginas sin red, que siguen por detrás.
        navigator.serviceWorker.addEventListener('message', function (e) {
            if (e.data && e.data.tipo === 'actualizacion-lista') recargar();
        });
        navigator.serviceWorker.getRegistration()
            .then(function (reg) { return reg ? reg.update().then(function () { return reg; }) : null; })
            .then(function (reg) {
                var sw = reg && (reg.installing || reg.waiting);
                var listo = function () { return !sw || sw.state === 'activated' || sw.state === 'redundant'; };
                // Mirar antes de esperar: si ya se activó, el statechange no vuelve a llegar.
                if (listo()) return recargar();
                sw.addEventListener('statechange', function () { if (listo()) recargar(); });
            })
            .catch(recargar);
    }

    // trasNavegar: recién se cambió de módulo. Si hubo despliegue se recarga ya (el usuario
    // acaba de llegar, no hay nada a medio escribir), igual que loadPage con las pantallas
    // que pide al servidor; así también las guardadas (Equipos, Almacén…) toman lo nuevo.
    // alVolver: la app vuelve a verse (en el teléfono, sale del segundo plano). Abrirla ES usarla,
    // aunque todavía no se haya tocado nada: sin esto la pregunta se saltaba justo al volver.
    function revisar(trasNavegar, alVolver) {
        // Ya avisado (el aviso sigue en pantalla) y se cambió de módulo: se recarga aquí, sin
        // preguntar otra vez. loadPage solo recarga por una versión nueva, no por un cambio de
        // permisos: sin esto seguía con los botones y permisos viejos hasta pulsar Actualizar.
        if (trasNavegar === true && avisando && !(window.__hdCargaMasiva && window.__hdCargaMasiva.corriendo)) {
            window.location.reload();
            return;
        }
        if (pidiendo || avisando || document.hidden || navigator.onLine === false || !(alVolver || window.usuarioActivo())) return;
        pidiendo = true;
        // Con tope: con la red del teléfono colgada, `pidiendo` quedaba en true y esta pestaña no
        // volvía a preguntar nunca (no se enteraba de ningún despliegue).
        var corta = typeof AbortController === 'function' ? new AbortController() : null;
        var tope = corta ? setTimeout(function () { corta.abort(); }, 10000) : null;
        fetch('/version-vistas', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', signal: corta ? corta.signal : undefined })
            .then(function (r) { return r.ok ? r.json() : null; })
            .catch(function () { return null; })      // sin red, sesión vencida o tope: se reintenta luego
            .then(function (j) {
                clearTimeout(tope);
                pidiendo = false;
                if (!j) return;
                var otraVersion = !!(j.v && j.v !== versionInicial);
                var otroAcceso = !!(j.a && accesoInicial && j.a !== accesoInicial);
                if (!otraVersion && !otroAcceso) return;
                // Con esto loadPage tampoco abre las pantallas guardadas (llevan la huella vieja).
                window.__versionNueva = true;
                if (trasNavegar === true && !(window.__hdCargaMasiva && window.__hdCargaMasiva.corriendo)) window.location.reload();
                else mostrarAviso(otraVersion ? undefined : 'Se actualizaron tus permisos');
            });
    }

    window.mostrarAvisoVersion = mostrarAviso;   // también lo usa ponerAlDia
    // Un 403 (fetch_interceptor) puede ser un permiso que le quitaron: se mira ya, sin esperar el minuto.
    window.revisarAcceso = function () { revisar(); };
    setInterval(revisar, CADA_MS);
    window.addEventListener('spa:contentLoaded', function () { revisar(true); });
    // Al volver a la pestaña (el caso típico: se edita, se vuelve y se mira) no hay que esperar.
    document.addEventListener('visibilitychange', function () { if (!document.hidden) revisar(false, true); });
})();

// Fotos protegidas en Equipos, Catálogo y el menú: sin "Guardar / Copiar / Abrir imagen" (clic derecho o
// mantener pulsado en el teléfono) y sin arrastrarlas. Dos oyentes por pestaña, sin trabajo por foto: la
// clase fotos-protegidas de <html> dice si el módulo abierto las protege (y el CSS quita el menú del iPhone).
// El servidor además niega abrir el enlace de la foto directo (GoogleDriveController::esFotoProtegida).
(function () {
    if (window._fotosProtegidas) return;
    window._fotosProtegidas = true;
    const MODULOS = ['/admin/equipos', '/admin/catalogo', '/menu'];
    const raiz = document.documentElement;
    const marcar = () => {
        const ruta = location.pathname;
        raiz.classList.toggle('fotos-protegidas', MODULOS.some((m) => ruta === m || ruta.startsWith(m + '/')));
    };
    const bloquear = (e) => {
        if (e.target instanceof HTMLImageElement && raiz.classList.contains('fotos-protegidas')) e.preventDefault();
    };
    marcar();
    window.addEventListener('spa:contentLoaded', marcar);
    window.addEventListener('popstate', marcar);
    document.addEventListener('contextmenu', bloquear, true);
    document.addEventListener('dragstart', bloquear, true);
})();
