<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use App\Services\InventarioService;
use App\Services\TraspasoService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Un producto en la papelera:
 *  - en operaciones NUEVAS se rechaza con un mensaje que lo dice (antes: "no existe", o un
 *    error 500 en el stock mínimo);
 *  - lo que ya estaba en camino se sigue pudiendo recibir o cancelar (antes quedaba en
 *    tránsito para siempre).
 */
class ProductoEnPapeleraTest extends MySqlTestCase
{
    private int $origen;
    private int $destino;
    private int $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $alm = fn () => (int) Almacen::forceCreate(['NOMBRE' => 'PAPELERA ' . uniqid(), 'TIPO' => Almacen::TIPO_GENERAL, 'ESTATUS' => 'ACTIVO'])->ID_ALMACEN;
        $this->origen = $alm();
        $this->destino = $alm();
        $this->producto = (int) ProductoInventario::create(['CODIGO' => 'P' . uniqid(), 'NOMBRE' => 'PRUEBA PAPELERA', 'UM' => 'UND'])->ID_PRODUCTO;
        app(InventarioService::class)->registrarEntrada($this->origen, $this->producto, 10);
    }

    private function saldo(int $almacen): float
    {
        return (float) DB::table('almacen_stock')->where('ID_ALMACEN', $almacen)->where('ID_PRODUCTO', $this->producto)->sum('CANTIDAD');
    }

    /** Envío de 4 en camino; después el producto va a la papelera. */
    private function envioEnCamino(): Traspaso
    {
        $svc = app(TraspasoService::class);
        $u = $this->superAdminGlobal();
        $tr = $svc->crearBorrador(['id_almacen_origen' => $this->origen, 'id_almacen_destino' => $this->destino, 'id_usuario' => $u->ID_USUARIO],
            [['id_producto' => $this->producto, 'cantidad' => 4]]);
        $svc->enviar($tr, ['id_usuario_envio' => $u->ID_USUARIO]);
        ProductoInventario::find($this->producto)->delete();
        return $tr->fresh('lineas');
    }

    public function test_el_stock_minimo_de_un_producto_en_la_papelera_no_da_error_500(): void
    {
        ProductoInventario::find($this->producto)->delete();
        $this->actingAs($this->superAdminGlobal())
            ->patchJson(route('almacen.minimo', $this->origen), ['id_producto' => $this->producto, 'cantidad_minima' => 2])
            ->assertStatus(422)->assertJsonFragment(['El producto no existe o está en la papelera.']);
    }

    public function test_el_stock_minimo_de_un_producto_inactivo_no_da_error_500(): void
    {
        ProductoInventario::whereKey($this->producto)->update(['ESTATUS' => 'INACTIVO']);
        $this->actingAs($this->superAdminGlobal())
            ->patchJson(route('almacen.minimo', $this->origen), ['id_producto' => $this->producto, 'cantidad_minima' => 2])
            ->assertStatus(422)->assertJsonFragment(['message' => 'El producto "PRUEBA PAPELERA" está inactivo.']);
    }

    /** Un fallo de la base (conexión, deadlock) al guardar el mínimo es un 500, no un 422 que lo esconda. */
    public function test_un_fallo_de_la_base_al_guardar_el_minimo_es_un_error_del_servidor(): void
    {
        $this->mock(InventarioService::class, fn ($m) => $m->shouldReceive('asegurarStock')->andThrow(
            new QueryException('mysql', 'update almacen_stock', [], new \PDOException('Deadlock found when trying to get lock'))
        ));
        $this->actingAs($this->superAdminGlobal())
            ->patchJson(route('almacen.minimo', $this->origen), ['id_producto' => $this->producto, 'cantidad_minima' => 2])
            ->assertStatus(500);
    }

    public function test_una_entrada_nueva_dice_que_esta_en_la_papelera(): void
    {
        ProductoInventario::find($this->producto)->delete();
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.movimientos.lote'), [
            'id_almacen' => $this->origen, 'tipo' => 'ENTRADA', 'lineas' => [['id_producto' => $this->producto, 'cantidad' => 1]],
        ])->assertStatus(422)->assertJsonFragment(['message' => 'El producto "PRUEBA PAPELERA" está en la papelera: restáuralo para usarlo.']);
        $this->assertEqualsWithDelta(10, $this->saldo($this->origen), 0.001);
    }

    public function test_un_envio_en_camino_se_recibe_aunque_el_producto_este_en_la_papelera(): void
    {
        $tr = $this->envioEnCamino();
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.recibir', $tr->ID_TRASPASO), [
            'lineas' => [['id_linea' => $tr->lineas->first()->getKey(), 'cantidad_recibida' => 4]],
        ])->assertSuccessful();
        $this->assertEqualsWithDelta(4, $this->saldo($this->destino), 0.001);
        $this->assertSame(Traspaso::ESTADO_RECIBIDO, $tr->fresh()->ESTADO);
    }

    public function test_un_envio_en_camino_se_cancela_aunque_el_producto_este_en_la_papelera(): void
    {
        $tr = $this->envioEnCamino();
        $this->assertEqualsWithDelta(6, $this->saldo($this->origen), 0.001);
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.cancelar', $tr->ID_TRASPASO))->assertSuccessful();
        $this->assertEqualsWithDelta(10, $this->saldo($this->origen), 0.001);
        $this->assertSame(Traspaso::ESTADO_CANCELADO, $tr->fresh()->ESTADO);
    }

    public function test_un_envio_nuevo_con_un_producto_en_la_papelera_lo_dice(): void
    {
        ProductoInventario::find($this->producto)->delete();
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.store'), [
            'id_almacen_origen' => $this->origen, 'id_almacen_destino' => $this->destino,
            'lineas' => [['id_producto' => $this->producto, 'cantidad' => 1]],
        ])->assertStatus(422)->assertJsonFragment(['message' => 'El producto "PRUEBA PAPELERA" está en la papelera: restáuralo para usarlo.']);
    }
}
