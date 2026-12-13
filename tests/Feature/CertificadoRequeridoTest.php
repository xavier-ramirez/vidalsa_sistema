<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\EquipoAuxiliar;
use App\Models\FrenteTrabajo;
use App\Support\CertificadoRequerido;
use Illuminate\Support\Facades\DB;
use Tests\EquiposLocal;
use Tests\MySqlTestCase;

/**
 * Qué tipos LLEVAN certificado (App\Support\CertificadoRequerido, decidido con el usuario el
 * 13-12-2026 según SIHO): con la casilla «Certificado» de Equipos solo cuentan esos tipos (una
 * camioneta no está «sin certificado»), las alertas de certificado solo salen para ellos (lo de un
 * chuto es un permiso INTT) y el catálogo de la copia local trae la marca.
 */
class CertificadoRequeridoTest extends MySqlTestCase
{
    use EquiposLocal;

    public function test_la_lista_de_tipos(): void
    {
        foreach (['EXCAVADORA', 'Grúa de terceros', 'MINI  EXCAVADORAS', 'mini shower', 'CAMION ARTICULADO', 'CAMION GRUA', 'Draga', 'VACUUM', 'Mototraílla', 'COMPACTADORA', 'Tractor agrícola'] as $t) {
            $this->assertTrue(CertificadoRequerido::tipoEquipo($t), "$t lleva certificado");
        }
        foreach (['CAMIONETA', 'CHUTO', 'VOLTEO', 'BATEA', 'CAMION DE SOLDADURA', 'CAMION  HIDROJET', null] as $t) {
            $this->assertFalse(CertificadoRequerido::tipoEquipo($t), ($t ?? 'null') . ' no lleva');
        }
        $this->assertTrue(CertificadoRequerido::auxiliar('MAQUINA_DE_SOLDAR'));
        $this->assertTrue(CertificadoRequerido::auxiliar('MANLIFT'));
        $this->assertFalse(CertificadoRequerido::auxiliar('CONTAINER'));
        $this->assertFalse(CertificadoRequerido::auxiliar('LUMINARIA'));
        $this->assertTrue(CertificadoRequerido::auxiliar('COMPRESOR'));
        $this->assertTrue(CertificadoRequerido::auxiliar('COMPRESOR_DEL_FLUSHING'));
        $this->assertFalse(CertificadoRequerido::auxiliar('HIDROJET'));
        $this->assertFalse(CertificadoRequerido::auxiliar('PLANTA_ELECTRICA'));
    }

    /** Un equipo vivo del tipo pedido, SIN certificado (la transacción lo revierte). */
    private function equipoSinCertificado(string $tipo): int
    {
        $id = (int) DB::table('equipos as e')->join('tipo_equipos as t', 't.id', '=', 'e.id_tipo_equipo')
            ->join('documentacion as d', 'd.ID_EQUIPO', '=', 'e.ID_EQUIPO')
            ->whereNull('e.deleted_at')->where('t.nombre', $tipo)->value('e.ID_EQUIPO');
        $this->assertGreaterThan(0, $id, "Hace falta un equipo $tipo con ficha de documentos.");
        DB::table('documentacion')->where('ID_EQUIPO', $id)->update(['LINK_DOC_ADICIONAL' => null, 'FECHA_ADICIONAL' => null]);
        return $id;
    }

    public function test_sin_certificado_solo_trae_los_tipos_que_lo_llevan(): void
    {
        $camioneta = $this->equipoSinCertificado('CAMIONETA');
        $excavadora = $this->equipoSinCertificado('EXCAVADORA');
        $user = $this->superAdminGlobal();

        $ids = $this->correrEquiposLocal($user, ['accion' => 'ids', 'filtros' => (object) ['filter_adicional' => 'true', 'doc_presence' => 'sin']]);
        $this->assertContains($excavadora, $ids['equipos'], 'La excavadora sin certificado sí sale.');
        $this->assertNotContains($camioneta, $ids['equipos'], 'La camioneta no lleva certificado: no está «sin certificado».');

        // El Consolidado: con + sin = solo los tipos que lo llevan.
        $stats = $this->consultaLocal($user, ['filter_adicional' => 'true'])['stats'];
        $tipos = collect($this->actingAs($user)->getJson('/sync/equipos')->json('catalogos.tipos'));
        $this->assertTrue($tipos->firstWhere('nombre', 'EXCAVADORA')['certificado']);
        $this->assertFalse($tipos->firstWhere('nombre', 'CAMIONETA')['certificado']);
        $idsLleva = $tipos->where('certificado', true)->pluck('id')->all();
        $esperado = DB::table('equipos')->whereNull('deleted_at')->whereIn('id_tipo_equipo', $idsLleva)->count();
        $this->assertLessThanOrEqual($esperado, $stats['doc_total'], 'El universo del Certificado son solo esos tipos.');
        $this->assertSame($stats['doc_total'], $stats['doc_con'] + $stats['doc_sin']);
    }

