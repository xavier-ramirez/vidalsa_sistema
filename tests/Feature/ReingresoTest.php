<?php

namespace Tests\Feature;

use App\Support\PaseReingreso;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Pase de reingreso (PaseReingreso, ReingresoController): quien entró sin conexión vuelve a
 * tener sesión al volver el servidor sin pasar por el inicio de sesión. Un solo uso, y no
 * sirve con otra clave, desactivado, con cambio de clave pendiente o vencido.
 */
class ReingresoTest extends MySqlTestCase
{
    public function test_el_pase_se_pide_con_sesion(): void
    {
        $this->postJson('/sesion/pase')->assertUnauthorized();
    }

    public function test_el_pase_abre_la_sesion_y_entrega_otro(): void
    {
        $usuario = $this->superAdminGlobal();
        $pase = $this->paseDe($usuario);

        $r = $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertOk()->assertJson(['ok' => true]);
        $this->assertAuthenticatedAs($usuario);
        $this->assertSame($usuario->fresh()->SESSION_TOKEN, session('current_session_token'), 'la sesión pasa ValidarSesionUnica');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $r->json('pase'));
        $this->assertNotSame($pase, $r->json('pase'));
        $this->assertNotEmpty($r->json('csrf'));
    }

    public function test_un_pase_sirve_una_sola_vez(): void
    {
        $pase = $this->paseDe($this->superAdminGlobal());
        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertOk();
        $this->salir();

        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_no_sirve_si_la_clave_cambio(): void
    {
        $usuario = $this->superAdminGlobal();
        $pase = $this->paseDe($usuario);
        DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->update(['PASSWORD_HASH' => bcrypt('otra-clave')]);

        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_no_sirve_desactivado_con_cambio_de_clave_pendiente_ni_vencido(): void
    {
        $usuario = $this->superAdminGlobal();
        $casos = [
            'desactivado'      => fn () => DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->update(['ESTATUS' => 'INACTIVO']),
            'cambio pendiente' => fn () => DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->update(['REQUIERE_CAMBIO_CLAVE' => 1]),
            'vencido'          => fn () => DB::table(PaseReingreso::TABLA)->update(['VENCE' => now()->subMinute()]),
        ];
        foreach ($casos as $caso => $aplicar) {
            $pase = $this->paseDe($usuario);
            $antes = DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->first(['ESTATUS', 'REQUIERE_CAMBIO_CLAVE']);
            $aplicar();
            $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertStatus(422);
            $this->assertGuest();
            DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->update((array) $antes);
        }
    }

    public function test_un_pase_inventado_no_abre_nada(): void
    {
        $this->postJson('/sesion/reanudar', ['pase' => str_repeat('a', 64)])->assertStatus(422);
        $this->postJson('/sesion/reanudar', ['pase' => 'x'])->assertStatus(422);
        $this->postJson('/sesion/reanudar', [])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_el_anterior_se_borra_y_no_quedan_mas_de_diez_por_usuario(): void
    {
        $usuario = $this->superAdminGlobal();
        DB::table(PaseReingreso::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO)->delete();

        $viejo = PaseReingreso::emitir($usuario);
        PaseReingreso::emitir($usuario, $viejo);
        $this->assertNull(PaseReingreso::canjear($viejo), 'el anterior ya no sirve');

        foreach (range(1, PaseReingreso::MAX_POR_USUARIO + 3) as $_) {
            PaseReingreso::emitir($usuario);
        }
        $this->assertSame(PaseReingreso::MAX_POR_USUARIO, DB::table(PaseReingreso::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO)->count());
    }

    /**
     * La señal se corta cuando el servidor ya gastó el pase y la respuesta no llega: el equipo
     * guardó antes el que propuso, y ese es el que quedó vivo. Al volver la red entra con él,
     * sin barra ni clave.
     */
    public function test_si_la_respuesta_del_canje_se_pierde_el_propuesto_abre_la_sesion(): void
    {
        $usuario = $this->superAdminGlobal();
        $pase = $this->paseDe($usuario);
        $propuesto = bin2hex(random_bytes(32));

        // El canje llegó y el servidor lo hizo; la respuesta se perdió en el camino.
        $this->postJson('/sesion/reanudar', ['pase' => $pase, 'nuevo' => $propuesto])->assertOk()->assertJson(['pase' => $propuesto]);
        $this->salir();

        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertStatus(422);   // el viejo ya no
        $this->salir();
        $this->postJson('/sesion/reanudar', ['pase' => $propuesto, 'nuevo' => bin2hex(random_bytes(32))])->assertOk();
        $this->assertAuthenticatedAs($usuario);
    }

    /** Lo mismo al renovar el pase cada día: el reintento con el mismo propuesto no duplica nada. */
    public function test_renovar_con_el_mismo_propuesto_es_un_reintento(): void
    {
        $usuario = $this->superAdminGlobal();
        DB::table(PaseReingreso::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO)->delete();
        $viejo = PaseReingreso::emitir($usuario);
        $propuesto = bin2hex(random_bytes(32));

        $this->actingAs($usuario);
        $this->postJson('/sesion/pase', ['anterior' => $viejo, 'nuevo' => $propuesto])->assertOk()->assertJson(['pase' => $propuesto]);
        // La respuesta no llegó: el equipo reintenta igual, con el viejo (ya gastado) y el mismo propuesto.
        $this->postJson('/sesion/pase', ['anterior' => $viejo, 'nuevo' => $propuesto])->assertOk()->assertJson(['pase' => $propuesto]);
        $this->assertSame(1, DB::table(PaseReingreso::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO)->count());
        $this->salir();

        $this->assertNull(PaseReingreso::canjear($viejo));
        $this->assertSame($usuario->ID_USUARIO, PaseReingreso::canjear($propuesto)?->ID_USUARIO);
    }

    /** El reintento no devuelve un pase que ya no serviría (la clave cambió entre medias). */
    public function test_el_reintento_no_devuelve_un_propuesto_de_antes_de_cambiar_la_clave(): void
    {
        $usuario = $this->superAdminGlobal();
        $propuesto = bin2hex(random_bytes(32));
        $this->assertSame($propuesto, PaseReingreso::emitir($usuario, null, $propuesto));
        DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)->update(['PASSWORD_HASH' => bcrypt('otra-clave')]);
        $usuario = $usuario->fresh();

        $otro = PaseReingreso::emitir($usuario, null, $propuesto);
        $this->assertNotSame($propuesto, $otro, 'uno nuevo, con la clave de ahora');
        $this->assertNull(PaseReingreso::canjear($propuesto));
        $this->assertSame($usuario->ID_USUARIO, PaseReingreso::canjear($otro)?->ID_USUARIO);
    }

    /** Un IP bloqueado no gasta ni invalida el pase: 403 (reingreso.js no lo borra) y sirve después. */
    public function test_con_el_ip_bloqueado_el_pase_no_se_toca(): void
    {
        $usuario = $this->superAdminGlobal();
        $pase = $this->paseDe($usuario);
        $bloqueo = \App\Models\BloqueoIp::create(['TIPO' => \App\Models\BloqueoIp::TIPO_IP, 'DIRECCION_IP' => '127.0.0.1', 'BLOQUEO_PERMANENTE' => true]);

        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertStatus(403)->assertJson(['motivo' => 'bloqueado']);
        $this->assertGuest();

        $bloqueo->delete();
        $this->postJson('/sesion/reanudar', ['pase' => $pase])->assertOk();
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_un_propuesto_mal_formado_se_rechaza_y_uno_de_otro_usuario_no_se_adopta(): void
    {
        $usuario = $this->superAdminGlobal();
        $this->actingAs($usuario)->postJson('/sesion/pase', ['nuevo' => 'corto'])->assertStatus(422);
        $this->assertNotSame(str_repeat('z', 64), PaseReingreso::emitir($usuario, null, str_repeat('z', 64)), 'sin formato: uno al azar');

        $otro = \App\Models\Usuario::where('ID_USUARIO', '!=', $usuario->ID_USUARIO)->firstOrFail();
        $suyo = PaseReingreso::emitir($otro);
        $this->assertNotSame($suyo, PaseReingreso::emitir($usuario, null, $suyo), 'el pase de otro no pasa a ser de este');
        $this->assertSame($otro->ID_USUARIO, PaseReingreso::canjear($suyo)?->ID_USUARIO, 'y el del otro sigue siendo suyo');
    }

    public function test_el_login_con_clave_abre_la_sesion_igual_que_el_pase(): void
    {
        $usuario = $this->superAdminGlobal();
        DB::table('usuarios')->where('ID_USUARIO', $usuario->ID_USUARIO)
            ->update(['PASSWORD_HASH' => bcrypt('clave-de-prueba'), 'REQUIERE_CAMBIO_CLAVE' => 0]);

        $this->postJson('/', ['login_identifier' => $usuario->CORREO_ELECTRONICO, 'password' => 'clave-de-prueba'])
            ->assertOk()->assertJson(['success' => true, 'usuario' => $usuario->ID_USUARIO])
            ->assertCookie(\App\Http\Controllers\Auth\LoginController::COOKIE_SESION_PREVIA);
        $this->assertAuthenticatedAs($usuario);
        $this->assertSame($usuario->fresh()->SESSION_TOKEN, session('current_session_token'));
    }

    /**
     * F5 (o reabrir la app) en una pantalla interna sin sesión: el login recibe a qué página
     * volver, para que quien entró sin conexión la recupere con su pase (offline-auth.js).
     */
    public function test_sin_sesion_una_pantalla_manda_al_login_con_la_pagina_de_vuelta(): void
    {
        $this->get('/admin/almacen?id_almacen=3')->assertRedirect('/?volver=' . rawurlencode('/admin/almacen?id_almacen=3'));
        $this->withCookie(\App\Http\Controllers\Auth\LoginController::COOKIE_SESION_PREVIA, '1')
            ->get('/menu')->assertRedirect('/?aviso=sesion_expirada&volver=' . rawurlencode('/menu'));
        // Una petición de datos no lleva la vuelta: responde 401.
        $this->getJson('/menu')->assertUnauthorized();
    }

    /** Un pase pedido con sesión, como lo pide reingreso.js; después se sale. */
    private function paseDe($usuario): string
    {
        $pase = $this->actingAs($usuario)->postJson('/sesion/pase')->assertOk()->json('pase');
        $this->salir();

        return $pase;
    }

    private function salir(): void
    {
        Auth::logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
