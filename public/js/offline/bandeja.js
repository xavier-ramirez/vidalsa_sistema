/**
 * Bandeja de lo que se hace SIN INTERNET — window.Bandeja.
 *
 * Una operación (registrar una salida, cambiar el estado de un equipo, movilizar…) va al MISMO
 * endpoint de siempre, con o sin conexión: si la red no llega, se guarda aquí (IndexedDB
 * `vidalsa_bandeja`) y se manda sola cuando vuelve, en el orden en que se hizo. Cada una lleva
 * su clave (cabecera X-Clave-Operacion, App\Http\Middleware\OperacionUnica): si se corta la
 * red con la respuesta en camino y se manda otra vez, el servidor no la aplica dos veces.
 *
 *   Bandeja.enviar(url, { method, body }, meta) → Promise<{ ok, status, b, enBandeja }>
 *       body = objeto (va como JSON) o FormData (va como formulario, con sus archivos: los
 *       PDF quedan guardados en el equipo hasta que suben). meta = { titulo, tipo, datos }: lo
 *       que se ve en el panel y lo que las pantallas ponen encima de su copia mientras no suba
 *       (datos). Con conexión responde el servidor; sin ella resuelve { enBandeja: true }.
 *   Bandeja.pendientes() → array (síncrono): lo que todavía no subió.
 *   Bandeja.subir() → manda lo pendiente ya.
 *   Bandeja.sinConexion() → sin red, o la copia local no llegó al servidor la última vez.
 *   Bandeja.tomarNumerosNota(n) → los n siguientes números de Nota apartados para este equipo
 *                                  (uno por Nota de la salida), o [] si no alcanzan.
 *   Bandeja.numerosLibres() → cuántos números de Nota apartados le quedan a este equipo.
 *   Bandeja.verNumerosNota(n) → los que tomará la próxima salida, SIN gastarlos (vista previa).
 *   Bandeja.apartarNumeros() → pide al servidor el bloque de números (con conexión).
 *   Evento 'bandeja' en window cada vez que cambia lo pendiente, y 'bandeja-subida' por cada
 *   cosa que el servidor aceptó ({ tipo, datos }): la copia todavía no la trae, y la pantalla
 *   la sigue poniendo encima hasta que llegue.
 *
 * Lo que el servidor rechaza (sin stock, falla abierta, sin permiso…) se queda en ROJO con su
 * motivo: no se vuelve a mandar solo. Desde el panel se puede reintentar o descartar. Un 5xx,
 * un 409 "en curso", la red caída o la sesión cerrada (401/419) se reintentan después, sin tocar
 * el orden.
 *
 * Una bandeja por usuario (meta usuario-id), igual que la copia local.
 *
 * Se guarda CIFRADA con la llave de llave-local.js, archivos incluidos: en el equipo solo queda
 * en claro de quién es, cuándo se hizo y su estado. Sin llave abierta se guarda tal cual antes
 * que perderlo, y se cifra la próxima vez que se lea. Si la sesión se cerró en el servidor
 * (401), lo que se guarda espera aquí como sin internet y sube al volver a entrar.
 */
