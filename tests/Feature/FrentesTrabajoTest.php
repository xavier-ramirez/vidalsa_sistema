<?php

namespace Tests\Feature;

use App\Models\FrenteTrabajo;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySqlTestCase;

/**
 * Módulo "Frentes de trabajo" (/admin/frentes): alta, edición, los dos guardas que
 * protegen la integridad (no finalizar ni borrar un frente con equipos encima) y el
 * trato de la columna CONTRATOS, que es la que se perdía al editar desde el buscador.
 * Todo corre dentro de la transacción de la prueba y se revierte al terminar.
 */
class FrentesTrabajoTest extends MySqlTestCase
{
    /**
     * El helper de la clase base ya descarta a quien tiene la clave pendiente de
     * cambiar: con REQUIERE_CAMBIO_CLAVE = 1, EnsurePasswordChanged redirige TODA
     * petición a /admin y la prueba fallaría con un 302 según a qué usuario real
     * de la base le tocara salir.
     */
    private function superAdmin(): Usuario
    {
        return $this->superAdminGlobal();
    }

    /** Frente recién creado, sin equipos encima. */
    private function frente(array $extra = []): FrenteTrabajo
    {
        return FrenteTrabajo::create(array_merge([
            'NOMBRE_FRENTE'  => 'FRENTE PRUEBA ' . strtoupper(Str::random(8)),
            'UBICACION'      => 'EL TIGRE',
            'TIPO_FRENTE'    => 'OPERACION',
            'ESTATUS_FRENTE' => 'ACTIVO',
        ], $extra));
    }

    /** Campos que el formulario manda SIEMPRE, para no disparar validaciones ajenas. */
    private function payload(FrenteTrabajo $f, array $cambios = []): array
    {
        return array_merge([
            'NOMBRE_FRENTE'  => $f->NOMBRE_FRENTE,
            'UBICACION'      => $f->UBICACION,
            'ZONA'           => $f->ZONA,
            'TIPO_FRENTE'    => $f->TIPO_FRENTE,
            'ESTATUS_FRENTE' => $f->ESTATUS_FRENTE,
            'CONTRATOS'      => is_array($f->CONTRATOS) ? implode(',', $f->CONTRATOS) : '',
        ], $cambios);
    }

    private function equipoEn(int $idFrente): int
    {
        return DB::table('equipos')->insertGetId([
            'MARCA' => 'TOYOTA', 'MODELO' => 'HILUX', 'ANIO' => 2020,
            'SERIAL_CHASIS' => 'S' . Str::random(12),
            'ID_FRENTE_ACTUAL' => $idFrente,
        ]);
    }

    public function test_editar_conserva_zona_y_contratos_cuando_el_formulario_los_manda(): void
    {
        $f = $this->frente(['ZONA' => 'MATURIN', 'CONTRATOS' => ['CTR-1', 'CTR-2']]);

        $r = $this->actingAs($this->superAdmin())
            ->putJson("/admin/frentes/{$f->ID_FRENTE}?json=true", $this->payload($f, ['UBICACION' => 'ANACO']));

        $r->assertOk()->assertJson(['success' => true]);
        $f->refresh();
        $this->assertSame('ANACO', $f->UBICACION);
        $this->assertSame('MATURIN', $f->ZONA, 'La zona (sale en el Acta de Traslado) no debe perderse al editar.');
        $this->assertSame(['CTR-1', 'CTR-2'], $f->CONTRATOS);
    }

    /**
     * Si la petición NO trae la clave CONTRATOS, el request la deja fuera del merge a
     * propósito para no vaciar la columna (ver FrenteRequest::prepareForValidation).
     */
    public function test_editar_sin_mandar_contratos_no_los_borra(): void
    {
        $f = $this->frente(['CONTRATOS' => ['CTR-9']]);
        $datos = $this->payload($f);
        unset($datos['CONTRATOS']);

        $this->actingAs($this->superAdmin())
            ->putJson("/admin/frentes/{$f->ID_FRENTE}?json=true", $datos)
            ->assertOk();

        $this->assertSame(['CTR-9'], $f->refresh()->CONTRATOS);
    }

    public function test_los_contratos_se_guardan_en_mayusculas_y_sin_repetidos(): void
    {
        $f = $this->frente();

        $this->actingAs($this->superAdmin())
            ->putJson("/admin/frentes/{$f->ID_FRENTE}?json=true",
                $this->payload($f, ['CONTRATOS' => 'ctr-a, ctr-b ;CTR-A']))
            ->assertOk();

        $this->assertSame(['CTR-A', 'CTR-B'], $f->refresh()->CONTRATOS);
    }

