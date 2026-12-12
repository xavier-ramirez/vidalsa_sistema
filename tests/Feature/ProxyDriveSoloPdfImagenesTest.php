<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\GoogleDriveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\DriveFalso;
use Tests\MySqlTestCase;

/**
 * /storage/google/{id} solo entrega PDF y fotos (GoogleDriveController::TIPOS_PERMITIDOS),
 * con nosniff. NUNCA toca Google Drive: la copia local va a un disco de mentira y el
 * servicio es DriveFalso.
 */
class ProxyDriveSoloPdfImagenesTest extends MySqlTestCase
{
    private DriveFalso $drive;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->drive = DriveFalso::instalar();
    }

    protected function tearDown(): void
    {
        DriveFalso::quitar();
        parent::tearDown();
    }

    public function test_un_pdf_de_la_copia_local_sale_con_nosniff(): void
    {
        $id = $this->copiaLocal("%PDF-1.4\n%prueba\n");

        $r = $this->actingAs($this->usuario())->get('/storage/google/' . $id);

        $r->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
    }

    public function test_html_o_svg_de_la_copia_local_no_se_sirven(): void
    {
        $u = $this->usuario();
        $html = $this->copiaLocal('<!doctype html><html><script>alert(1)</script></html>');
        $svg  = $this->copiaLocal('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->actingAs($u)->get('/storage/google/' . $html)->assertNotFound();
        $this->actingAs($u)->get('/storage/google/' . $svg)->assertNotFound();
    }

    public function test_lo_que_en_drive_no_es_pdf_ni_foto_ni_se_baja(): void
    {
        $this->drive->mimeDeArchivos = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $this->actingAs($this->usuario())->get('/storage/google/PRUEBA_' . Str::random(12))->assertNotFound();

        $this->assertSame(0, $this->drive->bajadas, 'No se pide el archivo a Drive si su tipo no va.');
    }

    public function test_un_pdf_que_viene_de_drive_si_sale(): void
    {
        $r = $this->actingAs($this->usuario())->get('/storage/google/PRUEBA_' . Str::random(12));

        $r->assertOk();
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertSame(1, $this->drive->bajadas);
    }

    /**
     * Una foto que se borró de Drive (la del F-350 Ambulancia del catálogo, 11-12-2026):
     * Google se consulta UNA vez y el "no existe" se recuerda. Antes, cada visita le
     * preguntaba dos veces (miniatura + archivo completo) y frenaba el catálogo 11,7 s.
     */
    public function test_una_foto_borrada_de_drive_se_pregunta_una_sola_vez(): void
    {
        $drive = DriveFalso::usar(new class extends DriveFalso {
            public int $consultas = 0;

            public function getDrive()
            {
                $padre = $this;
                return (object) ['files' => new class($padre) {
                    public function __construct(private $padre) {}

                    public function get($id, $opciones)
                    {
                        $this->padre->consultas++;
                        throw new \RuntimeException('File not found: ' . $id . '.', 404);
                    }
                }];
            }
        });
        $u = $this->usuario();

        foreach (['PRUEBA_' . Str::random(12) . '?sz=w300', 'PRUEBA_' . Str::random(12)] as $ruta) {
            $drive->consultas = 0;
            $this->actingAs($u)->get('/storage/google/' . $ruta)->assertNotFound();
            $this->assertSame(1, $drive->consultas, "Primera visita a $ruta: una sola consulta a Google.");

            $this->actingAs($u)->get('/storage/google/' . $ruta)->assertNotFound();
            $this->assertSame(1, $drive->consultas, "Segunda visita a $ruta: ya no se pregunta.");
        }
        $this->assertSame(0, $drive->bajadas, 'Nunca se intenta bajar el archivo.');
    }

    private function copiaLocal(string $contenido): string
    {
        $id = 'PRUEBA_' . Str::random(12);
        Storage::disk('local')->put(GoogleDriveService::rutaCopiaLocal($id), $contenido);
        return $id;
    }

    private function usuario(): Usuario
    {
        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO'       => 'PRUEBA PROXY',
            'CORREO_ELECTRONICO'    => 'prueba.proxy.' . strtolower(Str::random(8)) . '@local.test',
            'PASSWORD_HASH'         => Hash::make(Str::random(16)),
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
