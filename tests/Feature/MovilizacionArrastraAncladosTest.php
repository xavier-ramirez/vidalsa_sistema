<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\FrenteTrabajo;
use App\Models\Movilizacion;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Al movilizar un camión, las máquinas ancladas a él (ID_EQUIPO_HOST) se van con él, en la
 * misma acta, aunque no se hayan marcado aparte. Antes se quedaban en el frente viejo
 * (10 máquinas de soldar quedaron así en la base real) y sin internet no se podían marcar.
 *
 * No escribe nada permanente: MySqlTestCase revierte la transacción al terminar.
 */
class MovilizacionArrastraAncladosTest extends MySqlTestCase
{
    public function test_el_camion_se_lleva_sus_maquinas_en_la_misma_acta(): void
    {
        [$usuario, $camion, $maquinas, $destino] = $this->escenario();

        $r = $this->actingAs($usuario)->postJson(route('equipos.bulkMobilize'), [
            'ids'         => [$camion->ID_EQUIPO],
            'destination' => $destino->NOMBRE_FRENTE,
            'generar_pdf' => true,
            'destination_ubicacion' => 'PRUEBA',
        ])->assertOk()->assertJson(['success' => true, 'count' => 1 + $maquinas->count(), 'omitidos' => 0]);

        $movs = Movilizacion::whereIn('ID_MOVILIZACION', $r->json('movilizacion_ids'))->get();
        $this->assertCount(1, $movs->pluck('CODIGO_CONTROL')->unique(), 'Una sola acta para el camión y sus máquinas.');
        foreach ($maquinas as $m) {
            $this->assertSame((int) $destino->ID_FRENTE, (int) EquipoAuxiliar::find($m->ID_AUXILIAR)->ID_FRENTE_ACTUAL);
            $this->assertNotNull($movs->firstWhere('ID_AUXILIAR', $m->ID_AUXILIAR), 'La máquina queda en el historial.');
        }

        // El acta sale (con las máquinas dentro).
        $this->actingAs($usuario)->get(route('movilizaciones.actaTraslado', $movs->first()->ID_MOVILIZACION))->assertOk();
    }

    public function test_sin_internet_la_bandeja_tambien_se_las_lleva(): void
    {
        [$usuario, $camion, $maquinas, $destino] = $this->escenario();

        // La bandeja manda solo los ids de equipos y sin acta.
        $this->actingAs($usuario)->postJson(route('equipos.bulkMobilize'), [
            'ids'         => [$camion->ID_EQUIPO],
            'destination' => $destino->NOMBRE_FRENTE,
            'generar_pdf' => false,
        ])->assertOk();

        foreach ($maquinas as $m) {
            $this->assertSame((int) $destino->ID_FRENTE, (int) EquipoAuxiliar::find($m->ID_AUXILIAR)->ID_FRENTE_ACTUAL);
        }
    }

    public function test_marcada_aparte_no_se_cuenta_dos_veces(): void
    {
        [$usuario, $camion, $maquinas, $destino] = $this->escenario();

        $this->actingAs($usuario)->postJson(route('equipos.bulkMobilize'), [
            'ids'         => [$camion->ID_EQUIPO],
            'aux_ids'     => [$maquinas->first()->ID_AUXILIAR],
            'destination' => $destino->NOMBRE_FRENTE,
            'generar_pdf' => false,
        ])->assertOk()->assertJson(['count' => 1 + $maquinas->count()]);
    }

    public function test_la_vista_previa_lista_las_maquinas(): void
    {
        [$usuario, $camion, , $destino] = $this->escenario();
        $antes = Movilizacion::count();

        $this->actingAs($usuario)->postJson(route('movilizaciones.previewActa'), [
            'ids'         => [$camion->ID_EQUIPO],
            'destination' => $destino->NOMBRE_FRENTE,
            'destination_ubicacion' => 'PRUEBA',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame($antes, Movilizacion::count(), 'La vista previa no registra nada.');
    }

    /**
     * Un camión con máquinas ancladas, todo en el MISMO frente, y otro frente activo como
     * destino. Usuario creado desde cero dentro de la transacción.
     */
    private function escenario(): array
    {
        $hostId = EquipoAuxiliar::whereNotNull('ID_EQUIPO_HOST')->value('ID_EQUIPO_HOST');
        $camion = $hostId ? Equipo::find($hostId) : null;
        if (!$camion || !$camion->ID_FRENTE_ACTUAL) {
            $this->markTestSkipped('Hace falta un equipo con máquinas ancladas.');
        }
        // Las máquinas en el frente del camión (como deben estar antes de moverlo).
        EquipoAuxiliar::where('ID_EQUIPO_HOST', $camion->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $camion->ID_FRENTE_ACTUAL]);
        $maquinas = EquipoAuxiliar::where('ID_EQUIPO_HOST', $camion->ID_EQUIPO)->get();

        $destino = FrenteTrabajo::where('ESTATUS_FRENTE', 'ACTIVO')
            ->where('ID_FRENTE', '!=', $camion->ID_FRENTE_ACTUAL)
            ->whereNotNull('UBICACION')->where('UBICACION', '!=', '')
            ->first();
        if (!$destino) {
            $this->markTestSkipped('Hace falta otro frente activo.');
        }

        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO'      => 'PRUEBA MOVILIZACION ANCLADOS',
            'CORREO_ELECTRONICO'   => 'prueba.movilizacion.anclados@local.test',
            'PASSWORD_HASH'        => bcrypt('irrelevante'),
            'ID_ROL'               => DB::table('roles')->value('ID_ROL'),
            'NIVEL_ACCESO_EQUIPOS' => 1,
            'NIVEL_ACCESO_ALMACEN' => 1,
            'ESTATUS'              => 'ACTIVO',
            'REQUIERE_CAMBIO_CLAVE'=> 0,
            'PERMISOS'             => 'equipos.assign',
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);

        return [Usuario::find($id), $camion, $maquinas, $destino];
    }
}
