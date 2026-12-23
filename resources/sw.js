/**
 * Vidalsa PWA Service Worker
 * Estrategia: el login (/) sale AL INSTANTE de la caché y se refresca por detrás; network-first
 * para el resto del HTML (la app es dinámica), cache-first para assets estáticos (/img, /css,
 * /js, /fonts, /images) que ya vienen con cache-busting via ?v=filemtime.
 *
 * SIN INTERNET: las navegaciones (incluidas /admin/ y /dashboard/) son network-first y se
 * CACHEAN; sin red se sirve el cascarón guardado para que el módulo cargue igual. Online no
 * cambia: siempre se intenta la red primero, el cache solo se usa cuando NO hay internet. Los
 * datos los pone el JS desde la copia local de IndexedDB (ver /js/offline/copia-local.js). Las
 * rutas de API/acciones, la copia (/sync/) y el sondeo de conexión (/up) NUNCA se cachean
 * para no servir datos viejos.
 *
 * CACHE_VERSION lo pone la ruta Laravel que sirve este archivo (routes/web.php): commit de
 * git + filemtime de sw.js. Cada despliegue cambia de caché solo, incluidos los assets
 * PRECACHEADOS (cache-first); no hace falta tocar este archivo para que lleguen.
 */
const CACHE_VERSION = '__CACHE_VERSION__';
const STATIC_CACHE  = 'vidalsa-static-' + CACHE_VERSION;
const RUNTIME_CACHE = 'vidalsa-runtime-' + CACHE_VERSION;

// Todo lo que la pantalla de LOGIN necesita para pintarse ENTERA sin red: al tocar el
// ícono de la PWA instalada, '/' sale del caché (más abajo) y sus assets de aquí, así que
// no queda esperando a nadie, con internet o sin él.
//
// NO se precachean las fotos de /foto-login/ a propósito: el CSS esconde esa zona por
// debajo de 769px, o sea que el login de un TELÉFONO —el caso que importa para arrancar rápido—
// no las pide. Precacharlas serían más de 2 MB por dispositivo y por versión de caché a cambio
// de nada; en escritorio se guarda cada una al verla (fetch, más abajo) para el login sin red.
const PRECACHE_URLS = [
    '/img/app-iconos/icon-192.png',
    '/img/app-iconos/icon-512.png',
    '/favicon.png',
    '/css/fonts.css',
    '/css/maquinaria/inicio_sesion.css',
    '/js/pwa-update-overlay.js',
    '/images/maquinaria/logo.webp',
    '/js/offline/llave-local.js',
    '/js/offline/offline-auth.js',
    // dom_helpers.js lo carga el login porque webauthn.js usa window.apiFetch/getCsrf de
    // ahí: faltaba, así que el primer arranque tras cada versión de caché se quedaba
    // esperándolo por red antes de poder usar el formulario. Pesa 7 KB.
    '/js/maquinaria/dom_helpers.js',
    '/js/webauthn.js',
    // TODAS las fuentes de fonts.css: el navegador baja cada peso la primera vez que lo
    // usa, así que sin internet faltaba el que no se hubiera visto todavía (Inter 600 en
    // los módulos; Material Icons dejaría el NOMBRE del ícono escrito en su lugar).
    '/fonts/Nunito-Regular.woff2',
    '/fonts/Nunito-Bold.woff2',
    '/fonts/Nunito-SemiBold.woff2',
    '/fonts/Inter-Regular.woff2',
    '/fonts/Inter-SemiBold.woff2',
    '/fonts/Inter-Bold.woff2',
    '/fonts/Inter-ExtraBold.woff2',
    '/fonts/Lexend-Regular.woff2',
    '/fonts/Lexend-Bold.woff2',
    '/fonts/Lexend-ExtraBold.woff2',
    '/fonts/Lexend-Black.woff2',
    '/fonts/MaterialIcons-Regular.woff2'
];

const PAGINAS_SIN_RED = [
    '/menu',
    '/admin/equipos',
    '/admin/equipos/create',
    '/admin/movilizaciones',
    '/admin/almacen',
    '/admin/almacen/movimientos',
    '/admin/almacen/notas',
    '/admin/fallas',
];

