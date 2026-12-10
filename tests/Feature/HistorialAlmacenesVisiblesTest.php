<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Models\Usuario;
use App\Services\InventarioService;
use App\Services\TraspasoService;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * Historial de Almacén con varios almacenes (auditoría 09-12-2026):
 *  1. Deshacer / «Eliminar solo del historial» de un envío se lleva la pata del OTRO almacén:
 *     un super.admin LOCAL que no ve ese almacén no puede hacerlo (403, nada cambia); uno que
 *     ve los dos, sí.
 *  2. «Todos los almacenes» (?id_almacen=all) se conserva al recargar el Historial y las
 *     Notas: el filtro oculto lleva 'all' y no cae al almacén por defecto.
 */
class HistorialAlmacenesVisiblesTest extends MySqlTestCase
{
    private Usuario $admin;
    private int $origen;
    private int $destino;
    private int $frenteOrigen;
    private int $frenteDestino;
    private int $prod;
    private int $frenteExtra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Usuario::all()->first(fn ($u) => $u->can('super.admin'));
        $this->assertNotNull($this->admin, 'No hay ningún super.admin para probar.');

        // Dos almacenes PROYECTO con UN frente cada uno (no reparten saldo): así un usuario
        // LOCAL con el frente del origen ve el origen y no el destino.
        // Frentes ACTIVOS que el admin no tenga bloqueados; hacen falta tres (el tercero, para
        // el origen que reparte el saldo por proyecto).
        $bloq = array_map('intval', Almacen::frentesBloqueadosDe($this->admin));
        $frentes = DB::table('frentes_trabajo')->where('ESTATUS_FRENTE', 'ACTIVO')->orderBy('ID_FRENTE')
            ->pluck('ID_FRENTE')->map(fn ($v) => (int) $v)->reject(fn ($f) => in_array($f, $bloq, true))->values();
        if ($frentes->count() < 3) $this->markTestSkipped('Hacen falta 3 frentes activos sin bloquear.');
        [$this->frenteOrigen, $this->frenteDestino, $this->frenteExtra] = $frentes->take(3)->all();
        $nuevo = function (string $n, int $frente) {
            $id = (int) Almacen::forceCreate([
                'NOMBRE' => "PRUEBA HISTORIAL {$n} " . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO',
            ])->ID_ALMACEN;
            DB::table('almacen_frentes')->insert(['ID_ALMACEN' => $id, 'ID_FRENTE' => $frente]);
            return $id;
        };
        $this->origen  = $nuevo('ORIGEN', $this->frenteOrigen);
        $this->destino = $nuevo('DESTINO', $this->frenteDestino);