(function () {
    'use strict';
    if (window.Bandeja) return;

    const DB_NOMBRE = 'vidalsa_bandeja';
    const CABECERA = 'X-Clave-Operacion';
    const RUTA_NOTAS = '/admin/almacen/notas-reservadas';
    // Topes de un envío (ver mandar): hasta la respuesta, sin y con archivos; y de silencio del cuerpo.
    const ESPERA_ENVIO_MS = 30000;
    const ESPERA_ARCHIVOS_MS = 120000;
    const SILENCIO_MS = 15000;
    const RUTA_ANULAR = '/admin/almacen/notas-reservadas/anular';
    const REINTENTO_MS = 30000;

    const usuario = () => (document.querySelector('meta[name="usuario-id"]') || {}).content || '';
    const toast = (m, t) => window.toast && window.toast(m, t);

    // ── IndexedDB: items { clave, u, url, metodo, cuerpo, formulario, titulo, tipo, datos, creado, estado, motivo }
    //    formulario = pares [nombre, valor] de un FormData (los File se guardan tal cual); cuerpo, si no.
    let dbPromesa = null;
    function db() {
        if (!dbPromesa) {
            dbPromesa = new Promise((resolve) => {
                let req;
                try { req = indexedDB.open(DB_NOMBRE, 1); } catch (e) { resolve(null); return; }
                req.onupgradeneeded = () => req.result.createObjectStore('items', { keyPath: 'clave' });
                req.onsuccess = () => resolve(req.result);
                req.onerror = req.onblocked = () => resolve(null);
            });
        }
        return dbPromesa;
    }
    const pedir = (req) => new Promise((ok, mal) => { req.onsuccess = () => ok(req.result); req.onerror = () => mal(req.error); });
    // Sin IndexedDB (ventana privada) la bandeja vive en memoria: se pierde al cerrar.
    const memoria = new Map();
    async function todos() {
        const b = await db();
        if (!b) return Array.from(memoria.values()).filter((it) => it.u === usuario()).sort((a, z) => a.creado - z.creado);
        const guardados = (await pedir(b.transaction('items').objectStore('items').getAll())).filter((r) => r.u === usuario());
        const lista = await Promise.all(guardados.map(abrir));
        // Lo que quedó en claro (de antes del cifrado, o guardado sin llave) se cifra ya.
        for (let i = 0; i < guardados.length; i++) {
            if (!guardados[i].sello && !lista[i].ilegible) await guardarItem(lista[i]);
        }
        return lista.sort((a, z) => a.creado - z.creado);
    }
    async function guardarItem(it) {
        const b = await db();
        if (b) {
            const registro = await sellar(it);   // se cifra ANTES de abrir la transacción
            await pedir(b.transaction('items', 'readwrite').objectStore('items').put(registro));
        } else memoria.set(it.clave, it);
    }

    // ── Cifrado: { clave, u, creado, estado, motivo } en claro; el resto en `sello` y los
    //    archivos del formulario, cada uno cifrado, en `archivos` ─────────────────────────
    const SELLADOS = ['url', 'metodo', 'cuerpo', 'formulario', 'titulo', 'tipo', 'datos'];
    const visible = (it) => ({ clave: it.clave, u: it.u, creado: it.creado, estado: it.estado, motivo: it.motivo });

    async function sellar(it) {
        const llave = window.LlaveLocal;
        if (!llave || !(await llave.lista())) return it;
        const contenido = {};
        SELLADOS.forEach((k) => { contenido[k] = it[k]; });
        const archivos = [];
        if (it.formulario) {
            contenido.formulario = [];
            for (const [k, v] of it.formulario) {
                if (!(v instanceof Blob)) { contenido.formulario.push([k, v]); continue; }
                archivos.push(await llave.cifrarBytes(await v.arrayBuffer()));
                contenido.formulario.push([k, { archivo: archivos.length - 1, nombre: v.name || 'archivo', tipo: v.type }]);
            }
        }
        return Object.assign(visible(it), { sello: await llave.cifrar(contenido), archivos });
    }

    async function abrir(registro) {
        if (!registro.sello) return registro;
        try {
            const llave = window.LlaveLocal;
            const c = await llave.descifrar(registro.sello);
            if (c.formulario) {
                for (const par of c.formulario) {
                    const v = par[1];
                    if (v && typeof v === 'object' && 'archivo' in v) {
                        par[1] = new File([await llave.descifrarBytes(registro.archivos[v.archivo])], v.nombre, { type: v.tipo });
                    }
                }
            }
            return Object.assign(visible(registro), c);
        } catch (e) {
            // No se puede abrir con la llave de ahora: se muestra en rojo y NO se toca lo guardado.
            return Object.assign(visible(registro), {
                estado: 'rechazada', ilegible: true, titulo: 'Cambio guardado sin internet',
                motivo: 'No se puede leer con la llave de ahora. Entra con tu clave para recuperarlo.',
            });
        }
    }
    async function borrarItem(clave) {
        const b = await db();
        if (b) await pedir(b.transaction('items', 'readwrite').objectStore('items').delete(clave));
        else memoria.delete(clave);
    }

    // Las demás pestañas del equipo se enteran de cada cambio: así ponen encima de su copia lo
    // que otra dejó pendiente, y lo nuevo que guarden va detrás de eso.
    const canal = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel('vidalsa-bandeja') : null;
    let cache = [];
    async function refrescar(avisar = true) {
        cache = await todos();
        window.dispatchEvent(new CustomEvent('bandeja', { detail: { pendientes: cache.length } }));
        pintarPanel();
        if (avisar && canal) canal.postMessage('cambio');
    }
    if (canal) canal.onmessage = () => { refrescar(false); };

    const clave = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID()
        : 'op-' + Date.now().toString(16) + '-' + Math.random().toString(16).slice(2, 10);

    // ¿Llegó al servidor lo último que se le preguntó? Lo dicen la copia local (cada 15 s) y
    // lo que manda la propia bandeja.
    let conectado = true;
    function sinConexion() {
        return !navigator.onLine || !conectado;
    }

    function mandar(it, desdeBandeja) {
        const cabeceras = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', [CABECERA]: it.clave };
        // Lo hecho sin internet se guarda como se imprimió: el servidor no le completa la firma
        // RECIBIDO POR (AlmacenController::solicitanteEsQuienRecibe).
        if (desdeBandeja) cabeceras['X-Desde-Bandeja'] = '1';
        // De quién es: si la cookie ya es de otro usuario (equipo compartido), el servidor
        // contesta 401 en vez de aplicarlo a nombre de ese otro (OperacionUnica).
        if (it.u) cabeceras['X-Usuario-Esperado'] = String(it.u);
        let cuerpo;
        if (it.formulario) {
            // Sin Content-Type: el navegador pone el multipart con su separador.
            cuerpo = new FormData();
            it.formulario.forEach(([k, v]) => cuerpo.append(k, v));
        } else {
            cabeceras['Content-Type'] = 'application/json';
            cuerpo = JSON.stringify(it.cuerpo || {});
        }
        // Con tope: en el teléfono un envío puede quedarse colgado (la red conecta y no contesta).
        // Antes la operación dejaba el spinner para siempre y `subiendo` no se soltaba nunca: lo
        // pendiente no volvía a subir. Pasado el tope cuenta como sin red: queda en la bandeja y
        // sube luego con la MISMA clave, así que si el servidor ya lo había hecho no se repite
        // (OperacionUnica). Con archivos (PDF, fotos) el tope es mayor: la subida va antes de la
        // respuesta. Ya contestando, el cuerpo se corta si la red se calla (textoConTope).
        const corta = typeof AbortController === 'function' ? new AbortController() : null;
        const tope = corta ? setTimeout(() => corta.abort(), it.formulario ? ESPERA_ARCHIVOS_MS : ESPERA_ENVIO_MS) : null;
        return window.apiFetch(it.url, { method: it.metodo, headers: cabeceras, body: cuerpo, signal: corta ? corta.signal : undefined })
            .then((r) => {
                clearTimeout(tope);
                return window.jsonConTope(r, SILENCIO_MS, corta).catch(() => ({})).then((b) => ({ r, b }));
            })
            .finally(() => clearTimeout(tope));
    }

    // ── Enviar: al servidor si hay red; si no, a la bandeja ──────────────────
    async function enviar(url, opciones, meta) {
        meta = meta || {};
        const body = opciones && opciones.body;
        const esFormulario = typeof FormData !== 'undefined' && body instanceof FormData;
        const it = {
            clave: clave(), u: usuario(), url, metodo: String((opciones && opciones.method) || 'POST').toUpperCase(),
            cuerpo: esFormulario ? {} : (body || {}),
            // El _token del formulario se queda fuera: cuando suba ya será otro, y apiFetch
            // manda el vigente en la cabecera.
            formulario: esFormulario ? Array.from(body.entries()).filter(([k]) => k !== '_token') : null,
            titulo: meta.titulo || url, tipo: meta.tipo || '',
            datos: meta.datos || null, creado: Date.now(), estado: 'pendiente', motivo: '',
        };
        // meta.marcarDiferido: lo que queda guardado aquí sube con `en_diferido: true`, para
        // que el servidor sepa que no es de ahora (la Auditoría: AlmacenController::comprobarSaldoVisto).
        const diferir = () => {
            if (meta.marcarDiferido && !esFormulario && it.cuerpo && typeof it.cuerpo === 'object') {
                it.cuerpo = Object.assign({}, it.cuerpo, { en_diferido: true });
            }
        };
        // Lo de antes va primero: si quedó algo en la bandeja, esto espera su turno. Leído de la
        // bandeja misma, no de `cache`: recién abierta la página `cache` aún está vacía, y lo que
        // otra pestaña acaba de guardar llega por el canal un instante después. Con `cache`, una
        // operación hecha en ese momento se adelantaba a pendientes más viejas.
        if (sinConexion() || (await todos()).some((x) => x.estado === 'pendiente')) {
            diferir();
            await guardarItem(it);
            await refrescar();
            subir();
            return { ok: false, status: 0, b: {}, enBandeja: true };
        }
        try {
            const { r, b } = await mandar(it);
            conectado = true;
            // La sesión se cerró en el servidor (401, o 419 si ni el token nuevo sirvió): se
            // guarda aquí, sube al volver a entrar, y recién entonces al inicio de sesión.
            if (r.status === 401 || r.status === 419) {
                diferir();
                await guardarItem(it);
                await refrescar();
                window.irAlInicioDeSesion(r);
                return { ok: false, status: 0, b: {}, enBandeja: true };
            }
            return { ok: r.ok, status: r.status, b, enBandeja: false };
        } catch (e) {
            conectado = false;
            diferir();
            await guardarItem(it);
            await refrescar();
            return { ok: false, status: 0, b: {}, enBandeja: true };
        }
    }

    // ── Subir lo pendiente, en orden ─────────────────────────────────────────
    let subiendo = null;
    // Una pestaña a la vez en todo el equipo (navigator.locks): con dos abiertas, las dos subían la
    // misma operación; el servidor no la repetía (OperacionUnica), pero cada una bajaba su Nota.
    // La que espera el candado lee la bandeja al entrar, ya sin lo que la otra subió.
    function subir() {
        const ahora = () => (navigator.locks ? navigator.locks.request('vidalsa-bandeja-subir', subirAhora) : subirAhora());
        if (!subiendo) subiendo = ahora().finally(() => { subiendo = null; });
        return subiendo;
    }
    async function subirAhora() {
        if (!navigator.onLine) return;
        let subidos = 0, rechazados = 0, sinSesion = null;
        for (const it of (await todos()).filter((x) => x.estado === 'pendiente')) {
            let res;
            try { res = await mandar(it, true); } catch (e) { conectado = false; break; }   // sin red: luego
            conectado = true;
            const { r, b } = res;
            if (r.ok) {
                await borrarItem(it.clave);
                // Fuera ya de lo que se pone encima: la copia que llega ahora la trae aplicada
                // y, si siguiera aquí hasta el final de la tanda, se restaría dos veces.
                cache = cache.filter((x) => x.clave !== it.clave);
                subidos++;
                window.dispatchEvent(new CustomEvent('bandeja-subida', { detail: { tipo: it.tipo, datos: it.datos } }));
                if (window.descargarNotas) window.descargarNotas(b);
            } else if (r.status === 401 || r.status === 419) {
                sinSesion = r;                                             // sube al volver a entrar
                break;
            } else if (r.status >= 500 || r.headers.get('X-Operacion-En-Curso')) {
                break;                                                     // reintento luego
            } else {
                rechazados++;
                await guardarItem(Object.assign({}, it, { estado: 'rechazada', motivo: motivoDe(b) }));
            }
        }
        await refrescar();
        // Las salidas que subieron gastaron números apartados: se repone el bloque.
        if (subidos && apartaNumeros()) apartarNumeros();
        if (subidos) toast(subidos === 1 ? 'Se subió 1 cambio hecho sin internet.' : 'Se subieron ' + subidos + ' cambios hechos sin internet.', 'success');
        if (rechazados) toast(rechazados === 1 ? '1 cambio no se pudo aplicar: revísalo en la bandeja.' : rechazados + ' cambios no se pudieron aplicar: revísalos en la bandeja.', 'error');
        if (sinSesion) window.irAlInicioDeSesion(sinSesion);
    }
    function motivoDe(b) {
        if (b && b.errors) return Object.values(b.errors).map((a) => [].concat(a).join(' ')).join(' ');
        return (b && b.message) || 'El servidor no lo aceptó.';
    }

    async function reintentar(c) {
        const it = cache.find((x) => x.clave === c);
        if (!it || it.ilegible) return;
        // Clave nueva: la vieja quedó guardada en el servidor con su rechazo.
        await borrarItem(c);
        await guardarItem(Object.assign({}, it, { clave: clave(), estado: 'pendiente', motivo: '' }));
        await refrescar();
        subir();
    }
    // Una salida con Nota apartada ya tiene su papel impreso: al descartarla, ese número queda
    // ANULADO en el servidor (no vuelve a la lista: saldría otro papel con el mismo número).
    // Sin red, la anulación espera en la bandeja como cualquier otra operación.
    async function descartar(c) {
        const it = cache.find((x) => x.clave === c);
        await borrarItem(c);
        await refrescar();
        const nums = it ? apartados(it) : [];
        if (nums.length) {
            toast((nums.length > 1 ? 'Las Notas ' + nums.join(', ') + ' quedan ANULADAS: si se imprimieron, esos papeles ya no valen.'
                : 'La Nota ' + nums[0] + ' queda ANULADA: si se imprimió, ese papel ya no vale.'), 'warning');
            nums.forEach((n) => enviar(RUTA_ANULAR, { method: 'POST', body: { numero: n } }, { titulo: 'Anular Nota ' + n, tipo: 'anular-nota' }));
        }
    }
    // Los números apartados que lleva una salida: el de su Nota y, si pasó de 20 materiales, los
    // de las siguientes (numeros_nota_extra, ver NotasReservadas::tomarVarias).
    function apartados(it) {
        const c = it.cuerpo || {};
        return [c.numero_nota_reservado].concat(c.numeros_nota_extra || []).filter(Boolean);
    }

    // ── Números de Nota apartados para este equipo (App\Support\NotasReservadas) ─
    function dispositivo() {
        try {
            let d = localStorage.getItem('vidalsa_dispositivo');
            if (!d) { d = clave(); localStorage.setItem('vidalsa_dispositivo', d); }
            return d;
        } catch (e) { return ''; }
    }
    const claveNumeros = () => 'vidalsa_notas_' + usuario();
    // Los números apartados de otro usuario que usó este equipo se borran: no le sirven a nadie
    // más y, si vuelve, el servidor le devuelve los suyos (apartarNumeros).
    function borrarNumerosDeOtros() {
        try {
            Object.keys(localStorage).forEach((k) => {
                if (k.indexOf('vidalsa_notas_') === 0 && k !== claveNumeros() && k !== claveTomados()) localStorage.removeItem(k);
            });
        } catch (e) { /* sin almacenamiento */ }
    }
    function numeros() {
        try { return JSON.parse(localStorage.getItem(claveNumeros()) || '[]'); } catch (e) { return []; }
    }
    // Solo quien ya apartó alguna vez (almacén con permiso de mover) los repone solo.
    function apartaNumeros() {
        try { return localStorage.getItem(claveNumeros()) !== null; } catch (e) { return false; }
    }
    function guardarNumeros(lista) {
        try { localStorage.setItem(claveNumeros(), JSON.stringify(lista)); } catch (e) { /* sin almacenamiento */ }
    }
    // Los recién tomados (número → cuándo), mientras la salida que los lleva llega a la bandeja o
    // al servidor. Sin esto, otra pestaña que reponía la lista (apartarNumeros) en ese momento los
    // volvía a poner libres: el servidor todavía no los conoce como usados ni la bandeja los lleva,
    // y la siguiente salida salía con el mismo número de Nota.
    const TOMADOS_MS = 10 * 60 * 1000;
    const claveTomados = () => 'vidalsa_notas_tomados_' + usuario();
    function tomadosRecientes() {
        let m = {};
        try { m = JSON.parse(localStorage.getItem(claveTomados()) || '{}') || {}; } catch (e) { m = {}; }
        const vivos = {};
        Object.keys(m).forEach((n) => { if (Date.now() - m[n] < TOMADOS_MS) vivos[n] = m[n]; });
        return vivos;
    }
    function anotarTomados(lista) {
        const m = tomadosRecientes();
        lista.forEach((n) => { m[n] = Date.now(); });
        try { localStorage.setItem(claveTomados(), JSON.stringify(m)); } catch (e) { /* sin almacenamiento */ }
    }
    // Los libres según el servidor, menos los que ya lleva algo de la bandeja que no subió.
    function apartarNumeros() {
        const d = dispositivo();
        if (!d || sinConexion()) return Promise.resolve();
        return window.apiFetch(RUTA_NOTAS, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
            body: JSON.stringify({ dispositivo: d }),
        }).then((r) => (r.ok ? r.json() : null)).then((b) => {
            if (!b || !Array.isArray(b.numeros)) return;
            // Fuera los que ya lleva algo de la bandeja: una salida pendiente, o una Nota
            // descartada cuya anulación todavía no subió (el servidor aún la da por libre, y
            // volvería a la lista: dos papeles con el mismo número).
            const usados = new Set([].concat(...cache.map((it) => (it.tipo === 'anular-nota'
                ? [it.cuerpo && it.cuerpo.numero] : apartados(it))), Object.keys(tomadosRecientes())).filter(Boolean));
            guardarNumeros(b.numeros.filter((n) => !usados.has(n)));
        }).catch(() => {});
    }
    // Los `cuantos` siguientes (una salida de más de 20 materiales lleva una Nota por cada 20),
    // o ninguno si no alcanzan: medio juego de números dejaría papeles sin el suyo.
    function tomarNumerosNota(cuantos) {
        const lista = numeros();
        if (lista.length < cuantos) return [];
        const tomados = lista.splice(0, cuantos);
        guardarNumeros(lista);
        anotarTomados(tomados);
        return tomados;
    }

    window.Bandeja = {
        enviar, subir, sinConexion, tomarNumerosNota, apartarNumeros,
        numerosLibres: () => numeros().length,
        verNumerosNota: (cuantos) => numeros().slice(0, cuantos),
        // Una petición de la pantalla se quedó sin respuesta antes de que la copia lo notara
        // (WiFi conectado sin salida: navigator.onLine sigue en true hasta 2 min). Lo siguiente
        // va ya a la bandeja; la próxima respuesta del servidor lo vuelve a poner en true.
        marcarSinConexion: () => { conectado = false; },
        pendientes: () => cache.slice(),
    };

    // ── Panel flotante (#outboxTray, en estructura_base) ─────────────────────
    const $ = (id) => document.getElementById(id);
    function pintarPanel() {
        const tray = $('outboxTray');
        if (!tray) return;
        if (!cache.length) {
            tray.style.display = 'none';
            $('outboxTrayPanel').style.display = 'none';
            return;
        }
        const esc = window.escapeHtml;
        tray.style.display = 'block';
        $('outboxTrayCount').textContent = cache.length;
        const hayRojo = cache.some((it) => it.estado === 'rechazada');
        $('outboxTrayBtn').style.background = hayRojo ? '#dc2626' : '#0067b1';
        const BTN = 'border-radius:6px;padding:4px 9px;font-size:11px;font-weight:700;cursor:pointer;';
        $('outboxTrayList').innerHTML = cache.map((it) => {
            const rojo = it.estado === 'rechazada';
            const nums = apartados(it), numero = nums.join(', ');
            // La Nota armada en este equipo se vuelve a bajar mientras la salida no suba
            // (impresora que falló, archivo perdido): bajarNota.
            const btnNota = it.datos && it.datos.nota
                ? '<button data-nota="' + esc(it.clave) + '" style="background:#fff;color:#0067b1;border:1px solid #0067b1;' + BTN + '">Nota</button>' : '';
            const botones = (rojo || btnNota)
                ? '<div style="display:flex;gap:8px;margin-top:6px;">' + btnNota
                    + (rojo && !it.ilegible ? '<button data-reintentar="' + esc(it.clave) + '" style="background:#0067b1;color:#fff;border:none;' + BTN + '">Reintentar</button>' : '')
                    + (rojo ? '<button data-descartar="' + esc(it.clave) + '" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;' + BTN + '">Descartar</button>' : '')
                    + '</div>'
                : '';
            const avisoNota = rojo && numero
                ? '<div style="font-size:11px;color:#92400e;margin-top:3px;">Reintentar la registra con la Nota ' + esc(numero) + '; descartarla ANULA ' + (nums.length > 1 ? 'esas Notas' : 'esa Nota') + '.</div>'
                : '';
            return '<div style="padding:11px 14px;border-bottom:1px solid #f1f5f9;">'
                + '<div style="font-size:12.5px;font-weight:700;color:#1e293b;">' + esc(it.titulo) + '</div>'
                + '<div style="font-size:11.5px;font-weight:700;color:' + (rojo ? '#dc2626' : '#0067b1') + ';margin-top:3px;">'
                + esc(rojo ? 'No se aplicó · ' + it.motivo : 'Por subir') + '</div>' + avisoNota + botones + '</div>';
        }).join('');
    }
    document.addEventListener('click', (e) => {
        const t = e.target;
        if (!t.closest) return;
        if (t.closest('#outboxTrayBtn')) {
            const p = $('outboxTrayPanel');
            p.style.display = p.style.display === 'none' ? 'block' : 'none';
            return;
        }
        if (t.closest('#outboxTraySubir')) { subir(); return; }
        const r = t.closest('[data-reintentar]');
        if (r) { reintentar(r.getAttribute('data-reintentar')); return; }
        const d = t.closest('[data-descartar]');
        if (d) { descartar(d.getAttribute('data-descartar')); return; }
        const n = t.closest('[data-nota]');
        if (n) { bajarNota(n.getAttribute('data-nota')); return; }
        const panel = $('outboxTrayPanel');
        if (panel && panel.style.display === 'block' && !t.closest('#outboxTray')) panel.style.display = 'none';
    });

    function bajarNota(c) {
        const it = cache.find((x) => x.clave === c);
        const datos = it && it.datos && it.datos.nota;
        if (!datos) return;
        // Quien la arma (nota_entrega_local.js) se carga con Almacén.
        if (!window.NotaEntregaLocal) { toast('Abre Almacén para volver a bajar la Nota ' + datos.numero + '.', 'warning'); return; }
        const nums = window.NotaEntregaLocal.numeros(datos).join(', ');
        window.NotaEntregaLocal.generar(datos)
            .then((blob) => window.descargarBlob(blob, window.NotaEntregaLocal.archivo(datos)))
            .catch(() => toast('No se pudo armar la Nota ' + nums + ' en este equipo.', 'error'));
    }

    // ── La cola del modo sin conexión anterior (IndexedDB vidalsa_offline) ────
    // Lo que quedó sin subir en un equipo con la versión vieja (cambio de estado o
    // movilización de equipos) pasa a la bandeja con los endpoints de siempre, y esa base se
    // borra. La movilización vieja guardaba el id del frente; el endpoint pide el nombre, que
    // venía en su rótulo («Movilizar N equipo(s) → NOMBRE»).
    const DB_VIEJA = 'vidalsa_offline';
    function heredarColaVieja() {
        return new Promise((listo) => {
            let req;
            try { req = indexedDB.open(DB_VIEJA); } catch (e) { listo(); return; }
            req.onupgradeneeded = () => req.transaction.abort();   // no existía: nada que heredar
            req.onerror = req.onblocked = () => listo();
            req.onsuccess = () => {
                const vieja = req.result;
                const borrar = () => { vieja.close(); try { indexedDB.deleteDatabase(DB_VIEJA); } catch (e) { /* queda para otra vez */ } };
                if (!vieja.objectStoreNames.contains('outbox')) { borrar(); listo(); return; }
                pedir(vieja.transaction('outbox').objectStore('outbox').getAll()).then(async (items) => {
                    for (const it of items || []) {
                        const n = aItemNuevo(it);
                        if (n) await guardarItem(n);
                    }
                    borrar();
                }).catch(() => vieja.close()).then(listo);
            };
        });
    }
    function aItemNuevo(it) {
        const p = it.payload || {};
        const base = { clave: clave(), u: usuario(), titulo: it.label || '', creado: it.created || Date.now(), estado: 'pendiente', motivo: '' };
        if (it.status === 'synced') return null;
        if (it.action === 'estado' && p.id_equipo) {
            return Object.assign(base, {
                url: '/admin/equipos/' + Number(p.id_equipo) + '/status', metodo: 'PATCH', cuerpo: { status: p.status },
                tipo: 'estado', datos: { id_equipo: Number(p.id_equipo), status: p.status },
            });
        }
        const destino = String(it.label || '').split('→ ')[1];
        if (it.action === 'movilizar' && Array.isArray(p.ids) && destino) {
            return Object.assign(base, {
                url: '/admin/equipos/bulk-mobilize', metodo: 'POST', cuerpo: { ids: p.ids, destination: destino.trim(), generar_pdf: false },
                tipo: 'movilizar', datos: { ids: p.ids, id_frente_destino: Number(p.id_frente_destino) },
            });
        }
        return null;
    }

    // ── Cuándo se sube: al abrir, al volver la red, cuando la copia vuelve a llegar al
    //    servidor y, mientras quede algo, cada 30 s. ─────────────────────────────
    window.addEventListener('online', () => subir());
    window.addEventListener('copia-local', (e) => {
        if (!e.detail || !e.detail.estado || !e.detail.estado.listo) return;
        conectado = !!e.detail.estado.conectado;
        if (conectado && cache.length) subir();
    });
    setInterval(() => { if (!document.hidden && cache.some((x) => x.estado === 'pendiente')) subir(); }, REINTENTO_MS);
    const arrancar = () => {
        // Que el navegador no borre por su cuenta la bandeja ni la copia (falta de espacio; en
        // iPhone, Safari borra lo de un sitio que no se abre en 7 días si no está instalado).
        try { if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => {}); } catch (e) {}
        borrarNumerosDeOtros();
        return heredarColaVieja().then(refrescar).then(() => { if (cache.length) subir(); });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', arrancar);
    else arrancar();
})();
