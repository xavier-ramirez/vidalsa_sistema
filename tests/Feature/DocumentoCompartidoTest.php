<?php

namespace Tests\Feature;

use App\Jobs\DeleteGoogleDriveFile;
use App\Models\Documentacion;
use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\FrenteTrabajo;
use App\Models\Usuario;
use App\Services\CargaMasivaDocumentos;
use App\Services\GoogleDriveService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\DriveFalso;
use Tests\MySqlTestCase;

/**
 * Un mismo PDF enlazado a varias fichas (un RACDA de varias unidades, el título de 13
 * auxiliares). Eliminarlo o sustituirlo en UNA ficha cambia solo ESA fila; las demás siguen
 * con el suyo y el archivo NO va a la papelera de Drive. Sale de Drive solo cuando ya
 * ninguna ficha lo enlaza.
 *
 * Como en el SERVIDOR (DRIVE_ES_SERVIDOR=true) y con el job corriendo de verdad tras cada
 * petición, sobre el Drive de mentira de Tests\DriveFalso: nada sale a la red ni toca el
 * Drive real. La transacción de cada caso revierte la base.
 */
class DocumentoCompartidoTest extends MySqlTestCase
{
    private const COMPARTIDO = 'racda-compartido-prueba';

    private DriveFalso $drive;

