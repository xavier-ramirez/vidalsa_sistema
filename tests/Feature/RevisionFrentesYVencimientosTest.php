<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\FrenteTrabajo;
use App\Models\Usuario;
use App\Support\DocumentacionDeEquipo;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Errores de la revisión del 13-12-2026:
 *  - Bloquear un frente escondía TODOS los equipos sin frente (S/A): `NULL NOT IN (...)` no es
 *    verdadero en SQL (Usuario::aplicarBloqueoIds).
 *  - Fallas buscaba y creaba sobre activos de frentes bloqueados, que su lista esconde.
 *  - La ubicación masiva de equipos escribía en frentes bloqueados (la de auxiliares no).
 *  - Se podía anclar un equipo consigo mismo.
 *  - Subir un documento que vence HOY no cerraba su gestión (comparaba con la hora).
 *
 * MySqlTestCase revierte la transacción: no queda nada escrito.
 */
class RevisionFrentesYVencimientosTest extends MySqlTestCase
{
    public function test_bloquear_un_frente_no_esconde_los_equipos_sin_frente(): void
    {
        $frente = FrenteTrabajo::value('ID_FRENTE');
        // Un auxiliar S/A propio (la base puede no tener ninguno sin frente).
        $sa = EquipoAuxiliar::create([
            'TIPO' => 'MAQUINA_DE_SOLDAR', 'MARCA' => 'PRUEBA', 'MODELO' => 'SA-TEST',
            'SERIAL' => 'AUXSA' . random_int(100000, 999999), 'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => null,
        ]);

        $q = Usuario::aplicarBloqueoIds(EquipoAuxiliar::query()->whereKey($sa->ID_AUXILIAR), [$frente]);
        $this->assertSame(1, $q->count(), 'el S/A no está en ningún frente bloqueado');

        $enBloqueado = Usuario::aplicarBloqueoIds(Equipo::query()->where('ID_FRENTE_ACTUAL', $frente), [$frente]);
        $this->assertSame(0, $enBloqueado->count(), 'los del frente bloqueado siguen fuera');
    }

    public function test_fallas_no_ofrece_ni_reporta_activos_de_un_frente_bloqueado(): void
    {
        $equipo = Equipo::with('documentacion')->whereNotNull('ID_FRENTE_ACTUAL')
            ->where('ESTADO_OPERATIVO', '!=', 'DESINCORPORADO')
            ->whereHas('documentacion', fn ($q) => $q->whereRaw('CHAR_LENGTH(PLACA) >= 4'))
            ->first();
        if (!$equipo) {
            $this->markTestSkipped('Hace falta un equipo con frente y placa.');
        }
        $placa = $equipo->documentacion->PLACA;

        $libre = $this->usuario('');
        $ids = collect($this->actingAs($libre)->getJson(route('fallas.searchActivos', ['q' => $placa]))->assertOk()->json('results'))
            ->where('tipo', 'equipo')->pluck('id')->all();
        $this->assertContains($equipo->ID_EQUIPO, $ids, 'sin bloqueo sí aparece');

        $bloqueado = $this->usuario((string) $equipo->ID_FRENTE_ACTUAL);
        $ids = collect($this->actingAs($bloqueado)->getJson(route('fallas.searchActivos', ['q' => $placa]))->assertOk()->json('results'))
            ->where('tipo', 'equipo')->pluck('id')->all();
        $this->assertNotContains($equipo->ID_EQUIPO, $ids, 'con su frente bloqueado no aparece');

        $antes = $equipo->ESTADO_OPERATIVO;
        $this->actingAs($bloqueado)->postJson(route('fallas.store'), [
            'tipo_reporte' => 'corto', 'activo_tipo' => 'equipo', 'activo_id' => $equipo->ID_EQUIPO, 'descripcion' => 'prueba',
        ])->assertStatus(403);
        $this->assertSame($antes, Equipo::find($equipo->ID_EQUIPO)->ESTADO_OPERATIVO, 'no le cambió el estado');
    }

    public function test_la_ubicacion_masiva_no_escribe_en_un_frente_bloqueado(): void
    {
        $equipo = Equipo::whereNotNull('ID_FRENTE_ACTUAL')->first();
        if (!$equipo) {
            $this->markTestSkipped('Hace falta un equipo con frente.');
        }
        $antes = $equipo->DETALLE_UBICACION_ACTUAL;

        $this->actingAs($this->usuario((string) $equipo->ID_FRENTE_ACTUAL))
            ->postJson(route('equipos.bulkUbicacion'), ['ids' => [$equipo->ID_EQUIPO], 'detalle_ubicacion' => 'GALPON PRUEBA'])
            ->assertStatus(403);
        $this->assertSame($antes, Equipo::find($equipo->ID_EQUIPO)->DETALLE_UBICACION_ACTUAL);
    }

    public function test_no_se_ancla_un_equipo_consigo_mismo(): void
    {
        $id = Equipo::value('ID_EQUIPO');
        $this->actingAs($this->usuario(''))
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$id], 'master_id' => $id])
            ->assertStatus(422)->assertJsonValidationErrors('master_id');
    }

    public function test_un_documento_que_vence_hoy_cierra_su_gestion(): void
    {
        $hoy = DocumentacionDeEquipo::datosVencimiento('poliza', now()->toDateString());
        $this->assertArrayHasKey('poliza_gestion_frente_id', $hoy, 'vence hoy: todavía vale, cierra la gestión');

        $ayer = DocumentacionDeEquipo::datosVencimiento('poliza', now()->subDay()->toDateString());
        $this->assertArrayNotHasKey('poliza_gestion_frente_id', $ayer, 'ya vencido: la gestión sigue abierta');
    }

    /** Usuario de prueba desde cero (nunca replicate), dentro de la transacción. */
    private function usuario(string $bloqueados): Usuario
    {
        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO'       => 'PRUEBA REVISION FRENTES',
            'CORREO_ELECTRONICO'    => 'prueba.revision.' . uniqid() . '@local.test',
            'PASSWORD_HASH'         => bcrypt('irrelevante'),
            'ID_ROL'                => DB::table('roles')->value('ID_ROL'),
            'NIVEL_ACCESO_EQUIPOS'  => 1,
            'NIVEL_ACCESO_ALMACEN'  => 1,
            'ESTATUS'               => 'ACTIVO',
            'REQUIERE_CAMBIO_CLAVE' => 0,
            'PERMISOS'              => 'equipos.assign,equipos.edit',
            'ID_FRENTE_BLOQUEADO'   => $bloqueados !== '' ? $bloqueados : null,
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        return Usuario::find($id);
    }
}