    public function test_auxiliares_sin_certificado_solo_los_tipos_que_lo_llevan(): void
    {
        $soldar = EquipoAuxiliar::create(['TIPO' => 'MAQUINA_DE_SOLDAR', 'MARCA' => 'PRUEBA', 'MODELO' => 'RQ1', 'SERIAL' => 'RQSOL' . random_int(1000, 9999), 'ESTADO_OPERATIVO' => 'OPERATIVO']);
        $container = EquipoAuxiliar::create(['TIPO' => 'CONTAINER', 'MARCA' => 'PRUEBA', 'MODELO' => 'RQ1', 'SERIAL' => 'RQCON' . random_int(1000, 9999), 'ESTADO_OPERATIVO' => 'OPERATIVO']);

        $ids = $this->correrEquiposLocal($this->superAdminGlobal(), ['accion' => 'ids', 'filtros' => (object) ['filter_adicional' => 'true', 'doc_presence' => 'sin']]);
        $this->assertContains($soldar->ID_AUXILIAR, $ids['auxiliares']);
        $this->assertNotContains($container->ID_AUXILIAR, $ids['auxiliares'], 'Un container no lleva certificado.');
    }

    public function test_el_excel_de_equipos_dice_no_aplica_en_los_que_no_lo_llevan(): void
    {
        $camioneta = $this->equipoSinCertificado('CAMIONETA');
        $excavadora = $this->equipoSinCertificado('EXCAVADORA');
        $admin = $this->superAdminGlobal();
        $resp = $this->descargarExcel(fn () => $this->actingAs($admin)->post(route('equipos.export'), ['ids' => "$camioneta,$excavadora"]));
        $resp->assertOk();
        $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($resp->baseResponse->getFile()->getPathname())->getSheetByName('Equipos');

        $col = null;
        foreach (range(1, 40) as $i) {
            $c = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            if ((string) $hoja->getCell($c . '5')->getValue() === 'CERTIFICADO') $col = $c;
        }
        $this->assertNotNull($col);
        $valores = [];
        for ($r = 6; $r <= $hoja->getHighestRow(); $r++) {
            $valores[] = (string) $hoja->getCell($col . $r)->getValue();
        }
        $this->assertContains('NO APLICA', $valores, 'La camioneta no lleva certificado.');
        $this->assertContains('NO', $valores, 'La excavadora sin certificado dice NO.');
    }

    public function test_las_alertas_de_certificado_solo_para_los_tipos_que_lo_llevan(): void
    {
        $frente = FrenteTrabajo::whereNotIn('TIPO_FRENTE', FrenteTrabajo::TIPOS_FUERA_DE_FLOTA)
            ->whereNotIn('ID_FRENTE', DashboardController::FRENTES_FUERA_DE_ALERTAS)->value('ID_FRENTE');
        $vencido = now()->subDays(5)->toDateString();
        $poner = function (string $tipo) use ($frente, $vencido) {
            $id = $this->equipoSinCertificado($tipo);
            DB::table('equipos')->where('ID_EQUIPO', $id)->update(['ID_FRENTE_ACTUAL' => $frente, 'ESTADO_OPERATIVO' => 'OPERATIVO']);
            DB::table('documentacion')->where('ID_EQUIPO', $id)->update(['LINK_DOC_ADICIONAL' => '/storage/google/rq?v=1', 'FECHA_ADICIONAL' => $vencido]);
            return $id;
        };
        $chuto = $poner('CHUTO');
        $excavadora = $poner('EXCAVADORA');
        $aux = fn ($tipo) => EquipoAuxiliar::create(['TIPO' => $tipo, 'MARCA' => 'PRUEBA', 'MODELO' => 'RQ2', 'SERIAL' => 'RQA' . random_int(10000, 99999),
            'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => $frente, 'LINK_CERTIFICADO' => '/storage/google/rqa', 'FECHA_VENCIMIENTO_CERT' => $vencido]);
        $soldar = $aux('MAQUINA_DE_SOLDAR');
        $container = $aux('CONTAINER');

        $this->actingAs($this->superAdminGlobal());
        $cert = (new DashboardController())->generateAlertsList()->where('type_key', 'adicional');
        $deEquipo = fn ($id) => $cert->contains(fn ($a) => ($a->origen ?? null) !== 'auxiliar' && $a->equipo->ID_EQUIPO === $id);
        $deAux = fn ($id) => $cert->contains(fn ($a) => ($a->origen ?? null) === 'auxiliar' && $a->equipo->ID_AUXILIAR === $id);

        $this->assertTrue($deEquipo($excavadora), 'La excavadora con certificado vencido alerta.');
        $this->assertFalse($deEquipo($chuto), 'Lo del chuto es un permiso INTT: no alerta como certificado.');
        $this->assertTrue($deAux($soldar->ID_AUXILIAR));
        $this->assertFalse($deAux($container->ID_AUXILIAR));
    }
}
