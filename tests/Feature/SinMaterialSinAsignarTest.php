<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Services\InventarioService;
use App\Services\TraspasoService;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * En un almacén que separa el inventario por proyecto no entra material «sin asignar»: todo
 * lo que entra va a uno de SUS proyectos (el consumo interno también es uno). Los tres
 * caminos que lo dejaban pasar (10-12-2026):
 *  1. Producto nuevo con cantidad inicial.
 *  2. Auditoría que subía la bolsa «sin asignar».
 *  3. Envío desde otro almacén sin un proyecto del destino.
 * Y una salida no toma de OTRO proyecto por su cuenta: apoyarse en otro proyecto vale, pero lo
 * elige la persona («¿De qué proyecto sale?»).
 */
class SinMaterialSinAsignarTest extends MySqlTestCase
{
    private int $almacen;
    private int $otro;
    private int $frenteA;
    private int $frenteB;
    private int $ajeno;
    private int $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $libres = DB::table('frentes_trabajo')
            ->where('ESTATUS_FRENTE', 'ACTIVO')
            ->whereNotIn('ID_FRENTE', DB::table('almacen_frentes')->select('ID_FRENTE'))
            ->orderBy('ID_FRENTE')->limit(3)->pluck('ID_FRENTE')->map(fn ($v) => (int) $v)->all();
        if (count($libres) < 3) {
            $this->markTestSkipped('Hacen falta tres frentes activos sin almacén asignado.');
        }
        [$this->frenteA, $this->frenteB, $this->ajeno] = $libres;

        $this->almacen = (int) Almacen::forceCreate([
            'NOMBRE' => 'PRUEBA SIN ASIGNAR ' . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO',
        ])->ID_ALMACEN;
        DB::table('almacen_frentes')->insert([
            ['ID_ALMACEN' => $this->almacen, 'ID_FRENTE' => $this->frenteA],
            ['ID_ALMACEN' => $this->almacen, 'ID_FRENTE' => $this->frenteB],
        ]);
        $this->assertTrue(Almacen::find($this->almacen)->separaPorProyecto());

        // Un almacén GENERAL de un solo inventario, origen de los envíos.
        $this->otro = (int) Almacen::forceCreate([
            'NOMBRE' => 'PRUEBA SIN ASIGNAR ORIGEN ' . uniqid(), 'TIPO' => Almacen::TIPO_GENERAL, 'ESTATUS' => 'ACTIVO',
        ])->ID_ALMACEN;