    /** Jobs ya corridos (Bus::fake los guarda todos). */
    private int $corridos = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Bus::fake([DeleteGoogleDriveFile::class]);
        $this->drive = DriveFalso::instalar();
        config(['services.drive.es_servidor' => true]);
    }

    protected function tearDown(): void
    {
        DriveFalso::quitar();
        parent::tearDown();
    }

    private function usuario(): Usuario
    {
        $u = Usuario::where('REQUIERE_CAMBIO_CLAVE', 0)->whereNotNull('PERMISOS')->get()
            ->first(fn ($usr) => in_array('super.admin', array_map('strtolower', $usr->PERMISOS), true));
        $this->assertNotNull($u, 'hace falta un super.admin activo');
        return $u;
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.5\n" . str_repeat('x', 2048) . "\n%%EOF\n");
    }

    /** Lo que hace el servidor después de responder: correr los jobs pendientes. Devuelve la papelera. */
    private function despuesDeResponder(): array
    {
        $jobs = Bus::dispatchedAfterResponse(DeleteGoogleDriveFile::class)->values();
        foreach ($jobs->slice($this->corridos) as $job) $job->handle();
        $this->corridos = $jobs->count();
        return $this->drive->papelera();
    }

    /** Tres unidades con el MISMO RACDA y cada una con su ROTC propio. */
    private function tresConElMismoRacda(): array
    {
        return collect([1, 2, 3])->map(function ($n) {
            $e = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'COMPARTIDO', 'ANIO' => 2026,
                'SERIAL_CHASIS' => 'TESTCOMP' . $n . strtoupper(uniqid())]);
            Documentacion::create(['ID_EQUIPO' => $e->ID_EQUIPO,
                'LINK_RACDA' => '/storage/google/' . self::COMPARTIDO . '?v=' . $n,
                'LINK_ROTC'  => '/storage/google/rotc-propio-' . $e->ID_EQUIPO . '?v=1']);
            return $e;
        })->all();
    }

    private function racda(Equipo $e): ?string
    {
        return Documentacion::where('ID_EQUIPO', $e->ID_EQUIPO)->value('LINK_RACDA');
    }

    private function sigueConElCompartido(Equipo ...$equipos): void
    {
        foreach ($equipos as $e) {
            $this->assertStringContainsString(self::COMPARTIDO, (string) $this->racda($e), "La unidad {$e->ID_EQUIPO} perdió su RACDA");
        }
    }

    // ── Equipos, uno a uno ─────────────────────────────────────────────────────────

    public function test_eliminar_en_una_unidad_no_se_lo_quita_a_las_demas(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();

        $this->actingAs($this->usuario())
            ->deleteJson(route('equipos.deleteDoc', $a->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();

        $this->assertNull($this->racda($a));
        $this->sigueConElCompartido($b, $c);
        $this->assertSame([], $this->despuesDeResponder(), 'El RACDA lo usan otras dos: no va a la papelera');
    }

    public function test_la_copia_local_del_compartido_se_queda_y_la_del_propio_se_va(): void
    {
        [$a] = $this->tresConElMismoRacda();
        $propio = 'rotc-propio-' . $a->ID_EQUIPO;
        $disco = Storage::disk('local');
        $disco->put(GoogleDriveService::rutaCopiaLocal(self::COMPARTIDO), '%PDF-1.4 compartido');
        $disco->put(GoogleDriveService::rutaCopiaLocal($propio), '%PDF-1.4 propio');
        $this->actingAs($this->usuario());

        $this->deleteJson(route('equipos.deleteDoc', $a->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();
        $this->deleteJson(route('equipos.deleteDoc', $a->ID_EQUIPO), ['doc_type' => 'rotc'])->assertOk();
        $this->despuesDeResponder();

        // Las otras dos lo siguen abriendo desde el disco, y se puede volver a guardar.
        $disco->assertExists(GoogleDriveService::rutaCopiaLocal(self::COMPARTIDO));
        $this->assertFalse(GoogleDriveService::fueOlvidado(self::COMPARTIDO));
        $disco->assertMissing(GoogleDriveService::rutaCopiaLocal($propio));
        $this->assertTrue(GoogleDriveService::fueOlvidado($propio));
    }

    public function test_sustituir_desde_el_visor_cambia_solo_esa_unidad(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();

        $this->actingAs($this->usuario())->post(route('equipos.uploadDoc', $a->ID_EQUIPO),
            ['doc_type' => 'racda', 'file' => $this->pdf(), 'expiration_date' => now()->addYear()->toDateString()],
            ['Accept' => 'application/json'])->assertOk();

        $this->assertStringStartsWith('/storage/google/falso-1?v=', $this->racda($a));
        $this->sigueConElCompartido($b, $c);
        $this->assertSame([], $this->despuesDeResponder());
    }

    public function test_sustituir_desde_editar_equipo_cambia_solo_esa_unidad(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();

        $this->actingAs($this->usuario())->put(route('equipos.update', $a->ID_EQUIPO), [
            'TIPO_EQUIPO' => 'CAMIONETA', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA',
            'MARCA' => $a->MARCA, 'MODELO' => $a->MODELO, 'ANIO' => $a->ANIO, 'SERIAL_CHASIS' => $a->SERIAL_CHASIS,
            'ESTADO_OPERATIVO' => 'OPERATIVO',
            'documentacion' => ['PLACA' => '', 'FECHA_RACDA' => now()->addYear()->toDateString()],
            'doc_racda' => $this->pdf(),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $this->assertStringStartsWith('/storage/google/falso-1?v=', $this->racda($a));
        $this->sigueConElCompartido($b, $c);
        $this->assertSame([], $this->despuesDeResponder());
    }

    public function test_un_documento_propio_si_va_a_la_papelera_al_sustituirlo(): void
    {
        [$a] = $this->tresConElMismoRacda();

        $this->actingAs($this->usuario())->post(route('equipos.uploadDoc', $a->ID_EQUIPO),
            ['doc_type' => 'rotc', 'file' => $this->pdf(), 'expiration_date' => now()->addYear()->toDateString()],
            ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['rotc-propio-' . $a->ID_EQUIPO], $this->despuesDeResponder(), 'Solo era suyo: a la papelera (se recupera 30 días)');
    }

    public function test_una_unidad_en_la_papelera_del_sistema_tambien_lo_conserva(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();
        $this->actingAs($this->usuario());
        $this->deleteJson(route('equipos.deleteDoc', $c->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();
        $b->delete();   // a la papelera del sistema: si se restaura, tiene que abrir

        $this->deleteJson(route('equipos.deleteDoc', $a->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();

        $this->sigueConElCompartido($b);
        $this->assertSame([], $this->despuesDeResponder());
    }

    public function test_cuando_ya_nadie_lo_usa_sale_de_drive(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();
        $this->actingAs($this->usuario());

        foreach ([$a, $b] as $e) {
            $this->deleteJson(route('equipos.deleteDoc', $e->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();
            $this->assertSame([], $this->despuesDeResponder());
        }
        $this->deleteJson(route('equipos.deleteDoc', $c->ID_EQUIPO), ['doc_type' => 'racda'])->assertOk();

        $this->assertSame([self::COMPARTIDO], $this->despuesDeResponder(), 'La última que lo tenía: ahora sí, a la papelera');
    }

    // ── Carga masiva ───────────────────────────────────────────────────────────────

    public function test_carga_masiva_sustituye_unidad_por_unidad_y_el_viejo_sale_con_la_ultima(): void
    {
        [$a, $b, $c] = $this->tresConElMismoRacda();
        $this->actingAs($this->usuario());
        $masiva = app(CargaMasivaDocumentos::class);
        $nuevo = '/storage/google/racda-nuevo-prueba?v=1';
        $vence = now()->addYear()->toDateString();

        $this->assertTrue($masiva->aplicar($a->ID_EQUIPO, 'racda', $nuevo, $vence, null, true)['ok']);
        $this->assertSame($nuevo, $this->racda($a));
        $this->sigueConElCompartido($b, $c);
        $this->assertSame([], $this->despuesDeResponder(), 'Las otras dos siguen con el viejo');

        $this->assertTrue($masiva->aplicar($b->ID_EQUIPO, 'racda', $nuevo, $vence, null, true)['ok']);
        $this->sigueConElCompartido($c);
        $this->assertSame([], $this->despuesDeResponder());

        $this->assertTrue($masiva->aplicar($c->ID_EQUIPO, 'racda', $nuevo, $vence, null, true)['ok']);
        $this->assertSame([self::COMPARTIDO], $this->despuesDeResponder(), 'Con la última, el viejo ya no lo usa nadie');
        foreach ([$a, $b, $c] as $e) $this->assertSame($nuevo, $this->racda($e));
    }

    // ── Auxiliares ─────────────────────────────────────────────────────────────────

    /** Dos auxiliares con el MISMO título de propiedad. */
    private function dosConElMismoTitulo(): array
    {
        $frente = FrenteTrabajo::value('ID_FRENTE');
        return collect([1, 2])->map(fn ($n) => EquipoAuxiliar::create([
            'TIPO' => 'COMPRESOR', 'MARCA' => 'PRUEBA', 'MODELO' => 'COMPARTIDO', 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'SERIAL' => 'AUXCOMP' . $n . random_int(100000, 999999), 'ID_FRENTE_ACTUAL' => $frente,
            'LINK_DOC_PROPIEDAD' => '/storage/google/' . self::COMPARTIDO . '?v=' . $n,
        ]))->all();
    }

    public function test_auxiliar_eliminar_en_uno_no_se_lo_quita_al_otro(): void
    {
        [$a, $b] = $this->dosConElMismoTitulo();

        $this->actingAs($this->usuario())
            ->deleteJson(route('equipos-auxiliares.deleteDoc', $a->ID_AUXILIAR), ['doc_type' => 'propiedad'])->assertOk();

        $this->assertNull($a->fresh()->LINK_DOC_PROPIEDAD);
        $this->assertStringContainsString(self::COMPARTIDO, $b->fresh()->LINK_DOC_PROPIEDAD);
        $this->assertSame([], $this->despuesDeResponder());
    }

    public function test_auxiliar_sustituir_en_uno_cambia_solo_ese(): void
    {
        [$a, $b] = $this->dosConElMismoTitulo();

        $this->actingAs($this->usuario())->post(route('equipos-auxiliares.uploadDoc', $a->ID_AUXILIAR),
            ['doc_type' => 'propiedad', 'file' => $this->pdf()], ['Accept' => 'application/json'])->assertOk();

        $this->assertStringStartsWith('/storage/google/falso-1?v=', $a->fresh()->LINK_DOC_PROPIEDAD);
        $this->assertStringContainsString(self::COMPARTIDO, $b->fresh()->LINK_DOC_PROPIEDAD);
        $this->assertSame([], $this->despuesDeResponder());
    }

    public function test_auxiliar_carga_masiva_sustituye_solo_ese(): void
    {
        [$a, $b] = $this->dosConElMismoTitulo();
        $this->actingAs($this->usuario());

        $r = app(CargaMasivaDocumentos::class)->aplicar($a->ID_AUXILIAR, 'propiedad', '/storage/google/titulo-nuevo-prueba?v=1', null, null, true, false, true);

        $this->assertTrue($r['ok'], $r['mensaje'] ?? '');
        $this->assertStringContainsString(self::COMPARTIDO, $b->fresh()->LINK_DOC_PROPIEDAD);
        $this->assertSame([], $this->despuesDeResponder());
    }

    // ── El PC de desarrollo ────────────────────────────────────────────────────────

    public function test_en_el_pc_de_desarrollo_nada_va_a_la_papelera_aunque_sea_propio(): void
    {
        config(['services.drive.es_servidor' => false]);
        [$a] = $this->tresConElMismoRacda();

        $this->actingAs($this->usuario())->post(route('equipos.uploadDoc', $a->ID_EQUIPO),
            ['doc_type' => 'rotc', 'file' => $this->pdf(), 'expiration_date' => now()->addYear()->toDateString()],
            ['Accept' => 'application/json'])->assertOk();

        $this->assertSame([], $this->despuesDeResponder(), 'Desde tu PC no se toca el Drive del servidor');
    }
}