self.addEventListener('install', (event) => {
    self.skipWaiting();
    // Lo imprescindible (los archivos del login y el login mismo) avisa a las pestañas en
    // cuanto llega: el aviso «Actualizando aplicación…» (pwa-update-overlay.js) se quita ahí y
    // no espera a las páginas sin red, que son pesadas (Equipos, Almacén…) y lo dejaban hasta
    // el tope de 15 s. La instalación sigue esperándolas igual: el modo sin red no cambia.
    // Las páginas empiezan DESPUÉS: bajando a la vez le quitaban la conexión a lo imprescindible.
    const imprescindible = Promise.all([
        caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE_URLS)).catch(() => {}),
        // '/' (el login) aparte de PRECACHE_URLS/addAll: cada versión guarda SU login
        // (bajarLogin). Sin esto el primer reinicio de la PWA tras instalarla no tenía
        // nada bajo "/" y esperaba la red antes de pintar el login.
        bajarLogin(),
    ]).then(avisarActualizacionLista);
    event.waitUntil(imprescindible.then(() =>
        // Y el MENU y los módulos que trabajan con la copia local, si hay sesion (sin
        // sesion redirigen al login; sin permiso, 403: no se guardan). El menu es a donde
        // lleva el inicio de sesion sin servidor: si faltaba —recien actualizada la app y
        // sin haberlo abierto con red— entrar sin internet devolvia al login una y otra vez. Los
        // módulos, para que abran sin internet aunque en este equipo nunca se hayan
        // abierto con red.
        guardarPaginasSinRed(false)));
});

// El login de INVITADO, haya o no una sesión abierta: sin cookies (credentials:'omit') el
// servidor no redirige al menú. Con la cookie, quien tenía la sesión abierta nunca renovaba
// '/' (la redirección no se guarda), el activate pasaba la copia de la versión anterior y al
// abrir o cerrar sesión salía el diseño viejo. El @csrf de esta copia no es de nadie: el login
// pide el suyo a /refresh-csrf antes de enviar. Devuelve el HTML bajado (null si no se pudo)
// para que el fetch de '/' sepa si cambió respecto a lo que acaba de enseñar.
function bajarLogin() {
    return fetch('/', { credentials: 'omit', cache: 'no-store' }).then((response) => {
        if (!response || response.status !== 200 || response.redirected) return null;
        return response.clone().text().then((html) =>
            caches.open(RUNTIME_CACHE).then((cache) => cache.put('/', response)).then(() => html));
    }).catch(() => null);
}

