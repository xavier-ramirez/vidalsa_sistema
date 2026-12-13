<?php

namespace Tests\Feature;

use App\Models\EquipoAuxiliar;
use App\Support\Certificadoras;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Empresa certificadora de cada certificado (docs:leer-certificadoras).
 *
 * Los textos son trozos REALES del OCR de los certificados del servidor (13-12-2026): el
 * escaneo pega palabras, cambia letras y no siempre trae acentos. Lo que fijan estas pruebas
 * es el ORDEN de las reglas, que es lo facil de romper: un certificado de QA/QC trae anexos de
 * Exactitud, y WESECA comparte inspector con Exactitud.
 */
class CertificadorasTest extends MySqlTestCase
{
    public function test_qaqc_aunque_traiga_anexos_de_exactitud(): void
    {
        $t = 'ETIQUETA DE EQUIPO INSPECCIONADO | QA/QC | CERTIFICADO N° IEIZ-MAT-4245-26 | INTERNATIONALSERVICES.CA | '
           . 'RIF:31116210-0 | Equipo: Tractor con Pluma Lateral ... Certificado de calibración EXACTITUD DM, C.A.';
        $this->assertSame(Certificadoras::QAQC, Certificadoras::detectar($t));
    }

    public function test_qaqc_por_su_numero_de_movimiento_de_tierra(): void
    {
        $t = 'ETIQUETADEEQUIPOINSPECCIONADO | CERTIFICADON°IEMT-MAT-565-26 | Capacidad Certificada: 4.5 m3 | Certificado-NFIS-2024-005';
        $this->assertSame(Certificadoras::QAQC, Certificadoras::detectar($t));
    }

    public function test_exactitud_con_y_sin_acentos(): void
    {
        $this->assertSame(Certificadoras::EXACTITUD, Certificadoras::detectar(
            'CALIBRACIÓN, PRECISIÓN Y EXACTITUD DM, C.A. J-29575643-7 | CERTIFICADO DE INSPECCION EN EQUIPO DE IZAMIENTO | Nº CI-025-04-25'));
        $this->assertSame(Certificadoras::EXACTITUD, Certificadoras::detectar(
            '«CALIBRACION«PRECISION«DM,C.A. | Constructora Vidalsa 27,C.A. | Certificado de Calibracion N CC-042-05-26'));
    }

    public function test_weseca_antes_que_exactitud(): void
    {
        $t = 'CERTIFICADODEINSPECCION | WESECA | CLIENTE: CONSTRUCTORA VIDALSA 27 C.A. | TIPO: PAYLOADER | INSPECTOR GODOFREDO MEDINA '
           . '| Registro de Consultores SENCAMER J-5305 | WESECA DEL CARIBE, C.A.';
        $this->assertSame(Certificadoras::WESECA, Certificadoras::detectar($t));
    }

    public function test_la_autorizacion_del_intt_no_es_un_certificado(): void
    {
        $t = 'INTT | AUTORIZACIÓN PARA LA CIRCULACIÓN (CARGA ANCHA Y LARGA) | Perteneciente a la Operadora: CONSTRUCTORA VIDALSA 27, C.A. | ANCHI-LARGA';
        $this->assertSame(Certificadoras::INTT, Certificadoras::detectar($t));
    }

    public function test_texto_vacio_es_null_y_desconocido_no_identificada(): void
    {
        $this->assertNull(Certificadoras::detectar(''));
        $this->assertNull(Certificadoras::detectar("  \n "));
        $this->assertSame(Certificadoras::NO_IDENTIFICADA, Certificadoras::detectar(
            'CERTIFICADO DE INSPECCION emitido por INSPECCIONES TECNICAS DEL ORIENTE, C.A. para la grua serial XYZ123'));
    }

    public function test_pendientes_se_relee_solo_si_cambia_el_pdf(): void
    {
        $aux = EquipoAuxiliar::create([
            'TIPO' => 'CISTERNA', 'MARCA' => 'PRUEBA', 'MODELO' => 'CERT-TEST',
            'SERIAL' => 'AUXCERTIF' . random_int(100000, 999999), 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'LINK_CERTIFICADO' => '/storage/google/idPruebaCertificadora1?v=1',
        ]);
        $esta = fn () => collect(Certificadoras::pendientes(100000))
            ->contains(fn ($p) => $p['tabla'] === 'equipos_auxiliares' && $p['id'] == $aux->ID_AUXILIAR);

        $this->assertTrue($esta(), 'Un certificado sin leer tiene que estar pendiente');
        $pendiente = collect(Certificadoras::pendientes(100000))->firstWhere('id', $aux->ID_AUXILIAR);
        $this->assertSame('idPruebaCertificadora1', $pendiente['drive'], 'El id de Drive va sin "?v="');

        DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux->ID_AUXILIAR)
            ->update(['CERTIFICADORA' => Certificadoras::QAQC, 'CERTIFICADORA_DE' => 'idPruebaCertificadora1']);
        $this->assertFalse($esta(), 'Ya leido de ESE PDF: no se vuelve a leer');

        DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux->ID_AUXILIAR)
            ->update(['LINK_CERTIFICADO' => '/storage/google/idPruebaCertificadora2?v=9']);
        $this->assertTrue($esta(), 'Se cargo otro PDF: hay que leerlo');

        DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux->ID_AUXILIAR)->update(['LINK_CERTIFICADO' => null]);
        Certificadoras::sinCertificado(true);
        $fila = DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux->ID_AUXILIAR)->first();
        $this->assertNull($fila->CERTIFICADORA, 'Sin certificado, sin certificadora');
        $this->assertNull($fila->CERTIFICADORA_DE);
    }

    public function test_esta_en_la_franja_de_la_noche_con_polizas_y_titulos(): void
    {
        $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'docs:leer-certificadoras'));
        $this->assertNotNull($tarea, 'La tarea tiene que estar programada');
        $this->assertSame('* * * * *', $tarea->expression);
    }
}