    /** Responsable sin llenar = NULL (no ''): el acta pone entonces su cargo por defecto. */
    public function test_los_responsables_vacios_quedan_en_null_y_los_llenos_en_mayusculas(): void
    {
        $f = $this->frente();

        $this->actingAs($this->superAdmin())
            ->putJson("/admin/frentes/{$f->ID_FRENTE}?json=true", $this->payload($f, [
                'RESP_1_NOM' => ' juan pérez ', 'RESP_1_CAR' => 'gerente', 'RESP_1_CED' => 'v-123',
                'RESP_2_NOM' => '', 'RESP_2_CAR' => '', 'RESP_2_EQU' => '',
            ]))
            ->assertOk();

        $f->refresh();
        $this->assertSame('JUAN PÉREZ', $f->RESP_1_NOM);
        $this->assertSame('GERENTE', $f->RESP_1_CAR);
        $this->assertSame('V-123', $f->RESP_1_CED);
        $this->assertNull($f->RESP_2_NOM);
        $this->assertNull($f->RESP_2_CAR);
        $this->assertNull($f->RESP_2_EQU);
        $this->assertNull($f->RESP_5_NOM);
    }

    public function test_no_deja_finalizar_un_frente_con_equipos_asignados(): void
    {
        $f = $this->frente();
        $this->equipoEn($f->ID_FRENTE);

        $this->actingAs($this->superAdmin())
            ->putJson("/admin/frentes/{$f->ID_FRENTE}?json=true", $this->payload($f, ['ESTATUS_FRENTE' => 'FINALIZADO']))
            ->assertStatus(422)
            ->assertJson(['success' => false, 'equipos_asignados' => 1]);

        $this->assertSame('ACTIVO', $f->refresh()->ESTATUS_FRENTE);
    }

    public function test_no_deja_eliminar_un_frente_con_equipos_asignados(): void
    {
        $f = $this->frente();
        $this->equipoEn($f->ID_FRENTE);

        $this->actingAs($this->superAdmin())
            ->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertNotNull(FrenteTrabajo::find($f->ID_FRENTE));
    }

    public function test_elimina_el_frente_vacio_y_lo_lista_antes_en_sin_equipos(): void
    {
        $f = $this->frente();
        $admin = $this->superAdmin();

        $lista = $this->actingAs($admin)->getJson('/admin/frentes/sin-equipos');
        $lista->assertOk();
        $this->assertContains($f->ID_FRENTE, array_column($lista->json('frentes'), 'id'),
            'Un frente sin equipos debe salir en la lista de candidatos a eliminar.');

        $this->actingAs($admin)
            ->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNull(FrenteTrabajo::find($f->ID_FRENTE));
    }

    public function test_no_deja_eliminar_un_frente_con_stock_de_almacen(): void
    {
        $f = $this->frente();
        $fila = DB::table('almacen_stock')->first(['ID_ALMACEN', 'ID_PRODUCTO']);
        $this->assertNotNull($fila, 'Hace falta algún stock para tomar almacén y producto.');
        DB::table('almacen_stock')->insert(['ID_ALMACEN' => $fila->ID_ALMACEN, 'ID_PRODUCTO' => $fila->ID_PRODUCTO,
            'ID_FRENTE' => $f->ID_FRENTE, 'CANTIDAD' => 5]);
        $admin = $this->superAdmin();

        $this->assertNotContains($f->ID_FRENTE, array_column($this->actingAs($admin)->getJson('/admin/frentes/sin-equipos')->json('frentes'), 'id'),
            'Con stock no sale como candidato a eliminar.');
        $this->actingAs($admin)->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")
            ->assertStatus(422)->assertJson(['success' => false, 'productos_con_stock' => 1]);
        $this->assertNotNull(FrenteTrabajo::find($f->ID_FRENTE));
    }

