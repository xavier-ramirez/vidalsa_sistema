<?php

namespace Tests\Feature;

use App\Models\Documentacion;
use App\Models\Equipo;
use App\Models\FrenteTrabajo;
use Illuminate\Support\Facades\DB;
use Tests\EquiposLocal;
use Tests\MySqlTestCase;

/**
 * Excel del listado de /admin/equipos: las columnas de documentos llevan el número del
 * título y la fecha de EMISIÓN de cada documento junto a su vencimiento, cada valor bajo
 * su encabezado (las letras se calculan; si se corrieran, el archivo abriría igual). La pantalla
 * manda los ids que filtró (equipos_local.js) y el servidor arma el libro.
 */
class ExportEquiposDocumentosTest extends MySqlTestCase
{
    use EquiposLocal;

    public function test_el_excel_trae_numero_del_titulo_y_las_emisiones(): void
    {
        $serial = 'TESTXLS' . strtoupper(substr(uniqid(), -9));
        $equipo = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'EXCEL', 'ANIO' => 2026, 'SERIAL_CHASIS' => $serial]);
        // Un tipo que LLEVA certificado (CertificadoRequerido): sin él la columna dice NO APLICA.
        \Illuminate\Support\Facades\DB::table('equipos')->where('ID_EQUIPO', $equipo->ID_EQUIPO)
            ->update(['id_tipo_equipo' => \Illuminate\Support\Facades\DB::table('tipo_equipos')->where('nombre', 'EXCAVADORA')->value('id')]);
        Documentacion::create([
            'ID_EQUIPO' => $equipo->ID_EQUIPO,
            'NRO_DE_DOCUMENTO' => '260110691985', 'NOMBRE_DEL_TITULAR' => 'Constructora Vidalsa 27, C.A',
            'LINK_DOC_PROPIEDAD' => '/storage/google/titulo', 'FECHA_EMISION_PROPIEDAD' => '2025-03-04',
            'LINK_POLIZA_SEGURO' => '/storage/google/poliza', 'FECHA_EMISION_POLIZA' => '2026-06-09', 'FECHA_VENC_POLIZA' => '2027-06-09',
            'LINK_RACDA' => '/storage/google/racda', 'FECHA_EMISION_RACDA' => '2025-07-14', 'FECHA_RACDA' => '2027-07-14',
        ]);

        $admin = $this->superAdminGlobal();
        $ids = $this->idsExportarLocal($admin, ['search_query' => $serial]);
        $this->assertSame([$equipo->ID_EQUIPO], $ids['equipos']);

        $resp = $this->descargarExcel(fn () => $this->actingAs($admin)->post(route('equipos.export'), ['ids' => implode(',', $ids['equipos'])]));
        $resp->assertOk();
        $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($resp->baseResponse->getFile()->getPathname())->getSheetByName('Equipos');

        // Sin frente elegido sale la columna FRENTE: los documentos empiezan en la L (12).
        $fila = [];
        foreach (range(12, 27) as $i) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            $fila[str_replace("\n", ' ', (string) $hoja->getCell($col . '5')->getValue())] = (string) $hoja->getCell($col . '6')->getValue();
        }

        $this->assertSame([
            'TÍTULO DE PROPIEDAD' => 'SÍ', 'N° DEL TÍTULO' => '260110691985',
            'TITULAR' => 'CONSTRUCTORA VIDALSA 27, C.A', 'EMISIÓN TÍTULO' => '04/03/2025',
            'PÓLIZA' => 'SÍ', 'EMISIÓN PÓLIZA' => '09/06/2026', 'VENC. PÓLIZA' => '09/06/2027',
            'RACDA' => 'SÍ', 'EMISIÓN RACDA' => '14/07/2025', 'VENC. RACDA' => '14/07/2027',
            'ROTC' => 'NO', 'EMISIÓN ROTC' => '—', 'VENC. ROTC' => '—',
            'CERTIFICADO' => 'NO', 'VENC. CERTIF.' => '—',
            '' => '',   // la columna 27 tiene que estar vacía: no sobra ninguna
        ], $fila);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $hoja->getCell('M6')->getDataType(),
            'el número del título va como texto, no como 2,6E+11');
        $this->assertSame('FECHA: ' . date('d/m/Y'), (string) $hoja->getCell('U3')->getValue(), 'EDICIÓN/REVISIÓN/FECHA siguen en las 6 últimas columnas (U..Z)');
    }

    public function test_el_excel_de_todos_los_frentes_trae_los_de_fuera_de_flota(): void
    {
        // Con «todos los frentes» la tabla esconde los frentes fuera de la flota (aquí, uno
        // ESPECIAL como Asignaciones Especiales), pero el Excel tiene que traerlos (10-12-2026).
        $frente = FrenteTrabajo::create(['NOMBRE_FRENTE' => 'ESPECIAL PRUEBA ' . strtoupper(substr(uniqid(), -6)),
            'TIPO_FRENTE' => 'ESPECIAL', 'ESTATUS_FRENTE' => 'ACTIVO']);
        $equipo = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'ESPECIAL', 'ANIO' => 2026,
            'SERIAL_CHASIS' => 'TESTESP' . strtoupper(substr(uniqid(), -9))]);
        DB::table('equipos')->where('ID_EQUIPO', $equipo->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $frente->ID_FRENTE]);

        $admin = $this->superAdminGlobal();
        $this->assertContains($equipo->ID_EQUIPO, $this->idsExportarLocal($admin, ['id_frente' => 'all'])['equipos']);
        $this->assertContains($equipo->ID_EQUIPO, $this->idsExportarLocal($admin, ['id_frente' => (string) $frente->ID_FRENTE])['equipos']);
    }

    public function test_el_excel_no_trae_anclados_ni_el_nombre_de_frentes_que_el_usuario_no_ve(): void
    {
        // Chuto en un frente que el usuario ve; su batea, anclada a él, en uno que tiene bloqueado, y
        // otra anclada sin frente (S/A), que sí tiene que salir.
        $marca = strtoupper(substr(uniqid(), -6));
        $visible = FrenteTrabajo::create(['NOMBRE_FRENTE' => 'VISIBLE PRUEBA ' . $marca, 'ESTATUS_FRENTE' => 'ACTIVO']);
        $ajeno = FrenteTrabajo::create(['NOMBRE_FRENTE' => 'AJENO PRUEBA ' . $marca, 'ESTATUS_FRENTE' => 'ACTIVO']);
        $chuto = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'CHUTO', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TESTCHU' . $marca]);
        $batea = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'BATEA', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TESTBAT' . $marca]);
        $sinFrente = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'BATEA SA', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TESTBSA' . $marca]);
        DB::table('equipos')->where('ID_EQUIPO', $chuto->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $visible->ID_FRENTE]);
        DB::table('equipos')->where('ID_EQUIPO', $batea->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $ajeno->ID_FRENTE, 'ID_ANCLAJE' => $chuto->ID_EQUIPO]);
        DB::table('equipos')->where('ID_EQUIPO', $sinFrente->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => null, 'ID_ANCLAJE' => $chuto->ID_EQUIPO]);

        $admin = $this->superAdminGlobal();
        $excel = function (array $datos) use ($admin): string {
            $resp = $this->descargarExcel(fn () => $this->actingAs($admin->fresh())->post(route('equipos.export'), $datos));
            $resp->assertOk();
            $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($resp->baseResponse->getFile()->getPathname())->getSheetByName('Equipos');
            return json_encode($hoja->toArray(null, false, false), JSON_UNESCAPED_UNICODE);
        };

        // Sin bloqueo, la batea sale debajo de su chuto y el título lleva el frente pedido.
        $todo = $excel(['ids' => (string) $chuto->ID_EQUIPO, 'id_frente' => (string) $ajeno->ID_FRENTE]);
        $this->assertStringContainsString('TESTBAT' . $marca, $todo);
        $this->assertStringContainsString('AJENO PRUEBA ' . $marca, $todo);

        // Con el frente de la batea bloqueado, ni ella ni el nombre de ese frente.
        DB::table('usuarios')->where('ID_USUARIO', $admin->ID_USUARIO)->update(['ID_FRENTE_BLOQUEADO' => (string) $ajeno->ID_FRENTE]);
        $recortado = $excel(['ids' => (string) $chuto->ID_EQUIPO, 'id_frente' => (string) $ajeno->ID_FRENTE]);
        $this->assertStringContainsString('TESTCHU' . $marca, $recortado);
        $this->assertStringNotContainsString('TESTBAT' . $marca, $recortado);
        $this->assertStringNotContainsString('AJENO PRUEBA ' . $marca, $recortado);
        $this->assertStringContainsString('TESTBSA' . $marca, $recortado, 'el anclado sin frente sigue saliendo con su chuto');
        $this->assertStringContainsString('FRENTE NO DISPONIBLE', $recortado, 'un frente fuera de su alcance no se titula "todos los frentes"');
    }
}