        $this->producto = (int) ProductoInventario::where('ESTATUS', 'ACTIVO')->orderBy('ID_PRODUCTO')->value('ID_PRODUCTO');
        app(InventarioService::class)->registrarEntrada($this->almacen, $this->producto, 2, []);   // común = 2
        app(InventarioService::class)->registrarEntrada($this->otro, $this->producto, 10, []);
    }

    private function saldo(int $frente): float
    {
        return (float) AlmacenStock::where('ID_ALMACEN', $this->almacen)->where('ID_PRODUCTO', $this->producto)
            ->where('ID_FRENTE', $frente)->value('CANTIDAD');
    }

    private function crearProducto(array $extra)
    {
        return $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.productos.store'), [
            'NOMBRE' => 'PRUEBA SIN ASIGNAR PROD ' . uniqid(), 'UM' => 'UND',
            'id_almacen' => $this->almacen, 'cantidad_inicial' => 5,
        ] + $extra);
    }

    public function test_producto_nuevo_con_cantidad_exige_un_proyecto_del_almacen(): void
    {
        $antes = ProductoInventario::count();
        $this->crearProducto([])->assertStatus(422)->assertJsonValidationErrors('id_frente');
        $this->crearProducto(['id_frente' => $this->ajeno])->assertStatus(422);
        $this->assertSame($antes, ProductoInventario::count(), 'Rechazado: no se crea el producto.');

        $id = (int) $this->crearProducto(['id_frente' => $this->frenteB])->assertSuccessful()->json('producto.ID_PRODUCTO');
        $this->assertSame(5.0, (float) AlmacenStock::where('ID_ALMACEN', $this->almacen)->where('ID_PRODUCTO', $id)
            ->where('ID_FRENTE', $this->frenteB)->value('CANTIDAD'));
        $this->assertSame(0.0, (float) AlmacenStock::where('ID_ALMACEN', $this->almacen)->where('ID_PRODUCTO', $id)
            ->where('ID_FRENTE', 0)->sum('CANTIDAD'));
    }

    public function test_producto_nuevo_sin_cantidad_no_pide_proyecto(): void
    {
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.productos.store'), [
            'NOMBRE' => 'PRUEBA SIN ASIGNAR PROD ' . uniqid(), 'UM' => 'UND', 'id_almacen' => $this->almacen,
        ])->assertSuccessful();
    }

    public function test_auditoria_no_sube_sin_asignar_pero_si_lo_baja(): void
    {
        $auditar = fn (float $q) => $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.movimientos.lote'), [
            'id_almacen' => $this->almacen, 'tipo' => 'AJUSTE', 'motivo' => 'Auditoría de Inventario',
            'lineas' => [['id_producto' => $this->producto, 'cantidad' => $q, 'id_frente_saldo' => 0]],
        ]);

        $auditar(5)->assertStatus(422)->assertJsonPath('message',
            'Este almacén lleva el inventario por proyecto: el material que sobra cuéntalo en el proyecto al que pertenece, no en «sin asignar».');
        $this->assertSame(2.0, $this->saldo(0));

        $auditar(0)->assertCreated();
        $this->assertSame(0.0, $this->saldo(0), 'Lo que ya estaba sin asignar sí se puede contar a la baja.');
    }

    public function test_sin_asignar_en_negativo_se_puede_llevar_a_cero(): void
    {
        AlmacenStock::where('ID_ALMACEN', $this->almacen)->where('ID_PRODUCTO', $this->producto)->where('ID_FRENTE', 0)
            ->update(['CANTIDAD' => -5]);   // lo que deja una salida con permitir_negativo
        $auditar = fn (float $q) => $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.movimientos.lote'), [
            'id_almacen' => $this->almacen, 'tipo' => 'AJUSTE', 'motivo' => 'Auditoría de Inventario',
            'lineas' => [['id_producto' => $this->producto, 'cantidad' => $q, 'id_frente_saldo' => 0]],
        ]);

        $auditar(1)->assertStatus(422);   // pasar de 0 sería material sin proyecto
        $auditar(0)->assertCreated();
        $this->assertSame(0.0, $this->saldo(0));
    }

    public function test_enviar_un_borrador_viejo_aplica_las_reglas_del_inventario_por_proyecto(): void
    {
        $ts = app(TraspasoService::class);
        $admin = $this->superAdminGlobal();
        $enviar = function (int $origen, int $destino, ?int $frente, array $opts = []) use ($ts, $admin) {
            // Borrador como los de antes de la regla: se graba sin pasar por crearBorrador.
            $t = \App\Models\Traspaso::forceCreate([
                'NUMERO' => 'TRT-' . substr(uniqid(), -8), 'ID_ALMACEN_ORIGEN' => $origen, 'ID_ALMACEN_DESTINO' => $destino,
                'ID_FRENTE_DESTINO' => $frente, 'ESTADO' => \App\Models\Traspaso::ESTADO_BORRADOR, 'ID_USUARIO_CREO' => $admin->ID_USUARIO,
            ]);
            \App\Models\TraspasoLinea::forceCreate(['ID_TRASPASO' => $t->ID_TRASPASO, 'ID_PRODUCTO' => $this->producto, 'CANTIDAD_ENVIADA' => 1]);
            return $ts->enviar($t, ['id_usuario_envio' => $admin->ID_USUARIO] + $opts);
        };
        $esperaRechazo = function (callable $f, string $texto) {
            try { $f(); $this->fail('Debió rechazar el envío.'); }
            catch (\InvalidArgumentException $e) { $this->assertStringContainsString($texto, $e->getMessage()); }
        };

        // Destino que separa, sin proyecto: entraría «sin asignar».
        $esperaRechazo(fn () => $enviar($this->otro, $this->almacen, null), 'indica a cuál de sus proyectos');

        // Origen que separa, hacia un proyecto que no es suyo, sin elegir de qué bolsa sale.
        app(InventarioService::class)->registrarEntrada($this->almacen, $this->producto, 4, ['id_frente' => $this->frenteA]);
        $esperaRechazo(fn () => $enviar($this->almacen, $this->otro, $this->ajeno), 'elige de qué proyecto sale');
        $this->assertSame(4.0, $this->saldo($this->frenteA), 'Rechazado: nada se mueve.');

        // Eligiendo la bolsa, sí sale.
        $enviar($this->almacen, $this->otro, $this->ajeno, ['bolsa_por_producto' => [$this->producto => $this->frenteA]]);
        $this->assertSame(3.0, $this->saldo($this->frenteA));
    }

    public function test_envio_a_almacen_por_proyecto_exige_uno_de_sus_proyectos(): void
    {
        $ts = app(TraspasoService::class);
        $crear = fn ($frente) => $ts->crearBorrador(['id_almacen_origen' => $this->otro, 'id_almacen_destino' => $this->almacen,
            'id_frente_destino' => $frente, 'id_usuario' => $this->superAdminGlobal()->ID_USUARIO],
            [['id_producto' => $this->producto, 'cantidad' => 3]]);

        foreach ([null, $this->ajeno] as $frente) {
            try {
                $crear($frente);
                $this->fail('Debió rechazar el envío sin un proyecto del destino.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('lleva el inventario por proyecto', $e->getMessage());
            }
        }

        // Con su proyecto: al recibirlo entra a ESE proyecto, no a «sin asignar».
        $admin = $this->superAdminGlobal();
        $t = $ts->enviar($crear($this->frenteA), ['id_usuario_envio' => $admin->ID_USUARIO, 'numero_nota' => 'NE-TEST-SA-' . uniqid()]);
        $linea = $t->lineas()->firstOrFail();
        $ts->recibir($t, [['id_linea' => $linea->ID_LINEA, 'cantidad_recibida' => 3]], ['id_usuario_recepcion' => $admin->ID_USUARIO]);
        $this->assertSame(3.0, $this->saldo($this->frenteA));
        $this->assertSame(2.0, $this->saldo(0));
        $this->assertSame(1, MovimientoInventario::where('ID_ALMACEN', $this->almacen)
            ->where('TIPO', MovimientoInventario::TIPO_TRASPASO_ENTRADA)->where('ID_FRENTE_SALDO', $this->frenteA)->count());
    }

    public function test_el_apoyo_entre_proyectos_se_elige_y_no_se_toma_solo(): void
    {
        $inv = app(InventarioService::class);
        $inv->registrarEntrada($this->almacen, $this->producto, 1, ['id_frente' => $this->frenteA]);
        $inv->registrarEntrada($this->almacen, $this->producto, 5, ['id_frente' => $this->frenteB]);
        $salida = fn (array $lineas) => $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.movimientos.lote'), [
            'id_almacen' => $this->almacen, 'tipo' => 'SALIDA', 'id_frente_destino' => $this->frenteA, 'lineas' => $lineas,
        ]);

        // A tiene 1 y quedan 2 sin asignar: pedir 6 sin elegir de dónde se rechaza y dice quién
        // tiene. La vista previa rechaza lo mismo (antes avisaba de un préstamo que ya no ocurre).
        $previa = $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.salida.preview'), [
            'id_almacen' => $this->almacen, 'id_frente_destino' => $this->frenteA,
            'lineas' => [['id_producto' => $this->producto, 'cantidad' => 6]],
        ])->assertStatus(422)->json('message');
        $this->assertStringContainsString('tiene 3 en su proyecto', $previa);
        $this->assertStringContainsString('(5)', $previa);
        $msg = $salida([['id_producto' => $this->producto, 'cantidad' => 6]])->assertStatus(422)->json('message');
        $this->assertStringContainsString('tiene 3', $msg);
        $this->assertStringContainsString('(5)', $msg);
        $this->assertSame([1.0, 5.0, 2.0], [$this->saldo($this->frenteA), $this->saldo($this->frenteB), $this->saldo(0)], 'Rechazado: nada se mueve.');

        // Elegido a propósito: 1 de A y 4 de apoyo de B, entregado a A.
        $salida([
            ['id_producto' => $this->producto, 'cantidad' => 1, 'id_frente_saldo' => $this->frenteA],
            ['id_producto' => $this->producto, 'cantidad' => 4, 'id_frente_saldo' => $this->frenteB],
        ])->assertCreated();
        $this->assertSame([0.0, 1.0, 2.0], [$this->saldo($this->frenteA), $this->saldo($this->frenteB), $this->saldo(0)]);
        $apoyo = MovimientoInventario::where('ID_ALMACEN', $this->almacen)->where('TIPO', 'SALIDA')->where('ID_FRENTE_SALDO', $this->frenteB)->firstOrFail();
        $this->assertSame($this->frenteA, (int) $apoyo->ID_FRENTE, 'Se entrega a A aunque salga del saldo de B.');
    }
}
