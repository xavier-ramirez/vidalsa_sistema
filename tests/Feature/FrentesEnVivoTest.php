<?php

namespace Tests\Feature;

use App\Models\FrenteTrabajo;
use App\Models\Usuario;
use App\Support\RegistroCambios;
use Illuminate\Support\Str;
use Tests\MySqlTestCase;

/**
 * Un frente registrado, renombrado o cerrado en /admin/frentes llega a las OTRAS PC sin
 * recargar, sobre todo a las listas de frentes de Equipos y de Almacén.
 *
 * La cadena en el navegador: el trigger anota el cambio ('frentes') → /sync/equipos y
 * /sync/almacen lo devuelven en sus catálogos (copia-local.js avisa con cambio = true) →
 * navegacion.js · ponerAlDia vuelve a pedir la pantalla abierta y cambia SOLO las listas con
 * id. Aquí se prueban las dos mitades del servidor: que los dos dominios avisen y que la
 * pantalla nueva traiga el frente en cada lista que ponerAlDia reemplaza (el id del
 * desplegable o del data-al-dia es la clave con que compara).
 *
 * No escribe nada permanente: MySqlTestCase revierte la transacción al terminar.
 */
class FrentesEnVivoTest extends MySqlTestCase
{
    /** Listas de frentes de /admin/equipos: el filtro, el panel de Flota, «Tipo de frente», la consulta masiva y el datalist. */
    private const LISTAS_EQUIPOS = ['frenteFilterSelect', 'dashboardFrenteList', 'tipoFrenteFrente', 'bulkLookupFrenteDropdown', 'dynamicFrentesList'];

    /** Listas de frentes de /admin/almacen: el proyecto del almacén nuevo, sus frentes y el proyecto de la Nota de salida. */
    private const LISTAS_ALMACEN = ['almNvNombreDropdown', 'almNvFrentesLista', 'almSalidaProyectoDropdown'];

    protected function setUp(): void
    {
        parent::setUp();

        if (! RegistroCambios::activo()) {
            $this->markTestSkipped('Faltan los triggers del registro de cambios (php artisan migrate).');
        }
    }

    public function test_un_frente_registrado_llega_a_equipos_y_almacen(): void
    {
        $admin = $this->superAdminGlobal();
        [$equipos, $almacen] = [$this->sync($admin, 'equipos')->json(), $this->sync($admin, 'almacen')->json()];

        $nombre = 'FRENTE EN VIVO ' . strtoupper(Str::random(6));
        $this->actingAs($admin)->post(route('frentes.store'), [
            'NOMBRE_FRENTE' => $nombre, 'UBICACION' => 'EL TIGRE', 'ZONA' => 'MATURÍN',
            'TIPO_FRENTE' => 'OPERACION', 'ESTATUS_FRENTE' => 'ACTIVO', 'CONTRATOS' => '',
        ])->assertSessionHasNoErrors();
        $id = (int) FrenteTrabajo::where('NOMBRE_FRENTE', $nombre)->value('ID_FRENTE');
        $this->assertGreaterThan(0, $id, 'El formulario no registró el frente.');

        // Los dos dominios avisan (catálogo con el frente) aunque no tenga equipos ni almacén.
        foreach (['equipos' => $equipos, 'almacen' => $almacen] as $dominio => $previa) {
            $r = $this->sync($admin, $dominio, $previa)->assertOk()->assertJson(['completo' => false]);
            $this->assertContains($nombre, array_column($r->json('catalogos.frentes') ?? [], 'nombre'), "/sync/{$dominio} no avisó del frente nuevo.");
        }

        $this->assertEnListas($admin, '/admin/equipos', self::LISTAS_EQUIPOS, $id, $nombre);
        $this->assertEnListas($admin, '/admin/almacen', self::LISTAS_ALMACEN, $id, $nombre);
    }

    public function test_renombrar_o_cerrar_un_frente_cambia_las_listas(): void
    {
        $admin = $this->superAdminGlobal();
        $frente = FrenteTrabajo::create([
            'NOMBRE_FRENTE' => 'FRENTE EN VIVO ' . strtoupper(Str::random(6)), 'UBICACION' => 'EL TIGRE',
            'TIPO_FRENTE' => 'OPERACION', 'ESTATUS_FRENTE' => 'ACTIVO',
        ]);
        $almacen = $this->sync($admin, 'almacen')->json();

        $nuevo = $frente->NOMBRE_FRENTE . ' RENOMBRADO';
        $frente->update(['NOMBRE_FRENTE' => $nuevo]);
        $this->assertContains($nuevo, array_column($this->sync($admin, 'almacen', $almacen)->json('catalogos.frentes') ?? [], 'nombre'));
        $this->assertEnListas($admin, '/admin/equipos', self::LISTAS_EQUIPOS, $frente->ID_FRENTE, $nuevo);
        $this->assertEnListas($admin, '/admin/almacen', self::LISTAS_ALMACEN, $frente->ID_FRENTE, $nuevo);

        // Cerrado: sale de las listas para elegir (solo se ofrecen frentes activos).
        $frente->update(['ESTATUS_FRENTE' => 'FINALIZADO']);
        foreach (['/admin/equipos' => self::LISTAS_EQUIPOS, '/admin/almacen' => self::LISTAS_ALMACEN] as $url => $listas) {
            $html = $this->pantalla($admin, $url);
            foreach ($listas as $lista) {
                $this->assertStringNotContainsString(e($nuevo), $this->lista($html, $lista, $url), "{$url} #{$lista} sigue ofreciendo un frente cerrado.");
            }
        }
    }

    /** Cada lista de la pantalla (por su id, el que compara ponerAlDia) trae el frente. */
    private function assertEnListas(Usuario $u, string $url, array $listas, int $id, string $nombre): void
    {
        $html = $this->pantalla($u, $url);
        foreach ($listas as $lista) {
            $trozo = $this->lista($html, $lista, $url);
            $this->assertStringContainsString(e($nombre), $trozo, "{$url} #{$lista} no trae el frente.");
            // El id va como value="…", data-value/data-frente o argumento del onclick ('…').
            $this->assertMatchesRegularExpression('/(="|\(\'|,\s*\')' . $id . '["\']/', $trozo, "{$url} #{$lista} no trae el id del frente.");
        }
    }

    /** La pantalla tal como la pide navegacion.js (respuesta corta de la SPA). */
    private function pantalla(Usuario $u, string $url): string
    {
        return $this->actingAs($u)->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'X-SPA-Navigate' => '1'])
            ->get($url)->assertOk()->getContent();
    }

    /** El HTML del elemento con ese id, con todo lo que tiene dentro. */
    private function lista(string $html, string $id, string $url): string
    {
        $doc = new \DOMDocument();
        $previo = libxml_use_internal_errors(true);   // el HTML5 de la vista no es XML válido
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);
        $el = $doc->getElementById($id);
        $this->assertNotNull($el, "{$url} ya no tiene #{$id}: ponerAlDia no podría cambiar esa lista.");

        return $doc->saveHTML($el);
    }

    private function sync(Usuario $u, string $dominio, ?array $previa = null)
    {
        $q = $previa ? '?' . http_build_query(['desde' => $previa['hasta'], 'firma' => $previa['firma'], 'esquema' => $previa['esquema']]) : '';

        return $this->actingAs($u)->getJson("/sync/{$dominio}" . $q);
    }
}
