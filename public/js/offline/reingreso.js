/**
 * Pase de reingreso — window.Reingreso (App\Support\PaseReingreso).
 *
 * Quien entra SIN conexión (el inicio de sesión sin servidor) comprueba su clave en el equipo y el
 * servidor no se entera: allá no tiene sesión. Lo mismo quien entró con red y siguió
 * trabajando con ella caída más que la vida de la sesión: el servidor la cerró sin saber que
 * se usaba. Al volver la red, en vez de mandarlo otra vez al inicio de sesión estando ya
 * dentro, se canjea un pase que el servidor dio cuando sí había sesión, y lo pendiente sube solo.
 *
 * El pase se guarda CIFRADO con la llave local (localStorage 'vidalsa_pases', uno por
 * usuario): sin la clave no se puede leer. Solo se usa si en ESTA ventana se trabajó sin
 * servidor (LlaveLocal.trabajaSinServidor): una sesión que se cerró por inactividad, con la
 * llave todavía abierta, sigue yendo al inicio de sesión.
 *
 *   Reingreso.reanudar() → Promise<true | false | 'sin_red'>. Recupera la sesión con el pase.
 *       'sin_red': se cortó otra vez en medio o falló el servidor (no es que falte la
 *       sesión ni que el pase no sirva: eso es false, y solo lo dice un 422). Lo llaman
 *       fetch_interceptor.js ante un 401/419 y partials/session_timeout cuando su aviso al
 *       servidor vuelve como invitado, antes de mandar al inicio de sesión.
 *   Con sesión se pide un pase nuevo una vez al día (el anterior se borra en el servidor):
 *   se mira al cargar la página, al volver a la app y cada media hora.
 *
 * El pase SIGUIENTE lo inventa el equipo y lo guarda (cifrado, en 'candidatos') ANTES de
 * pedirlo; el servidor lo adopta (PaseReingreso::emitir). Si la señal se corta cuando el
 * servidor ya gastó el anterior y la respuesta no llega, el que quedó vivo ya está guardado:
 * reanudar prueba los candidatos (el más nuevo primero) y el pase. Un candidato solo se quita
 * cuando el servidor contestó por él; se guardan varios porque cada corte puede dejar uno vivo. Antes, perder esa respuesta dejaba al equipo
 * sin pase y al volver la red salía la barra «Vuelve a entrar» en vez de subir todo solo.
 */
