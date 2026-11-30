/**
 * Llave de lo guardado en el equipo — window.LlaveLocal.
 *
 * La copia de los datos (copia-local.js) y la bandeja (bandeja.js) se guardan CIFRADAS
 * (AES-GCM 256): con el equipo en la mano, sin entrar al sistema, no se pueden leer.
 *
 * La llave de los datos es aleatoria, una por usuario y equipo, y se guarda ENVUELTA dos
 * veces en localStorage ('vidalsa_llaves'):
 *   · srv: con la llave que da el servidor solo con sesión abierta (GET /sync/llave). Con
 *     internet abre siempre, se haya entrado con clave o con huella.
 *   · pwd: con una llave sacada de la clave del usuario (PBKDF2). Es la que abre la copia
 *     SIN internet, al iniciar sesión sin servidor. Se rehace en cada inicio de sesión con clave.
 * Y una tercera, por huella ('vidalsa_llaves_huella', { credencial: { u, rpId, salt, iv, ct } }):
 *   · con la llave que da la propia huella (extensión PRF de WebAuthn: el lector solo la
 *     entrega tras leer el dedo). Se crea al registrar la huella, se rehace en cada inicio de
 *     sesión con huella CON servidor y es la que deja entrar con huella SIN internet. Si el
 *     teléfono no tiene PRF, no se crea.
 *   · modo 'equipo' (solo teléfonos), cuando el lector NO da la llave PRF (Samsung Pass, por
 *     ejemplo): la llave de los datos se envuelve con una llave del propio teléfono que no se
 *     puede sacar de él (CryptoKey no exportable, en IndexedDB 'vidalsa_llave_equipo'), y
 *     webauthn.js solo la usa tras comprobar en el teléfono la firma de la huella con su
 *     llave pública (firmaValida). Protege menos que PRF —quien tenga el teléfono desbloqueado
 *     y lo conecte a las herramientas de programador podría usarla—; por eso no se usa en la
 *     PC. Decisión del usuario (30-11-2026): que la huella entre sin internet en cualquier teléfono.
 * Abierta, vive solo en sessionStorage (esta ventana): se borra al cerrar la app o el
 * navegador y al volver a la pantalla de inicio de sesión. Si se abrió con la clave SIN
 * servidor (inicio de sesión sin red), o se siguió trabajando con la red caída (lo anota
 * partials/session_timeout), queda marcada hasta que el servidor vuelva a contestar con
 * sesión: es lo que deja usar el pase de reingreso (reingreso.js).
 *
 *   LlaveLocal.lista() → Promise<boolean>. Abre la llave (pidiéndola al servidor si hace falta).
 *   LlaveLocal.cifrar(valor) → Promise<{ iv, ct }> · descifrar({ iv, ct }) → Promise<valor>
 *   LlaveLocal.cifrarBytes(ArrayBuffer) / descifrarBytes({ iv, ct }) → para los archivos.
 *   LlaveLocal.preparar(id, clave) / confirmar() / descartar() → inicio de sesión con clave
 *       (los llama offline-auth.js, igual que su verificador).
 *   LlaveLocal.abrirConClave(id, clave) → Promise<boolean>. Inicio de sesión sin servidor.
 *   LlaveLocal.salHuella(cred) → la sal PRF de esa credencial (se crea la primera vez).
 *       huellaPreparada(cred, rpId, prf) → el servidor aceptó la huella: la página siguiente
 *       envuelve la llave también con ella. envolverConHuella(cred, rpId, sal, prf) → huella
 *       recién registrada: la envuelve ya (con la llave abierta). huellasLocales(creds) → las
 *       que abren sin servidor.
 *       abrirConHuella(cred, prf) → Promise<boolean>. olvidarHuellas() → las tira todas.
 *   LlaveLocal.trabajaSinServidor() → boolean · marcarSinServidor() → la pone (se cortó la red
 *       con alguien trabajando) · conServidor() → la quita (el servidor contestó con sesión).
 *   LlaveLocal.cerrar() → olvida la llave abierta (pantalla de inicio de sesión y al salir:
 *       window.salirDelSistema en global_handlers.js).
 */
