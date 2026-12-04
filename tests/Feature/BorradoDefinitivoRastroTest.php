<?php

namespace Tests\Feature;

use App\Jobs\DeleteGoogleDriveFile;
use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\Falla;
use App\Models\FrenteTrabajo;
use App\Models\VerificacionDocumento;
use App\Support\EnlacesDocumentos;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Borrar para siempre un equipo o un auxiliar se lleva lo mismo en los dos módulos: sus
 * reportes de falla con su auditoría, la bitácora, las movilizaciones y las verificaciones
 * de documentos. Y un PDF que otra ficha también enlaza no se va a la papelera de Drive.
 * La transacción de cada caso lo revierte todo.
 */
class BorradoDefinitivoRastroTest extends MySqlTestCase
{
    private function equipo(): Equipo
    {
        return Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'RASTRO', 'ANIO' => 2026,
            'SERIAL_CHASIS' => 'TESTRAS' . strtoupper(uniqid())]);
    }

    private function auxiliar(): EquipoAuxiliar
    {
        return EquipoAuxiliar::create(['TIPO' => 'COMPRESOR', 'MARCA' => 'PRUEBA', 'MODELO' => 'RASTRO',
            'SERIAL' => 'AUXRAS' . random_int(100000, 999999)]);
    }

    /** Un rastro de cada clase para el activo; devuelve el ID de su falla. */
    private function rastro(string $tipo, int $id, string $col): int
    {
        $u = $this->superAdminGlobal();
        $falla = Falla::create([
            'CODIGO_REPORTE' => 'TEST-' . uniqid(), 'ID_USUARIO_REPORTA' => $u->ID_USUARIO,
            'ACTIVO_TIPO' => $tipo, 'ACTIVO_ID' => $id,
            'TIPO_REPORTE' => 'corto', 'ESTADO_REPORTE' => 'cerrado', 'FECHA_EMISION' => now(),
        ]);
        $falla->delete();   // archivada: también se va
        DB::table('fallas_audit_log')->insert(['ID_FALLA' => $falla->ID_FALLA, 'ACTIVO_TIPO' => $tipo,
            'ACTIVO_ID' => $id, 'ACCION' => 'create', 'ID_USUARIO' => $u->ID_USUARIO]);
        DB::table('equipo_audit_log')->insert([$col => $id, 'ACCION' => 'edit']);
        $frente = FrenteTrabajo::value('ID_FRENTE');
        DB::table('movilizacion_historial')->insert([$col => $id, 'ID_FRENTE_ORIGEN' => $frente,
            'ID_FRENTE_DESTINO' => $frente, 'USUARIO_REGISTRO' => 'prueba']);
        DB::table('verificacion_documento_registro')->insert([$col => $id, 'ESTADO' => 'OK']);
        return $falla->ID_FALLA;
    }

    private function assertSinRastro(string $tipo, int $id, string $col, int $idFalla): void
    {
        $this->assertFalse(Falla::withTrashed()->where('ACTIVO_TIPO', $tipo)->where('ACTIVO_ID', $id)->exists());
        $this->assertFalse(DB::table('fallas_audit_log')->where('ID_FALLA', $idFalla)->exists());
        foreach (['equipo_audit_log', 'movilizacion_historial', 'verificacion_documento_registro'] as $tabla) {
            $this->assertFalse(DB::table($tabla)->where($col, $id)->exists(), "Quedó rastro en $tabla");
        }
    }

    public function test_equipo_borrado_para_siempre_no_deja_rastro(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $e = $this->equipo();
        $idFalla = $this->rastro('equipo', $e->ID_EQUIPO, 'ID_EQUIPO');
        DB::table('gps_lecturas')->insert(['ID_EQUIPO' => $e->ID_EQUIPO, 'KM' => 1, 'LEIDO_EN' => now()]);
        $e->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $e->ID_EQUIPO))->assertOk();

        $this->assertSinRastro('equipo', $e->ID_EQUIPO, 'ID_EQUIPO', $idFalla);
        $this->assertFalse(DB::table('gps_lecturas')->where('ID_EQUIPO', $e->ID_EQUIPO)->exists());
    }

    public function test_auxiliar_borrado_para_siempre_no_deja_rastro(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $a = $this->auxiliar();
        $idFalla = $this->rastro('equipo_auxiliar', $a->ID_AUXILIAR, 'ID_AUXILIAR');
        $a->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos-auxiliares.forceDelete', $a->ID_AUXILIAR))->assertOk();

        $this->assertSinRastro('equipo_auxiliar', $a->ID_AUXILIAR, 'ID_AUXILIAR', $idFalla);
    }

    public function test_el_rastro_de_otro_activo_no_se_toca(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $borrado = $this->equipo();
        $otro = $this->equipo();
        $idFalla = $this->rastro('equipo', $otro->ID_EQUIPO, 'ID_EQUIPO');
        $borrado->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $borrado->ID_EQUIPO))->assertOk();

        $this->assertTrue(Falla::withTrashed()->whereKey($idFalla)->exists());
        $this->assertTrue(DB::table('fallas_audit_log')->where('ID_FALLA', $idFalla)->exists());
        foreach (['equipo_audit_log', 'movilizacion_historial', 'verificacion_documento_registro'] as $tabla) {
            $this->assertTrue(DB::table($tabla)->where('ID_EQUIPO', $otro->ID_EQUIPO)->exists(), "Se borró el de otro en $tabla");
        }
    }

    public function test_la_foto_que_otra_ficha_usa_se_queda_aunque_lleve_otro_v(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $foto = 'PRUEBA_FOTO_' . uniqid();
        $borrado = $this->equipo();
        $otro = $this->equipo();
        $borrado->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=1"]);
        $otro->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=2"]);
        $a = $this->auxiliar();
        $b = $this->auxiliar();
        $a->update(['FOTO' => "/storage/google/{$foto}AUX?v=1"]);
        $b->update(['FOTO' => "/storage/google/{$foto}AUX?v=2"]);
        $borrado->delete();
        $a->delete();

        $this->actingAs($this->superAdminGlobal());
        $this->deleteJson(route('equipos.forceDelete', $borrado->ID_EQUIPO))->assertOk();
        $this->deleteJson(route('equipos-auxiliares.forceDelete', $a->ID_AUXILIAR))->assertOk();

        Bus::assertNotDispatchedAfterResponse(DeleteGoogleDriveFile::class);
    }

    public function test_una_propuesta_de_la_carga_masiva_pendiente_se_queda_sin_la_ficha(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $e = $this->equipo();
        $pendiente = DB::table('verificacion_documento_registro')->insertGetId(['ID_EQUIPO' => $e->ID_EQUIPO,
            'ESTADO' => VerificacionDocumento::POR_ENGANCHAR, 'ORIGEN' => VerificacionDocumento::DE_CARGA_MASIVA]);
        $aplicada = DB::table('verificacion_documento_registro')->insertGetId(['ID_EQUIPO' => $e->ID_EQUIPO,
            'ESTADO' => VerificacionDocumento::APLICADO, 'ORIGEN' => VerificacionDocumento::DE_CARGA_MASIVA]);
        $e->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $e->ID_EQUIPO))->assertOk();

        $fila = DB::table('verificacion_documento_registro')->where('ID_REGISTRO', $pendiente)->first();
        $this->assertNotNull($fila, 'La propuesta pendiente sigue en Revisión de documentos');
        $this->assertNull($fila->ID_EQUIPO);
        $this->assertFalse(DB::table('verificacion_documento_registro')->where('ID_REGISTRO', $aplicada)->exists());
    }

    /** Una propuesta pendiente de la carga masiva, con estas fichas en su lista. */
    private function propuesta(array $fichas, array $extra = []): int
    {
        $driveId = 'PRUEBA_PROP_' . uniqid();
        $primera = $fichas[0] ?? null;
        return VerificacionDocumento::create([
            'ID_EQUIPO' => $primera && !$primera['auxiliar'] ? $primera['id'] : null,
            'ID_AUXILIAR' => $primera && $primera['auxiliar'] ? $primera['id'] : null,
            'TIPO' => 'racda', 'DRIVE_ID' => $driveId, 'ARCHIVO' => 'prueba.pdf',
            'ORIGEN' => VerificacionDocumento::DE_CARGA_MASIVA, 'ESTADO' => VerificacionDocumento::POR_ENGANCHAR,
            'PROPUESTA' => ['tipo' => 'racda', 'link' => "/storage/google/$driveId", 'equipos' => $fichas] + $extra,
        ])->ID_REGISTRO;
    }

    public function test_la_propuesta_de_una_sola_unidad_queda_sin_ficha(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $e = $this->equipo();
        $fila = $this->propuesta([['id' => $e->ID_EQUIPO, 'auxiliar' => false, 'placa' => 'AB1', 'serial' => 'S1']]);
        $e->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $e->ID_EQUIPO))->assertOk();

        $v = VerificacionDocumento::find($fila);
        $this->assertSame(VerificacionDocumento::SIN_FICHA, $v->ESTADO);
        $this->assertNull($v->ID_EQUIPO);
        $this->assertSame([], $v->PROPUESTA['equipos'], 'el reintento de cada hora ya no busca la ficha borrada');
    }

    public function test_la_unidad_borrada_de_un_pdf_de_varias_pasa_a_las_que_faltan(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $borrado = $this->equipo();
        $otro = $this->equipo();
        $aux = $this->auxiliar();
        $fila = $this->propuesta([
            ['id' => $otro->ID_EQUIPO, 'auxiliar' => false, 'placa' => 'OT1', 'serial' => 'SOT', 'coincide_por' => 'la placa OT1'],
            ['id' => $borrado->ID_EQUIPO, 'auxiliar' => false, 'placa' => 'BO1', 'serial' => 'SBO', 'coincide_por' => 'la placa BO1'],
            // Un auxiliar con el mismo número de ID no es el equipo borrado.
            ['id' => $borrado->ID_EQUIPO, 'auxiliar' => true, 'placa' => null, 'serial' => 'AUXS'],
        ], ['faltan' => [['codigo' => 'XX9']]]);
        $borrado->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $borrado->ID_EQUIPO))->assertOk();

        $v = VerificacionDocumento::find($fila);
        $this->assertSame(VerificacionDocumento::POR_ENGANCHAR, $v->ESTADO);
        $this->assertSame($otro->ID_EQUIPO, $v->ID_EQUIPO, 'la fila era de la otra ficha: no cambia');
        $this->assertSame([[$otro->ID_EQUIPO, false], [$borrado->ID_EQUIPO, true]],
            array_map(fn ($f) => [$f['id'], $f['auxiliar']], $v->PROPUESTA['equipos']));
        $this->assertSame(['XX9', 'BO1'], array_column($v->PROPUESTA['faltan'], 'codigo'), 'se ata a otra ficha por su placa');
    }

    public function test_el_pdf_de_una_propuesta_pendiente_no_va_a_la_papelera(): void
    {
        $e = $this->equipo();
        $fila = $this->propuesta([['id' => $e->ID_EQUIPO, 'auxiliar' => false, 'placa' => 'AB1', 'serial' => 'S1']]);
        $driveId = VerificacionDocumento::find($fila)->DRIVE_ID;
        $this->assertTrue(EnlacesDocumentos::esPropuestaPendiente($driveId));

        VerificacionDocumento::whereKey($fila)->update(['ESTADO' => VerificacionDocumento::APLICADO]);
        $this->assertFalse(EnlacesDocumentos::esPropuestaPendiente($driveId), 'aplicada ya no la protege');
    }

    public function test_la_foto_local_compartida_se_queda_aunque_lleve_otro_v(): void
    {
        $a = $this->auxiliar();
        $b = $this->auxiliar();
        $ruta = '/storage/equipos_auxiliares/prueba_' . uniqid() . '.webp';
        $a->update(['FOTO' => "$ruta?v=1"]);
        $b->update(['FOTO' => "$ruta?v=2"]);

        $this->assertTrue(\App\Support\RastroDelActivo::fotoCompartida('equipos_auxiliares', 'FOTO', 'ID_AUXILIAR', $a->ID_AUXILIAR, "$ruta?v=1"));
        $b->update(['FOTO' => null]);
        $this->assertFalse(\App\Support\RastroDelActivo::fotoCompartida('equipos_auxiliares', 'FOTO', 'ID_AUXILIAR', $a->ID_AUXILIAR, "$ruta?v=1"));
    }

    public function test_un_pdf_que_otra_unidad_enlaza_no_va_a_la_papelera(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $compartido = 'PRUEBA_RACDA_COMPARTIDO_' . uniqid();
        $propio = 'PRUEBA_ROTC_PROPIO_' . uniqid();
        $borrado = $this->equipo();
        $otro = $this->equipo();
        DB::table('documentacion')->insert(['ID_EQUIPO' => $borrado->ID_EQUIPO,
            'LINK_RACDA' => "/storage/google/$compartido?v=1", 'LINK_ROTC' => "/storage/google/$propio?v=1"]);
        DB::table('documentacion')->insert(['ID_EQUIPO' => $otro->ID_EQUIPO, 'LINK_RACDA' => "/storage/google/$compartido?v=2"]);
        $borrado->delete();

        $this->actingAs($this->superAdminGlobal())->deleteJson(route('equipos.forceDelete', $borrado->ID_EQUIPO))->assertOk();

        // Los dos pasan por el job, que decide justo antes de retirar el archivo.
        Bus::assertDispatchedAfterResponse(DeleteGoogleDriveFile::class, 2);
        $this->assertTrue(EnlacesDocumentos::sigueEnUso($compartido), 'El RACDA lo sigue usando la otra unidad: se queda');
        $this->assertFalse(EnlacesDocumentos::sigueEnUso($propio), 'El ROTC era solo suyo: va a la papelera');
    }
}
