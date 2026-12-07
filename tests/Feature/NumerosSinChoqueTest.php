<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use App\Support\Contador;
use Tests\MySqlTestCase;

/**
 * El número de envío (TR-…) y el código de producto no se repiten aunque dos altas los pidan
 * a la vez. Antes los dos eran "el mayor que hay + 1": dos peticiones que leían antes de que
 * la otra guardara salían con el MISMO número y la segunda reventaba en el índice único.
 * Pedir dos números seguidos sin guardar nada entre medias es exactamente esa carrera.
 */
class NumerosSinChoqueTest extends MySqlTestCase
{
    public function test_dos_envios_a_la_vez_no_salen_con_el_mismo_tr(): void
    {
        $a = Traspaso::generarNumero();
        $b = Traspaso::generarNumero();
        $this->assertMatchesRegularExpression('/^TR-\d{4}-\d{4,}$/', $a);
        $this->assertNotSame($a, $b);
    }

    public function test_el_tr_sigue_al_mayor_ya_usado(): void
    {
        $u = $this->superAdminGlobal();
        $alm = fn () => Almacen::forceCreate(['NOMBRE' => 'TR ' . uniqid(), 'TIPO' => Almacen::TIPO_GENERAL, 'ESTATUS' => 'ACTIVO'])->ID_ALMACEN;
        $tope = (int) substr(Traspaso::generarNumero(), 8) + 500;
        Traspaso::create([
            'NUMERO' => sprintf('TR-2020-%04d', $tope), 'ID_ALMACEN_ORIGEN' => $alm(), 'ID_ALMACEN_DESTINO' => $alm(),
            'ESTADO' => 'BORRADOR', 'ID_USUARIO_CREO' => $u->ID_USUARIO,
        ]);
        $this->assertSame(sprintf('TR-%d-%04d', now()->year, $tope + 1), Traspaso::generarNumero());
    }

    public function test_dos_altas_de_producto_a_la_vez_no_chocan_en_el_codigo(): void
    {
        $gen = new \ReflectionMethod(\App\Http\Controllers\AlmacenController::class, 'generarCodigoProducto');
        $ctl = app(\App\Http\Controllers\AlmacenController::class);
        $a = $gen->invoke($ctl);
        $b = $gen->invoke($ctl);
        $this->assertMatchesRegularExpression('/^\d{6,}$/', $a);
        $this->assertSame((int) $a + 1, (int) $b);
        $this->assertFalse(ProductoInventario::withTrashed()->whereIn('CODIGO', [$a, $b])->exists());
    }

    public function test_el_alta_de_producto_pone_codigos_seguidos(): void
    {
        $u = $this->superAdminGlobal();
        $alta = fn () => $this->actingAs($u)->postJson(route('almacen.productos.store'), ['NOMBRE' => 'PRUEBA CODIGO ' . uniqid(), 'UM' => 'UND'])
            ->assertCreated()->json('producto.CODIGO');
        $a = $alta();
        $b = $alta();
        $this->assertSame((int) $a + 1, (int) $b);
    }

    public function test_el_contador_nunca_baja_del_minimo(): void
    {
        $clave = 'PRUEBA_' . uniqid();
        $this->assertSame(51, Contador::siguiente($clave, 50));
        $this->assertSame(52, Contador::siguiente($clave, 50));
        $this->assertSame(91, Contador::siguiente($clave, 90));
    }
}