(function () {
    'use strict';
    if (window.LlaveLocal) return;

    const LLAVES = 'vidalsa_llaves';
    const SESION = 'vidalsa_llave_sesion';
    const PENDIENTE = 'vidalsa_llave_pendiente';
    const HUELLAS = 'vidalsa_llaves_huella';
    const PENDIENTE_HUELLA = 'vidalsa_llave_pendiente_huella';
    const ITER = 120000; // el mismo costo que el verificador de offline-auth.js
    const ESPERA_LLAVE_MS = 10000; // /sync/llave: ver abrir()
    const sub = window.crypto && window.crypto.subtle;
    const usuario = () => (document.querySelector('meta[name="usuario-id"]') || {}).content || '';

    const b64 = (buf) => btoa(String.fromCharCode.apply(null, new Uint8Array(buf)));
    const deB64 = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
    const leer = (almacen, k) => { try { return JSON.parse(almacen.getItem(k) || 'null'); } catch (e) { return null; } };
    const escribir = (almacen, k, v) => { try { if (v == null) almacen.removeItem(k); else almacen.setItem(k, JSON.stringify(v)); } catch (e) {} };
    const aes = (raw) => sub.importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
    // Dos ventanas abriendo a la vez la PRIMERA llave crearían dos distintas: una sola a la vez.
    const unaALaVez = (fn) => (navigator.locks ? navigator.locks.request('vidalsa-llave', fn) : fn());

    async function envolver(kek, dek) {
        const iv = crypto.getRandomValues(new Uint8Array(12));
        return { iv: b64(iv), ct: b64(await sub.encrypt({ name: 'AES-GCM', iv }, await aes(kek), dek)) };
    }
    async function desenvolver(kek, w) {
        return new Uint8Array(await sub.decrypt({ name: 'AES-GCM', iv: deB64(w.iv) }, await aes(kek), deB64(w.ct)));
    }
    // ── Llave del equipo (modo 'equipo') ──
    const esTelefono = () => /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)
        || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
    function llaveDeEquipo(crear) {
        return new Promise((ok) => {
            let req;
            try { req = indexedDB.open('vidalsa_llave_equipo', 1); } catch (e) { ok(null); return; }
            req.onupgradeneeded = () => req.result.createObjectStore('llaves');
            req.onerror = () => ok(null);
            req.onsuccess = () => {
                const db = req.result;
                const fin = (k) => { db.close(); ok(k || null); };
                const g = db.transaction('llaves').objectStore('llaves').get('equipo');
                g.onerror = () => fin(null);
                g.onsuccess = () => {
                    if (g.result || !crear) { fin(g.result); return; }
                    sub.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']).then((k) => {
                        const t = db.transaction('llaves', 'readwrite');
                        t.objectStore('llaves').put(k, 'equipo');
                        t.oncomplete = () => fin(k);
                        t.onerror = () => fin(null);
                    }, () => fin(null));
                };
            };
        });
    }
    async function envolverConEquipo(dek) {
        const k = await llaveDeEquipo(true);
        if (!k) return null;
        const iv = crypto.getRandomValues(new Uint8Array(12));
        return { iv: b64(iv), ct: b64(await sub.encrypt({ name: 'AES-GCM', iv }, k, dek)) };
    }
    async function desenvolverConEquipo(w) {
        const k = await llaveDeEquipo(false);
        if (!k) throw new Error('sin llave de equipo');
        return new Uint8Array(await sub.decrypt({ name: 'AES-GCM', iv: deB64(w.iv) }, k, deB64(w.ct)));
    }
    // La entrada de huella en modo 'equipo' (conserva la sal PRF, por si se vuelve a pedir).
    async function entradaDeEquipo(previa, u, rpId, spki, alg, dek) {
        const w = await envolverConEquipo(dek);
        return w ? Object.assign({ u, rpId, salt: previa && previa.salt, modo: 'equipo', spki, alg }, w) : null;
    }

    async function kekDeClave(id, clave, salt) {
        const material = await sub.importKey('raw', new TextEncoder().encode(id + ':' + String(clave)), { name: 'PBKDF2' }, false, ['deriveBits']);
        return new Uint8Array(await sub.deriveBits({ name: 'PBKDF2', salt, iterations: ITER, hash: 'SHA-256' }, material, 256));
    }
    const identidad = (id) => String(id || '').trim().toLowerCase();

    // ── Abrir ────────────────────────────────────────────────────────────────
    let llave = null;      // CryptoKey abierta en esta página
    let abriendo = null;

    async function abrir() {
        const u = usuario();
        if (!sub || !u) return false;
        const s = leer(sessionStorage, SESION);
        let dek = s && s.u === u ? deB64(s.k) : null;
        let sinServidor = !!(dek && s.sinServidor);
        const pend = leer(sessionStorage, PENDIENTE);
        const pendHuella = leer(sessionStorage, PENDIENTE_HUELLA);
        let sinRed = false;   // el servidor no contestó (no un 401: eso lo atiende el interceptor)
        if (!dek || pend || pendHuella) {
            // Con internet: la del servidor abre la guardada (o se crea la primera vez) y, si se
            // acaba de entrar con clave, se envuelve también con ella para poder entrar sin red.
            // Con tope: en el teléfono la red a veces conecta y no contesta, y sin esta respuesta
            // no abría ninguna copia (los módulos se quedaban con el spinner). Pasado el tope no
            // se manda al inicio de sesión (no es «sin internet»): queda sin llave por ahora y
            // la próxima vez que la copia la necesite se vuelve a pedir (lista()).
            let r = null, srv = null;
            const corta = typeof AbortController === 'function' ? new AbortController() : null;
            const tope = corta ? setTimeout(() => corta.abort(), ESPERA_LLAVE_MS) : null;
            try {
                r = await (window.fetchSinInterceptor || window.fetch)('/sync/llave', {
                    credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
                    signal: corta ? corta.signal : undefined,
                });
            } catch (e) { r = null; if (!corta || !corta.signal.aborted) sinRed = true; }
            // El cuerpo, dentro del mismo tope (puede quedarse a medias).
            if (r && r.ok) { try { srv = deB64((await r.json()).llave); } catch (e) { srv = null; } }
            clearTimeout(tope);
            if (srv) {
                sinServidor = false;
                dek = await unaALaVez(async () => {
                    const todas = leer(localStorage, LLAVES) || {};
                    const mia = todas[u] || {};
                    if (!dek && mia.srv) { try { dek = await desenvolver(srv, mia.srv); } catch (e) { dek = null; } }
                    // La del servidor ya no abre (cambió APP_KEY): la recupera la clave recién escrita.
                    if (!dek && pend && pend.dek && mia.pwd && mia.pwd.id === pend.id) dek = deB64(pend.dek);
                    // ...o la huella con que se acaba de entrar, si ya la envolvía (misma sal).
                    // Sin esto se creaba una llave nueva y lo guardado sin subir quedaba ilegible.
                    if (!dek && pendHuella) {
                        const e = (leer(localStorage, HUELLAS) || {})[pendHuella.cred];
                        if (e && e.ct && String(e.u) === String(u)) {
                            try {
                                if (pendHuella.modo === 'equipo' && e.modo === 'equipo') dek = await desenvolverConEquipo(e);
                                else if (pendHuella.modo !== 'equipo' && e.modo !== 'equipo' && e.salt === pendHuella.salt) dek = await desenvolver(deB64(pendHuella.kek), e);
                            } catch (x) { dek = null; }
                        }
                    }
                    if (!dek) {
                        dek = crypto.getRandomValues(new Uint8Array(32));
                        delete mia.pwd;   // envolvía otra llave: ya no abre nada
                    }
                    mia.srv = await envolver(srv, dek);
                    if (pend) mia.pwd = Object.assign({ id: pend.id, salt: pend.salt }, await envolver(deB64(pend.kek), dek));
                    todas[u] = mia;
                    escribir(localStorage, LLAVES, todas);
                    escribir(sessionStorage, PENDIENTE, null);
                    // Se acaba de entrar con huella: la llave queda envuelta también con ella
                    // (con la sal que se usó al leer el dedo; si cambió, no se toca).
                    if (pendHuella) {
                        const hs = leer(localStorage, HUELLAS) || {};
                        const e = hs[pendHuella.cred];
                        if (pendHuella.modo === 'equipo') {
                            const nueva = await entradaDeEquipo(e, u, pendHuella.rpId, pendHuella.spki, pendHuella.alg, dek);
                            if (nueva) { hs[pendHuella.cred] = nueva; escribir(localStorage, HUELLAS, hs); }
                        } else if (e && e.salt === pendHuella.salt) {
                            hs[pendHuella.cred] = Object.assign({ u, rpId: pendHuella.rpId, salt: e.salt }, await envolver(deB64(pendHuella.kek), dek));
                            escribir(localStorage, HUELLAS, hs);
                        }
                        escribir(sessionStorage, PENDIENTE_HUELLA, null);
                    }
                    return dek;
                });
            }
        }
        if (!dek) {
            if (sinRed && !pend) pedirClaveSinRed();
            return false;
        }
        escribir(sessionStorage, SESION, sinServidor ? { u, k: b64(dek), sinServidor } : { u, k: b64(dek) });
        llave = await aes(dek);
        return true;
    }

    // Página interna abierta SIN red y sin la llave de esta ventana: Chrome en la PC reabre las
    // pestañas de ayer (o se entra por un marcador) y el service worker sirve el módulo guardado,
    // pero sin servidor la llave solo la abre la clave, y aquí nadie la escribió. El módulo salía
    // vacío y sin aviso («en la PC no puedo entrar sin internet»; el teléfono arranca en el
    // inicio y no pasaba). Se va al inicio de sesión, que sin servidor entra con la clave, y
    // después se vuelve a esta misma página (offline-auth.js · VOLVER_A).
    let yendoAlInicio = false;
    function pedirClaveSinRed() {
        if (yendoAlInicio || !usuario()) return;
        yendoAlInicio = true;
        try { sessionStorage.setItem('vidalsa_volver_a', location.pathname + location.search); } catch (e) {}
        location.replace('/?aviso=sin_conexion');
    }

    function lista() {
        if (llave) return Promise.resolve(true);
        if (!abriendo) abriendo = abrir().catch(() => false).then((ok) => { abriendo = null; return ok; });
        return abriendo;
    }

    // ── Cifrar ───────────────────────────────────────────────────────────────
    async function cifrarBytes(buf) {
        if (!(await lista())) throw new Error('Sin llave');
        const iv = crypto.getRandomValues(new Uint8Array(12));
        return { iv, ct: await sub.encrypt({ name: 'AES-GCM', iv }, llave, buf) };
    }
    async function descifrarBytes(c) {
        if (!(await lista())) throw new Error('Sin llave');
        return sub.decrypt({ name: 'AES-GCM', iv: c.iv }, llave, c.ct);
    }

    // ── Inicio de sesión con clave ───────────────────────────────────────────
    let preparada = null;   // Promise<{ id, salt, kek }> mientras va el intento de login

    window.LlaveLocal = {
        lista,
        cifrarBytes,
        descifrarBytes,
        cifrar: (valor) => cifrarBytes(new TextEncoder().encode(JSON.stringify(valor))),
        descifrar: (c) => descifrarBytes(c).then((buf) => JSON.parse(new TextDecoder().decode(buf))),
        // Se calcula mientras va la petición, como el verificador: no añade espera. También
        // abre, si la hay, la llave que esta clave ya envolvía en este equipo (ver abrir()).
        preparar(id, clave) {
            if (!sub || !id || !clave) { preparada = null; return; }
            const ident = identidad(id);
            const salt = crypto.getRandomValues(new Uint8Array(16));
            const todas = leer(localStorage, LLAVES) || {};
            const previa = Object.keys(todas).map((u) => todas[u] && todas[u].pwd).find((w) => w && w.id === ident);
            preparada = Promise.all([
                kekDeClave(ident, clave, salt),
                previa ? kekDeClave(ident, clave, deB64(previa.salt)).then((k) => desenvolver(k, previa)).catch(() => null) : null,
            ])
                .then(([kek, dek]) => ({ id: ident, salt: b64(salt), kek: b64(kek), dek: dek ? b64(dek) : null }))
                .catch(() => null);
        },
        // El servidor aceptó la clave: se envuelve la llave también con ella. La abre la página
        // siguiente.
        confirmar() {
            const p = preparada;
            preparada = null;
            return p ? p.then((v) => {
                if (!v) return;
                escribir(sessionStorage, PENDIENTE, v);
                if (llave) return abrir().catch(() => false);
            }) : Promise.resolve();
        },
        descartar() { preparada = null; },
        async abrirConClave(id, clave) {
            if (!sub) return false;
            const ident = identidad(id);
            const todas = leer(localStorage, LLAVES) || {};
            for (const u of Object.keys(todas)) {
                const w = todas[u] && todas[u].pwd;
                if (!w || w.id !== ident) continue;
                try {
                    const dek = await desenvolver(await kekDeClave(ident, clave, deB64(w.salt)), w);
                    escribir(sessionStorage, SESION, { u, k: b64(dek), sinServidor: true });
                    return true;
                } catch (e) { /* otra clave: no abre */ }
            }
            return false;
        },
        // ── Huella (PRF) ──
        salHuella(cred) {
            const hs = leer(localStorage, HUELLAS) || {};
            if (!hs[cred] || !hs[cred].salt) {
                hs[cred] = { salt: b64(crypto.getRandomValues(new Uint8Array(32))) };
                escribir(localStorage, HUELLAS, hs);
            }
            return deB64(hs[cred].salt);
        },
        huellaPreparada(cred, rpId, prf) {
            const hs = leer(localStorage, HUELLAS) || {};
            if (!sub || !prf || !hs[cred] || !hs[cred].salt) return;
            escribir(sessionStorage, PENDIENTE_HUELLA, { cred, rpId: rpId || location.hostname, salt: hs[cred].salt, kek: b64(prf) });
        },
        // El servidor aceptó una huella cuyo lector no dio la llave PRF: en un teléfono, la
        // página siguiente envuelve la llave con la del equipo (modo 'equipo'), con la llave
        // pública que mandó el servidor para comprobar el dedo sin él.
        huellaSinPrfPreparada(cred, rpId, spki, alg) {
            if (!sub || !cred || !spki || !esTelefono()) return;
            escribir(sessionStorage, PENDIENTE_HUELLA, { cred, rpId: rpId || location.hostname, modo: 'equipo', spki, alg });
        },
        // Huella recién registrada sin PRF (webauthn.js · registrar): lo mismo, ya mismo.
        async envolverConEquipo(cred, rpId, spki, alg) {
            if (!sub || !cred || !spki || !esTelefono() || !(await lista())) return false;
            const s = leer(sessionStorage, SESION);
            if (!s || s.u !== usuario()) return false;
            const hs = leer(localStorage, HUELLAS) || {};
            const nueva = await entradaDeEquipo(hs[cred], s.u, rpId || location.hostname, spki, alg, deB64(s.k));
            if (!nueva) return false;
            hs[cred] = nueva;
            escribir(localStorage, HUELLAS, hs);
            return true;
        },
        // Huella recién registrada (webauthn.js · prepararSinServidor): la llave ABIERTA en esta
        // sesión se envuelve ya con su llave PRF, con la sal con que se pidió. true = lista para
        // entrar sin internet.
        async envolverConHuella(cred, rpId, sal, prf) {
            if (!sub || !cred || !prf || !(await lista())) return false;
            const s = leer(sessionStorage, SESION);
            if (!s || s.u !== usuario()) return false;
            const hs = leer(localStorage, HUELLAS) || {};
            hs[cred] = Object.assign({ u: s.u, rpId, salt: b64(sal) }, await envolver(new Uint8Array(prf), deB64(s.k)));
            escribir(localStorage, HUELLAS, hs);
            return true;
        },
        huellasLocales(creds) {
            const hs = leer(localStorage, HUELLAS) || {};
            return (creds || []).filter((c) => hs[c] && hs[c].ct && (hs[c].modo !== 'equipo' || esTelefono()))
                .map((c) => hs[c].modo === 'equipo'
                    ? { cred: c, rpId: hs[c].rpId, modo: 'equipo', spki: hs[c].spki, alg: hs[c].alg }
                    : { cred: c, rpId: hs[c].rpId, salt: deB64(hs[c].salt) });
        },
        async abrirConHuella(cred, prf) {
            const e = (leer(localStorage, HUELLAS) || {})[cred];
            if (!sub || !prf || !e || !e.ct || e.modo === 'equipo') return false;
            try {
                const dek = await desenvolver(new Uint8Array(prf), e);
                escribir(sessionStorage, SESION, { u: e.u, k: b64(dek), sinServidor: true });
                return true;
            } catch (err) { return false; }   // otra huella u otra sal: no abre
        },
        // Modo 'equipo': webauthn.js ya comprobó la firma de la huella (firmaValida).
        async abrirConEquipo(cred) {
            const e = (leer(localStorage, HUELLAS) || {})[cred];
            if (!sub || !e || !e.ct || e.modo !== 'equipo' || !esTelefono()) return false;
            try {
                const dek = await desenvolverConEquipo(e);
                escribir(sessionStorage, SESION, { u: e.u, k: b64(dek), sinServidor: true });
                return true;
            } catch (err) { return false; }
        },
        // Sin usuario, todas (cambio de clave en este equipo); con él, solo las suyas: la huella
        // que acaba de usar otro para entrar (PENDIENTE_HUELLA) y las de los demás se quedan.
        olvidarHuellas(idUsuario) {
            if (idUsuario == null) {
                escribir(localStorage, HUELLAS, null);
                escribir(sessionStorage, PENDIENTE_HUELLA, null);
                return;
            }
            const hs = leer(localStorage, HUELLAS) || {};
            Object.keys(hs).forEach((c) => { if (hs[c] && String(hs[c].u) === String(idUsuario)) delete hs[c]; });
            escribir(localStorage, HUELLAS, hs);
        },
        trabajaSinServidor() {
            const s = leer(sessionStorage, SESION);
            return !!(s && s.u === usuario() && s.sinServidor);
        },
        marcarSinServidor() {
            const s = leer(sessionStorage, SESION);
            if (s && s.u === usuario() && !s.sinServidor) escribir(sessionStorage, SESION, { u: s.u, k: s.k, sinServidor: true });
        },
        conServidor() {
            const s = leer(sessionStorage, SESION);
            if (s && s.sinServidor) escribir(sessionStorage, SESION, { u: s.u, k: s.k });
        },
        cerrar() {
            llave = null;
            escribir(sessionStorage, SESION, null);
            escribir(sessionStorage, PENDIENTE, null);
            escribir(sessionStorage, PENDIENTE_HUELLA, null);
        },
    };
})();
