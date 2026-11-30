<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\Usuario;
use App\Support\CacheVersion;
use App\Support\RecepcionDelUsuario;
use Tests\MySqlTestCase;

/**
 * El enlace "Recepción" del menú lleva DIRECTO a la pantalla que le toca al usuario
 * (RecepcionDelUsuario::urlMenu), con la MISMA regla con que la bandeja redirige
 * (TraspasoController::index): un viaje menos al abrir, y la Entrada por ODC puede abrir
 * desde la pantalla guardada y sin internet. La Entrada por ODC trae solo el formulario: el
 * catálogo y las UMs salen de la copia local.
 */
class RecepcionEnlaceMenuTest extends MySqlTestCase
{
    /** Un usuario activo cuyo almacén de entrada a Recepción es del tipo pedido. */
    private function usuarioQueEntraA(string $tipo): Usuario
    {
        $u = Usuario::where('REQUIERE_CAMBIO_CLAVE', 0)->where('ESTATUS', 'ACTIVO')->get()->first(function ($u) use ($tipo) {
            $visibles = Almacen::visiblesPara($u)->orderBy('TIPO')->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);
            return RecepcionDelUsuario::almacenDeEntrada($u, $visibles)?->TIPO === $tipo;
        });
        $this->assertNotNull($u, "Hace falta un usuario que entre a Recepción por un almacén {$tipo}.");
        return $u;
    }

    public function test_el_menu_lleva_a_cada_uno_a_la_pantalla_a_la_que_lo_manda_la_bandeja(): void
    {
        foreach ([Almacen::TIPO_GENERAL, Almacen::TIPO_PROYECTO] as $tipo) {
            $u = $this->usuarioQueEntraA($tipo);
            $url = RecepcionDelUsuario::urlMenu($u);
            $r = $this->actingAs($u)->get(route('almacen.recepcion.index'));
            if ($tipo === Almacen::TIPO_GENERAL) {
                $this->assertSame(route('almacen.recepcion.nueva'), $url);
                $r->assertRedirect(route('almacen.recepcion.nueva'));
            } else {
                $this->assertSame(route('almacen.recepcion.index'), $url);
                $r->assertOk();
            }
            // El menú de la página pinta ese enlace (escritorio y teléfono).
            $html = $this->actingAs($u)->get(route('almacen.index'))->assertOk()->getContent();
            $this->assertStringContainsString('href="' . $url . '"', $html);
        }
    }

    public function test_si_cambia_el_tipo_de_su_almacen_el_enlace_cambia_al_instante(): void
    {
        $u = $this->usuarioQueEntraA(Almacen::TIPO_GENERAL);
        $this->assertSame(route('almacen.recepcion.nueva'), RecepcionDelUsuario::urlMenu($u));

        $visibles = Almacen::visiblesPara($u)->orderBy('TIPO')->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);
        $suyo = Almacen::findOrFail(RecepcionDelUsuario::almacenDeEntrada($u, $visibles)->ID_ALMACEN);
        // Fuera del mismo "request": CacheVersion sube una sola vez por request.
        CacheVersion::olvidarMarcasDelRequest();
        $suyo->TIPO = Almacen::TIPO_PROYECTO;
        $suyo->save();

        // Sin esperar a que caduque la caché del enlace: la versión de almacenes subió.
        $this->assertSame(route('almacen.recepcion.index'), RecepcionDelUsuario::urlMenu($u));
    }

    public function test_la_entrada_por_odc_no_trae_el_catalogo_ni_las_ums(): void
    {
        $u = $this->usuarioQueEntraA(Almacen::TIPO_GENERAL);
        $r = $this->actingAs($u)->get(route('almacen.recepcion.nueva'))->assertOk();
        $html = $r->getContent();
        $this->assertStringNotContainsString('productos-autocomplete', $html, 'El catálogo sale de la copia local.');
        $this->assertStringNotContainsString('unidadesMedida', $html, 'Las UMs salen de la copia local.');
        $this->assertStringContainsString('recepcion_captura.js', $html, 'Las reglas compartidas de la captura.');
        $this->assertStringContainsString('<script data-al-dia>', $html, 'RECE_CFG se pone al día en la pantalla guardada.');
    }
}
