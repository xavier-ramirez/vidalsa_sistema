/**
 * WebAuthn (huella/biometría) para Vidalsa PWA.
 * Registro: tras login con contraseña, pregunta si activar huella (debeOfrecerRegistro).
 * Login: desde la pantalla de inicio, autenticación biométrica sin contraseña.
 *
 * El teléfono sabe que tiene huella por los IDs guardados en localStorage. Ese almacén se
 * puede perder (Chrome lo limpia si falta espacio, el iPhone separa el de la app de la
 * pantalla de inicio, entrar por otra dirección es otro almacén) y entonces la app volvía
 * a pedir vincular la huella aunque siguiera registrada: en el servidor había usuarios con
 * la misma huella registrada hasta 8 veces. Ahora, tras entrar con clave, los IDs se
 * RECUPERAN del servidor (sin preguntar nada) y solo se pregunta si de verdad no hay.
 *
 * SIN SERVIDOR: al leer el dedo se pide también la extensión PRF (una llave que el lector
 * solo entrega tras la huella). Al registrarla (prepararSinServidor) y entrando con servidor,
 * llave-local.js envuelve con ella la llave de los datos guardados; sin servidor, esa misma
 * lectura los abre
 * (autenticarSinServidor). Si el lector de un TELÉFONO no da PRF (Samsung Pass), se usa el modo
 * 'equipo' de llave-local.js: el teléfono comprueba él mismo la firma del dedo con la llave
 * pública de la huella (firmaValida) y abre con una llave suya que no se puede sacar. Se prepara
 * al registrar la huella o al entrar con ella y con internet (el servidor manda la llave pública).
 */