(function () {
    'use strict';
    if (window.Reingreso) return;

    const GUARDADOS = 'vidalsa_pases';
    const RENOVAR_MS = 24 * 3600 * 1000;
    const REPROBAR_MS = 30 * 60 * 1000;
    // Lo que tarda en llegar la respuesta de las peticiones que salieron antes de reanudar:
    // su 401 ya no dice que la sesión falte.
    const RECIEN_MS = 30000;
    const usuario = () => (document.querySelector('meta[name="usuario-id"]') || {}).content || '';
    // Sin el interceptor: un 401 de aquí no tiene que llevar a ningún lado.
    const crudo = (url, opciones) => (window.fetchSinInterceptor || window.fetch)(url, Object.assign({ credentials: 'same-origin', cache: 'no-store' }, opciones));

    // cifrar() da binarios (iv, ct): en localStorage van en base64.
    const b64 = (buf) => btoa(String.fromCharCode.apply(null, new Uint8Array(buf)));
    const deB64 = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
    const todos = () => { try { return JSON.parse(localStorage.getItem(GUARDADOS) || '{}') || {}; } catch (e) { return {}; } };
    function guardarTodos(t) { try { localStorage.setItem(GUARDADOS, JSON.stringify(t)); } catch (e) {} }

    const sellar = async (pase) => { const c = await window.LlaveLocal.cifrar(pase); return { iv: b64(c.iv), ct: b64(c.ct) }; };
    // El servidor lo confirmó: es EL pase; los candidatos ya no hacen falta.
    async function guardar(pase) {
        const sello = await sellar(pase);
        const t = todos();
        t[usuario()] = { sello, emitido: Date.now() };
        guardarTodos(t);
    }
    // 32 bytes al azar, en hexadecimal (el formato que acepta PaseReingreso).
    const inventar = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (b) => b.toString(16).padStart(2, '0')).join('');
    // El que se va a proponer, guardado antes de enviarlo: si la respuesta se pierde, sigue aquí.
    // Se AÑADE (no pisa a otro candidato, que puede ser el único que el servidor acepta).
    const MAX_CANDIDATOS = 6;
    async function agregarCandidato(pase) {
        const sello = await sellar(pase);
        const t = todos();
        const g = Object.assign({ emitido: 0 }, t[usuario()] || {});
        g.candidatos = [...(g.candidatos || []), sello].slice(-MAX_CANDIDATOS);
        t[usuario()] = g;
        guardarTodos(t);
    }
    // El servidor contestó que no lo adoptó (422): fuera el último añadido.
    function quitarUltimoCandidato() {
        const t = todos();
        const g = t[usuario()];
        if (!g || !g.candidatos) return;
        g.candidatos.pop();
        guardarTodos(t);
    }
    function olvidar() {
        const t = todos();
        delete t[usuario()];
        guardarTodos(t);
    }
    async function abrir(g) {
        if (!g) return null;
        try { return await window.LlaveLocal.descifrar({ iv: deB64(g.iv), ct: deB64(g.ct) }); } catch (e) { return null; }
    }
    const leer = () => abrir((todos()[usuario()] || {}).sello);
    // Los candidatos, el más nuevo primero: si una respuesta se perdió, el vivo es el último propuesto.
    async function leerCandidatos() {
        const lista = ((todos()[usuario()] || {}).candidatos || []).slice().reverse();
        return (await Promise.all(lista.map(abrir))).filter(Boolean);
    }
    const enviar = (url, csrf, cuerpo) => crudo(url, {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(cuerpo),
    });
    // Varias pestañas comparten el pase (localStorage) y la cookie de sesión: una a la vez.
    const unaALaVez = (fn) => (navigator.locks ? navigator.locks.request('vidalsa-pase', fn) : fn());
    // Token fresco y si hay sesión (el <meta> de una página que salió de la caché puede ser viejo).
    async function estado() {
        const r = await crudo('/refresh-csrf').catch(() => null);
        if (!r || !r.ok) return null;
        const conSesion = r.headers.get('X-Auth-Status') === 'authenticated';
        // La cookie es de OTRO usuario (entró en otra pestaña del mismo equipo): ni se le pide
        // un pase a su nombre para guardarlo como de este, ni se da esta sesión por recuperada.
        const deOtro = conSesion && (r.headers.get('X-Auth-Usuario') || '') !== usuario();
        return { csrf: (await r.text()).trim(), conSesion: conSesion && !deOtro, deOtro };
    }

    // ── Con sesión: tener el pase al día ─────────────────────────────────────
    function renovar() {
        if (!usuario() || !window.LlaveLocal || !navigator.onLine || window.LlaveLocal.trabajaSinServidor()) return Promise.resolve();
        return unaALaVez(async () => {
            const g = todos()[usuario()];   // dentro del candado: otra pestaña pudo renovarlo recién
            // Con un candidato a medias (la respuesta anterior no llegó) se termina ya, sin esperar al día.
            if (g && !(g.candidatos || []).length && Date.now() - g.emitido < RENOVAR_MS) return;
            const e = await estado();
            if (!e || !e.conSesion || !(await window.LlaveLocal.lista())) return;   // deOtro: conSesion es false
            const anterior = await leer();
            // El mismo candidato en el reintento: si el servidor ya lo adoptó, lo devuelve tal cual.
            let nuevo = (await leerCandidatos())[0];
            if (!nuevo) { nuevo = inventar(); await agregarCandidato(nuevo); }
            const r = await enviar('/sesion/pase', e.csrf, { anterior, nuevo });
            if (r.ok) await guardar((await r.json()).pase);
        });
    }

    // ── Sin sesión y entrado sin servidor: recuperarla ───────────────────────
    let enCurso = null;
    let reanudada = 0;
    function listo(csrf) {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && csrf) meta.setAttribute('content', csrf);
        window.LlaveLocal.conServidor();
        reanudada = Date.now();
        return true;
    }
    function intentar() {
        if (!window.LlaveLocal || !window.LlaveLocal.trabajaSinServidor()) return Promise.resolve(false);
        return unaALaVez(async () => {
            const e = await estado();
            if (!e) return 'sin_red';
            // Otra pestaña ya la recuperó: la cookie es la misma, no hay nada que canjear.
            if (e.conSesion) return listo(e.csrf);
            // Hay otra persona dentro en este equipo: canjear el pase le cerraría su sesión.
            // Como un pase que no sirve: la barra «Volvió la conexión… Entrar».
            if (e.deOtro) return false;
            // Los candidatos y el pase: el que quedó vivo si una respuesta se perdió.
            const probar = [...new Set([...(await leerCandidatos()), await leer()].filter(Boolean))];
            for (const pase of probar) {
                const nuevo = inventar();
                await agregarCandidato(nuevo);   // antes de enviarlo: si la respuesta no llega, es el vivo
                let r = await enviar('/sesion/reanudar', e.csrf, { pase, nuevo }).catch(() => null);
                // 419: el token no era de la cookie que llegó (otra petición sin cookie cambió la sesión
                // de invitado a la vez). No dice nada del pase: token nuevo y UN reintento con el mismo.
                if (r && r.status === 419) {
                    const e2 = await estado();
                    if (!e2) return 'sin_red';
                    if (e2.conSesion) return listo(e2.csrf);
                    if (e2.deOtro) return false;
                    e.csrf = e2.csrf;
                    r = await enviar('/sesion/reanudar', e.csrf, { pase, nuevo }).catch(() => null);
                }
                if (!r) return 'sin_red';
                // 422: ese pase no sirve (gastado, vencido, otra clave) y el servidor no adoptó el
                // propuesto. Un IP bloqueado es 403: no dice nada del pase y se reintenta después.
                if (r.status === 422) { quitarUltimoCandidato(); continue; }
                // IP bloqueado: ahora no se puede entrar, pero los pases siguen guardados para después.
                if (r.status === 403) { quitarUltimoCandidato(); return false; }
                // Falló el servidor (500, 429…): el pase sigue sirviendo, se prueba en el próximo intento.
                if (!r.ok) return 'sin_red';
                const b = await r.json();
                await guardar(b.pase);
                return listo(b.csrf);
            }
            // Ninguno sirve (venció, cambió la clave…): el inicio de sesión dará otro.
            olvidar();
            return false;
        });
    }

    window.Reingreso = {
        reanudar() {
            if (Date.now() - reanudada < RECIEN_MS) return Promise.resolve(true);
            if (!enCurso) enCurso = intentar().catch(() => false).finally(() => { enCurso = null; });
            return enCurso;
        },
    };

    const arrancar = () => { renovar().catch(() => {}); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', arrancar);
    else arrancar();
    // Si al cargar no se pudo (servidor ocupado, red floja) no se espera a la próxima carga
    // completa, que en la app puede tardar el día entero. Con el pase al día no sale nada.
    setInterval(() => { if (!document.hidden) arrancar(); }, REPROBAR_MS);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) arrancar(); });
})();
