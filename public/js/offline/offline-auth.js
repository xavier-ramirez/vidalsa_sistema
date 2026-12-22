/**
 * Vidalsa — Login OFFLINE (desbloqueo local, Fase 1)
 * --------------------------------------------------
 * Permite ENTRAR sin internet a la versión cacheada, SIN guardar la clave en texto.
 *
 * Cómo: al iniciar sesión CON internet (cuando escribes tu clave), se calcula un
 * HASH irreversible (PBKDF2-SHA256 con sal) de correo+clave y se guarda local. Sin
 * internet, escribes tu correo+clave, se recalcula el hash y se compara. Si coincide,
 * entras a las páginas cacheadas. La clave real NUNCA se almacena; el hash solo no
 * sirve sin conocer la clave (hay que escribirla). Es un "desbloqueo", no da acceso
 * nuevo al servidor (offline no hay servidor): solo abre lo ya cacheado + IndexedDB.
 *
 * Seguridad: si roban el equipo, no hay clave en claro; para entrar hay que saberla.
 * Para olvidar el acceso offline de este equipo: window.OfflineAuth.olvidar().
 */
(function () {
    'use strict';

    const KEY     = 'vidalsa_offline_auth';
    // Clave HEREDADA: antes el verificador "pendiente" se guardaba en localStorage y se
    // confirmaba al llegar a una página autenticada. Eso dejaba basura y un agujero real:
    // un intento con la clave EQUIVOCADA dejaba su pendiente ahí, y el siguiente acceso
    // que llegara al menú por OTRA vía (huella, o el cambio de clave obligatorio) lo
    // promovía a verificador bueno — el acceso offline quedaba pidiendo una clave errónea,
    // o peor, la que tecleó otra persona en este equipo. Ahora el pendiente vive SOLO en
    // memoria y lo resuelve la propia pantalla de login, que ya sabe si el servidor aceptó
    // las credenciales. Esta constante queda únicamente para borrar los restos viejos.
    const PENDING_LEGACY = 'vidalsa_offline_auth_pending';
    // La página interna que mandó aquí por no poder abrir la llave sin red (llave-local.js):
    // entrar sin servidor vuelve a ella en vez de al menú. Solo rutas propias ('/x', no '//x').
    const VOLVER_A = 'vidalsa_volver_a';
    function tomarVolverA() {
        let v = null;
        try { v = sessionStorage.getItem(VOLVER_A); sessionStorage.removeItem(VOLVER_A); } catch (e) {}
        return v && /^\/(?![\/\\])/.test(v) ? v : null;
    }
    const ITER    = 120000; // iteraciones PBKDF2 (lento a propósito, dificulta fuerza bruta)

    function disponible() {
        return !!(window.crypto && window.crypto.subtle && window.localStorage);
    }
    function hex(buf) {
        return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }
    function unhex(s) {
        const a = new Uint8Array(s.length / 2);
        for (let i = 0; i < a.length; i++) a[i] = parseInt(s.substr(i * 2, 2), 16);
        return a;
    }
    async function derivar(identifier, password, salt) {
        const enc = new TextEncoder();
        const material = await crypto.subtle.importKey(
            'raw', enc.encode(String(identifier).trim().toLowerCase() + ':' + String(password)),
            { name: 'PBKDF2' }, false, ['deriveBits']
        );
        const bits = await crypto.subtle.deriveBits(
            { name: 'PBKDF2', salt: salt, iterations: ITER, hash: 'SHA-256' }, material, 256
        );
        return hex(bits);
    }

    // Verificador a medio hacer: vive SOLO aquí, en memoria, mientras dura el intento de
    // login de esta página. Nunca toca localStorage hasta que sincronizar() lo asciende.
    let _preparado = null; // Promise<{identifier,salt,hash}|null>

    // ¿El candado guardado se hizo con OTRA clave? `claveV` es la huella de la clave
    // actual que manda el servidor (Usuario::claveVersion). Un candado sin `claveV` es de
    // antes de esta comprobación y tampoco se puede dar por bueno.
    // Solo cuenta el candado del MISMO usuario: el de otro que usó este equipo no dice nada de
    // la clave de quien entra (antes, entrar B tiraba el candado y las huellas de A y las suyas).
    // Un candado de antes, sin `u`, se compara como siempre.
    function candadoDesfasado(claveV, idUsuario) {
        let v;
        try { v = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return false; }
        if (!v || v.claveV === claveV) return false;
        return v.u == null || idUsuario == null || String(v.u) === String(idUsuario);
    }

    // La versión de clave con que entró la última vez CADA usuario en este equipo. El candado es
    // uno solo (del último que entró): sin esto, si A cambiaba su clave y el candado era de B,
    // las huellas sin internet de A seguían abriendo (el servidor ya las había borrado).
    const VERSIONES = 'vidalsa_clave_v';
    function claveCambio(claveV, idUsuario) {
        if (!claveV || idUsuario == null) return false;
        let m = {};
        try { m = JSON.parse(localStorage.getItem(VERSIONES) || '{}') || {}; } catch (e) { m = {}; }
        const antes = m[String(idUsuario)];
        m[String(idUsuario)] = claveV;
        try { localStorage.setItem(VERSIONES, JSON.stringify(m)); } catch (e) {}
        return !!antes && antes !== claveV;
    }

    // Solo una página de ESTE sitio: el navegador quita tabs y saltos de línea de la dirección,
    // así que «/<tab>/otro.com» pasaba un filtro de texto y terminaba en //otro.com.
    function mismaWeb(volver) {
        if (!volver || volver.charAt(0) !== '/') return null;
        try {
            const u = new URL(volver, location.origin);
            return u.origin === location.origin ? u.pathname + u.search + u.hash : null;
        } catch (e) { return null; }
    }

    // `disponible()` NO se exporta: solo lo usa este módulo por dentro. Cada método
    // público ya se protege solo cuando falta WebCrypto o localStorage.
    window.OfflineAuth = {
        tieneOffline: function () {
            try { return !!JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return false; }
        },
        identidad: function () {
            try { return (JSON.parse(localStorage.getItem(KEY) || 'null') || {}).identifier || ''; } catch (e) { return ''; }
        },
        // Calcula el verificador al ENVIAR el login (en paralelo con la ida y vuelta a la
        // red, así el PBKDF2 no añade espera). Todavía no se guarda: solo queda listo.
        preparar: function (identifier, password) {
            // La llave de lo guardado en el equipo se prepara a la vez (llave-local.js).
            if (window.LlaveLocal) window.LlaveLocal.preparar(identifier, password);
            if (!disponible() || !identifier || !password) { _preparado = null; return null; }
            _preparado = (async function () {
                try {
                    const salt = crypto.getRandomValues(new Uint8Array(16));
                    const hash = await derivar(identifier, password, salt);
                    return { identifier: String(identifier).trim().toLowerCase(), salt: hex(salt), hash: hash };
                } catch (e) { return null; } // sin crypto seguro: no se habilita offline-login
            })();
            return _preparado;
        },
        // El servidor aceptó el acceso. UNA sola entrada para los dos caminos:
        //  · con contraseña → había un verificador preparándose: se guarda ya, sellado con
        //    la versión de la clave con la que se acaba de entrar.
        //  · con huella → no hay nada preparado (no se escribió ninguna clave), así que lo
        //    único que se puede hacer es comprobar que el candado guardado siga
        //    correspondiendo a la clave de hoy. Si no —típico: la cambió un admin desde
        //    otro equipo— se tira, y lo rehace el próximo inicio de sesión con contraseña,
        //    que es el que sí demuestra saberla.
        // En los dos, si la clave cambió desde el último candado se tira también la huella sin
        // internet (cambiar la clave borra las huellas en el servidor). Se mira ANTES de
        // guardar el candado nuevo, que ya trae la versión de hoy.
        sincronizar: async function (claveV, idUsuario) {
            tomarVolverA();   // entró con servidor: va a donde lo lleve el inicio de sesión
            const desfasado = !!claveV && candadoDesfasado(claveV, idUsuario);
            // Su clave cambió aunque el candado sea de otro: sus huellas también (si el candado es
            // suyo, ya se tiran abajo con él).
            if (claveCambio(claveV, idUsuario) && !desfasado && window.LlaveLocal) window.LlaveLocal.olvidarHuellas(idUsuario);
            const p = _preparado;
            _preparado = null;
            if (window.LlaveLocal) await window.LlaveLocal.confirmar();
            if (p) {
                try {
                    const v = await p;
                    if (v) {
                        v.claveV = claveV || null;
                        v.u = idUsuario == null ? null : String(idUsuario);
                        localStorage.setItem(KEY, JSON.stringify(v));
                        if (desfasado && window.LlaveLocal) window.LlaveLocal.olvidarHuellas(idUsuario);
                        return;
                    }
                } catch (e) {}
            }
            if (desfasado) {
                try { localStorage.removeItem(KEY); } catch (e) {}
                if (window.LlaveLocal) window.LlaveLocal.olvidarHuellas(idUsuario);
            }
        },
        // El intento no prosperó (credenciales rechazadas, red caída, o la clave está a
        // punto de cambiarse): el verificador a medio hacer se tira y el guardado de antes
        // se queda como estaba.
        descartar: function () {
            _preparado = null;
            if (window.LlaveLocal) window.LlaveLocal.descartar();
        },
        verificar: async function (identifier, password) {
            if (!disponible()) return false;
            let v;
            try { v = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return false; }
            if (!v || !v.salt || !v.hash) return false;
            if (String(identifier).trim().toLowerCase() !== v.identifier) return false;
            const h = await derivar(identifier, password, unhex(v.salt));
            if (h.length !== v.hash.length) return false;
            let dif = 0; // comparación de tiempo ~constante
            for (let i = 0; i < h.length; i++) dif |= h.charCodeAt(i) ^ v.hash.charCodeAt(i);
            return dif === 0;
        },
        // También la huella sin servidor: el candado se tira cuando la clave cambió, y cambiar
        // la clave borra las huellas en el servidor (Usuario::establecerClave).
        olvidar: function () {
            _preparado = null;
            try { localStorage.removeItem(KEY); } catch (e) {}
            if (window.LlaveLocal) window.LlaveLocal.olvidarHuellas();
        }
    };

    // Restos de la versión anterior (pendiente en localStorage). Se borran una vez.
    try { localStorage.removeItem(PENDING_LEGACY); } catch (e) {}

    // ── Comportamiento según la página ──────────────────────────────────────────
    // Todo lo de abajo es de la pantalla de LOGIN (prepara/confirma el verificador y
    // decide qué accesos se ofrecen). Otras pantallas cargan este archivo solo por la API
    // de arriba —cambiar la clave llama a olvidar()— y salen aquí. Por eso NO se carga en
    // el layout general: ahí no hay nada que hacer.
    const loginForm = document.getElementById('loginForm');
    if (!loginForm) return;

    // En el inicio de sesión no hay nadie dentro: la llave abierta de lo guardado se olvida.
    // Salvo un caso: quien ENTRÓ SIN CONEXIÓN (o siguió trabajando con la red caída) y, con la
    // red ya de vuelta, pulsó F5 o reabrió la app. El servidor no tenía su sesión y lo trajo
    // aquí (bootstrap/app.php, con ?volver=); dentro de la app el pase lo habría recuperado
    // sin pedir la clave, así que aquí también: se canjea y vuelve a su página.
    const llaveAlLlegar = (function () { try { return sessionStorage.getItem('vidalsa_llave_sesion'); } catch (e) { return null; } })();
    // Lo esperan el submit y la precarga de la huella (inicio_sesion.blade.php): no salen a la vez.
    window.__reanudando = reanudarEnElLogin();
    window.__reanudando.then(function (ok) {
        if (ok || !window.LlaveLocal) return;
        // Mientras se probaba el pase pudo entrar con su clave (la llave ya es la nueva o está
        // por envolverse): eso no se toca.
        let ahora = null, pendiente = null;
        try { ahora = sessionStorage.getItem('vidalsa_llave_sesion'); pendiente = sessionStorage.getItem('vidalsa_llave_pendiente'); } catch (e) {}
        if (ahora === llaveAlLlegar && !pendiente) window.LlaveLocal.cerrar();
    });
    async function reanudarEnElLogin() {
        const params = new URLSearchParams(location.search);
        // Solo la sesión vencida sin más (F5 / reabrir). Salir, inactividad, clave cambiada o
        // un pase que ya no sirvió (volvio_conexion) van a pedir la clave como siempre.
        if (!/^(sesion_expirada(_pendientes)?)?$/.test(params.get('aviso') || '')) return false;
        // Y solo si el servidor lo trajo desde una pantalla (?volver=): abrir el inicio de sesión
        // a propósito (otra persona, entrar con huella) muestra el formulario.
        if (!params.get('volver')) return false;
        let s = null;
        try { s = JSON.parse(sessionStorage.getItem('vidalsa_llave_sesion') || 'null'); } catch (e) { return false; }
        let pases = {};
        try { pases = JSON.parse(localStorage.getItem('vidalsa_pases') || '{}') || {}; } catch (e) { return false; }
        if (!s || !s.sinServidor || !s.u || !pases[s.u] || !window.Reingreso || !window.LlaveLocal || !navigator.onLine) return false;
        // reingreso.js y la llave leen de quién es la sesión en <meta usuario-id>: aquí no hay.
        const meta = document.createElement('meta');
        meta.name = 'usuario-id';
        meta.content = s.u;
        document.head.appendChild(meta);
        // Primero que termine el /refresh-csrf del login (precalentarCsrf): sin cookie, cada uno crea
        // SU sesión de invitado y la que llega última pisa la cookie. El canje salía con la cookie de
        // una y el token de la otra (419) o, si ya había entrado, le pisaban la sesión recuperada.
        if (window.__primerToken) await window.__primerToken.catch(() => {});
        // La persona ya pulsó «Iniciar sesión» mientras tanto: manda su inicio de sesión.
        if (window._loginEnCurso) { meta.remove(); return false; }
        const r = await window.Reingreso.reanudar().catch(() => false);
        if (r === true) {
            const destino = mismaWeb(params.get('volver')) || '/menu';
            // Respaldo: un login viejo en la caché del SW (sin irDesdeLogin) igual navega.
            if (window.irDesdeLogin) window.irDesdeLogin(destino);
            else location.replace(destino);
            return true;
        }
        meta.remove();
        return false;
    }

    // Página de LOGIN. Hay UN solo botón, «Iniciar sesión», y con qué se entra lo decide la
    // app: con servidor, el inicio de sesión normal; sin él (o si se cae a mitad del
    // intento), la comprobación en el equipo contra el verificador de la última sesión.
    // El usuario no elige: no hay un segundo botón «sin conexión».
    const btnBio = document.getElementById('btnBiometricLogin');
    const nota   = document.getElementById('loginSinRedNota');
    const idEl   = document.getElementById('login_identifier');
    const pwEl   = document.getElementById('password');

    // La huella la HABILITA el blade (cuando el dispositivo la soporta y hay credencial
    // registrada), pero quien la PINTA es refrescarAccesos(): sin servidor solo sale si su
    // llave ya quedó guardada en este equipo (webauthn.js · puedeSinServidor); si no, al
    // tocarla solo podría dar "sin conexión".
    let huellaHabilitada = false;

    // ── ¿Hay SERVIDOR de verdad? ────────────────────────────────────────────────
    // navigator.onLine MIENTE: dice "online" con el wifi levantado y el servidor caído,
    // que es justo el caso que hay que cubrir. El resto de la app ya dejó de confiar en él
    // (comprobarConexion() en estado_red.js) y aquí se hace lo mismo: se sondea /up (la
    // ruta de salud de Laravel, sin sesión ni base de datos) y SOLO un fallo de red cuenta
    // como sin conexión — cualquier respuesta HTTP significa servidor vivo. El service
    // worker nunca cachea /up, así que el sondeo siempre va a la red.
    // Se arranca en `!navigator.onLine`: si el navegador ya se declara sin red, no hace
    // falta preguntar.
    let sinServidor = !navigator.onLine;
    // ¿Llegó a lanzarse el sondeo? El de la carga se salta cuando no hay nada que decidir;
    // si la huella se habilita después (llega por una promesa), ahí sí lo hay y se lanza.
    let sondeoLanzado = false;
    // ¿El sondeo cambia algo de lo que se ve? Solo si hay acceso local (la nota «sin
    // internet: entrarás con los datos guardados») o huella habilitada (que se oculta
    // cuando el servidor no responde, salvo que abra lo guardado sin él). En la mayoría de las sesiones —equipo nuevo, o
    // quien nunca entró aquí— no hay nada que decidir, y sondear sería una petición de
    // más y un arranque de Laravel de más en CADA carga del login.
    function hayAlgoQueDecidir() {
        return window.OfflineAuth.tieneOffline() || huellaHabilitada;
    }

    // ¿Contesta el servidor? Con tope: sin él, una red que traga los paquetes sin contestar
    // dejaría la pantalla esperando para siempre. true = contestó; false = la red falló;
    // null = no contestó a tiempo (puede ser solo lento: recién desplegado, red floja).
    function hayServidor(ms) {
        if (!navigator.onLine) return Promise.resolve(false);
        const corta = (typeof AbortController === 'function') ? new AbortController() : null;
        let vencido = false;
        const tope = corta ? setTimeout(function () { vencido = true; corta.abort(); }, ms) : null;
        return fetch('/up', {
            method: 'GET', cache: 'no-store', credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: corta ? corta.signal : undefined
        })
            .then(function () { return true; }, function () { return vencido ? null : false; })
            .finally(function () { if (tope) clearTimeout(tope); });
    }

    // Un solo sondeo a la vez: el que ya va le sirve a quien pregunte (conServidor).
    let sondeo = null;
    // Cuándo contestó por última vez «no hay servidor» (0 = nunca). conServidor lo usa para no
    // volver a esperar los 4 s al pulsar: con el wifi sin salida, el sondeo de la carga ya lo
    // dijo y el clic esperaba otro sondeo entero con el spinner encima.
    let ultimoNo = 0;
    // Un inicio de sesión ya se quedó sin respuesta (noContesto): desde ahí un sondeo LENTO (null)
    // también cuenta como «no» (wifi sin salida: si no, cada clic esperaba 4 s + 10 s). Se borra
    // en cuanto un sondeo contesta.
    let intentoSinRespuesta = false;
    // Sondeos SEGUIDOS sin respuesta (null). Uno solo puede ser un servidor lento; dos seguidos
    // (el re-sondeo va cada 15 s, o el del clic) es el wifi sin salida (22-12-2026): antes la
    // pantalla ya decía «Sin internet», pero al pulsar volvía a sondear 4 s y probaba el inicio
    // normal 10 s más —14 s con el spinner, «congelado»— antes de entrar con lo guardado.
    let nulosSeguidos = 0;
    const MS_NO_VIGENTE = 25000;   // más que MS_RESONDEO: el re-sondeo lo renueva antes de vencer
    function preguntar() {
        if (!sondeo) sondeo = hayServidor(4000).then(function (hay) {
            // Solo un FALLO de red (false) da el atajo de entrar con lo guardado al pulsar. Uno que no
            // contestó en 4 s (null) puede ser solo lento (recién desplegado, servidor frío, la app
            // bajando la versión nueva): al pulsar se prueba el inicio normal, que con sus topes termina
            // igual en lo guardado si de verdad no hay salida. Antes ese «lento» entraba sin servidor
            // teniendo internet y luego pedía la clave otra vez. Desde el SEGUNDO null seguido ya no se
            // espera: si solo era lento, reingreso.js canjea el pase en cuanto conteste.
            if (hay === true) intentoSinRespuesta = false;
            nulosSeguidos = hay === null ? nulosSeguidos + 1 : 0;
            const no = hay === false || (hay === null && (intentoSinRespuesta || nulosSeguidos >= 2));
            sondeo = null; sinServidor = !hay; ultimoNo = no ? Date.now() : 0; refrescarAccesos(); return hay;
        });
        return sondeo;
    }
    function sondearServidor() {
        if (!hayAlgoQueDecidir()) return;
        sondeoLanzado = true;
        preguntar();
    }

    // Punto ÚNICO que decide qué se ve según haya servidor.
    function refrescarAccesos() {
        // Sin servidor y con acceso local: se avisa ANTES de pulsar con qué se va a entrar.
        // Con un mensaje a la vista no: los dos decían lo mismo a la vez (mostrarMsgLogin
        // llama aquí al pintar uno).
        const msg = document.getElementById('offlineLoginMsg');
        const hayMensaje = !!(msg && msg.style.display === 'block');
        if (nota) nota.style.display = (sinServidor && window.OfflineAuth.tieneOffline() && !hayMensaje) ? 'block' : 'none';
        if (btnBio) btnBio.style.display = (huellaHabilitada && (!sinServidor || huellaSinServidor())) ? 'flex' : 'none';
        // Mientras no haya servidor hay que seguir preguntando: puede volver con el usuario
        // mirando esta pantalla. Va aquí porque este es el punto que YA conoce el estado.
        ajustarResondeo();
    }

    // ── Re-sondeo mientras no hay servidor ────────────────────────────────────
    // El evento 'online' NO basta: solo salta cuando el navegador pasa de "sin interfaz de
    // red" a "con interfaz", y el caso típico es el otro: wifi levantado y servidor
    // inalcanzable (router sin salida, portal cautivo, VPN, servidor caído). Ahí
    // navigator.onLine nunca fue false y al volver el servidor no se dispara nada.
    //
    // Coste: mientras no hay servidor las peticiones NI LLEGAN (fallan en red), o sea
    // que no arrancan Laravel; en cuanto una responde, sinServidor pasa a false y el
    // temporizador se apaga solo. Y no se sondea en segundo plano.
    const MS_RESONDEO = 15000;
    let resondeo = null;
    function ajustarResondeo() {
        if (!(sinServidor && hayAlgoQueDecidir())) {
            if (resondeo) { clearInterval(resondeo); resondeo = null; }
            return;
        }
        if (resondeo) return;                       // ya hay uno en marcha
        resondeo = setInterval(function () {
            if (document.hidden) return;            // en segundo plano no se gasta
            sondearServidor();
        }, MS_RESONDEO);
    }

    // Volver a la app (cambiar de pestaña, desbloquear el teléfono) es el momento con
    // más probabilidad de que la conexión haya cambiado: se pregunta ya.
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && sinServidor) sondearServidor();
    });

    function huellaSinServidor() {
        return typeof VidalsaWebAuthn !== 'undefined' && VidalsaWebAuthn.puedeSinServidor();
    }
    // El blade decide con esto si la huella va al servidor o se comprueba en el equipo.
    window.OfflineAuth.estaSinServidor = function () { return sinServidor; };

    // La llama el blade cuando ya sabe que el dispositivo tiene lector y credencial.
    window.OfflineAuth.habilitarHuella = function () {
        huellaHabilitada = true;
        refrescarAccesos();
        if (!sondeoLanzado) sondearServidor(); // ahora sí hay algo que decidir con el sondeo
    };
    // Lo contrario: la huella recuperada del servidor resultó ser de OTRO teléfono
    // (webauthn.js la descarta) y el ícono ya no tiene nada que firmar.
    window.OfflineAuth.deshabilitarHuella = function () {
        huellaHabilitada = false;
        refrescarAccesos();
    };
    // Los mensajes salen por window.mostrarMsgLogin (inicio_sesion.blade.php): es el
    // único sitio que escribe #offlineLoginMsg y además apaga el spinner. Al pintar uno
    // llama aquí, para que la nota «Sin internet» no salga a la vez.
    window.OfflineAuth.refrescarAccesos = refrescarAccesos;

    // Comodidad: precarga el correo de la última sesión local. Se hace en 'load'
    // (después del loginForm.reset() que corre en DOMContentLoaded) para que no se borre.
    window.addEventListener('load', function () {
        if (idEl && window.OfflineAuth.tieneOffline() && !idEl.value) {
            idEl.value = window.OfflineAuth.identidad();
            if (idEl.classList) idEl.classList.add('has-value'); // activa la etiqueta flotante
        }
        refrescarAccesos();
    });

    // ¿Se intenta el inicio de sesión normal? Lo preguntan el submit y la huella.
    //   · La pantalla cree que SÍ hay servidor y no hay sondeo en vuelo: no se pregunta; el
    //     propio inicio de sesión lo descubre (y si no llega, entrarSinServidor).
    //   · Hay acceso guardado en el equipo y un sondeo de hace menos de MS_NO_VIGENTE ya dijo
    //     que NO hay (o el navegador está sin red): se entra con lo guardado AL INSTANTE, sin
    //     volver a esperar. El re-sondeo de fondo sigue y, si el servidor vuelve (o solo estaba
    //     lento: el sondeo sin respuesta en 4 s también cuenta como «no»), reingreso.js canjea
    //     el pase. Sin acceso guardado no se toma el atajo: lo único que sirve es el servidor.
    //     Solo lo marca un sondeo (preguntar), no un intento fallido: si no, cada clic lo
    //     renovaba y, con la red de vuelta, nunca se volvía a probar el servidor.
    //   · El sondeo de la carga todavía no contestó (se pulsó enseguida), o el «no» es viejo:
    //     se espera ese sondeo o se pregunta otra vez. Solo si contesta se intenta el inicio
    //     normal; si falla o no contesta en 4 s, se entra con lo guardado. Sin esperarlo, con
    //     el wifi sin salida el inicio normal agotaba su tope de 10 s. Si el servidor solo
    //     estaba lento, reingreso.js canjea el pase en cuanto conteste, así que entrar en
    //     local no deja a nadie fuera.
    window.OfflineAuth.conServidor = function () {
        if (!sinServidor && !sondeo) return Promise.resolve(true);
        if (window.OfflineAuth.tieneOffline()
            && (!navigator.onLine || (sinServidor && ultimoNo && Date.now() - ultimoNo < MS_NO_VIGENTE))) return Promise.resolve(false);
        // null (lento): se prueba el servidor, salvo que un intento anterior ya se quedara sin respuesta.
        return preguntar().then(function (hay) { return hay === true || (hay === null && !intentoSinRespuesta && nulosSeguidos < 2); });
    };

    // Un intento no llegó al servidor (el inicio de sesión o la huella): desde aquí cuenta
    // como sin servidor —sale la nota, la huella queda solo si abre sin servidor y se vuelve a sondear—.
    window.OfflineAuth.noContesto = function () {
        sinServidor = true;
        intentoSinRespuesta = true;
        refrescarAccesos();
    };

    // No hay servidor (sin red, o el inicio de sesión normal no llegó): se entra con lo
    // guardado en el equipo si se puede. true = sigue la entrada local; false = en este
    // equipo no hay acceso local y quien llama avisa "sin conexión".
    window.OfflineAuth.entrarSinServidor = function () {
        window.OfflineAuth.noContesto();
        window.OfflineAuth.descartar();   // el verificador a medio hacer: nadie lo validó
        if (!window.OfflineAuth.tieneOffline()) return false;
        const id = (idEl && idEl.value || '').trim();
        const pw = (pwEl && pwEl.value || '');
        if (!id || !pw) window.mostrarMsgLogin('Escribe tu correo y tu clave.');
        else entrarLocal(id, pw);
        return true;
    };

    // La comprobación en el equipo, sin servidor.
    async function entrarLocal(id, pw) {
        const ok = await window.OfflineAuth.verificar(id, pw).catch(function () { return false; });
        if (!ok) {
            window.mostrarMsgLogin('Sin conexión, y el correo o la clave no coinciden con la última vez que se entró en este equipo.', true);
            return;
        }
        // La misma clave abre la copia cifrada que quedó en el equipo. Si no abre (la primera
        // entrada aquí no llegó a guardarla: se cerró la app antes de que contestara
        // /sync/llave), adentro no hay nada que leer y la página interna volvería a mandar
        // aquí: un bucle con la clave correcta. Se avisa y se queda.
        const abierta = !window.LlaveLocal || await window.LlaveLocal.abrirConClave(id, pw).catch(function () { return false; });
        if (!abierta) {
            window.mostrarMsgLogin('Sin conexión, y este equipo todavía no tiene tus datos guardados.\nEntra una vez con internet.', true);
            return;
        }
        window.OfflineAuth.adentroSinServidor();
    }

    // Lo guardado ya quedó abierto sin servidor (con la clave o con la huella): adentro.
    // Promise<boolean>: false = no entra (las pantallas guardadas son de otro usuario).
    //
    // Las pantallas guardadas (resources/sw.js · DUENO) son de UNA persona, la última que entró
    // con internet; el candado y la huella sin internet pueden ser de otra (Y entró con clave y
    // después X con huella). Sin mirar, Y veía el menú de X —su nombre, sus contadores— y la
    // llave, que no es de esa página, lo devolvía al login: un bucle sin poder entrar.
    window.OfflineAuth.adentroSinServidor = async function () {
        const dueno = await duenoDeLoGuardado();
        const quien = usuarioQueEntra();
        if (dueno && quien && dueno !== quien) {
            if (window.LlaveLocal) window.LlaveLocal.cerrar();
            window.mostrarMsgLogin('Sin conexión, y las pantallas guardadas en este equipo son de otro usuario.\nEntra una vez con internet.', true);
            return false;
        }
        // El menú omite el spinner general en esta primera carga tras login.
        if (window.marcarLoginReciente) window.marcarLoginReciente();
        const destino = tomarVolverA() || '/menu';
        avisarSwSinServidor().then(function () { window.location.href = destino; });
        return true;
    };
    // De quién son las pantallas guardadas: la marca que deja el service worker (DUENO en sw.js).
    // null si no hay ninguna (nada guardado, o sin Cache Storage).
    function duenoDeLoGuardado() {
        if (!window.caches) return Promise.resolve(null);
        return caches.match('/__dueno-paginas').then((r) => (r ? r.text() : null)).catch(() => null);
    }
    // Quién acaba de abrir lo guardado sin servidor: la llave de esta pestaña, que dejan
    // LlaveLocal.abrirConClave y abrirConHuella (misma clave que lee reanudarEnElLogin).
    function usuarioQueEntra() {
        try { const s = JSON.parse(sessionStorage.getItem('vidalsa_llave_sesion') || 'null'); return s && s.u ? String(s.u) : null; }
        catch (e) { return null; }
    }

    // Le dice al service worker que no hay servidor ANTES de navegar: si no, con el wifi sin
    // salida espera su tope (6 s) por el menú, en blanco y sin spinner. Espera su respuesta
    // como mucho 300 ms: sin service worker, o si no contesta, se navega igual.
    function avisarSwSinServidor() {
        const sw = navigator.serviceWorker && navigator.serviceWorker.controller;
        if (!sw || typeof MessageChannel !== 'function') return Promise.resolve();
        return new Promise(function (listo) {
            const canal = new MessageChannel();
            const tope = setTimeout(fin, 300);
            function fin() { clearTimeout(tope); canal.port1.close(); listo(); }
            canal.port1.onmessage = fin;
            sw.postMessage({ type: 'SIN_SERVIDOR' }, [canal.port2]);
        });
    }

    // 'online' vuelve a SONDEAR (que haya red no significa que el servidor conteste);
    // 'offline' es concluyente, así que ahí basta con repintar.
    //
    // Estos dos eventos NO son suficientes por sí solos: solo saltan cuando cambia la
    // INTERFAZ de red, y el caso típico —wifi levantado y servidor inalcanzable— no la
    // cambia nunca. De la reconexión se encarga ajustarResondeo(); esto es solo el atajo
    // para cuando el evento sí llega. Repintar en 'offline' arma además ese re-sondeo:
    // mientras no hay red el tic no gasta nada, pero recupera el caso en que
    // navigator.onLine vuelve a true sin disparar 'online' (algunos teléfonos).
    window.addEventListener('online', sondearServidor);
    window.addEventListener('offline', function () { sinServidor = true; refrescarAccesos(); });
    // Un solo arranque: sondearServidor() ya pinta al resolverse. Si se salta por no haber
    // nada que decidir, tampoco hay que pintar: el blade ya trae la nota y la huella con
    // display:none, que es el estado de un equipo sin acceso local ni huella registrada.
    // (Cuando la huella sí existe, habilitarHuella() lanza el sondeo que faltaba.)
    sondearServidor();
})();