const VidalsaWebAuthn = (() => {
    const STORAGE_KEY = 'vidalsa_webauthn_creds';
    // Los IDs se recuperaron del servidor y aún no se probaron en ESTE teléfono: pueden
    // ser de otro. Se borra la marca con el primer acceso con huella que funcione.
    const SIN_VERIFICAR_KEY = 'vidalsa_webauthn_sin_verificar';
    // Los recuperados resultaron ser de otro teléfono: el próximo login con clave pregunta
    // por vincular ESTE (sin volver a recuperarlos, que sería un ciclo).
    const VINCULAR_ESTE_KEY = 'vidalsa_webauthn_vincular_este';
    // "Ahora no": {ID_USUARIO: fecha}. No se vuelve a preguntar en NO_PREGUNTAR_DIAS.
    const NO_PREGUNTAR_KEY = 'vidalsa_webauthn_no_preguntar';
    const NO_PREGUNTAR_DIAS = 30;
    // La huella entró con servidor y el lector NO dio la llave PRF: con ella no se puede entrar
    // sin internet (en Android, las registradas con residentKey 'discouraged' no la dan). El
    // próximo login con clave la cambia por una nueva, UNA sola vez (CAMBIO_PRF_KEY): si la
    // nueva tampoco la da, el teléfono no tiene PRF y no se vuelve a pedir.
    // En un teléfono casi nunca hace falta: sin PRF entra el modo 'equipo' (llave-local.js) y
    // con eso puedeSinServidor() ya es true, así que no se pide cambiarla.
    const SIN_PRF_KEY = 'vidalsa_webauthn_sin_prf';
    const CAMBIO_PRF_KEY = 'vidalsa_webauthn_cambio_prf';

    // localStorage puede no existir o fallar (modo privado): nada de esto debe tumbar el login.
    function leer(clave) { try { return localStorage.getItem(clave); } catch { return null; } }
    function escribir(clave, valor) { try { localStorage.setItem(clave, valor); } catch { /* sin almacén */ } }
    function quitar(clave) { try { localStorage.removeItem(clave); } catch { /* sin almacén */ } }

    // Pide al navegador que NO limpie el almacén de esta app por falta de espacio. Si no
    // lo concede (o no existe la API) no pasa nada: la recuperación del servidor lo cubre.
    function pedirPersistencia() {
        try {
            if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => {});
        } catch { /* sin API */ }
    }

    function soportado() {
        return !!(window.PublicKeyCredential && navigator.credentials);
    }

    async function plataformaDisponible() {
        if (!soportado()) return false;
        try {
            return await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
        } catch { return false; }
    }

    function getCredIds() {
        try {
            return JSON.parse(leer(STORAGE_KEY) || '[]');
        } catch { return []; }
    }

    function saveCredIds(nuevos) {
        const ids = getCredIds();
        nuevos.forEach((id) => { if (id && !ids.includes(id)) ids.push(id); });
        escribir(STORAGE_KEY, JSON.stringify(ids));
        pedirPersistencia();
    }

    function base64UrlToBytes(b64) {
        const padded = b64.replace(/-/g, '+').replace(/_/g, '/');
        const bin = atob(padded);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        return bytes;
    }

    // Las claves de evalByCredential van en base64url sin relleno.
    function bytesToBase64Url(bytes) {
        return bytesToBase64(bytes).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    // PRF para cada credencial (su sal, guardada en llave-local.js). null sin LlaveLocal.
    function extensionPrf(allowCredentials) {
        if (!window.LlaveLocal || !allowCredentials || !allowCredentials.length) return null;
        const porCredencial = {};
        allowCredentials.forEach((c) => {
            porCredencial[bytesToBase64Url(c.id)] = { first: window.LlaveLocal.salHuella(bytesToBase64(c.id)) };
        });
        return { prf: { evalByCredential: porCredencial } };
    }
    function resultadoPrf(assertion) {
        try {
            const r = assertion.getClientExtensionResults().prf;
            return (r && r.results && r.results.first) || null;
        } catch { return null; }
    }

    // ¿La lectura del dedo la firmó de verdad esta huella, para este sitio y este reto? Lo
    // mismo que comprueba el servidor (WebAuthnController::login), hecho en el teléfono para
    // el modo 'equipo'. entrada = { rpId, spki (base64 DER), alg (-7 ES256 | -257 RS256) }.
    async function firmaValida(assertion, reto, entrada) {
        try {
            const r = assertion.response;
            const datos = JSON.parse(new TextDecoder().decode(r.clientDataJSON));
            if (datos.type !== 'webauthn.get' || datos.origin !== location.origin) return false;
            if (datos.challenge !== bytesToBase64Url(reto)) return false;
            const ad = new Uint8Array(r.authenticatorData);
            const rp = new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(entrada.rpId || location.hostname)));
            if (ad.length < 37 || rp.some((b, i) => ad[i] !== b)) return false;
            if ((ad[32] & 0x05) !== 0x05) return false;   // dedo puesto (UP) y verificado (UV)
            const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', r.clientDataJSON));
            const firmado = new Uint8Array(ad.length + hash.length);
            firmado.set(ad); firmado.set(hash, ad.length);
            const der = base64UrlToBytes(entrada.spki);
            if (Number(entrada.alg) === -257) {
                const k = await crypto.subtle.importKey('spki', der, { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' }, false, ['verify']);
                return await crypto.subtle.verify('RSASSA-PKCS1-v1_5', k, r.signature, firmado);
            }
            const k = await crypto.subtle.importKey('spki', der, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['verify']);
            return await crypto.subtle.verify({ name: 'ECDSA', hash: 'SHA-256' }, k, firmaEcdsaCruda(new Uint8Array(r.signature)), firmado);
        } catch { return false; }
    }
    // WebAuthn da la firma ECDSA en DER; WebCrypto la quiere cruda (r || s, 32 + 32 bytes).
    function firmaEcdsaCruda(der) {
        let i = 2;
        if (der[1] & 0x80) i += der[1] & 0x7f;
        const parte = () => {
            const largo = der[i + 1];
            let v = der.slice(i + 2, i + 2 + largo);
            i += 2 + largo;
            while (v.length > 32 && v[0] === 0) v = v.slice(1);
            const out = new Uint8Array(32);
            out.set(v, 32 - v.length);
            return out;
        };
        const r = parte(), sv = parte();
        const cruda = new Uint8Array(64);
        cruda.set(r); cruda.set(sv, 32);
        return cruda;
    }
    // Abre lo guardado con una lectura del dedo ya hecha, por PRF o por el modo 'equipo'.
    async function abrirConLectura(assertion, reto, prf) {
        const cred = bytesToBase64(new Uint8Array(assertion.rawId));
        if (prf && await window.LlaveLocal.abrirConHuella(cred, prf)) return true;
        const local = window.LlaveLocal.huellasLocales([cred])[0];
        return !!(local && local.modo === 'equipo' && await firmaValida(assertion, reto, local)
            && await window.LlaveLocal.abrirConEquipo(cred));
    }

    function bytesToBase64(bytes) {
        let bin = '';
        const u8 = new Uint8Array(bytes);
        for (let i = 0; i < u8.length; i++) bin += String.fromCharCode(u8[i]);
        return btoa(bin);
    }

    // El CSRF y las cabeceras de AJAX/JSON las pone window.apiFetch (dom_helpers.js).

    // Texto del error, venga con la clave que venga. El servidor no es uniforme: estas
    // rutas responden con `error`, pero los handlers globales de bootstrap/app.php y el
    // middleware de sesión usan `message`. Leer solo una era ver "Error de autenticación"
    // genérico en vez del motivo real; y renombrar en el servidor rompería el contrato
    // del endpoint móvil, que ya está publicado.
    function textoError(datos, porDefecto) {
        return (datos && (datos.error || datos.message)) || porDefecto;
    }

    // ¿La respuesta es realmente JSON? Un redirect a /login o una página de error
    // vienen como text/html y NO se deben pasar a res.json().
    function esJson(res) {
        return (res.headers.get('content-type') || '').includes('application/json');
    }

    // Una respuesta redirigida, 419/422 o no-JSON = sesión/CSRF caducada: el servidor
    // sirvió el HTML del login (o un redirect a él) en vez de JSON. Es un fallo
    // TRANSITORIO, no un error del usuario: recargamos para que el siguiente intento
    // tenga sesión y challenge frescos, en vez de mostrar el error de JSON.parse
    // sobre HTML ("Unexpected token '<'"). Los errores reales (401/403/429) vienen
    // como JSON y NO entran aquí: caen abajo y se muestran al usuario.
    function esRespuestaDeSesion(res) {
        return res.redirected || res.status === 419 || res.status === 422 || !esJson(res);
    }

    // ─── REGISTRO ────────────────────────────────────────────────────

    // opts.sinGesto: se llama al cargar la página, sin que la persona haya tocado nada. Android
    // muestra igual el lector de huella; Safari (iPhone) no lo deja sin un toque y lo rechaza al
    // instante: entonces devuelve 'sin-gesto' para que quien llama ofrezca un botón. Cancelar
    // el lector de verdad tarda más y sigue devolviendo false. Sin gesto, un fallo de red o del
    // servidor no saca alert (nadie lo pidió) y devuelve 'error': no es un «Ahora no».
    async function registrar(opts) {
        const sinGesto = !!(opts && opts.sinGesto);
        const fallo = (msg) => {
            if (sinGesto) { console.warn('Huella: ' + msg); return 'error'; }
            (window.avisar || alert)(msg);
            return false;
        };
        if (!(await plataformaDisponible())) {
            return fallo('Este dispositivo no soporta autenticación biométrica.');
        }

        // Sal de la llave PRF de esta huella (la credencial aún no tiene id: se le asigna al nacer).
        const salRegistro = crypto.getRandomValues(new Uint8Array(32));
        let options;
        try {
            const res = await window.apiFetch('/webauthn/register-options', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' }
            });
            if (esRespuestaDeSesion(res)) { window.location.reload(); return false; }
            options = await res.json();
            if (!res.ok) throw new Error(textoError(options, 'Error obteniendo opciones'));
        } catch (e) {
            return fallo('Error al preparar el registro biométrico: ' + e.message);
        }

        const publicKey = {
            challenge:        base64UrlToBytes(options.challenge),
            rp:               options.rp,
            user: {
                id:          base64UrlToBytes(options.user.id),
                name:        options.user.name,
                displayName: options.user.displayName
            },
            pubKeyCredParams:       options.pubKeyCredParams,
            timeout:                options.timeout,
            authenticatorSelection: options.authenticatorSelection,
            attestation:            options.attestation,
            // PRF desde el registro: varios lectores (los de llave de seguridad y Windows
            // Hello) solo la dan después si la credencial nació con ella. Con `eval` el que
            // pueda la da ya aquí (ver prepararSinServidor). Sin PRF no pasa nada: la huella
            // sigue entrando con servidor.
            extensions:             { prf: { eval: { first: salRegistro } } }
        };

        let credential;
        const t0 = Date.now();
        try {
            credential = await navigator.credentials.create({ publicKey });
        } catch (e) {
            if (sinGesto && e && e.name === 'NotAllowedError' && Date.now() - t0 < 1000) return 'sin-gesto';
            return false;
        }

        const spkiKey = credential.response.getPublicKey();
        if (!spkiKey) {
            return fallo('El navegador no soporta getPublicKey(). Actualice el navegador.');
        }

        const body = {
            credential_id:      bytesToBase64(new Uint8Array(credential.rawId)),
            public_key_spki:    bytesToBase64(new Uint8Array(spkiKey)),
            client_data_json:   bytesToBase64(new Uint8Array(credential.response.clientDataJSON)),
            nombre_dispositivo: detectarDispositivo()
        };

        try {
            const res = await window.apiFetch('/webauthn/register', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            if (esRespuestaDeSesion(res)) { window.location.reload(); return false; }
            const data = await res.json();
            if (!res.ok) throw new Error(textoError(data, 'Error al registrar'));
            saveCredIds([body.credential_id]);
            // Recién registrada en ESTE teléfono: ni dudas ni recordatorios pendientes.
            quitar(SIN_VERIFICAR_KEY);
            quitar(VINCULAR_ESTE_KEY);
            const rpId = options.rp && options.rp.id;
            if (await prepararSinServidor(credential, body.credential_id, rpId, salRegistro)) quitar(SIN_PRF_KEY);
            else if (window.LlaveLocal && window.LlaveLocal.envolverConEquipo
                && await window.LlaveLocal.envolverConEquipo(body.credential_id, rpId, body.public_key_spki, algDe(credential))) quitar(SIN_PRF_KEY);
            return true;
        } catch (e) {
            return fallo('Error al guardar la huella: ' + e.message);
        }
    }

    // La huella recién registrada sirve YA para entrar sin internet: lo guardado en el equipo se
    // envuelve ahora con su llave PRF (antes hacía falta entrar una vez con ella y con internet,
    // y quien siempre entra con la clave nunca la tenía sin red). La llave sale del propio
    // registro si el lector la da; si no, se lee el dedo una vez más aquí (sin servidor: solo
    // hace falta la llave PRF, no una firma que verificar). Sin PRF (enabled false) no se pide
    // nada. Si no sale, la huella se prepara al entrar con ella y con internet, como antes.
    // El número COSE con que firma la huella recién creada (-7 ES256 por defecto).
    function algDe(credential) {
        try { return credential.response.getPublicKeyAlgorithm(); } catch { return -7; }
    }

    async function prepararSinServidor(credential, cred, rpId, sal) {
        if (!window.LlaveLocal || !window.LlaveLocal.envolverConHuella) return false;
        try {
            const ext = credential.getClientExtensionResults().prf || {};
            let prf = ext.results && ext.results.first;
            if (!prf && ext.enabled === true) {
                const porCredencial = {};
                porCredencial[bytesToBase64Url(new Uint8Array(credential.rawId))] = { first: sal };
                const a = await navigator.credentials.get({ publicKey: {
                    challenge:        crypto.getRandomValues(new Uint8Array(32)),
                    rpId:             rpId || location.hostname,
                    allowCredentials: [{ type: 'public-key', id: credential.rawId }],
                    userVerification: 'required',
                    timeout:          60000,
                    extensions:       { prf: { evalByCredential: porCredencial } },
                } });
                prf = resultadoPrf(a);
            }
            return prf ? await window.LlaveLocal.envolverConHuella(cred, rpId || location.hostname, sal, prf) : false;
        } catch { return false; }   // canceló o el lector no la da: queda para la próxima con red
    }

    // ─── AUTENTICACIÓN ───────────────────────────────────────────────

    // publicKey pre-cargado (challenge) para abrir el lector de huella SIN esperar
    // la red al tocar el botón. El servidor solo consume el challenge cuando llega
    // POST /webauthn/login (pull() en WebAuthnController::login): una cancelación
    // del lector lo deja válido, así que el precache se CONSERVA hasta consumirse
    // o reemplazarse por un refresh. Ver iniciarPrecarga() / autenticar().
    let _precachedPublicKey = null;
    let _precachedAt = 0;        // timestamp del último prefetch exitoso
    let _prefetchEnCurso = null; // promesa del fetch en vuelo (deduplica llamadas)
    let _precargaIniciada = false;
    // Pausa los refreshes mientras el lector está abierto: un refresh reemplazaría
    // en la sesión el challenge que el usuario está firmando en ese momento.
    let _autenticando = false;

    // Vigencia del precache: el servidor anuncia el TTL del challenge en
    // expires_in (WebAuthnController::loginOptions) y aquí se descuenta un margen
    // para no firmar uno a punto de vencer. El fallback aplica si el servidor
    // aún no manda expires_in.
    const PRECACHE_MARGEN_MS   = 2 * 60 * 1000;
    const PRECACHE_FALLBACK_MS = 8 * 60 * 1000;
    let _precacheMaxMs = PRECACHE_FALLBACK_MS;
    // Muy por debajo de cualquier SESSION_LIFETIME razonable: cada refresh además
    // mantiene viva la sesión guest que guarda el challenge.
    const REFRESH_MS       = 4 * 60 * 1000;
    const FETCH_TIMEOUT_MS = 6000;  // /webauthn/login-options
    const LOGIN_TIMEOUT_MS = 10000; // /webauthn/login

    // fetch con límite de tiempo: en redes malas evita esperas indefinidas. El
    // llamador convierte el abort/fallo de red en 'SIN_CONEXION'.
    function _fetchConTimeout(url, opts, ms) {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), ms);
        return window.apiFetch(url, { ...opts, signal: ctrl.signal }).finally(() => clearTimeout(timer));
    }

    // Pide /webauthn/login-options y arma el objeto publicKey listo para
    // navigator.credentials.get(). Devuelve null si la sesión caducó (recarga en curso).
    //
    // `silencioso` = la llamada viene de la precarga de fondo, no de que el usuario
    // tocara el botón. En ese caso NUNCA se borran las credenciales: un fallo del que
    // el usuario ni se entera no puede dejarlo sin huella (ver el 404 más abajo).
    async function _obtenerPublicKey(silencioso) {
        const credIds = getCredIds();
        if (!credIds.length) throw new Error('NO_CREDENTIALS');

        let resOpt;
        try {
            resOpt = await _fetchConTimeout('/webauthn/login-options', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ credential_ids: credIds })
            }, FETCH_TIMEOUT_MS);
        } catch {
            throw new Error('SIN_CONEXION');
        }
        // Sesión/CSRF caducada o HTML del login servido en vez de JSON → recargar, pero
        // solo si lo pidió el usuario: la precarga de fondo recargaba el login mientras
        // escribía la clave (un proxy con su página de error al desplegar, un portal wifi).
        // OJO: se comprueba ANTES de res.json() para no parsear "<!DOCTYPE...".
        if (esRespuestaDeSesion(resOpt)) {
            if (!silencioso) window.location.reload();
            return null;
        }
        if (resOpt.status === 404) {
            // Borrar aquí es IRREVERSIBLE: deja al usuario sin huella y obligado a
            // registrarla de cero. Así que solo se borra cuando se cumplen las DOS cosas:
            //   1) el intento lo pidió el usuario (no la precarga de fondo), y
            //   2) el servidor marcó explícitamente `code: 'sin_credenciales'`.
            // Sin la marca, un 404 puede ser pasajero — rutas recacheándose en pleno
            // despliegue, el móvil pegándole a otro host, o un proxy metiendo su página
            // de error — y eso borraba la huella de TODOS con cada actualización.
            let esBorradoReal = false;
            if (!silencioso) {
                try {
                    esBorradoReal = (await resOpt.clone().json()).code === 'sin_credenciales';
                } catch { esBorradoReal = false; }
            }
            if (esBorradoReal) quitar(STORAGE_KEY);
            throw new Error('NO_CREDENTIALS');
        }
        const options = await resOpt.json();
        if (!resOpt.ok) throw new Error(textoError(options, 'Error obteniendo opciones'));

        // Derivar la vigencia del TTL real del servidor (fuente única de verdad).
        if (typeof options.expires_in === 'number' && options.expires_in > 0) {
            _precacheMaxMs = Math.max(options.expires_in * 1000 - PRECACHE_MARGEN_MS, 60000);
        }

        return {
            challenge:        base64UrlToBytes(options.challenge),
            timeout:          options.timeout,
            rpId:             options.rpId,
            allowCredentials: options.allowCredentials.map(c => ({ type: c.type, id: base64UrlToBytes(c.id) })),
            userVerification: options.userVerification
        };
    }

    // Pre-carga/refresca el challenge. Deduplica: si ya hay un fetch en vuelo,
    // devuelve esa misma promesa (autenticar() la espera en vez de duplicar).
    // Sin retry propio: los fallos transitorios los curan el intervalo de
    // REFRESH_MS, el evento 'online', el visibilitychange y, en último caso,
    // el fetch de respaldo al tocar el botón.
    function _precargar(silencioso) {
        if (_prefetchEnCurso) return _prefetchEnCurso;
        _prefetchEnCurso = _obtenerPublicKey(silencioso)
            .then(pk => {
                if (pk) {
                    _precachedPublicKey = pk;
                    _precachedAt = Date.now();
                }
                return pk;
            })
            .finally(() => { _prefetchEnCurso = null; });
        return _prefetchEnCurso;
    }

    // Variante para llamadas en segundo plano (intervalo/eventos): nunca revienta.
    // No corre con el lector abierto NI con la pestaña oculta — el servidor guarda
    // UN solo challenge por sesión, y un refresh desde una pestaña de fondo
    // pisaría el que otra pestaña visible está por firmar.
    function _precargarSilencioso() {
        if (_autenticando || document.hidden) return;
        // silencioso=true: este fallo se traga con el catch de abajo, así que no puede
        // tener efectos destructivos. Es la llamada que borraba la huella en cada
        // despliegue sin que el usuario tocara nada.
        _precargar(true).catch(() => {});
    }

    // Las precargas de después (intervalo, 'online', volver a la pestaña) van DETRÁS del token del
    // login (window.precalentarLogin, inicio_sesion.blade.php): con la cookie de invitado ya vencida
    // (dura SESSION_LIFETIME) salían las dos sin cookie, cada una creaba su sesión y la última pisaba
    // a la otra. Fuera del login no existe y precarga directo.
    function _precargarTrasToken() {
        // Con un inicio de sesión con clave en marcha, no: su respuesta pisaría la cookie (otra
        // sesión de invitado). Solo aquí: el re-primado tras un intento de huella fallido
        // (finally de autenticar) corre con _loginEnCurso todavía puesto por ese mismo intento.
        if (_autenticando || document.hidden || window._loginEnCurso) return;
        const antes = window.precalentarLogin ? window.precalentarLogin() : null;
        Promise.resolve(antes).catch(() => {}).then(_precargarSilencioso);
    }

    function _precacheVigente() {
        return !!_precachedPublicKey && (Date.now() - _precachedAt) < _precacheMaxMs;
    }

    // Punto de entrada del LOGIN: prefetch inmediato + refresh periódico +
    // re-prefetch al recuperar conexión o volver a primer plano (justo cuando el
    // usuario va a tocar el botón). Idempotente. El layout (estructura_base)
    // también carga este módulo para el REGISTRO de huella y NO debe llamar esto:
    // solo lo invoca inicio_sesion.blade.php.
    function iniciarPrecarga() {
        if (_precargaIniciada) return;
        _precargaIniciada = true;

        _precargarSilencioso();   // la primera ya va detrás del token (el login la llama tras primerToken)
        setInterval(_precargarTrasToken, REFRESH_MS);
        window.addEventListener('online', _precargarTrasToken);
        document.addEventListener('visibilitychange', () => {
            // Al volver a primer plano (el intervalo no corre oculto), re-primar
            // solo si ya tocaría — sin esto cada alt-tab dispararía un POST
            // aunque el challenge precargado siga vigente.
            if (document.visibilityState === 'visible' && Date.now() - _precachedAt > REFRESH_MS) {
                _precargarTrasToken();
            }
        });
    }

    async function autenticar() {
        _autenticando = true;
        try {
            // Un refresh EN VUELO ya está reemplazando el challenge de la sesión
            // en el servidor: firmar el precache viejo garantizaría "Challenge no
            // coincide" + hit del rate-limiter. Se espera ese resultado (acotado
            // por FETCH_TIMEOUT_MS) y se firma el challenge vigente.
            let publicKey = null;
            if (_prefetchEnCurso) {
                publicKey = await _prefetchEnCurso.catch(() => null);
            }
            // Usa el challenge pre-cargado (lector instantáneo). NO se anula aquí:
            // el servidor solo lo consume en POST /webauthn/login, así que una
            // cancelación del lector lo deja listo para el siguiente toque.
            if (!publicKey) publicKey = _precacheVigente() ? _precachedPublicKey : null;
            if (!publicKey) {
                // Solo si los refreshes llevan rato fallando o nunca corrieron.
                if (!navigator.onLine) throw new Error('SIN_CONEXION'); // fallo rápido, sin colgarse
                publicKey = await _precargar(); // acotado por FETCH_TIMEOUT_MS
                if (!publicKey) return; // sesión caducada → recargando
            }

            let assertion;
            const ext = extensionPrf(publicKey.allowCredentials);
            try {
                assertion = await navigator.credentials.get({ publicKey: ext ? { ...publicKey, extensions: ext } : publicKey });
            } catch {
                // Con IDs recuperados del servidor y nunca probados aquí, que el lector no
                // encuentre la huella casi siempre es porque son de OTRO teléfono. Se
                // descartan y el próximo login con clave pregunta por vincular este. (Si fue
                // una cancelación de verdad, lo peor es registrar una huella más.)
                if (leer(SIN_VERIFICAR_KEY)) {
                    quitar(STORAGE_KEY);
                    quitar(SIN_VERIFICAR_KEY);
                    escribir(VINCULAR_ESTE_KEY, '1');
                    throw new Error('HUELLA_DE_OTRO_TELEFONO');
                }
                throw new Error('USER_CANCELLED');
            }

            const body = {
                credential_id:      bytesToBase64(new Uint8Array(assertion.rawId)),
                authenticator_data: bytesToBase64(new Uint8Array(assertion.response.authenticatorData)),
                client_data_json:   bytesToBase64(new Uint8Array(assertion.response.clientDataJSON)),
                signature:          bytesToBase64(new Uint8Array(assertion.response.signature))
            };

            _precachedPublicKey = null;
            _precachedAt = 0;
            const prf = resultadoPrf(assertion);

            let res;
            try {
                res = await _fetchConTimeout('/webauthn/login', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body)
                }, LOGIN_TIMEOUT_MS);
            } catch {
                // Timeout o bajón de red con el POST ya despachado: el botón no
                // debe quedarse en "Verificando...". El dedo ya se leyó: si su llave
                // abre lo guardado en el equipo, se entra sin servidor sin pedirlo otra vez.
                if (window.LlaveLocal && await abrirConLectura(assertion, publicKey.challenge, prf)) return { sinServidor: true };
                throw new Error('SIN_CONEXION');
            }
            // 419 (CSRF/sesión), 422 (challenge expirado o vencido por el TTL de
            // 10 min del servidor) y una respuesta redirigida/no-JSON (HTML del
            // login servido en vez de JSON) son fallos TRANSITORIOS de sesión, no
            // errores del usuario. En vez de mostrar el críptico "Unexpected
            // token '<'" del JSON.parse sobre el HTML, recargamos para que el
            // siguiente toque genere un challenge fresco. Los errores reales
            // (401/403/429) sí caen abajo y se muestran.
            if (esRespuestaDeSesion(res)) { window.location.reload(); return; }
            const data = await res.json();
            if (!res.ok) throw new Error(textoError(data, 'Error de autenticación'));
            if (data && data.success) {
                quitar(SIN_VERIFICAR_KEY); // la huella SÍ es de este teléfono
                if (prf) { window.LlaveLocal.huellaPreparada(body.credential_id, publicKey.rpId, prf); quitar(SIN_PRF_KEY); }
                else {
                    if (ext) escribir(SIN_PRF_KEY, '1');   // se pidió y el lector no la dio
                    // Sin PRF: el teléfono comprobará él mismo el dedo (modo 'equipo').
                    if (window.LlaveLocal && data.llave_publica) window.LlaveLocal.huellaSinPrfPreparada(body.credential_id, publicKey.rpId, data.llave_publica, data.alg);
                }
            }
            return data;
        } finally {
            _autenticando = false;
            // Re-primar si el challenge quedó consumido/vencido (el POST de login
            // lo consume en el servidor; una cancelación del lector lo deja
            // intacto y no dispara nada). Tras un login EXITOSO la página
            // redirige y este POST extra se descarta — costo asumido a cambio
            // de no mantener un flag más.
            if (!_precacheVigente()) _precargarSilencioso();
        }
    }

    function tieneCredenciales() {
        return getCredIds().length > 0;
    }

    // ¿Puede entrar con huella SIN servidor? Solo con una huella de este teléfono cuya llave
    // ya quedó guardada (al registrarla o al entrar con ella y con internet): por PRF o, en un
    // teléfono sin PRF, por el modo 'equipo'.
    function huellasSinServidor() {
        return window.LlaveLocal ? window.LlaveLocal.huellasLocales(getCredIds()) : [];
    }
    function puedeSinServidor() {
        return huellasSinServidor().length > 0;
    }

    // Entrar con huella sin servidor: el reto es local (nadie lo comprueba), lo que importa es
    // la llave PRF, que el lector solo da tras leer el dedo. true = lo guardado quedó abierto.
    async function autenticarSinServidor() {
        const locales = huellasSinServidor();
        if (!locales.length) throw new Error('SIN_CONEXION');
        const porCredencial = {};
        locales.filter((l) => l.salt).forEach((l) => { porCredencial[bytesToBase64Url(base64UrlToBytes(l.cred))] = { first: l.salt }; });
        const reto = crypto.getRandomValues(new Uint8Array(32));
        const publicKey = {
            challenge:        reto,
            rpId:             locales[0].rpId,
            allowCredentials: locales.map((l) => ({ type: 'public-key', id: base64UrlToBytes(l.cred) })),
            userVerification: 'required',
            timeout:          60000,
        };
        if (Object.keys(porCredencial).length) publicKey.extensions = { prf: { evalByCredential: porCredencial } };
        let assertion;
        try {
            assertion = await navigator.credentials.get({ publicKey });
        } catch {
            throw new Error('USER_CANCELLED');
        }
        if (!(await abrirConLectura(assertion, reto, resultadoPrf(assertion)))) throw new Error('HUELLA_NO_ABRE');
        return { sinServidor: true };
    }

    function detectarDispositivo() {
        const ua = navigator.userAgent;
        if (/iPhone/i.test(ua)) return 'iPhone';
        if (/iPad/i.test(ua))   return 'iPad';
        if (/Android/i.test(ua)) {
            const match = ua.match(/;\s*([^;)]+)\s*Build/);
            return match ? match[1].trim() : 'Android';
        }
        return 'Dispositivo';
    }

    // ─── ¿OFRECER EL REGISTRO? (tras entrar con clave) ────────────────
    // Devuelve true solo si hay que mostrar "Activar acceso con huella". Antes se mostraba
    // con solo no ver IDs en localStorage, y "Ahora no" no se recordaba.
    async function debeOfrecerRegistro(idUsuario) {
        // La huella de este teléfono no sirve sin internet (SIN_PRF_KEY): se cambia una sola vez.
        if (leer(SIN_PRF_KEY) && !leer(CAMBIO_PRF_KEY) && !puedeSinServidor()) {
            escribir(CAMBIO_PRF_KEY, '1');
            return true;
        }
        if (tieneCredenciales()) return false;
        if (leer(VINCULAR_ESTE_KEY)) return true; // los recuperados no eran de este teléfono

        // 1) ¿El servidor ya tiene huellas de este usuario? Se recuperan sin preguntar.
        try {
            const res = await window.apiFetch('/webauthn/mis-credenciales', { headers: { Accept: 'application/json' } });
            if (res.ok && esJson(res)) {
                const ids = (await res.json()).credential_ids || [];
                if (ids.length) {
                    saveCredIds(ids);
                    escribir(SIN_VERIFICAR_KEY, '1');
                    return false;
                }
            }
        } catch { /* sin red: se decide con lo que hay en el teléfono */ }

        // 2) No hay ninguna: se pregunta, salvo que haya dicho "Ahora no" hace poco.
        try {
            const fecha = (JSON.parse(leer(NO_PREGUNTAR_KEY) || '{}') || {})[idUsuario];
            if (fecha && Date.now() - fecha < NO_PREGUNTAR_DIAS * 86400000) return false;
        } catch { /* valor dañado: se pregunta */ }
        return true;
    }

    // "Ahora no": no volver a preguntar a este usuario en este teléfono por NO_PREGUNTAR_DIAS.
    function noPreguntarPorAhora(idUsuario) {
        let mapa = {};
        try { mapa = JSON.parse(leer(NO_PREGUNTAR_KEY) || '{}') || {}; } catch { mapa = {}; }
        mapa[idUsuario] = Date.now();
        escribir(NO_PREGUNTAR_KEY, JSON.stringify(mapa));
        quitar(VINCULAR_ESTE_KEY);
    }

    // El submit del login espera la precarga que ya iba en vuelo (ver inicio_sesion.blade.php).
    const precargaEnVuelo = () => _prefetchEnCurso || Promise.resolve();
    return { soportado, plataformaDisponible, registrar, autenticar, autenticarSinServidor, puedeSinServidor, iniciarPrecarga, precargaEnVuelo, tieneCredenciales, debeOfrecerRegistro, noPreguntarPorAhora };
})();
