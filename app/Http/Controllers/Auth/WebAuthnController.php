<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\WebAuthnCredential;
use App\Models\Usuario;
use App\Models\BloqueoIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class WebAuthnController extends Controller
{
    private const RP_NAME = 'Vidalsa Sistema';

    /**
     * Vida útil del challenge de login (segundos). Se anuncia al cliente como
     * expires_in en loginOptions(): webauthn.js deriva de ahí cuándo descartar
     * su challenge pre-cargado (con margen), así el umbral vive en UN solo sitio.
     */
    private const LOGIN_CHALLENGE_TTL = 600;

    /**
     * Marca de sesión que abre la ventana para registrar una huella: la pone
     * LoginController al entrar CON CLAVE y dura REGISTRO_TTL. Sin ella, quien tuviera
     * una sesión ajena (una PC sin bloquear, una cookie robada) podía dejarse una huella
     * suya para entrar cuando quisiera, sin saber la clave.
     */
    public const SESION_REGISTRO = 'webauthn_registro_hasta';
    public const REGISTRO_TTL = 600;

    /** Vida del challenge de registro (el lector espera 60 s; margen para leer el dedo). */
    private const REGISTRO_CHALLENGE_TTL = 300;

    // ─── REGISTRO (usuario ya autenticado) ───────────────────────────────

    public function registerOptions(Request $request)
    {
        if (! $this->ventanaDeRegistro($request)) {
            return $this->sinVentanaDeRegistro();
        }

        $user = $request->user();
        $challenge = random_bytes(32);
        Cache::put($this->claveRegistro($request), base64_encode($challenge), self::REGISTRO_CHALLENGE_TTL);

        $rpId = $this->getRpId($request);

        return response()->json([
            'rp' => [
                'name' => self::RP_NAME,
                'id'   => $rpId,
            ],
            'user' => [
                'id'          => base64_encode((string) $user->ID_USUARIO),
                'name'        => $user->CORREO_ELECTRONICO,
                'displayName' => $user->NOMBRE_COMPLETO,
            ],
            'challenge'            => base64_encode($challenge),
            'pubKeyCredParams'     => [
                ['type' => 'public-key', 'alg' => -7],   // ES256
                ['type' => 'public-key', 'alg' => -257],  // RS256
            ],
            'timeout'              => 60000,
            'authenticatorSelection' => [
                'authenticatorAttachment' => 'platform',
                'userVerification'        => 'required',
                // 'preferred' y no 'discouraged': con 'discouraged' Android la guarda como credencial
                // antigua, fuera del gestor de llaves de acceso, y esa no da la llave PRF: la huella
                // no servía nunca sin internet (webauthn.js · SIN_PRF_KEY).
                'residentKey'             => 'preferred',
            ],
            'attestation' => 'none',
        ]);
    }

    public function register(Request $request)
    {
        $request->validate([
            'credential_id'     => 'required|string',
            'public_key_spki'   => 'required|string',
            'client_data_json'  => 'required|string',
            'nombre_dispositivo' => 'nullable|string|max:150',
        ]);

        if (! $this->ventanaDeRegistro($request)) {
            return $this->sinVentanaDeRegistro();
        }

        $challenge = base64_decode((string) Cache::pull($this->claveRegistro($request)));
        if (!$challenge) {
            return response()->json(['error' => "Challenge expirado.\nIntente de nuevo."], 422);
        }

        // Lo mismo que login(): la respuesta tiene que ser de una creación hecha en ESTE
        // sitio con el challenge que se acaba de dar, no una llave armada a mano.
        $clientData = json_decode((string) base64_decode($request->input('client_data_json')), true);
        if (! $this->clientDataValido($request, $clientData, 'webauthn.create', $challenge)) {
            return response()->json(['error' => 'Registro biométrico no válido.'], 422);
        }

        $credentialId = $request->input('credential_id');
        // Una huella ya registrada a OTRA persona no se reasigna (antes updateOrCreate se
        // la quitaba con solo conocer su ID, que es público).
        if (WebAuthnCredential::where('credential_id', $credentialId)->where('ID_USUARIO', '!=', $request->user()->ID_USUARIO)->exists()) {
            return response()->json(['error' => 'Esa huella ya está registrada.'], 422);
        }

        $spkiBytes    = base64_decode($request->input('public_key_spki'));

        if (!$spkiBytes || strlen($spkiBytes) < 32) {
            return response()->json(['error' => 'Llave pública inválida.'], 422);
        }

        $pem = $this->spkiToPem($spkiBytes);
        $pubKey = openssl_pkey_get_public($pem);
        if (!$pubKey) {
            return response()->json(['error' => 'No se pudo procesar la llave pública.'], 422);
        }

        $user = $request->user();

        WebAuthnCredential::updateOrCreate(
            ['credential_id' => $credentialId],
            [
                'ID_USUARIO'         => $user->ID_USUARIO,
                'public_key_pem'     => $pem,
                'nombre_dispositivo' => $request->input('nombre_dispositivo', 'Dispositivo móvil'),
                'counter'            => 0,
                'created_at'         => now(),
            ]
        );
        // Una huella por entrada con clave.
        $request->session()->forget(self::SESION_REGISTRO);

        return response()->json(['success' => true, 'message' => 'Huella registrada correctamente.']);
    }

    /**
     * IDs de las huellas que el usuario YA tiene registradas. El teléfono guarda los suyos
     * en localStorage, y ese almacén se puede perder (limpieza de Chrome por espacio, iPhone
     * con la app en la pantalla de inicio, entrar por otra dirección): sin ellos la app
     * creía que no había huella y volvía a pedir vincularla. Tras entrar con clave, el
     * teléfono los recupera de aquí en vez de registrar otra. Solo IDs públicos: sin la
     * llave privada, que nunca sale del teléfono, no sirven para entrar.
     */
    public function misCredenciales(Request $request)
    {
        return response()->json([
            'credential_ids' => WebAuthnCredential::where('ID_USUARIO', $request->user()->ID_USUARIO)
                ->orderByDesc('created_at')
                ->pluck('credential_id')
                ->values(),
        ]);
    }

    // ─── AUTENTICACIÓN (usuario NO autenticado) ──────────────────────────

    public function loginOptions(Request $request)
    {
        $request->validate(['credential_ids' => 'required|array|min:1']);

        $credentials = WebAuthnCredential::whereIn('credential_id', $request->input('credential_ids'))->get();

        if ($credentials->isEmpty()) {
            // `code` es una MARCA EXPLÍCITA de "el servidor miró y de verdad no están".
            // El cliente solo borra las credenciales del teléfono cuando ve esta marca:
            // sin ella, cualquier 404 pasajero (rutas recacheándose durante un despliegue,
            // el móvil pegándole a otro host, un proxy devolviendo su propia página de
            // error) borraba la huella de todos y obligaba a registrarla de cero.
            return response()->json([
                'error' => 'No se encontraron credenciales registradas.',
                'code'  => 'sin_credenciales',
            ], 404);
        }

        $challenge = random_bytes(32);
        // issued_at da al challenge un TTL propio (ver login()): el cliente lo
        // mantiene pre-cargado entre refreshes y no debe firmar uno condenado.
        $request->session()->put('webauthn_login_challenge', [
            'bytes'     => $challenge,
            'issued_at' => now()->timestamp,
        ]);

        $rpId = $this->getRpId($request);

        $allowCredentials = $credentials->map(fn ($c) => [
            'type' => 'public-key',
            'id'   => $c->credential_id,
        ])->values()->toArray();

        return response()->json([
            'challenge'        => base64_encode($challenge),
            'timeout'          => 60000,
            'rpId'             => $rpId,
            'allowCredentials' => $allowCredentials,
            'userVerification' => 'required',
            'expires_in'       => self::LOGIN_CHALLENGE_TTL,
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'credential_id'     => 'required|string',
            'authenticator_data' => 'required|string',
            'client_data_json'  => 'required|string',
            'signature'         => 'required|string',
        ]);

        $ip = $request->ip();
        $equipo = BloqueoIp::equipo($request);

        // Equipo o IP bloqueados (los mismos que el login con clave, ver BloqueoIp)
        if ($motivo = BloqueoIp::motivoBloqueo($ip, $equipo)) {
            return response()->json(['error' => $motivo], 403);
        }

        // Rate limiting por equipo: por IP frenaba a toda la oficina por lo que hacía uno.
        // Sin cookie de equipo (ver BloqueoIp::equipo), por IP.
        $throttleKey = 'webauthn|' . ($equipo ?? $ip);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return response()->json(['error' => "Demasiados intentos. Intente en {$seconds} segundos."], 429);
        }

        // TTL explícito (LOGIN_CHALLENGE_TTL), independiente de la vida de la
        // sesión. El cliente descarta los suyos antes (expires_in menos margen),
        // así que un challenge pre-cargado vigente siempre pasa este umbral.
        $challengeData = $request->session()->pull('webauthn_login_challenge');
        $challenge = is_array($challengeData) ? ($challengeData['bytes'] ?? null) : null;
        if (!$challenge || (now()->timestamp - ($challengeData['issued_at'] ?? 0)) > self::LOGIN_CHALLENGE_TTL) {
            return response()->json(['error' => "Challenge expirado.\nRecargue la página."], 422);
        }

        $credential = WebAuthnCredential::where('credential_id', $request->input('credential_id'))->first();
        if (!$credential) {
            RateLimiter::hit($throttleKey);
            return response()->json(['error' => 'Credencial no encontrada.'], 401);
        }

        // Verificar clientDataJSON
        $clientDataJson = base64_decode($request->input('client_data_json'));
        if (! $this->clientDataValido($request, json_decode($clientDataJson, true), 'webauthn.get', $challenge)) {
            RateLimiter::hit($throttleKey);
            return response()->json(['error' => 'Verificación biométrica no válida.'], 401);
        }

        // Verificar firma
        $authenticatorData = base64_decode($request->input('authenticator_data'));

        // El teléfono dice en estos datos (firmados) para qué sitio es y si comprobó a la
        // persona: bit UP (tocó) y bit UV (huella, cara o PIN del teléfono). Se pide UV
        // ('required') pero hasta aquí no se miraba: una llave que solo pide tocarla, sin
        // comprobar quién, también entraba.
        if (strlen($authenticatorData) < 37
            || ! hash_equals(hash('sha256', $this->getRpId($request), true), substr($authenticatorData, 0, 32))
            || (ord($authenticatorData[32]) & 0x05) !== 0x05) {
            RateLimiter::hit($throttleKey);
            return response()->json(['error' => 'Verificación biométrica no válida.'], 401);
        }
        $clientDataHash    = hash('sha256', $clientDataJson, true);
        $signedData        = $authenticatorData . $clientDataHash;
        $signature         = base64_decode($request->input('signature'));

        $pubKey = openssl_pkey_get_public($credential->public_key_pem);
        if (!$pubKey) {
            return response()->json(['error' => 'Error procesando la credencial.'], 500);
        }

        $valid = openssl_verify($signedData, $signature, $pubKey, OPENSSL_ALGO_SHA256);

        if ($valid !== 1) {
            RateLimiter::hit($throttleKey);
            BloqueoIp::registrarFallo($ip, $equipo, 'huella:' . $credential->credential_id);
            return response()->json(['error' => 'Verificación biométrica fallida.'], 401);
        }

        // Actualizar counter (replay protection)
        $newCounter = unpack('N', substr($authenticatorData, 33, 4))[1] ?? 0;
        if ($newCounter > 0 && $newCounter <= $credential->counter) {
            return response()->json(['error' => 'Posible ataque de replay detectado.'], 401);
        }
        $credential->counter = $newCounter;
        $credential->save();

        // ─── Iniciar sesión (replica LoginController::login) ─────────
        $user = Usuario::find($credential->ID_USUARIO);
        if (!$user) {
            return response()->json(['error' => 'Usuario no encontrado.'], 401);
        }

        if ($user->ESTATUS === 'INACTIVO') {
            return response()->json(['error' => "Usuario inactivo.\nContacte al administrador."], 403);
        }

        Auth::login($user);
        // Lo mismo que el login con clave, también la marca COOKIE_SESION_PREVIA: sin ella,
        // entrar con huella —la vía normal en el teléfono— no dejaba constancia de que aquí
        // hubo sesión y el día que se venciera el login no explicaba nada.
        LoginController::abrirSesion($request, $user);

        RateLimiter::clear($throttleKey);
        // Descuenta los fallos de esta huella y los de la clave de la misma persona.
        BloqueoIp::registrarExito($ip, $equipo, 'huella:' . $credential->credential_id, Str::lower($user->CORREO_ELECTRONICO));

        // route() y no URLs a mano: el LoginController resuelve el mismo destino igual,
        // y con rutas literales un cambio en routes/web.php dejaba el login biométrico
        // apuntando a una URL inexistente sin que nada avisara.
        $redirect = $user->REQUIERE_CAMBIO_CLAVE ? route('password.change') : route('menu');

        // clave_v igual que en el login con contraseña, pero aquí sirve para lo contrario:
        // la huella NO prueba que el usuario sepa la clave actual, así que el cliente la
        // usa para TIRAR el candado de acceso sin internet si ya no corresponde. Cambiar
        // la clave ya borra las huellas (Usuario::establecerClave); esto queda de respaldo.
        return response()->json([
            'success'  => true,
            'redirect' => $redirect,
            'clave_v'  => $user->claveVersion(),
            'usuario'  => $user->ID_USUARIO,
        ] + $this->llavePublica($credential->public_key_pem));
    }

    /**
     * La llave pública de la huella (es pública: solo sirve para COMPROBAR una firma). Con
     * ella el teléfono cuyo lector no da la llave PRF comprueba el dedo él mismo para entrar
     * sin internet (webauthn.js · firmaValida, llave-local.js · modo 'equipo').
     * alg: el número COSE con que firma (-7 ES256, -257 RS256), como en pubKeyCredParams.
     */
    private function llavePublica(string $pem): array
    {
        $det = ($k = openssl_pkey_get_public($pem)) ? openssl_pkey_get_details($k) : null;
        if (!$det || !in_array($det['type'], [OPENSSL_KEYTYPE_EC, OPENSSL_KEYTYPE_RSA], true)) {
            return [];
        }
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $det['key']));
        return [
            'llave_publica' => base64_encode($der),
            'alg'           => $det['type'] === OPENSSL_KEYTYPE_EC ? -7 : -257,
        ];
    }

    // ─── Helpers ─────────────────────────────────────────────────────────

    private function ventanaDeRegistro(Request $request): bool
    {
        return (int) $request->session()->get(self::SESION_REGISTRO, 0) >= now()->timestamp;
    }

    /**
     * Dónde espera el challenge de registro: en la caché, por usuario, y NO en la sesión. Al
     * entrar, la app hace varias peticiones a la vez (pantallas guardadas, copia local) y la
     * que termina después de register-options guardaba la sesión que había leído ANTES, sin el
     * challenge: el registro daba «Challenge expirado». Pedir la huella al entrar, sin modal
     * (24-11-2026), cae justo en ese momento.
     */
    private function claveRegistro(Request $request): string
    {
        // Uno por usuario: dos teléfonos de la misma persona registrando en el mismo segundo
        // se pisarían y el primero tendría que reintentar (raro y sin daño).
        return 'webauthn_registro_challenge:' . $request->user()->ID_USUARIO;
    }

    private function sinVentanaDeRegistro()
    {
        return response()->json(['error' => 'Para activar la huella, vuelva a entrar con su clave.'], 403);
    }

    /** clientDataJSON del navegador: tipo de operación, challenge dado y origen de este sitio. */
    private function clientDataValido(Request $request, mixed $clientData, string $tipo, string $challenge): bool
    {
        return is_array($clientData)
            && ($clientData['type'] ?? '') === $tipo
            && hash_equals(rtrim(strtr(base64_encode($challenge), '+/', '-_'), '='), (string) ($clientData['challenge'] ?? ''))
            && ($clientData['origin'] ?? '') === $request->getSchemeAndHttpHost();
    }

    /**
     * Dominio al que quedan atadas las huellas.
     *
     * Por defecto es el host de la petición, que funciona mientras se entre SIEMPRE por
     * la misma URL. Con dos formas de llegar (con y sin www, un dominio nuevo, una IP)
     * las credenciales se parten en dos juegos incompatibles. config/webauthn.php permite
     * fijarlo al dominio registrable para que deje de depender de por dónde entren.
     */
    private function getRpId(Request $request): string
    {
        $fijado = config('webauthn.rp_id');

        return is_string($fijado) && $fijado !== '' ? $fijado : $request->getHost();
    }

    private function spkiToPem(string $spkiDer): string
    {
        $base64 = base64_encode($spkiDer);
        $pem    = "-----BEGIN PUBLIC KEY-----\n";
        $pem   .= chunk_split($base64, 64, "\n");
        $pem   .= "-----END PUBLIC KEY-----\n";
        return $pem;
    }
}
