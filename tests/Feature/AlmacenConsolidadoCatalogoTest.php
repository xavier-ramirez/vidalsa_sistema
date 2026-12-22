<?php

namespace Tests\Feature;

use App\Models\Almacen;
use Illuminate\Support\Facades\DB;
use Tests\AlmacenLocal;
use Tests\MySqlTestCase;

/**
 * Consolidado de /admin/almacen (22-12-2026): «Productos» es el CATÁLOGO entero (las mismas
 * descripciones para todos los almacenes, sin la papelera ni los inactivos) y sale igual en
 * cualquier almacén; «Con stock» y «Stock bajo» son del almacén elegido.
 */
class AlmacenConsolidadoCatalogoTest extends MySqlTestCase
{
    use AlmacenLocal;

    private function catalogo(): int
    {
        return DB::table('productos_inventario')->whereNull('deleted_at')->where('ESTATUS', 'ACTIVO')->count();
    }

    public function test_productos_es_el_catalogo_y_lo_demas_del_almacen(): void
    {
        $usuario = $this->superAdminGlobal();
        $almacenes = Almacen::visiblesPara($usuario)->pluck('ID_ALMACEN');
        $this->assertNotEmpty($almacenes);

        foreach ($almacenes as $id) {
            $stats = $this->inventarioLocal($usuario, ['id_almacen' => $id])['stats'];
            $saldos = DB::table('almacen_stock as s')
                ->join('productos_inventario as p', 'p.ID_PRODUCTO', '=', 's.ID_PRODUCTO')
                ->whereNull('p.deleted_at')->where('p.ESTATUS', 'ACTIVO')->where('s.ID_ALMACEN', $id)
                ->groupBy('s.ID_PRODUCTO')
                ->selectRaw('SUM(s.CANTIDAD) cant, MAX(s.CANTIDAD_MINIMA) minimo')->get();

            $this->assertSame($this->catalogo(), $stats['total'], "Productos = catálogo en el almacén $id");
            $this->assertSame($saldos->where('cant', '>', 0)->count(), $stats['con_saldo'], "Con stock del almacén $id");
            $this->assertSame(
                $saldos->filter(fn ($s) => $s->minimo !== null && (float) $s->cant <= (float) $s->minimo)->count(),
                $stats['stock_bajo'], "Stock bajo del almacén $id");
        }
    }

    public function test_clic_en_productos_lista_lo_mismo_que_cuenta(): void
    {
        $usuario = $this->superAdminGlobal();
        $id = Almacen::visiblesPara($usuario)->value('ID_ALMACEN');

        $ids = $this->idsInventarioLocal($usuario, ['id_almacen' => $id, 'ver_todo' => '1']);

        $this->assertCount($this->inventarioLocal($usuario, ['id_almacen' => $id])['stats']['total'], $ids);
        $this->assertCount(count($ids), array_unique($ids), 'Sin productos repetidos.');
    }

    /** Filas de datos del Excel del inventario (desde la fila 6, con código). */
    private function filasExcel(array $datos): array
    {
        $resp = $this->actingAs($this->superAdminGlobal())->post('/admin/almacen/export', $datos)->assertOk();
        ob_start();
        $resp->baseResponse->sendContent();
        $ruta = tempnam(sys_get_temp_dir(), 'expcat') . '.xlsx';
        file_put_contents($ruta, (string) ob_get_clean());
        try {
            $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($ruta)->getActiveSheet();
            $filas = [];
            for ($r = 6; $r <= $hoja->getHighestRow(); $r++) {
                $cod = (string) $hoja->getCell('B' . $r)->getValue();
                if ($cod !== '') $filas[$cod] = (float) $hoja->getCell('F' . $r)->getValue();
            }
            return $filas;
        } finally {
            @unlink($ruta);
        }
    }

    public function test_excel_todo_el_catalogo_o_solo_con_stock(): void
    {
        $usuario = $this->superAdminGlobal();
        $id = Almacen::visiblesPara($usuario)->value('ID_ALMACEN');

        // «Todo el catálogo»: todas las descripciones, también las de stock 0, sin repetir.
        $ids = $this->idsInventarioLocal($usuario, ['id_almacen' => $id, 'ver_todo' => '1']);
        $catalogo = $this->filasExcel(['id_almacen' => $id, 'ids' => implode(',', $ids), 'incluir_cero' => '1']);
        $this->assertCount($this->catalogo(), $catalogo, 'El catálogo entero, una fila por producto.');
        $this->assertContains(0.0, $catalogo, 'Trae también los de stock 0.');

        // «Solo con stock» (lo de siempre): los mismos ids sin incluir_cero → solo saldo > 0.
        $conStock = $this->filasExcel(['id_almacen' => $id, 'ids' => implode(',', $ids)]);
        $this->assertSame($this->inventarioLocal($usuario, ['id_almacen' => $id])['stats']['con_saldo'], count($conStock));
        foreach ($conStock as $cod => $q) {
            $this->assertGreaterThan(0, $q, "El $cod tiene stock.");
            $this->assertSame($catalogo[$cod], $q, 'Mismo stock en los dos archivos.');
        }
    }

    public function test_la_papelera_no_cuenta(): void
    {
        $usuario = $this->superAdminGlobal();
        $id = Almacen::visiblesPara($usuario)->value('ID_ALMACEN');
        $antes = $this->inventarioLocal($usuario, ['id_almacen' => $id])['stats']['total'];

        $p = DB::table('productos_inventario')->whereNull('deleted_at')->where('ESTATUS', 'ACTIVO')->value('ID_PRODUCTO');
        DB::table('productos_inventario')->where('ID_PRODUCTO', $p)->update(['deleted_at' => now(), 'updated_at' => now()]);

        $this->assertSame($antes - 1, $this->inventarioLocal($usuario, ['id_almacen' => $id])['stats']['total']);
    }
}
