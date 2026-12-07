<?php

namespace Tests\Feature;

use App\Jobs\DeleteGoogleDriveFile;
use App\Models\Documentacion;
use App\Models\Equipo;
use App\Models\Usuario;
use App\Services\GoogleDriveService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\DriveFalso;
use Tests\MySqlTestCase;

/**
 * PDF de equipos: mismo camino que los de auxiliares (GoogleDriveService::subirPdf y
 * borrarTrasResponder). Se reemplaza SOLO la API de Google (Tests\DriveFalso): uploadFile
 * y subirPdf reales corren enteros —con la copia local que evita volver a bajar el PDF—
 * y nada sale a la red.
 */
class DocsEquipoEnDriveTest extends MySqlTestCase
{
    private DriveFalso $drive;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Bus::fake([DeleteGoogleDriveFile::class]);

        $this->drive = DriveFalso::instalar();
    }

    protected function tearDown(): void
    {
        DriveFalso::quitar();
        parent::tearDown();
    }

    /** super.admin real sin cambio de clave pendiente (si no, el middleware lo desvía). */
    private function usuario(): Usuario
    {
        $u = Usuario::where('REQUIERE_CAMBIO_CLAVE', 0)->whereNotNull('PERMISOS')->get()
            ->first(fn ($usr) => in_array('super.admin', array_map('strtolower', $usr->PERMISOS), true));
        $this->assertNotNull($u, 'hace falta un super.admin activo');

        return $u;
    }

    /** Equipo propio con un ROTC ya cargado; la transacción del caso lo revierte. */
    private function equipoConRotc(): Equipo
    {
        $equipo = Equipo::create([
            'MARCA' => 'PRUEBA', 'MODELO' => 'DOC-DRIVE', 'ANIO' => 2026,
            'SERIAL_CHASIS' => 'TEST-DOCDRIVE-' . uniqid(),
        ]);
        Documentacion::create(['ID_EQUIPO' => $equipo->ID_EQUIPO, 'LINK_ROTC' => '/storage/google/rotc-viejo?v=1']);

        return $equipo;
    }

    private function pdf(): UploadedFile
    {
        // createWithContent y no create(): create deja un archivo de CERO bytes con un tamano
        // declarado, y subirPdf comprueba que el PDF este entero (cabecera y marca de fin).
        return UploadedFile::fake()->createWithContent('rotc.pdf', "%PDF-1.5
" . str_repeat('x', 2048) . "
%%EOF
");
    }

    public function test_subir_desde_el_visor_deja_copia_local_y_borra_el_viejo_despues_de_responder(): void
    {
        $equipo = $this->equipoConRotc();
        $vence  = now()->addYear()->toDateString();
        // Una gestion de renovacion abierta: con el documento nuevo y vigente, termina.
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update([
            'rotc_gestion_frente_id' => \App\Models\FrenteTrabajo::value('ID_FRENTE'),
            'rotc_gestion_fecha'     => now(),
        ]);

        $res = $this->actingAs($this->usuario())
            ->post("/admin/equipos/{$equipo->ID_EQUIPO}/upload-doc", ['doc_type' => 'rotc', 'file' => $this->pdf(), 'expiration_date' => $vence], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['success' => true, 'vencimiento' => $vence]);
        $link = $res->json('link');

        $doc = $equipo->documentacion()->first();
        $this->assertStringStartsWith('/storage/google/falso-1?v=', $link);
        $this->assertSame($link, $doc->LINK_ROTC);
        $this->assertStringStartsWith($vence, (string) $doc->getRawOriginal('FECHA_ROTC'), 'la fecha viaja con el PDF');
        $this->assertNull($doc->rotc_gestion_frente_id, 'la gestion termina con un documento vigente');
        // El historial guarda la fecha como una edicion del visor (antes → despues).
        $log = \App\Models\EquipoAuditLog::where('ID_EQUIPO', $equipo->ID_EQUIPO)->where('ACCION', 'metadata_rotc')->first();
        $this->assertNotNull($log, 'el cambio de fecha no quedo en el historial');
        $this->assertSame(['antes' => null, 'despues' => $vence], $log->CAMBIOS['FECHA_ROTC']);
        // El visor lo abre en el acto: tiene que salir del disco, no volver a bajarse de Drive.
        Storage::disk('local')->assertExists(GoogleDriveService::rutaCopiaLocal('falso-1'));
        Bus::assertDispatchedAfterResponse(DeleteGoogleDriveFile::class, 1);
    }

    public function test_un_documento_que_vence_no_se_sube_sin_fecha(): void
    {
        $equipo = $this->equipoConRotc();

        $this->actingAs($this->usuario())
            ->post("/admin/equipos/{$equipo->ID_EQUIPO}/upload-doc", ['doc_type' => 'rotc', 'file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('expiration_date');

        $this->assertSame('/storage/google/rotc-viejo?v=1', $equipo->documentacion()->first()->LINK_ROTC);
        $this->assertSame(0, $this->drive->subidos(), 'sin fecha no se llega a subir el archivo');
    }

    public function test_un_documento_que_no_vence_se_sube_sin_fecha(): void
    {
        $equipo = $this->equipoConRotc();

        $this->actingAs($this->usuario())
            ->post("/admin/equipos/{$equipo->ID_EQUIPO}/upload-doc", ['doc_type' => 'propiedad', 'file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonMissingPath('vencimiento');
    }

    public function test_el_visor_no_deja_vaciar_la_fecha(): void
    {
        $equipo = $this->equipoConRotc();
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update(['FECHA_ROTC' => '2027-01-15']);

        $this->actingAs($this->usuario())
            ->post("/admin/equipos/{$equipo->ID_EQUIPO}/update-metadata", ['doc_type' => 'rotc', 'fecha_vencimiento' => ''])
            ->assertStatus(422)
            ->assertJson(['success' => false, 'message' => 'La fecha de vencimiento es obligatoria.']);

        $this->assertStringStartsWith('2027-01-15', (string) $equipo->documentacion()->first()->getRawOriginal('FECHA_ROTC'));
    }

    public function test_el_visor_muestra_placa_y_serial_en_poliza_rotc_y_racda(): void
    {
        // Solo para mirarlos contra el PDF: se editan en el titulo de propiedad.
        $equipo = $this->equipoConRotc();
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update(['PLACA' => 'A00TEST']);
        $url = "/admin/equipos/{$equipo->ID_EQUIPO}/metadata?type=";

        foreach (['poliza', 'rotc', 'racda'] as $tipo) {
            $this->actingAs($this->usuario())->get($url . $tipo)->assertOk()
                ->assertJsonPath('data.vehiculo.placa', 'A00TEST')
                ->assertJsonPath('data.vehiculo.serial_chasis', $equipo->SERIAL_CHASIS);
        }
        // El titulo los trae como campos propios, editables.
        $this->actingAs($this->usuario())->get($url . 'propiedad')->assertOk()
            ->assertJsonMissingPath('data.vehiculo')->assertJsonPath('data.placa', 'A00TEST');
    }

    public function test_el_visor_ofrece_y_guarda_la_fecha_de_emision(): void
    {
        // El panel del visor la trae siempre (título, póliza, ROTC y RACDA) para ponerla a mano
        // cuando la verificación no la sacó del PDF. Es opcional y se puede borrar.
        $equipo = $this->equipoConRotc();
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update(['FECHA_ROTC' => '2027-01-15']);
        $url = "/admin/equipos/{$equipo->ID_EQUIPO}";

        $this->actingAs($this->usuario())->get("$url/metadata?type=rotc")
            ->assertOk()->assertJsonPath('data.fecha_emision', '');
        // La compraventa no tiene fecha de emisión: el panel no la ofrece.
        $this->actingAs($this->usuario())->get("$url/metadata?type=adicional_2")
            ->assertOk()->assertJsonMissingPath('data.fecha_emision');

        $guardar = fn (array $extra) => $this->actingAs($this->usuario())
            ->post("$url/update-metadata", ['doc_type' => 'rotc', 'fecha_vencimiento' => '2027-01-15'] + $extra);

        $guardar(['fecha_emision' => '2026-01-15'])->assertOk();
        $this->assertStringStartsWith('2026-01-15', (string) $equipo->documentacion()->first()->getRawOriginal('FECHA_EMISION_ROTC'));
        $this->actingAs($this->usuario())->get("$url/metadata?type=rotc")->assertJsonPath('data.fecha_emision', '2026-01-15');

        $guardar(['fecha_emision' => 'no-es-fecha'])->assertStatus(422)->assertJson(['message' => 'La fecha de emisión no es válida.']);
        // Un panel viejo, sin el campo, no la borra.
        $guardar([])->assertOk();
        $this->assertNotNull($equipo->documentacion()->first()->getRawOriginal('FECHA_EMISION_ROTC'));
        // Vaciarla la borra.
        $guardar(['fecha_emision' => ''])->assertOk();
        $this->assertNull($equipo->documentacion()->first()->getRawOriginal('FECHA_EMISION_ROTC'));
    }

    /** El formulario de editar equipo con un ROTC nuevo adjunto. */
    private function editarConRotc(Equipo $equipo, ?string $fechaRotc = null)
    {
        return $this->actingAs($this->usuario())
            ->put(route('equipos.update', $equipo->ID_EQUIPO), [
                'TIPO_EQUIPO'      => 'CAMIONETA',
                'CATEGORIA_FLOTA'  => 'FLOTA LIVIANA',
                'MARCA'            => $equipo->MARCA,
                'MODELO'           => $equipo->MODELO,
                'ANIO'             => $equipo->ANIO,
                'SERIAL_CHASIS'    => $equipo->SERIAL_CHASIS,
                'ESTADO_OPERATIVO' => 'OPERATIVO',
                'documentacion'    => ['PLACA' => '', 'FECHA_ROTC' => $fechaRotc ?? now()->addYear()->toDateString()],
                'doc_rotc'         => $this->pdf(),
            ], ['Accept' => 'application/json']);
    }

    public function test_editar_con_pdf_nuevo_y_la_fecha_vaciada_se_rechaza(): void
    {
        // Ya tenia fecha: era la del documento ANTERIOR, no vale para el nuevo.
        $equipo = $this->equipoConRotc();
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update(['FECHA_ROTC' => '2025-01-15']);

        $this->editarConRotc($equipo, '')
            ->assertStatus(422)
            ->assertJsonValidationErrors('documentacion.FECHA_ROTC');

        $this->assertSame('/storage/google/rotc-viejo?v=1', $equipo->documentacion()->first()->LINK_ROTC);
    }

    public function test_editar_equipo_reemplaza_el_pdf_y_borra_el_viejo_despues_de_guardar(): void
    {
        $equipo = $this->equipoConRotc();

        $this->editarConRotc($equipo)->assertOk();

        $this->assertStringStartsWith('/storage/google/falso-1?v=', $equipo->documentacion()->first()->LINK_ROTC);
        Storage::disk('local')->assertExists(GoogleDriveService::rutaCopiaLocal('falso-1'));
        Bus::assertDispatchedAfterResponse(DeleteGoogleDriveFile::class, 1);
    }

    public function test_editar_equipo_si_drive_falla_el_documento_viejo_sigue_vivo(): void
    {
        $this->drive->caido = true;
        $equipo = $this->equipoConRotc();

        $this->editarConRotc($equipo)->assertStatus(503);

        // Antes se borraba el viejo ANTES de subir el nuevo: con la subida caída se perdía.
        $this->assertSame('/storage/google/rotc-viejo?v=1', $equipo->documentacion()->first()->LINK_ROTC);
        Bus::assertNotDispatched(DeleteGoogleDriveFile::class);
    }

    /**
     * Foto y PDF se suben ANTES de abrir la transacción (subir tarda segundos y, dentro, dejaba
     * la fila del equipo bloqueada); si el guardado falla después, lo recién subido se retira.
     */
    public function test_editar_equipo_sube_antes_de_guardar_y_si_falla_retira_lo_subido(): void
    {
        $equipo = $this->equipoConRotc();
        $this->drive = new class extends DriveFalso {
            public array $niveles = [];
            public function uploadFile($folderId, $file, $name = null, $mimeType = null)
            {
                $this->niveles[] = \Illuminate\Support\Facades\DB::transactionLevel();
                return parent::uploadFile($folderId, $file, $name, $mimeType);
            }
        };
        DriveFalso::usar($this->drive);
        // El caso corre dentro de una transacción (MySqlTestCase): ese es el nivel "afuera".
        $afuera = \Illuminate\Support\Facades\DB::transactionLevel();

        Equipo::updating(function () { throw new \RuntimeException('falla al guardar (simulada)'); });
        $r = $this->actingAs($this->usuario())->put(route('equipos.update', $equipo->ID_EQUIPO), [
            'TIPO_EQUIPO' => 'CAMIONETA', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA',
            'MARCA' => $equipo->MARCA, 'MODELO' => $equipo->MODELO, 'ANIO' => $equipo->ANIO,
            'SERIAL_CHASIS' => $equipo->SERIAL_CHASIS, 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'documentacion' => ['PLACA' => '', 'FECHA_ROTC' => now()->addYear()->toDateString()],
            'doc_rotc' => $this->pdf(),
            'foto_equipo' => UploadedFile::fake()->image('foto.jpg', 40, 40),
        ], ['Accept' => 'application/json']);
        Equipo::flushEventListeners();

        $this->assertSame(500, $r->status());
        $this->assertSame([$afuera], array_unique($this->drive->niveles), 'la foto se sube fuera de la transacción del guardado');
        $subidos = $this->retirados();
        $this->assertCount(2, $subidos, 'la foto y el PDF recién subidos se retiran: ' . json_encode($subidos));
        $this->assertNotContains('rotc-viejo', $subidos, 'el documento viejo sigue vivo');
        $this->assertSame('/storage/google/rotc-viejo?v=1', Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->value('LINK_ROTC'));
    }

    /** Editar equipo con solo una foto nueva. */
    private function editarConFoto(Equipo $equipo)
    {
        return $this->actingAs($this->usuario())->put(route('equipos.update', $equipo->ID_EQUIPO), [
            'TIPO_EQUIPO' => 'CAMIONETA', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA',
            'MARCA' => $equipo->MARCA, 'MODELO' => $equipo->MODELO, 'ANIO' => $equipo->ANIO,
            'SERIAL_CHASIS' => $equipo->SERIAL_CHASIS, 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'foto_equipo' => UploadedFile::fake()->image('foto.jpg', 40, 40),
        ], ['Accept' => 'application/json']);
    }

    private function retirados(): array
    {
        return Bus::dispatchedAfterResponse(DeleteGoogleDriveFile::class)->map(fn ($j) => (fn () => $this->fileId)->call($j))->values()->all();
    }

    /** Lo que hace el servidor después de responder: corre los jobs y devuelve la papelera de Drive. */
    private function papeleraTrasResponder(): array
    {
        config(['services.drive.es_servidor' => true]);
        Bus::dispatchedAfterResponse(DeleteGoogleDriveFile::class)->each(fn ($j) => $j->handle());

        return $this->drive->papelera();
    }

    public function test_la_foto_vieja_de_la_unidad_se_retira_si_nadie_mas_la_usa(): void
    {
        $equipo = $this->equipoConRotc();
        $equipo->update(['FOTO_EQUIPO' => '/storage/google/foto-vieja-' . $equipo->ID_EQUIPO . '?v=1']);

        $this->editarConFoto($equipo)->assertOk();

        $nueva = $equipo->fresh()->FOTO_EQUIPO;
        $this->assertStringStartsWith('/storage/google/falso-', $nueva);
        $this->assertSame(['foto-vieja-' . $equipo->ID_EQUIPO], $this->papeleraTrasResponder());
    }

    public function test_la_foto_vieja_que_otra_ficha_usa_se_queda(): void
    {
        $equipo = $this->equipoConRotc();
        $otro = $this->equipoConRotc();
        $foto = 'foto-compartida-' . $equipo->ID_EQUIPO;
        $equipo->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=1"]);
        $otro->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=7"]);

        $this->editarConFoto($equipo)->assertOk();

        $this->assertSame([], $this->papeleraTrasResponder(), 'otra unidad la muestra: no va a la papelera');
        $this->assertSame("/storage/google/$foto?v=7", $otro->fresh()->FOTO_EQUIPO);
    }

    /** La foto del catálogo que también es la de una unidad se queda aunque el catálogo la cambie. */
    public function test_la_foto_vieja_del_catalogo_que_una_unidad_muestra_se_queda(): void
    {
        $espec = \App\Models\CaracteristicaModelo::query()->whereNull('FOTO_REFERENCIAL')->first()
            ?? \App\Models\CaracteristicaModelo::query()->first();
        $this->assertNotNull($espec, 'hace falta un modelo en el catálogo');
        $foto = 'foto-modelo-' . $espec->ID_ESPEC;
        $espec->update(['FOTO_REFERENCIAL' => "/storage/google/$foto"]);
        $equipo = $this->equipoConRotc();
        $equipo->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=3", 'COLOR' => null]);

        $this->actingAs($this->usuario())->put(route('equipos.update', $equipo->ID_EQUIPO), [
            'TIPO_EQUIPO' => 'CAMIONETA', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA',
            'MARCA' => $equipo->MARCA, 'MODELO' => $equipo->MODELO, 'ANIO' => $equipo->ANIO,
            'SERIAL_CHASIS' => $equipo->SERIAL_CHASIS, 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'ID_ESPEC' => $espec->ID_ESPEC,
            'foto_referencial' => UploadedFile::fake()->image('modelo.jpg', 40, 40),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertStringStartsWith('/storage/google/falso-', $espec->fresh()->FOTO_REFERENCIAL);
        $this->assertSame([], $this->papeleraTrasResponder(), 'la unidad la sigue mostrando');
    }

    /** Quitar la foto de un modelo en el Catálogo no tira el archivo si una unidad lo muestra. */
    public function test_quitar_la_foto_del_catalogo_respeta_la_de_una_unidad(): void
    {
        config(['services.drive.es_servidor' => true]);
        $this->withoutDefer();
        $espec = \App\Models\CaracteristicaModelo::query()->first();
        $this->assertNotNull($espec, 'hace falta un modelo en el catálogo');
        $equipo = $this->equipoConRotc();

        $foto = 'foto-compartida-cat-' . $espec->ID_ESPEC;
        $espec->update(['FOTO_REFERENCIAL' => "/storage/google/$foto"]);
        $equipo->update(['FOTO_EQUIPO' => "/storage/google/$foto?v=2"]);
        $this->actingAs($this->usuario())->deleteJson(route('catalogo.deleteFoto', $espec->ID_ESPEC))->assertOk();
        $this->assertNull($espec->fresh()->FOTO_REFERENCIAL);
        $this->assertSame([], $this->drive->papelera(), 'la unidad la sigue mostrando');

        // Control: la que nadie más usa sí va a la papelera.
        $sola = 'foto-sola-cat-' . $espec->ID_ESPEC;
        $espec->update(['FOTO_REFERENCIAL' => "/storage/google/$sola"]);
        $this->actingAs($this->usuario())->deleteJson(route('catalogo.deleteFoto', $espec->ID_ESPEC))->assertOk();
        $this->assertSame([$sola], $this->drive->papelera());
    }

    /** Un fallo DESPUÉS del commit (un observador afterCommit) no retira la foto que ya quedó en la ficha. */
    public function test_un_fallo_despues_de_guardar_no_retira_la_foto_nueva(): void
    {
        $equipo = $this->equipoConRotc();
        Equipo::saved(function () { \Illuminate\Support\Facades\DB::afterCommit(fn () => throw new \RuntimeException('falla tras el commit (simulada)')); });

        $r = $this->editarConFoto($equipo);
        Equipo::flushEventListeners();

        $this->assertSame(500, $r->status());
        $nueva = $equipo->fresh()->FOTO_EQUIPO;
        $this->assertStringStartsWith('/storage/google/falso-', $nueva, 'la ficha quedó guardada con la foto nueva');
        $this->assertNotContains(\App\Models\DocumentoAnexo::driveIdDeLink($nueva), $this->retirados(), 'y esa foto no se retira');
    }

    /** Registrar un equipo nuevo con foto y PDF (el formulario de alta). */
    private function registrar(array $extra = [])
    {
        return $this->actingAs($this->usuario())->post(route('equipos.storeUnified'), $extra + ['__modo' => 'equipo',
            'TIPO_EQUIPO' => 'CAMIONETA', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA',
            'MARCA' => 'PRUEBA', 'MODELO' => 'ALTA-DRIVE', 'ANIO' => 2026,
            'SERIAL_CHASIS' => 'TEST-ALTA-' . strtoupper(uniqid()), 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'documentacion' => ['PLACA' => '', 'FECHA_ROTC' => now()->addYear()->toDateString()],
            'doc_rotc' => $this->pdf(),
            'foto_equipo' => UploadedFile::fake()->image('foto.jpg', 40, 40),
        ], ['Accept' => 'application/json']);
    }

    /** Si el alta no llega a guardarse, la foto y el PDF ya subidos a Drive se retiran. */
    public function test_registrar_equipo_si_falla_retira_lo_subido(): void
    {
        Documentacion::creating(function () { throw new \RuntimeException('falla al guardar (simulada)'); });
        $r = $this->registrar(['SERIAL_CHASIS' => $serial = 'TEST-ALTA-FALLA-' . strtoupper(uniqid())]);
        Documentacion::flushEventListeners();

        $this->assertSame(500, $r->status());
        $this->assertFalse(Equipo::where('SERIAL_CHASIS', $serial)->exists(), 'el equipo no se registró');
        $retirados = $this->retirados();
        $this->assertCount(2, $retirados, 'la foto y el PDF subidos se retiran: ' . json_encode($retirados));
        foreach ($retirados as $id) {
            $this->assertStringStartsWith('falso-', $id);
        }
    }

    /** Un fallo DESPUÉS del commit no retira lo subido: el equipo quedó registrado con eso. */
    public function test_registrar_equipo_con_fallo_tras_guardar_no_retira_lo_subido(): void
    {
        Equipo::saved(function () { \Illuminate\Support\Facades\DB::afterCommit(fn () => throw new \RuntimeException('falla tras el commit (simulada)')); });
        $r = $this->registrar(['SERIAL_CHASIS' => $serial = 'TEST-ALTA-TRAS-' . strtoupper(uniqid())]);
        Equipo::flushEventListeners();

        $this->assertSame(500, $r->status());
        $equipo = Equipo::where('SERIAL_CHASIS', $serial)->first();
        $this->assertNotNull($equipo, 'el equipo quedó registrado');
        $this->assertStringStartsWith('/storage/google/falso-', $equipo->FOTO_EQUIPO);
        $this->assertSame([], $this->retirados(), 'nada de lo subido se retira');
    }

    /** Un PDF cortado rechaza el alta antes de copiar nada: ni la foto queda en el staging local. */
    public function test_registrar_equipo_con_pdf_cortado_no_deja_nada_en_staging(): void
    {
        $cortado = UploadedFile::fake()->createWithContent('rotc.pdf', "%PDF-1.5
" . str_repeat('x', 2048));
        $r = $this->registrar(['SERIAL_CHASIS' => $serial = 'TEST-ALTA-CORTADO-' . strtoupper(uniqid()), 'doc_rotc' => $cortado]);

        $this->assertSame(422, $r->status());
        $this->assertFalse(Equipo::where('SERIAL_CHASIS', $serial)->exists());
        $this->assertSame([], Storage::disk('local')->allFiles('temp_staging'), 'la foto no se copió');
        $this->assertSame([], $this->retirados(), 'nada subió a Drive');
    }

    /** Si Drive no devuelve el id del archivo, el alta es un error (como al editar), no un registro sin foto. */
    public function test_registrar_equipo_sin_id_de_drive_no_registra(): void
    {
        DriveFalso::usar($this->drive = new class extends DriveFalso {
            public function uploadFile($folderId, $file, $name = null, $mimeType = null)
            {
                return null;
            }
        });

        $r = $this->registrar(['SERIAL_CHASIS' => $serial = 'TEST-ALTA-SINID-' . strtoupper(uniqid()), 'doc_rotc' => null, 'documentacion' => []]);

        $this->assertSame(503, $r->status());
        $this->assertFalse(Equipo::where('SERIAL_CHASIS', $serial)->exists());
    }

    /** Si la ficha del catálogo desaparece mientras sube su foto, esa foto no queda suelta en Drive. */
    public function test_registrar_equipo_retira_la_foto_del_catalogo_si_la_ficha_ya_no_esta(): void
    {
        $espec = \App\Models\CaracteristicaModelo::query()->first();
        $this->assertNotNull($espec, 'hace falta un modelo en el catálogo');
        $quitar = $espec->ID_ESPEC;
        DriveFalso::usar($this->drive = new class extends DriveFalso {
            public ?int $quitar = null;
            public function uploadFile($folderId, $file, $name = null, $mimeType = null)
            {
                if ($this->quitar && str_starts_with((string) $name, 'catalog_ref_')) {
                    \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=0');
                    \Illuminate\Support\Facades\DB::table('caracteristicas_modelo')->where('ID_ESPEC', $this->quitar)->delete();
                    \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=1');
                }
                return parent::uploadFile($folderId, $file, $name, $mimeType);
            }
        });
        $this->drive->quitar = $quitar;

        $this->registrar(['SERIAL_CHASIS' => $serial = 'TEST-ALTA-SINFICHA-' . strtoupper(uniqid()), 'ID_ESPEC' => $quitar, 'COLOR' => '',
            'doc_rotc' => null, 'documentacion' => [], 'foto_referencial' => UploadedFile::fake()->image('modelo.jpg', 40, 40)])->assertOk();

        $papelera = $this->papeleraTrasResponder();
        $this->assertCount(1, $papelera, 'solo la foto del modelo, que ya no tiene ficha: ' . json_encode($papelera));
        $fotoUnidad = \App\Models\DocumentoAnexo::driveIdDeLink(Equipo::where('SERIAL_CHASIS', $serial)->value('FOTO_EQUIPO'));
        $this->assertNotContains($fotoUnidad, $papelera, 'la foto de la unidad se queda');
    }

    /** La foto del catálogo que el alta reemplaza va a la papelera si nadie más la usa. */
    public function test_registrar_equipo_retira_la_foto_vieja_del_catalogo(): void
    {
        $espec = \App\Models\CaracteristicaModelo::query()->first();
        $this->assertNotNull($espec, 'hace falta un modelo en el catálogo');
        $vieja = 'foto-cat-alta-' . $espec->ID_ESPEC;
        $espec->update(['FOTO_REFERENCIAL' => "/storage/google/$vieja"]);

        $this->registrar(['ID_ESPEC' => $espec->ID_ESPEC, 'COLOR' => '',
            'foto_referencial' => UploadedFile::fake()->image('modelo.jpg', 40, 40)])->assertOk();

        $this->assertStringStartsWith('/storage/google/falso-', $espec->fresh()->FOTO_REFERENCIAL);
        $this->assertSame([$vieja], $this->papeleraTrasResponder());
    }

    public function test_el_panel_responde_aunque_el_equipo_no_tenga_ningun_documento(): void
    {
        // Un equipo al que nunca se le cargó nada no tiene fila en `documentacion`. El panel
        // del visor es donde se escribe la fecha al cargar el PRIMERO (y donde se elige la
        // aseguradora), así que tiene que recibir sus campos igual, vacíos.
        $equipo = Equipo::create([
            'MARCA' => 'PRUEBA', 'MODELO' => 'SIN-DOCS', 'ANIO' => 2026,
            'SERIAL_CHASIS' => 'TEST-SINDOCS-' . uniqid(),
        ]);
        $this->assertNull($equipo->documentacion, 'el equipo de la prueba no debe tener fila');
        $url = "/admin/equipos/{$equipo->ID_EQUIPO}/metadata";

        $this->actingAs($this->usuario())->get("$url?type=poliza")
            ->assertOk()
            ->assertJsonPath('data.fecha_vencimiento', '')
            ->assertJsonStructure(['data' => ['fecha_vencimiento', 'insurers']]);

        foreach (['rotc', 'racda', 'adicional'] as $tipo) {
            $this->actingAs($this->usuario())->get("$url?type=$tipo")
                ->assertOk()->assertJsonPath('data.fecha_vencimiento', '');
        }
    }

    public function test_borrar_el_documento_se_lleva_su_vencimiento_y_su_emision(): void
    {
        // La otra mitad de "ni fecha sin PDF, ni PDF sin fecha". Antes el borrado solo
        // limpiaba el enlace: la ficha quedaba diciendo cuándo vence un papel que ya no
        // está, y por ahí el listado de equipos (mira el enlace) y las alertas (miran la
        // fecha) dejaban de cuadrar.
        $equipo = $this->equipoConRotc();
        Documentacion::where('ID_EQUIPO', $equipo->ID_EQUIPO)->update([
            'FECHA_ROTC'         => '2027-01-15',
            'FECHA_EMISION_ROTC' => '2026-01-15',
        ]);

        $this->actingAs($this->usuario())
            ->delete("/admin/equipos/{$equipo->ID_EQUIPO}/delete-doc", ["doc_type" => "rotc"], ["Accept" => "application/json"])
            ->assertOk()
            ->assertJson(['success' => true]);

        $doc = $equipo->documentacion()->first();
        $this->assertNull($doc->LINK_ROTC);
        $this->assertNull($doc->getRawOriginal('FECHA_ROTC'), 'el vencimiento se queda sin PDF que lo respalde');
        $this->assertNull($doc->getRawOriginal('FECHA_EMISION_ROTC'), 'la emisión también sale del PDF borrado');
    }

    /**
     * Una fecha que no es una fecha se rechaza ANTES de subir nada a Drive.
     *
     * Por qué existe: la regla del formulario era `nullable|required_with:doc_rotc`, sin
     * `date`. Mandar "abc" pasaba la validación, el PDF YA se había subido a Drive y el
     * INSERT reventaba con un 500 crudo (SQLSTATE[22007]). La transacción devolvía el equipo
     * a como estaba, pero el archivo se quedaba HUÉRFANO en Drive: subido, pagado y sin
     * ninguna ficha que lo apunte. Y en un servidor sin STRICT_TRANS_TABLES, MySQL no habría
     * protestado: habría guardado 0000-00-00 y el documento pasaría por vencido para siempre.
     */
    public function test_una_fecha_invalida_se_rechaza_antes_de_subir_a_drive(): void
    {
        $equipo = $this->equipoConRotc();
        $antes  = $equipo->documentacion()->first();
        $linkPrevio  = $antes->LINK_ROTC;
        $fechaPrevia = $antes->getRawOriginal('FECHA_ROTC');
        $subidasPrevias = $this->drive->subidos();

        $this->editarConRotc($equipo, 'abc')->assertStatus(422);

        $this->assertSame($subidasPrevias, $this->drive->subidos(),
            'No puede subirse el PDF a Drive para luego rechazar la fecha.');

        $doc = $equipo->documentacion()->first();
        $this->assertSame($linkPrevio, $doc->LINK_ROTC, 'El documento anterior se queda como estaba.');
        $this->assertSame($fechaPrevia, $doc->getRawOriginal('FECHA_ROTC'), 'Y su fecha también.');
    }
}