    public function test_eliminar_no_borra_el_frente_del_historial(): void
    {
        $origen = $this->frente();
        $f = $this->frente();
        // Movilización vieja SIN nombre guardado: el nombre sale de la relación con el frente.
        $idMov = DB::table('movilizacion_historial')->insertGetId([
            'ID_FRENTE_ORIGEN' => $origen->ID_FRENTE, 'ID_FRENTE_DESTINO' => $f->ID_FRENTE,
            'USUARIO_REGISTRO' => 'prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = $this->superAdmin();
        $this->actingAs($admin)->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")->assertOk();

        $this->assertNull(FrenteTrabajo::find($f->ID_FRENTE), 'Ya no sale en listas ni selectores.');
        $this->assertNotNull(FrenteTrabajo::withTrashed()->find($f->ID_FRENTE), 'Pero la fila se queda (borrado lógico).');
        $this->assertSame($f->NOMBRE_FRENTE, \App\Models\Movilizacion::find($idMov)->frenteDestino?->NOMBRE_FRENTE,
            'El historial sigue mostrando el nombre del frente eliminado.');
        $this->assertNotContains($f->ID_FRENTE, array_column($this->actingAs($admin)->getJson('/admin/frentes/sin-equipos')->json('frentes'), 'id'));
    }

    public function test_crear_un_frente_con_el_nombre_de_uno_eliminado_lo_revive(): void
    {
        $f = $this->frente();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")->assertOk();

        $this->actingAs($admin)->postJson('/admin/frentes?json=true', $this->payload($f, ['UBICACION' => 'MATURIN']))
            ->assertOk()->assertJson(['success' => true]);

        $vivo = FrenteTrabajo::find($f->ID_FRENTE);
        $this->assertNotNull($vivo, 'Vuelve el MISMO frente (mismo ID), con su historial.');
        $this->assertSame('MATURIN', $vivo->UBICACION);
    }

    public function test_movilizar_al_nombre_de_un_frente_eliminado_lo_revive(): void
    {
        $f = $this->frente();
        $admin = $this->superAdmin();
        $this->actingAs($admin)->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")->assertOk();
        $equipo = \App\Models\Equipo::whereNotNull('ID_FRENTE_ACTUAL')->first();
        $this->assertNotNull($equipo, 'Hace falta un equipo con frente.');

        $this->actingAs($admin)->postJson(route('equipos.bulkMobilize'), [
            'ids' => [$equipo->ID_EQUIPO], 'destination' => $f->NOMBRE_FRENTE, 'generar_pdf' => false,
        ])->assertOk();

        $this->assertNotNull(FrenteTrabajo::find($f->ID_FRENTE), 'Revive el MISMO frente, sin chocar con el nombre único.');
        $this->assertSame(1, FrenteTrabajo::withTrashed()->where('NOMBRE_FRENTE', $f->NOMBRE_FRENTE)->count());
        $this->assertTrue(DB::table('movilizacion_historial')->where('ID_EQUIPO', $equipo->ID_EQUIPO)
            ->where('ID_FRENTE_DESTINO', $f->ID_FRENTE)->exists());
    }

    public function test_un_frente_eliminado_no_se_acepta_como_destino(): void
    {
        $f = $this->frente();
        $this->actingAs($this->superAdmin())->deleteJson("/admin/frentes/{$f->ID_FRENTE}?json=true")->assertOk();

        $v = \Illuminate\Support\Facades\Validator::make(['x' => $f->ID_FRENTE], ['x' => 'exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL']);
        $this->assertTrue($v->fails());
    }

    public function test_no_admite_dos_frentes_con_el_mismo_nombre(): void
    {
        $f = $this->frente();

        $this->actingAs($this->superAdmin())
            ->postJson('/admin/frentes?json=true', $this->payload($f))
            ->assertStatus(422)
            ->assertJsonValidationErrors('NOMBRE_FRENTE');
    }

    /**
     * «Quitar confirmación» del formulario: cuenta y luego deja «sin confirmar» los equipos y
     * auxiliares de ESE frente, sin tocar los de otro frente. Solo super.admin (como el módulo).
     */
    public function test_quitar_confirmacion_en_sitio_solo_del_frente_elegido(): void
    {
        $f = $this->frente();
        $otro = $this->frente();
        $e1 = $this->equipoEn($f->ID_FRENTE);
        $e2 = $this->equipoEn($f->ID_FRENTE);
        $ajeno = $this->equipoEn($otro->ID_FRENTE);
        $papelera = $this->equipoEn($f->ID_FRENTE);   // en la papelera: también se le quita
        DB::table('equipos')->whereIn('ID_EQUIPO', [$e1, $e2, $ajeno, $papelera])->update(['CONFIRMADO_EN_SITIO' => 1]);
        DB::table('equipos')->where('ID_EQUIPO', $papelera)->update(['deleted_at' => now()]);
        $aux = DB::table('equipos_auxiliares')->insertGetId([
            'TIPO' => 'PLANTA', 'ID_FRENTE_ACTUAL' => $f->ID_FRENTE, 'CONFIRMADO_EN_SITIO' => 1,
        ]);

        $admin = $this->superAdmin();
        $this->actingAs($admin)->getJson("/admin/frentes/{$f->ID_FRENTE}/confirmados")
            ->assertOk()->assertJson(['success' => true, 'equipos' => 3, 'auxiliares' => 1]);

        $this->actingAs($admin)->patchJson("/admin/frentes/{$f->ID_FRENTE}/quitar-confirmacion")
            ->assertOk()->assertJson(['success' => true, 'equipos' => 3, 'auxiliares' => 1]);

        $this->assertSame(0, DB::table('equipos')->whereIn('ID_EQUIPO', [$e1, $e2, $papelera])->sum('CONFIRMADO_EN_SITIO'));
        $this->assertSame(0, (int) DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux)->value('CONFIRMADO_EN_SITIO'));
        $this->assertSame(1, (int) DB::table('equipos')->where('ID_EQUIPO', $ajeno)->value('CONFIRMADO_EN_SITIO'),
            'El equipo de otro frente no se toca.');

        // Como el check de Equipos: queda en el historial del equipo (quién se la quitó)…
        $log = \App\Models\EquipoAuditLog::where('ID_EQUIPO', $e1)->where('ACCION', 'edit')->latest('ID_LOG')->first();
        $this->assertNotNull($log, 'El historial del equipo debe anotar que se quitó la confirmación.');
        $this->assertSame(0, (int) $log->CAMBIOS['CONFIRMADO_EN_SITIO']['despues']);
        $this->assertSame($admin->getKey(), (int) $log->ID_USUARIO);
        // …y en el registro de cambios que avisa a las otras PC (lo llenan los triggers de MySQL).
        if (DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', 'cambios_equipos_au')->exists()) {
            $this->assertTrue(DB::table('cambios')->where('TABLA', 'equipos')->where('ID_FILA', $e2)->exists(),
                'Las otras PC no se enterarían del cambio.');
        }

        $sinPermiso = Usuario::where('REQUIERE_CAMBIO_CLAVE', 0)->where('ESTATUS', 'ACTIVO')->get()
            ->first(fn ($u) => ! $u->can('super.admin'));
        $this->assertNotNull($sinPermiso, 'Hace falta un usuario activo SIN super.admin.');
        $this->actingAs($sinPermiso)->patchJson("/admin/frentes/{$otro->ID_FRENTE}/quitar-confirmacion")->assertForbidden();
        $this->assertSame(1, (int) DB::table('equipos')->where('ID_EQUIPO', $ajeno)->value('CONFIRMADO_EN_SITIO'));
    }

    public function test_la_raiz_del_modulo_lleva_al_formulario(): void
    {
        $this->actingAs($this->superAdmin())
            ->get('/admin/frentes')
            ->assertRedirect(route('frentes.create'));
    }

    /**
     * El menú apunta al formulario DIRECTO (no a /admin/frentes, que solo redirige):
     * ese salto de más cuesta un viaje entero de red en obra. Y solo se pinta con la
     * clave super.admin — ni en escritorio ni en teléfono.
     */
    public function test_el_menu_enlaza_al_formulario_y_solo_para_super_admin(): void
    {
        $this->actingAs($this->superAdmin())
            ->get('/menu')
            ->assertOk()
            ->assertSee(route('frentes.create'), false)
            ->assertDontSee('href="' . route('frentes.index') . '"', false);

        // Mismo cuidado con REQUIERE_CAMBIO_CLAVE: si sale uno con la clave pendiente,
        // /menu redirige a cambiarla y el assertOk falla sin que nada esté roto.
        $sinClave = Usuario::where('REQUIERE_CAMBIO_CLAVE', 0)->where('ESTATUS', 'ACTIVO')->get()
            ->first(fn ($u) => ! $u->can('super.admin'));
        $this->assertNotNull($sinClave, 'Hace falta un usuario activo SIN super.admin.');

        $this->actingAs($sinClave)
            ->get('/menu')
            ->assertOk()
            ->assertDontSee(route('frentes.create'), false)
            ->assertDontSee('Frentes de trabajo', false);
    }
}
