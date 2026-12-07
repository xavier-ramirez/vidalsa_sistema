<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Models\WebAuthnCredential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\MySqlTestCase;

/**
 * Entrar con huella devuelve la llave PÚBLICA de esa huella (llave_publica + alg). Con ella el
 * teléfono cuyo lector no da la llave PRF (Samsung Pass) comprueba el dedo él mismo para entrar
 * sin internet (webauthn.js · firmaValida, llave-local.js · modo 'equipo'). Se firma de verdad,
 * con una llave P-256 de prueba, como lo haría el lector. Corre en la transacción de la prueba.
 */
class WebAuthnLlavePublicaTest extends MySqlTestCase
{
    /**
     * Par P-256 SOLO de prueba (fijo: openssl_pkey_new necesita un openssl.cnf que en Windows
     * no siempre está). No abre nada: la huella de la prueba vive en la transacción.
     */
    private const LLAVE_PRIVADA = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgO1AM/f7eDeu9/Jo3
LZS/YwfSxvAOVuK9towFUorxODmhRANCAAQ0OESqEqDRB80P5Q52WmdavnkLD+7U
yI9EoGx7kkt0OPDQzVuB+zLwCQ2S4EWfGMV0xwGkb/1FzaI1HJU0Di6P
-----END PRIVATE KEY-----
PEM;

    public function test_entrar_con_huella_devuelve_su_llave_publica_y_el_algoritmo(): void
    {
        $privada = openssl_pkey_get_private(self::LLAVE_PRIVADA);
        $pem = openssl_pkey_get_details($privada)['key'];
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));

        $u = $this->usuario();
        $cred = 'PRUEBA-' . Str::random(16);
        WebAuthnCredential::create([
            'ID_USUARIO' => $u->ID_USUARIO, 'credential_id' => $cred, 'public_key_pem' => $pem,
            'nombre_dispositivo' => 'Android', 'counter' => 0, 'created_at' => now(),
        ]);

        $opciones = $this->postJson('/webauthn/login-options', ['credential_ids' => [$cred]])->assertOk()->json();
        $clientData = json_encode([
            'type'      => 'webauthn.get',
            'challenge' => rtrim(strtr($opciones['challenge'], '+/', '-_'), '='),
            'origin'    => rtrim(url('/'), '/'),
        ]);
        // rpIdHash · flags (UP + UV) · contador 1
        $authData = hash('sha256', $opciones['rpId'], true) . chr(0x05) . pack('N', 1);
        openssl_sign($authData . hash('sha256', $clientData, true), $firma, $privada, OPENSSL_ALGO_SHA256);

        $this->postJson('/webauthn/login', [
            'credential_id'      => $cred,
            'authenticator_data' => base64_encode($authData),
            'client_data_json'   => base64_encode($clientData),
            'signature'          => base64_encode($firma),
        ])->assertOk()->assertJson([
            'success'       => true,
            'llave_publica' => base64_encode($der),
            'alg'           => -7,
        ]);
    }

    /**
     * El teléfono firma si comprobó a la persona (bit UV) y para qué sitio es (rpIdHash). Una
     * firma válida sin UV (llave que solo pide tocarla) o de otro sitio no entra.
     */
    public function test_sin_huella_comprobada_o_de_otro_sitio_no_entra(): void
    {
        $privada = openssl_pkey_get_private(self::LLAVE_PRIVADA);
        $pem = openssl_pkey_get_details($privada)['key'];
        $u = $this->usuario();
        $cred = 'PRUEBA-' . Str::random(16);
        WebAuthnCredential::create([
            'ID_USUARIO' => $u->ID_USUARIO, 'credential_id' => $cred, 'public_key_pem' => $pem,
            'nombre_dispositivo' => 'Android', 'counter' => 0, 'created_at' => now(),
        ]);

        $intentar = function (callable $authData) use ($cred, $privada) {
            $opciones = $this->postJson('/webauthn/login-options', ['credential_ids' => [$cred]])->assertOk()->json();
            $clientData = json_encode([
                'type'      => 'webauthn.get',
                'challenge' => rtrim(strtr($opciones['challenge'], '+/', '-_'), '='),
                'origin'    => rtrim(url('/'), '/'),
            ]);
            $datos = $authData($opciones['rpId']);
            openssl_sign($datos . hash('sha256', $clientData, true), $firma, $privada, OPENSSL_ALGO_SHA256);

            return $this->postJson('/webauthn/login', [
                'credential_id'      => $cred,
                'authenticator_data' => base64_encode($datos),
                'client_data_json'   => base64_encode($clientData),
                'signature'          => base64_encode($firma),
            ]);
        };

        $intentar(fn ($rp) => hash('sha256', $rp, true) . chr(0x01) . pack('N', 1))->assertStatus(401);       // solo tocó
        $intentar(fn ($rp) => hash('sha256', 'otro.sitio', true) . chr(0x05) . pack('N', 2))->assertStatus(401); // otro sitio
        $this->assertGuest();
        $intentar(fn ($rp) => hash('sha256', $rp, true) . chr(0x05) . pack('N', 3))->assertOk();                // huella comprobada
        $this->assertAuthenticatedAs($u);
    }

    /** Usuario de prueba creado DESDE CERO (nunca replicate) y solo dentro de la transacción. */
    private function usuario(): Usuario
    {
        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO'       => 'PRUEBA HUELLA',
            'CORREO_ELECTRONICO'    => 'prueba.huella.' . strtolower(Str::random(8)) . '@local.test',
            'PASSWORD_HASH'         => Hash::make('Clave#123456'),
            'ID_ROL'                => DB::table('roles')->value('ID_ROL'),
            'NIVEL_ACCESO_EQUIPOS'  => 1,
            'NIVEL_ACCESO_ALMACEN'  => 1,
            'ESTATUS'               => 'ACTIVO',
            'REQUIERE_CAMBIO_CLAVE' => 0,
            'PERMISOS'              => '',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        return Usuario::find($id);
    }
}