        $this->prod = (int) ProductoInventario::where('ESTATUS', 'ACTIVO')->value('ID_PRODUCTO');
        if (! $this->prod) $this->markTestSkipped('No hay productos activos.');
        app(InventarioService::class)->registrarEntrada($this->origen, $this->prod, 10);
    }

    /** Envío de 4 del origen al destino, ya RECIBIDO. Devuelve el id de la TRASPASO_SALIDA. */
    private function envioRecibido(): int
    {
        $ts = app(TraspasoService::class);
        $t = $ts->crearBorrador(['id_almacen_origen' => $this->origen, 'id_almacen_destino' => $this->destino,
            'id_usuario' => $this->admin->ID_USUARIO], [['id_producto' => $this->prod, 'cantidad' => 4]]);
        $t = $ts->enviar($t, ['id_usuario_envio' => $this->admin->ID_USUARIO, 'numero_nota' => 'NE-TEST-' . $t->ID_TRASPASO]);
        $linea = $t->lineas()->firstOrFail();
        $ts->recibir($t, [['id_linea' => $linea->ID_LINEA, 'cantidad_recibida' => 4]], ['id_usuario_recepcion' => $this->admin->ID_USUARIO]);

        return (int) MovimientoInventario::where('ID_TRASPASO', $t->ID_TRASPASO)
            ->where('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)->value('ID_MOVIMIENTO');
    }

    /** super.admin LOCAL con solo el frente del origen. En memoria: no se guarda el usuario. */
    private function adminLocalDelOrigen(): Usuario
    {
        $local = clone $this->admin;
        $local->NIVEL_ACCESO_ALMACEN = 2;
        $local->ID_FRENTE_ASIGNADO = (string) $this->frenteOrigen;
        $this->assertTrue(Almacen::find($this->origen)->visiblePara($local));
        $this->assertFalse(Almacen::find($this->destino)->visiblePara($local));
        return $local;
    }

    private function stock(int $almacen): float
    {
        return round((float) AlmacenStock::where('ID_ALMACEN', $almacen)->where('ID_PRODUCTO', $this->prod)->sum('CANTIDAD'), 3);
    }

    public function test_deshacer_un_envio_exige_ver_tambien_el_almacen_destino(): void
    {
        $salida = $this->envioRecibido();
        $this->assertSame(6.0, $this->stock($this->origen));
        $this->assertSame(4.0, $this->stock($this->destino));

        foreach (['almacen.movimientos.destroy', 'almacen.movimientos.destroyHistorial'] as $ruta) {
            $this->actingAs($this->adminLocalDelOrigen())->deleteJson(route($ruta, ['id' => $salida]))
                ->assertStatus(403)->assertJsonFragment(['message' => 'Este movimiento también cambia el almacén «' . Almacen::find($this->destino)->NOMBRE . '», que no tienes asignado.']);
            $this->assertTrue(MovimientoInventario::whereKey($salida)->exists(), "{$ruta}: no debía borrar nada.");
            $this->assertSame(6.0, $this->stock($this->origen));
            $this->assertSame(4.0, $this->stock($this->destino));
        }

        // Quien ve los dos almacenes (GLOBAL) sí lo deshace: vuelve todo al origen.
        $this->actingAs($this->admin)->deleteJson(route('almacen.movimientos.destroy', ['id' => $salida]))->assertOk();
        $this->assertSame(10.0, $this->stock($this->origen));
        $this->assertSame(0.0, $this->stock($this->destino));
    }

    public function test_un_envio_partido_en_tramos_tampoco_salta_el_control(): void
    {
        // Origen que REPARTE por proyecto (frentes origen + extra): un envío de 5 sale en dos
        // tramos (su proyecto y lo sin asignar) y la entrada del destino cuelga solo de uno. Se
        // pulsa el OTRO tramo.
        $ori = (int) Almacen::forceCreate(['NOMBRE' => 'PRUEBA HISTORIAL TRAMOS ' . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO'])->ID_ALMACEN;
        DB::table('almacen_frentes')->insert([['ID_ALMACEN' => $ori, 'ID_FRENTE' => $this->frenteOrigen], ['ID_ALMACEN' => $ori, 'ID_FRENTE' => $this->frenteExtra]]);
        $this->assertTrue(Almacen::find($ori)->separaPorProyecto());
        app(InventarioService::class)->registrarEntrada($ori, $this->prod, 3, ['id_frente' => $this->frenteOrigen]);
        app(InventarioService::class)->registrarEntrada($ori, $this->prod, 2, []);

        $ts = app(TraspasoService::class);
        $t = $ts->crearBorrador(['id_almacen_origen' => $ori, 'id_almacen_destino' => $this->destino, 'id_usuario' => $this->admin->ID_USUARIO],
            [['id_producto' => $this->prod, 'cantidad' => 5]]);
        $t = $ts->enviar($t, ['id_usuario_envio' => $this->admin->ID_USUARIO, 'numero_nota' => 'NE-TEST-' . $t->ID_TRASPASO,
            'bolsa_por_producto' => [$this->prod => $this->frenteOrigen]]);
        $linea = $t->lineas()->firstOrFail();
        $ts->recibir($t, [['id_linea' => $linea->ID_LINEA, 'cantidad_recibida' => 5]], ['id_usuario_recepcion' => $this->admin->ID_USUARIO]);
        $tramos = MovimientoInventario::where('ID_TRASPASO', $t->ID_TRASPASO)->where('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)->pluck('ID_MOVIMIENTO')->map(fn ($v) => (int) $v)->all();
        $this->assertCount(2, $tramos, 'El envío de 5 tenía que salir en dos tramos.');
        $otro = current(array_diff($tramos, [(int) $linea->fresh()->ID_MOVIMIENTO_SALIDA]));

        $local = $this->adminLocalDelOrigen();
        $this->assertTrue(Almacen::find($ori)->visiblePara($local));
        $antes = MovimientoInventario::where('ID_TRASPASO', $t->ID_TRASPASO)->count();

        // El aviso previo ya lo dice, y el deshacer lo rechaza sin tocar nada.
        $this->actingAs($local)->getJson(route('almacen.movimientos.impactoDeshacer', ['id' => $otro]))
            ->assertOk()->assertJsonFragment(['avisos' => ['Este movimiento también cambia el almacén «' . Almacen::find($this->destino)->NOMBRE . '», que no tienes asignado.']]);
        $this->actingAs($local)->deleteJson(route('almacen.movimientos.destroy', ['id' => $otro]))->assertStatus(403);
        $this->assertSame($antes, MovimientoInventario::where('ID_TRASPASO', $t->ID_TRASPASO)->count(), 'No debía borrar ningún tramo.');
        $this->assertSame(5.0, $this->stock($this->destino));
    }

    public function test_un_destino_dado_de_baja_no_impide_deshacer(): void
    {
        $salida = $this->envioRecibido();
        Almacen::whereKey($this->destino)->update(['ESTATUS' => 'INACTIVO']);
        $this->actingAs($this->adminLocalDelOrigen())->deleteJson(route('almacen.movimientos.destroy', ['id' => $salida]))->assertOk();
        $this->assertSame(10.0, $this->stock($this->origen));
    }

    public function test_un_movimiento_de_un_solo_almacen_lo_deshace_el_admin_local(): void
    {
        $id = (int) app(InventarioService::class)->registrarSalida($this->origen, $this->prod, 3, ['id_usuario' => $this->admin->ID_USUARIO])->ID_MOVIMIENTO;
        $this->actingAs($this->adminLocalDelOrigen())->deleteJson(route('almacen.movimientos.destroy', ['id' => $id]))->assertOk();
        $this->assertSame(10.0, $this->stock($this->origen));
    }

    public function test_dashboard_de_consumo_con_un_almacen_que_no_ve_da_vacio(): void
    {
        app(InventarioService::class)->registrarSalida($this->origen, $this->prod, 2, ['id_usuario' => $this->admin->ID_USUARIO]);
        $local = $this->adminLocalDelOrigen();
        $total = fn (array $f) => $this->actingAs($local)->getJson(route('almacen.consumoDashboard', $f + ['desde' => '2000-01-01', 'hasta' => '2100-12-31']))->assertOk()->json();

        $delOrigen = $total(['id_almacen' => $this->origen]);
        $ajeno     = $total(['id_almacen' => $this->destino]);
        $this->assertNotEquals($delOrigen, $ajeno, 'Con el origen tenía que salir la salida de 2.');
        $this->assertSame($total(['id_almacen' => 999999999]), $ajeno, 'Un almacén que no ve da lo mismo que uno inexistente (vacío).');
        $this->assertStringNotContainsString((string) Almacen::find($this->origen)->NOMBRE, json_encode($ajeno), 'No debía mostrar datos del origen.');
    }

    public function test_el_filtro_frente_ofrece_frentes_finalizados_con_consumo(): void
    {
        // Salida del origen a un frente que después se FINALIZA (la transacción lo deshace).
        app(InventarioService::class)->registrarSalida($this->origen, $this->prod, 1, ['id_usuario' => $this->admin->ID_USUARIO, 'id_frente' => $this->frenteExtra]);
        DB::table('frentes_trabajo')->where('ID_FRENTE', $this->frenteExtra)->update(['ESTATUS_FRENTE' => 'FINALIZADO']);
        $nombre = (string) DB::table('frentes_trabajo')->where('ID_FRENTE', $this->frenteExtra)->value('NOMBRE_FRENTE');

        foreach (['almacen.movimientos', 'almacen.notas'] as $ruta) {
            $html = $this->actingAs($this->adminLocalDelOrigen())->get(route($ruta))->assertOk()->getContent();
            $this->assertStringContainsString(e($nombre) . ' (finalizado)', $html, "{$ruta}: el frente finalizado con consumo debía salir en el filtro.");
        }
    }

    public function test_todos_los_almacenes_se_conserva_al_recargar_historial_y_notas(): void
    {
        foreach (['almacen.movimientos', 'almacen.notas'] as $ruta) {
            $html = $this->actingAs($this->admin)->get(route($ruta, ['id_almacen' => 'all']))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/name="id_almacen" data-filter-value value="all"/', $html, "{$ruta}: el filtro debía quedar en «todos».");

            // Un almacén que no ve (dirección vieja): abre con el de por defecto, no «Todos» vacío.
            $local = $this->adminLocalDelOrigen();
            $html = $this->actingAs($local)->get(route($ruta, ['id_almacen' => $this->destino]))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/value="' . $this->destino . '"/', $html, "{$ruta}: no debía quedar el almacén ajeno.");
            $this->assertMatchesRegularExpression('/name="id_almacen" data-filter-value value="\d+"/', $html, "{$ruta}: debía abrir con un almacén que sí ve.");

            // Sin pedirlo, sigue abriendo con un almacén concreto (el de por defecto).
            $html = $this->actingAs($this->admin)->get(route($ruta))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/name="id_almacen" data-filter-value value="\d+"/', $html, "{$ruta}: sin pedir nada abre con un almacén.");
        }
    }
}