// Dos logins son el mismo si solo cambian los tokens CSRF (lo único distinto en cada petición).
function huellaLogin(html) {
    return html.replace(/(name="csrf-token" content="|name="_token" value=")[^"]*/g, '$1');
}

// Ya está lo que hace falta para abrir la versión nueva (ver install).
function avisarActualizacionLista() {
    return self.clients.matchAll({ type: 'window', includeUncontrolled: true })
        .then((ventanas) => ventanas.forEach((v) => v.postMessage({ tipo: 'actualizacion-lista' })))
        .catch(() => {});
}

// Hubo un despliegue: el login que se enseñó desde la caché ya no es el del servidor.
// Las pestañas en el login deciden si recargan (pwa-update-overlay.js: solo sin nada escrito).
function avisarLoginNuevo() {
    return self.clients.matchAll({ type: 'window' }).then((ventanas) => ventanas.forEach((v) => {
        if (new URL(v.url).pathname === '/') v.postMessage({ tipo: 'login-nuevo' });
    }));
}

// ── De quién son las páginas guardadas ─────────────────────────────────────────────
// El HTML de los módulos trae datos del usuario que los abrió (la copia de IndexedDB va
// cifrada por usuario; estas páginas no). En una PC compartida, el siguiente que entrara
// veía lo que el anterior. Por eso cada página con sesión dice quién es (PAGINAS_SIN_RED con
// `usuario`): si no es el dueño de lo guardado, se tira todo antes de guardar lo suyo.
// Salir del sistema NO las tira: el acceso sin internet (offline-auth.js) sigue siendo de
// quien salió, y sin estas páginas al día siguiente no podría entrar sin red. Sin dueño
// anotado (lo guardado antes de existir esta marca) se adopta, sin tirar nada.
// Se quedan el login ('/'), que no tiene datos de nadie, y los CSS/JS.
// La lee también el inicio de sesión sin internet (offline-auth.js · duenoDeLoGuardado): si
// cambia esta ruta, cambiarla allí.
const DUENO = '/__dueno-paginas';

function esPagina(req) {
    const ruta = new URL(req.url).pathname;
    return ruta !== '/' && ruta !== DUENO && !/^\/(js|css|fonts|images|img|icons|foto-login)\//.test(ruta);
}

function olvidarPaginas() {
    return caches.keys().then((keys) => Promise.all(keys.filter((k) => k.startsWith('vidalsa-runtime-')).map((k) =>
        caches.open(k).then((cache) => cache.keys().then((reqs) => Promise.all(
            reqs.filter(esPagina).map((req) => cache.delete(req))
        )).then(() => cache.delete(DUENO)))
    )));
}

function asegurarDueno(usuario) {
    if (!usuario) return Promise.resolve();
    return caches.open(RUNTIME_CACHE).then((cache) => cache.match(DUENO)
        .then((r) => (r ? r.text() : null))
        .then((dueno) => (dueno === String(usuario) ? null
            : (dueno === null ? Promise.resolve() : olvidarPaginas())
                .then(() => cache.put(DUENO, new Response(String(usuario)))))));
}

// Si el install corrió SIN sesión (la app se abrió en el login), ninguna página quedó guardada.
// El layout, ya con sesión, pide 'PAGINAS_SIN_RED' en cada carga (pwa-install.js) y aquí solo
// se bajan las que faltan en la caché de esta versión. Con cada página, sus CSS/JS propios
// (los ?v= de su HTML): sin ellos un módulo nunca abierto con red salía sin estilos.
// Sin `usuario` (el install de una versión nueva) van todas a la vez, como siempre: el
// install no tiene un clic esperando y así la versión nueva activa antes.
// Con `usuario` (el mensaje del layout, recién iniciada la sesión) van DE UNA EN UNA: eran 8
// pantallas completas (y sus CSS/JS) en paralelo con la copia local, y el primer módulo que
// se abría esperaba en la cola del servidor detrás de ellas (medido: 6-7 s al cambiar de
// usuario; luego, 70-150 ms). Antes de cada una y antes de guardarla se mira que el dueño
// siga siendo ese usuario: si entró otro mientras tanto, lo bajado con la sesión anterior
// no se guarda a nombre del nuevo.
const esDueno = (cache, usuario) => cache.match(DUENO).then((r) => (r ? r.text() : null)).then((d) => d === String(usuario));

function guardarPagina(cache, ruta, soloFaltantes, usuario) {
    return (soloFaltantes ? cache.match(ruta) : Promise.resolve(null)).then((ya) => ya || fetch(ruta, { credentials: 'same-origin' }).then((response) => {
        if (!response || response.status !== 200 || response.redirected) return;
        return response.clone().text().then((html) => (usuario ? esDueno(cache, usuario) : Promise.resolve(true))
            .then((sigue) => sigue && cache.put(ruta, response).then(() => guardarArchivosDe(cache, html))));
    })).catch(() => {});
}

function guardarPaginasSinRed(soloFaltantes, usuario) {
    return caches.open(RUNTIME_CACHE).then(async (cache) => {
        if (!usuario) {
            await Promise.all(PAGINAS_SIN_RED.map((ruta) => guardarPagina(cache, ruta, soloFaltantes)));
            return;
        }
        for (const ruta of PAGINAS_SIN_RED) {
            if (!(await esDueno(cache, usuario))) return;
            await guardarPagina(cache, ruta, soloFaltantes, usuario);
        }
    });
}

// Una sola tanda por usuario aunque haya varias pestañas; si entra otro, la suya empieza aparte
// (la anterior se corta sola al ver que ya no es el dueño).
let guardandoPaginas = null;
function guardarPaginasDe(usuario) {
    if (!guardandoPaginas || guardandoPaginas.usuario !== usuario) {
        const tanda = { usuario, promesa: null };
        tanda.promesa = guardarPaginasSinRed(true, usuario)
            .finally(() => { if (guardandoPaginas === tanda) guardandoPaginas = null; });
        guardandoPaginas = tanda;
    }
    return guardandoPaginas.promesa;
}

// Tambien los que la pagina pide despues por JS ('/js/...?v=' entre comillas simples: los
// del ModuleManager del layout, como el selector de tipo y equipo vinculado del auxiliar).
function guardarArchivosDe(cache, html) {
    const urls = new Set();
    for (const m of html.matchAll(/(?:href|src)="([^"]+\?v=[^"]+)"|'(\/(?:css|js)\/[^']+\?v=[^']+)'/g)) {
        try {
            const u = new URL((m[1] || m[2]).replace(/&amp;/g, '&'), self.location.origin);
            if (u.origin === self.location.origin && /^\/(css|js)\//.test(u.pathname)) urls.add(u.toString());
        } catch (e) { /* URL rara: se salta */ }
    }
    return Promise.all([...urls].map((u) => cache.match(u).then((ya) => ya || fetch(u).then((r) => {
        if (r && r.ok) return cache.put(u, r);
    })).catch(() => {})));
}

// ¿Se puede pasar esta entrada de la caché vieja a la nueva? Las PAGINAS (HTML, incluidas
// las respuestas cortas de la SPA y el panel de alertas) y los archivos con ?v= en la URL:
// esos nunca pueden servir una version equivocada (la pagina se pide primero a la red, y el
// ?v= cambia con el archivo). NO los assets sin version (los del PRECACHE): para refrescar
// esos existe justamente el cambio de CACHE_VERSION.
/**
 * ¿Es el HTML del LOGIN guardado con la clave de OTRA pagina?
 *
 * Lo dejaba el SW anterior al arreglo de `redirected`: si la sesion se caia a mitad de
 * navegacion, el servidor mandaba al login y ese HTML se guardaba como si fuera el modulo
 * pedido. Ya no se guardan nuevos, pero los que YA estaban se copiaban de version en
 * version en cada despliegue (sePuedeConservar deja pasar cualquier text/html), asi que el
 * problema sobrevivia para siempre: abrir ese modulo sin red —o con el servidor lento—
 * enseñaba el login, y el login, al ver que si hay sesion, mandaba al menu.
 *
 * El login legitimo vive en '/' y ese SI se conserva.
 */
function esLoginEnClaveAjena(req, res) {
    const u = new URL(req.url);
    if (u.pathname === '/' || !(res.headers.get('Content-Type') || '').includes('text/html')) {
        return Promise.resolve(false);
    }
    return res.clone().text()
        .then((html) => html.includes('id="loginForm"'))
        .catch(() => false);   // si no se puede leer, no se tira nada
}

function sePuedeConservar(req, res) {
    const u = new URL(req.url);
    if (u.pathname === DUENO) return true;   // sin él, cada despliegue tiraría las páginas
    // Una respuesta CORTA de la SPA guardada con la clave normal (lo hacia el SW anterior a
    // las claves ?__spa=1): pasarla abriria la app sin menu ni scripts. Fuera.
    if (req.headers.get('X-SPA-Navigate') === '1') return false;
    if (u.search.includes('v=') && u.pathname.match(/^\/(js|css|fonts|images|img|icons)\//)) return true;
    // Las fotos del login (sin ?v=: una por nombre): sin esto, cada despliegue las tiraba y el
    // login sin red se quedaba sin foto hasta volver a verlas con red.
    if (u.pathname.startsWith('/foto-login/')) return true;
    return (res.headers.get('Content-Type') || '').includes('text/html') || u.pathname === '/dashboard/alerts-html';
}

self.addEventListener('activate', (event) => {
    // CACHE_VERSION cambia en CADA despliegue (commit + filemtime). Antes eso borraba TODO
    // lo guardado: el menu y los modulos desaparecian de la caché cada vez que se subia una
    // version, y quien se quedaba sin red justo despues no podia entrar ni abrir modulos
    // (volvia al login). Ahora lo que no puede quedar desfasado (sePuedeConservar) se pasa
    // a la caché nueva antes de borrar la vieja; con red, cada pagina se refresca sola la
    // proxima vez que se abra (network-first).
    event.waitUntil(
        caches.keys().then((keys) => {
            const viejas = keys.filter((key) => key !== STATIC_CACHE && key !== RUNTIME_CACHE && key.startsWith('vidalsa-'));
            return caches.open(RUNTIME_CACHE).then((nueva) => Promise.all(
                viejas.filter((k) => k.startsWith('vidalsa-runtime-')).map((k) => caches.open(k).then((vieja) =>
                    vieja.keys().then((reqs) => Promise.all(reqs.map((req) =>
                        vieja.match(req).then((res) => {
                            if (!res || !sePuedeConservar(req, res)) return;
                            return esLoginEnClaveAjena(req, res).then((envenenada) => {
                                if (envenenada) return;   // se queda en la cache vieja, que se borra
                                // No pisar lo que el install ya bajo fresco (el login, el menu).
                                return nueva.match(req).then((ya) => ya ? null : nueva.put(req, res));
                            });
                        }).catch(() => {})
                    )))
                ).catch(() => {}))
            )).then(() => Promise.all(viejas.map((key) => caches.delete(key))));
        }).then(() => self.clients.claim())
    );
});

// La red, pero con un tope. Con el wifi conectado y el servidor inalcanzable (router sin
// salida, portal cautivo, servidor caido) la peticion no falla: se queda colgada minutos, y
// la pantalla en blanco esperando. Pasado el tope se usa lo guardado; la peticion sigue en
// segundo plano y, si llega, actualiza la caché para la proxima vez.
//
// Y una vez que el servidor no contesto, se RECUERDA un rato (sinServidorHasta): cada pagina,
// cada JS y cada CSS esperaba su propio tope y abrir un modulo costaba 20 s. Mientras dure,
// se va directo a lo guardado; la red se sigue intentando por detras y, en cuanto responde
// algo, se olvida.
const TOPE_RED_MS = 6000;
const RECORDAR_SIN_SERVIDOR_MS = 30000;
let sinServidorHasta = 0;
function redConTope(peticion) {
    // Solo un fallo DE VERDAD (no hay red, el servidor no acepta) enciende el "sin
    // servidor". Antes lo encendia tambien el tope, y eso confundia un servidor LENTO con
    // uno caido: bastaba UNA pagina que tardara mas de TOPE_RED_MS para que, durante los
    // RECORDAR_SIN_SERVIDOR_MS siguientes, el tope pasara a 0 y CADA modulo se sirviera de
    // la cache sin siquiera intentar la red. Con el servidor cargado (o una consulta
    // pesada) eso se disparaba solo, y lo guardado podia ser el login: de ahi el "abro un
    // modulo y me manda al login, y luego al menu".
    //
    // Que una respuesta tarde no dice que el servidor no este; que el fetch se rompa, si.
    // (La otra forma de encenderlo es el aviso SIN_SERVIDOR del login, mas abajo: ahi ya se
    // comprobo que no hay servidor.)
    peticion.then(
        () => { sinServidorHasta = 0; },
        () => { sinServidorHasta = Date.now() + RECORDAR_SIN_SERVIDOR_MS; }
    );
    return new Promise((resolve, reject) => {
        const tope = Date.now() < sinServidorHasta ? 0 : TOPE_RED_MS;
        const t = setTimeout(() => reject(new Error('tope')), tope);
        peticion.then((r) => { clearTimeout(t); resolve(r); }, (e) => { clearTimeout(t); reject(e); });
    });
}

// La red para la SPA: se espera lo que tarde (el tope lo pone navegacion.js). Solo si un fetch
// acaba de FALLAR de verdad (sinServidorHasta: lo encienden redConTope y el aviso
// SIN_SERVIDOR del login) se va directo a lo guardado, sin esperar a que falle otra vez.
function redSinTopeSpa(peticion) {
    peticion.then(() => { sinServidorHasta = 0; }, () => { sinServidorHasta = Date.now() + RECORDAR_SIN_SERVIDOR_MS; });
    return Date.now() < sinServidorHasta ? Promise.reject(new Error('sin servidor')) : peticion;
}

// Una pagina servida DESDE LA CACHÉ (sin red) lleva esta marca. navegacion.js la mira para
// no comparar versiones: una copia guardada es de la version de cuando se guardo, y tomar
// esa diferencia por "hubo un despliegue" forzaba una recarga que, sin servidor, acababa en
// el menu en vez de en el modulo pedido.
function marcarDesdeCache(res) {
    if (!res) return res;
    const h = new Headers(res.headers);
    h.set('X-Vidalsa-Desde-Cache', '1');
    return res.blob().then((b) => new Response(b, { status: res.status, statusText: res.statusText, headers: h }));
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Fotos del login: red primero (el servidor las da con no-cache: una foto reemplazada con
    // el mismo nombre sale nueva al instante) y, sin red, la última copia de ESA foto, guardada
    // sin el ?v= para no juntar versiones. Solo para un <img>: abrir el enlace directo
    // (destination 'document') no lo atiende el SW y la ruta lo rechaza.
    // Con tope (redConTope): con el wifi sin salida el fetch no falla, se cuelga. Un error del
    // servidor (503 al desplegar, 500) también da la copia, si la hay.
    if (url.pathname.startsWith('/foto-login/')) {
        if (request.destination !== 'image') return;
        const guardada = () => caches.match(url.pathname, { ignoreVary: true });
        event.respondWith(
            redConTope(fetch(request)).then((response) => {
                if (response.status === 200) {
                    const copy = response.clone();
                    caches.open(RUNTIME_CACHE).then((cache) => cache.put(url.pathname, copy)).catch(() => {});
                }
                return response.ok ? response : guardada().then((m) => m || response);
            }).catch(() => guardada().then((m) => m || Response.error()))
        );
        return;
    }

    // Nunca cachear API/acciones, la sincronización de la copia local (/sync/: una respuesta
    // vieja pisaría datos más nuevos), el sondeo de conexión (/up), ni el manifest (el manifest
    // debe leerse fresco siempre: si cachea uno viejo, el navegador no detecta cambios
    // en display_override / tab_strip y nunca activa el modo pestañas aunque reinstales
    // el PWA). OJO: /admin/ y /dashboard/ YA NO se excluyen — sus navegaciones se
    // cachean (network-first) para que los módulos carguen offline; los datos viejos
    // del HTML cacheado los reemplaza el JS leyendo la copia local.
    if (
        url.pathname.startsWith('/webauthn/') ||
        url.pathname.startsWith('/api/') ||
        url.pathname === '/up' ||
        url.pathname.startsWith('/sync/') ||
        url.pathname.startsWith('/storage/') ||
        url.pathname.includes('/export') ||
        url.pathname.includes('/acta-traslado') ||
        url.pathname === '/login' ||
        url.pathname === '/logout' ||
        url.pathname === '/refresh-csrf' ||
        url.pathname === '/manifest.json'
    ) {
        return;
    }

    // Panel de Alertas del menú: el menú lo pide en segundo plano (menu.js ·
    // refreshDashboardAlerts). Red primero y, sin conexión, la última lista que llegó —como
    // antes, cuando venía dentro del HTML cacheado de /menu—. Una sola entrada, sin el ?t=
    // con que se pide.
    if (url.pathname === '/dashboard/alerts-html') {
        event.respondWith(
            fetch(request).then((response) => {
                if (response && response.ok) {
                    const copy = response.clone();
                    caches.open(RUNTIME_CACHE).then((cache) => cache.put('/dashboard/alerts-html', copy)).catch(() => {});
                }
                return response;
            }).catch(() => caches.match('/dashboard/alerts-html').then((cached) => cached || Response.error()))
        );
        return;
    }

    const isStaticAsset =
        url.pathname.startsWith('/img/app-iconos/') ||
        url.pathname.startsWith('/css/') ||
        url.pathname.startsWith('/js/') ||
        url.pathname.startsWith('/fonts/') ||
        url.pathname.startsWith('/images/') ||
        url.pathname.startsWith('/img/') ||
        url.pathname === '/favicon.png' ||
        url.pathname === '/favicon.ico';

    if (isStaticAsset) {
        // Match EXACTO primero (respeta el "?v=filemtime" — cache-busting real: un
        // JS/CSS editado cambia de URL y NUNCA sirve la copia vieja desde acá). Si
        // no hay copia exacta (primer arranque, u OFFLINE) se cae a ignoreSearch
        // como fallback — sirve CUALQUIER versión cacheada (ej. la precacheada sin
        // "?v=" en el install) en vez de nada, mientras la red trae la correcta.
        // OJO: ignoreSearch como estrategia PRINCIPAL (no fallback) fue un bug real
        // acá — servía JS/CSS viejo indefinidamente hasta que sw.js mismo cambiara,
        // aunque el archivo en el servidor ya estuviera corregido.
        //
        // Poda de versiones viejas: CACHE_VERSION (el nombre del bucket completo)
        // solo cambia si se edita sw.js — NO cuando cambia equipos_index.js o
        // cualquier otro asset. Sin poda, RUNTIME_CACHE va ACUMULANDO una entrada
        // por cada "?v=" que ese archivo tuvo alguna vez (meses de historial), y el
        // fallback ignoreSearch de arriba puede resucitar CUALQUIERA de esas viejas
        // — se vio en producción: un modal eliminado hace semanas volvía a aparecer
        // tras un simple fallo de red transitorio. Al guardar la respuesta fresca,
        // borramos las demás entradas del MISMO pathname: ignoreSearch ya solo
        // puede encontrar la última versión que sí llegó a cachearse.
        event.respondWith(
            caches.match(request).then((exact) => {
                const networkFetch = fetch(request).then((response) => {
                    if (response && response.status === 200) {
                        const copy = response.clone();
                        caches.open(RUNTIME_CACHE).then((cache) => {
                            cache.put(request, copy);
                            return cache.keys().then((keys) => Promise.all(
                                keys
                                    .filter((k) => k.url !== request.url && new URL(k.url).pathname === url.pathname)
                                    .map((k) => cache.delete(k))
                            ));
                        }).catch(() => {});
                    }
                    return response;
                });
                if (exact) {
                    networkFetch.catch(() => {}); // revalida en el fondo; el catch es solo para no dejar la promesa colgada
                    return exact;
                }
                // Sin copia exacta: la red, con tope (con el servidor colgado, un JS o un CSS
                // esperando dejaba la pagina —el login incluido— sin terminar de cargar).
                return redConTope(networkFetch).catch(() => caches.match(request, { ignoreSearch: true })
                    .then((c) => c || networkFetch));
            })
        );
        return;
    }

    // Login (/): AL INSTANTE desde la caché, con red o sin ella, y se refresca por detrás
    // (bajarLogin: siempre el login de esta versión). Si lo bajado es distinto de lo enseñado
    // (hubo un despliegue), avisarLoginNuevo: la pestaña lo recarga sin que nadie pulse F5.
    // Con la sesión abierta el login pinta solo el logo y pasa al menú en cuanto el servidor
    // lo confirma (esperarSesion en auth/inicio_sesion). Sin copia guardada todavía, la red
    // (con tope).
    // !response.redirected: si el usuario está logueado, el servidor redirige a /menu;
    // NO debemos cachear esa respuesta bajo la clave "/" o sobreescribiríamos el login.
    if (url.pathname === '/' && (request.mode === 'navigate' || (request.headers.get('accept') || '').includes('text/html'))) {
        // Clave de caché SIEMPRE '/' (sin query). El login recibe la raíz con parámetros
        // —hoy '?aviso=' cuando la sesión se cayó o la clave cambió, mañana
        // cualquier '?utm='— y con la request completa como clave no había coincidencia:
        // sin red, caches.match fallaba, el fetch también, y el usuario acababa en la
        // página de error del navegador en vez de en el login cacheado. El HTML es el
        // mismo en los dos casos (el aviso lo pinta el JS leyendo la URL), así que una
        // sola entrada '/' sirve para todas las variantes y no duplica copias.
        event.respondWith(
            caches.match('/').then((cached) => {
                if (cached) {
                    const mostrado = cached.clone().text();
                    event.waitUntil(bajarLogin().then((nuevo) => nuevo && mostrado.then((antes) => {
                        if (huellaLogin(antes) !== huellaLogin(nuevo)) return avisarLoginNuevo();
                    })).catch(() => {}));
                    return cached;
                }
                const networkFetch = fetch(request).then((response) => {
                    if (response && response.status === 200 && !response.redirected) {
                        const copy = response.clone();
                        caches.open(RUNTIME_CACHE).then((cache) => cache.put('/', copy)).catch(() => {});
                    }
                    return response;
                });
                return redConTope(networkFetch).catch(() => networkFetch);
            })
        );
        return;
    }

    // HTML / rutas no-admin: network-first con fallback a cache si está offline.
    //
    // La navegacion SPA (X-SPA-Navigate) recibe una respuesta CORTA: solo el contenido del
    // modulo, sin menu ni scripts (layouts/estructura_base). Se guarda con su PROPIA clave
    // (?__spa=1): si pisara la pagina completa de la misma URL, abrir la app sin conexion en
    // ese modulo (F5, o reabrir la PWA) mostraria el contenido suelto, sin menu ni JS. Al
    // reves si vale: una pagina completa sirve a la SPA, que solo toma su <main>.
    const esSpa = request.headers.get('X-SPA-Navigate') === '1';
    if (request.mode === 'navigate' || esSpa || (request.headers.get('accept') || '').includes('text/html')) {
        const claveSpa = () => { const u = new URL(request.url); u.searchParams.set('__spa', '1'); return u.toString(); };
        const red = fetch(request).then((response) => {
            // Sin redirect: si la sesion se cayo, el servidor manda al login y ESE HTML
            // quedaba guardado como si fuera el modulo pedido (sin red, abrir ese modulo
            // enseñaba el login). El login tiene su propia entrada ('/', mas arriba).
            if (response && response.status === 200 && !response.redirected) {
                const copy = response.clone();
                caches.open(RUNTIME_CACHE).then((cache) => cache.put(esSpa ? claveSpa() : request, copy)).catch(() => {});
            }
            return response;
        });
        red.catch(() => {}); // si gana el tope, que esta no quede como promesa rechazada suelta
        event.respondWith(
            // En la SPA SIN tope: navegacion.js ya tiene el suyo (12 s) y sabe qué hacer. Con el
            // tope, un servidor VIVO pero LENTO (cargado, una consulta pesada) servía la copia
            // vieja sin avisar —datos que parecían actuales— o, sin copia, "sin conexión" estando
            // conectado. Aquí solo se usa lo guardado si la red FALLA (o acaba de fallar: ver
            // sinServidorHasta). El tope se queda para abrir la app (F5, icono), donde la
            // alternativa es la pantalla en blanco.
            (esSpa ? redSinTopeSpa(red) : redConTope(red)).catch(() => (esSpa ? caches.match(claveSpa()) : Promise.resolve(undefined)).then(
                // Sin red: 1) la respuesta corta de este modulo (solo la SPA); 2) la misma
                // pagina completa (en la SPA con ignoreVary: se guardo sin X-SPA-Navigate;
                // en una navegacion NO, para no servir nunca una respuesta corta).
                (corta) => corta || caches.match(request, esSpa ? { ignoreVary: true } : undefined)
            ).then((cached) => cached || mismaPaginaSinFiltros(request, esSpa))
            .then((cached) => cached && esLoginEnClaveAjena(request, cached).then((login) => login ? null : cached))
            .then((cached) => {
                // (Una copia que resulta ser el LOGIN guardado con la clave de este modulo no
                // cuenta: se trata como si no hubiera copia. La migracion ya no las pasa, pero
                // hasta el siguiente despliegue pueden seguir en la caché actual.)
                if (cached) return marcarDesdeCache(cached);
                // Un modulo que nunca se abrio con red en este equipo. En la SPA, error de
                // red: navegacion.js avisa y DEJA al usuario donde estaba (antes le pintaba
                // el menu con la direccion del modulo, y parecia que el modulo no abria).
                if (esSpa) return Response.error();
                // Abriendo la app (F5, icono de la PWA) en un modulo al que se llego por la SPA
                // (solo hay su copia corta): el menu guardado, que al arrancar ve que su
                // contenido no es el de la direccion y carga la copia corta del modulo
                // (data-ruta, ver navegacion.js). Sin menu, el login como ultimo recurso.
                return caches.match('/menu')
                    .then((m) => m && esLoginEnClaveAjena(new Request('/menu'), m).then((login) => login ? null : m))
                    .then((m) => m ? marcarDesdeCache(m) : caches.match('/'));
            }))
        );
    }
});

// Sin red, un módulo de la copia local abierto CON filtros en la dirección (?id_almacen=1,
// ?search=…, un enlace guardado o F5) no tiene copia exacta: se guardó sin ellos. Estos módulos
// leen sus filtros de la dirección en el navegador, así que sirve su misma página sin filtros.
// Solo como ÚLTIMO recurso y solo para PAGINAS_SIN_RED: con red siempre manda el servidor, y
// usar ignoreSearch como estrategia principal ya resucitó páginas viejas (ver más arriba).
function mismaPaginaSinFiltros(request, esSpa) {
    const u = new URL(request.url);
    if (!u.search || !PAGINAS_SIN_RED.includes(u.pathname)) return null;
    const base = u.origin + u.pathname;
    return (esSpa ? caches.match(base + '?__spa=1') : Promise.resolve(null))
        .then((corta) => corta || caches.match(base, esSpa ? { ignoreVary: true } : undefined));
}

self.addEventListener('message', (event) => {
    const tipo = event.data && event.data.type;
    if (tipo === 'PAGINAS_SIN_RED') {
        const usuario = event.data.usuario;
        event.waitUntil(asegurarDueno(usuario).then(() => (usuario ? guardarPaginasDe(usuario) : guardarPaginasSinRed(true))));
    }
    // El login ya comprobó que no hay servidor y entra con lo guardado: el menú sale de la
    // caché sin esperar TOPE_RED_MS (con el wifi sin salida eran 6 s en blanco). Si la red
    // contesta después, redConTope lo olvida solo.
    if (tipo === 'SIN_SERVIDOR') {
        sinServidorHasta = Date.now() + RECORDAR_SIN_SERVIDOR_MS;
        if (event.ports && event.ports[0]) event.ports[0].postMessage(true);
    }
});

// Notificación «Descarga lista» (aviso_descarga.js): al tocarla, trae la app al frente
// (o la abre si estaba cerrada). El archivo ya está en Descargas.
self.addEventListener('notificationclick', (event) => {
    if (!(event.notification.data && event.notification.data.tipo === 'descarga')) return;
    event.notification.close();
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((lista) => {
            const abierta = lista.find((c) => 'focus' in c);
            return abierta ? abierta.focus() : self.clients.openWindow('/menu');
        })
    );
});
