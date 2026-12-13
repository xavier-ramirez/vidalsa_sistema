<?php

namespace Tests\Feature;

use App\Models\EquipoAuxiliar;
use Illuminate\Support\Facades\DB;
use Tests\EquiposLocal;
use Tests\MySqlTestCase;

/**
 * Lupa de «Certificado» en Filtros Avanzados de Equipos: filtra por la EMPRESA CERTIFICADORA
 * (documentacion.CERTIFICADORA del equipo / equipos_auxiliares.CERTIFICADORA del auxiliar), con
 * su ventana de lista como Título y Póliza. A diferencia de esas dos, el certificado también lo
 * tienen los auxiliares: el filtro los trae y su lupa sigue a la vista en modo auxiliar.
 *
 * La tabla y la lista salen de la copia local (equipos_local.js), como las demás lupas.
 */
class CertificadoraFiltroTest extends MySqlTestCase
{
    use EquiposLocal;

    private const EMPRESA = 'CERTIFICADORA PRUEBA-QZ9, C.A.';

    /** Un equipo vivo con la certificadora de prueba (la transacción lo revierte). */
    private function equipoConCertificadora(): int
    {
        $id = (int) DB::table('documentacion')->join('equipos', 'equipos.ID_EQUIPO', '=', 'documentacion.ID_EQUIPO')
            ->whereNull('equipos.deleted_at')->whereNotNull('equipos.id_tipo_equipo')->value('documentacion.ID_EQUIPO');
        DB::table('documentacion')->where('ID_EQUIPO', $id)->update([
            'LINK_DOC_ADICIONAL' => '/storage/google/idPruebaQZ9?v=1', 'CERTIFICADORA' => self::EMPRESA, 'CERTIFICADORA_DE' => 'idPruebaQZ9',
        ]);
        return $id;
    }

    private function auxiliarConCertificadora(): EquipoAuxiliar
    {
        $aux = EquipoAuxiliar::create([
            'TIPO' => 'CISTERNA', 'MARCA' => 'PRUEBA', 'MODELO' => 'CERT-QZ9',
            'SERIAL' => 'AUXQZ9' . random_int(100000, 999999), 'ESTADO_OPERATIVO' => 'OPERATIVO',
            'LINK_CERTIFICADO' => '/storage/google/idPruebaQZ9aux?v=1',
        ]);
        // CERTIFICADORA no es fillable: solo la escribe docs:leer-certificadoras.
        DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $aux->ID_AUXILIAR)->update(['CERTIFICADORA' => self::EMPRESA, 'CERTIFICADORA_DE' => 'idPruebaQZ9aux']);
        return $aux;
    }

    public function test_filtra_equipos_y_auxiliares_por_su_certificadora(): void
    {
        $id = $this->equipoConCertificadora();
        $aux = $this->auxiliarConCertificadora();
        $r = $this->consultaLocal($this->superAdminGlobal(), ['certificadora' => 'prueba-qz9']);

        $this->assertSame([$id], array_map('intval', array_keys($r['equiposData'])), 'Solo el equipo de esa certificadora, por una parte del nombre.');
        $this->assertSame([$aux->ID_AUXILIAR], array_map('intval', array_keys($r['auxData'])), 'Y el auxiliar con certificado de esa empresa.');
    }

    public function test_en_modo_auxiliar_tambien_filtra(): void
    {
        $this->equipoConCertificadora();
        $aux = $this->auxiliarConCertificadora();
        $r = $this->consultaLocal($this->superAdminGlobal(), ['certificadora' => 'PRUEBA-QZ9', 'id_tipo' => 'tipo_aux:CISTERNA']);

        $this->assertSame([], array_keys($r['equiposData']), 'En modo auxiliar no salen equipos.');
        $this->assertSame([$aux->ID_AUXILIAR], array_map('intval', array_keys($r['auxData'])));
    }

    public function test_la_ventana_lista_la_certificadora_con_cuantos_la_tienen(): void
    {
        $this->equipoConCertificadora();
        $this->auxiliarConCertificadora();
        $user = $this->superAdminGlobal();

        $this->assertContains(self::EMPRESA, $this->opcionesLocal($user, 'certificadora'), 'El nombre sale en la lista de su ventana.');
        $this->assertNotContains(self::EMPRESA, $this->opcionesLocal($user, 'certificadora', ['marca' => 'MARCA-QUE-NO-EXISTE-QZ9', 'id_tipo' => 'tipo_aux:NO-EXISTE']),
            'La lista se acota con los demás filtros.');
        $this->assertContains(self::EMPRESA, $this->opcionesLocal($user, 'certificadora', ['certificadora' => 'OTRA EMPRESA']),
            'Su propio filtro puesto no recorta la lista (si no, solo quedaría el nombre ya elegido).');

        $conCuenta = $this->correrEquiposLocal($user, ['accion' => 'opciones', 'campo' => 'certificadora', 'filtros' => (object) [], 'conCuenta' => true]);
        $fila = collect($conCuenta)->firstWhere('nombre', self::EMPRESA);
        $this->assertSame(2, $fila['n'] ?? null, 'Cuenta el equipo y el auxiliar.');
    }

    public function test_si_cambian_el_pdf_no_se_muestra_la_empresa_del_viejo(): void
    {
        $id = $this->equipoConCertificadora();
        DB::table('documentacion')->where('ID_EQUIPO', $id)->update(['LINK_DOC_ADICIONAL' => '/storage/google/otroPdfQZ9?v=2']);

        $this->assertSame([], array_keys($this->consultaLocal($this->superAdminGlobal(), ['certificadora' => 'PRUEBA-QZ9'])['equiposData']),
            'Hasta que la noche lea el PDF nuevo, el equipo no sale con la empresa del viejo.');
        $this->assertNull(\App\Support\Certificadoras::delEnlaceActual('/storage/google/a?v=1', 'b', 'X'));
        $this->assertSame('X', \App\Support\Certificadoras::delEnlaceActual('/storage/google/a?v=1', 'a', 'X'));
        $this->assertSame('X', \App\Support\Certificadoras::delEnlaceActual('/storage/google/a', 'a', 'X'));
        $this->assertNull(\App\Support\Certificadoras::delEnlaceActual(null, 'a', 'X'));
    }

    public function test_el_panel_trae_la_lupa_y_su_ventana_tambien_para_auxiliares(): void
    {
        $html = (string) $this->actingAs($this->superAdminGlobal())
            ->get(route('equipos.index', ['certificadora' => self::EMPRESA]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/class="adv-lupa\s+activo"\s+data-filtro-de="certificadoraAdvFilter"/', $html,
            'La lupa de Certificado, en azul con el filtro puesto y sin adv-filter-eq-only.');
        $this->assertMatchesRegularExpression('/<div id="certificadoraVentana" class="eq-ventana-filtro\s*"/', $html,
            'Su ventana no se esconde en modo auxiliar.');
        $this->assertStringContainsString('<input type="hidden" name="certificadora" value="' . e(self::EMPRESA) . '">', $html);
        $this->assertStringContainsString('btn-filtro-avanzado activo', $html, 'El botón de filtros se pinta en rojo.');
        $this->assertMatchesRegularExpression('/<div id="titularVentana" class="eq-ventana-filtro adv-filter-eq-only"/', $html,
            'La del titular sigue siendo solo de equipos.');
    }
}
