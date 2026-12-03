<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * "Registrar y despachar" de la recepción de materiales
 * (AlmacenController::registrarRecepcionConDespacho): lo que llega entra y, en la misma
 * operación, sale al proyecto con su Nota de Entrega — con los mismos datos de la nota que la
 * salida de /admin/almacen.
 */
class RecepcionDespachoDirectoTest extends MySqlTestCase
{
    private int $general;
    private int $almProyecto;
    private int $frenteConsumo;     // sin almacén propio: la salida es consumo en el general
    private int $frenteConAlmacen;  // con almacén propio: la salida va como traspaso enviado
    private int $p1;
    private int $p2;

    protected function setUp(): void
    {
        parent::setUp();

        $libres = DB::table('frentes_trabajo')
            ->where('ESTATUS_FRENTE', 'ACTIVO')
            ->whereNotIn('ID_FRENTE', DB::table('almacen_frentes')->select('ID_FRENTE'))
            ->orderBy('ID_FRENTE')->limit(2)->pluck('ID_FRENTE')->map(fn ($v) => (int) $v)->all();
        if (count($libres) < 2) {
            $this->markTestSkipped('Hacen falta dos frentes activos sin almacén asignado.');
        }
        [$this->frenteConsumo, $this->frenteConAlmacen] = $libres;

        $this->general = (int) Almacen::forceCreate([
            'NOMBRE' => 'PRUEBA GENERAL DESPACHO ' . uniqid(), 'TIPO' => Almacen::TIPO_GENERAL, 'ESTATUS' => 'ACTIVO',
        ])->ID_ALMACEN;
        $this->almProyecto = (int) Almacen::forceCreate([
            'NOMBRE' => 'PRUEBA PROYECTO DESPACHO ' . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO',
        ])->ID_ALMACEN;
        DB::table('almacen_frentes')->insert(['ID_ALMACEN' => $this->almProyecto, 'ID_FRENTE' => $this->frenteConAlmacen]);

        // Dos productos activos con a lo sumo un número de parte (los de varios se despachan
        // desde Salida, donde se elige cuál se entrega).
        $ids = ProductoInventario::where('ESTATUS', 'ACTIVO')
            ->whereNotIn('ID_PRODUCTO', DB::table('producto_equivalencias')->select('ID_PRODUCTO')
                ->groupBy('ID_PRODUCTO')->havingRaw('COUNT(*) > 1'))
            ->orderBy('ID_PRODUCTO')->limit(2)->pluck('ID_PRODUCTO')->map(fn ($v) => (int) $v)->all();
        [$this->p1, $this->p2] = $ids;
    }

    private function despachar(int $almacen, int $frente, array $extra = [])
    {
        return $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen'        => $almacen,
            'id_frente_destino' => $frente,
            'lineas'            => [
                ['id_producto' => $this->p1, 'cantidad' => 4],
                ['id_producto' => $this->p2, 'cantidad' => 5],
                ['id_producto' => $this->p1, 'cantidad' => 1],   // repetido: se suma
            ],
        ] + $extra + self::MOVILIZACION);
    }

    private function saldo(int $almacen, int $producto, ?int $frente = null): float
    {
        return (float) AlmacenStock::where('ID_ALMACEN', $almacen)->where('ID_PRODUCTO', $producto)
            ->when($frente !== null, fn ($q) => $q->where('ID_FRENTE', $frente))->sum('CANTIDAD');
    }

    public function test_entra_y_sale_al_proyecto_con_su_nota_de_entrega(): void
    {
        // El Contrato N° es el del proyecto (el primero de sus CONTRATOS); lo que mande el
        // formulario no cuenta.
        DB::table('frentes_trabajo')->where('ID_FRENTE', $this->frenteConsumo)->update(['CONTRATOS' => json_encode(['CTR-9', 'CTR-10'])]);
        $nota = $this->despachar($this->general, $this->frenteConsumo, [
            'numero_contrato'     => 'ESCRITO A MANO',
            'numero_rq'           => 'RQ-77',
            'solicitante'         => 'ING. PEREZ',
            'departamento'        => 'MANTENIMIENTO',
            'motivo'              => 'DESPACHO DE QUINCENA',
            'transporte_chofer'   => 'JOSE PEREZ',
            'transporte_cedula'   => '12.345.678',
        ])->assertCreated()->assertJsonPath('numero_traspaso', null)->json('numero_nota');

        // La entrada, una línea por producto (sin nota ni proveedor: el modal no los pide).
        $entradas = MovimientoInventario::where('ID_ALMACEN', $this->general)->where('TIPO', 'ENTRADA')->get();
        $this->assertCount(2, $entradas);
        $this->assertSame(5.0, (float) $entradas->firstWhere('ID_PRODUCTO', $this->p1)->CANTIDAD);

        // La salida es la nota de entrega, con todos los datos que pide la de /admin/almacen.
        $salidas = MovimientoInventario::where('NUMERO_NOTA', $nota)->get();
        $this->assertCount(2, $salidas);
        $s = $salidas->first();
        $this->assertSame('SALIDA', $s->TIPO);
        $this->assertSame($this->frenteConsumo, (int) $s->ID_FRENTE);
        $this->assertSame(['CTR-9', 'RQ-77', 'ING. PEREZ', 'MANTENIMIENTO', 'DESPACHO DE QUINCENA', 'JOSE PEREZ'],
            [$s->NUMERO_CONTRATO, $s->NUMERO_RQ, $s->SOLICITANTE, $s->DEPARTAMENTO, $s->MOTIVO, $s->TRANSPORTE_CHOFER]);
        $this->assertSame(Almacen::find($this->general)->formatoNota(), $s->FORMATO_NOTA, 'En el formato del almacén.');

        // No queda nada en el almacén: todo salió.
        $this->assertSame(0.0, $this->saldo($this->general, $this->p1));
        $this->assertSame(0.0, $this->saldo($this->general, $this->p2));

        // La nota abre su PDF, como cualquier nota de entrega.
        $this->actingAs($this->superAdminGlobal())->get(route('almacen.nota-entrega', ['numero' => $nota]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_un_proyecto_con_almacen_propio_sale_como_traspaso_enviado(): void
    {
        $res = $this->despachar($this->general, $this->frenteConAlmacen)->assertCreated();

        $this->assertSame(Traspaso::ESTADO_ENVIADO, Traspaso::where('NUMERO', $res->json('numero_traspaso'))->value('ESTADO'));
        $this->assertSame(2, MovimientoInventario::where('NUMERO_NOTA', $res->json('numero_nota'))->where('TIPO', 'TRASPASO_SALIDA')->count());
        $this->assertSame(0.0, $this->saldo($this->general, $this->p1));
    }

    public function test_en_almacen_que_separa_sale_de_la_bolsa_a_la_que_entro(): void
    {
        // El almacén de proyecto pasa a manejar DOS proyectos: separa el saldo.
        DB::table('almacen_frentes')->insert(['ID_ALMACEN' => $this->almProyecto, 'ID_FRENTE' => $this->frenteConsumo]);
        $this->assertTrue(Almacen::find($this->almProyecto)->separaPorProyecto());
        // 2 que ya tenía el otro proyecto: no se pueden tocar.
        app(\App\Services\InventarioService::class)->registrarEntrada($this->almProyecto, $this->p1, 2, ['id_frente' => $this->frenteConAlmacen]);

        $this->despachar($this->almProyecto, $this->frenteConsumo)->assertCreated();

        $this->assertSame(0.0, $this->saldo($this->almProyecto, $this->p1, $this->frenteConsumo), 'Entraron 5 al proyecto destino y salieron 5.');
        $this->assertSame(2.0, $this->saldo($this->almProyecto, $this->p1, $this->frenteConAlmacen), 'El saldo del otro proyecto queda igual.');
    }

    public function test_si_no_se_puede_despachar_no_se_registra_nada(): void
    {
        // El frente queda en DOS almacenes y no se dijo a cuál va.
        $otro = (int) Almacen::forceCreate([
            'NOMBRE' => 'PRUEBA PROYECTO DESPACHO 2 ' . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO',
        ])->ID_ALMACEN;
        DB::table('almacen_frentes')->insert(['ID_ALMACEN' => $otro, 'ID_FRENTE' => $this->frenteConAlmacen]);

        $this->despachar($this->general, $this->frenteConAlmacen)->assertStatus(422)->assertJsonStructure(['almacenes_destino']);

        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count(), 'Ni la entrada.');
    }

    public function test_si_falla_despues_de_la_entrada_no_queda_nada(): void
    {
        // El envío del traspaso revienta cuando las entradas ya se escribieron: la
        // transacción tiene que deshacerlas también.
        $this->mock(\App\Services\TraspasoService::class, function ($m) {
            $m->shouldReceive('crearBorrador')->andThrow(new \RuntimeException('Falla simulada al enviar.'));
        });

        // La excepción no sale de app/: se responde el mensaje genérico (MensajeError).
        $this->despachar($this->general, $this->frenteConAlmacen)
            ->assertStatus(422)->assertJsonPath('message', \App\Support\MensajeError::GENERICO);

        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count(), 'Ni la entrada.');
        $this->assertSame(0.0, $this->saldo($this->general, $this->p1));
    }

    public function test_la_vista_previa_da_el_pdf_sin_registrar_nada(): void
    {
        // Sin saldo previo en el general: la vista previa no lo exige, porque el material
        // entra y sale en el mismo registro.
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho.preview'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConsumo,
            'lineas'            => [['id_producto' => $this->p1, 'cantidad' => 3]],
        ] + self::MOVILIZACION)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count(), 'No escribe nada.');

        // Rechaza lo mismo que el registro.
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho.preview'), [
            'id_almacen' => $this->general,
            'lineas'     => [['id_producto' => $this->p1, 'cantidad' => 3]],
        ])->assertStatus(422)->assertJsonValidationErrors('id_frente_destino');
    }

    /** Líneas con DESTINO (nota horizontal): el mismo producto repartido entre dos destinos. */
    private function lineasConDestino(): array
    {
        return [
            ['id_producto' => $this->p1, 'cantidad' => 3, 'destino' => 'frente  norte'],
            ['id_producto' => $this->p1, 'cantidad' => 2, 'destino' => 'CHUTO A60EO9P'],
            ['id_producto' => $this->p1, 'cantidad' => 1, 'destino' => 'FRENTE NORTE'],   // mismo destino: se suma
            ['id_producto' => $this->p2, 'cantidad' => 5],                                // sin destino
        ];
    }

    public function test_cada_linea_sale_con_su_destino_en_la_nota(): void
    {
        $nota = $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConsumo,
            'lineas'            => $this->lineasConDestino(),
        ] + self::MOVILIZACION)->assertCreated()->json('numero_nota');

        $salidas = MovimientoInventario::where('NUMERO_NOTA', $nota)->get();
        $this->assertSame(
            ['CHUTO A60EO9P' => 2.0, 'FRENTE NORTE' => 4.0],
            $salidas->where('ID_PRODUCTO', $this->p1)->mapWithKeys(fn ($m) => [$m->DESTINO_ITEM => (float) $m->CANTIDAD])->sortKeys()->all(),
            'Un renglón por destino, en mayúsculas y con los espacios limpios.'
        );
        $this->assertNull($salidas->firstWhere('ID_PRODUCTO', $this->p2)->DESTINO_ITEM);
        // Lo que llegó es un solo ingreso por producto, aunque salga a varios destinos.
        $this->assertSame([6.0], MovimientoInventario::where('ID_ALMACEN', $this->general)->where('TIPO', 'ENTRADA')
            ->where('ID_PRODUCTO', $this->p1)->pluck('CANTIDAD')->map(fn ($c) => (float) $c)->all());
        $this->assertSame(0.0, $this->saldo($this->general, $this->p1), 'Entró y salió todo.');

        // La vista previa acepta lo mismo.
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho.preview'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConsumo,
            'lineas'            => $this->lineasConDestino(),
        ] + self::MOVILIZACION)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_al_almacen_propio_del_proyecto_cada_producto_lleva_un_solo_destino(): void
    {
        // Repartido entre dos destinos: el traspaso no lo puede llevar.
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConAlmacen,
            'lineas'            => $this->lineasConDestino(),
        ] + self::MOVILIZACION)->assertStatus(422)->assertJsonValidationErrors('lineas');
        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count(), 'Ni la entrada.');

        // Un destino por producto: viaja en la salida del traspaso.
        $nota = $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConAlmacen,
            'lineas'            => [['id_producto' => $this->p1, 'cantidad' => 3, 'destino' => 'Chuto A60EO9P']],
        ] + self::MOVILIZACION)->assertCreated()->json('numero_nota');
        $this->assertSame('CHUTO A60EO9P', MovimientoInventario::where('NUMERO_NOTA', $nota)->where('TIPO', 'TRASPASO_SALIDA')->value('DESTINO_ITEM'));
    }

    public function test_sin_proyecto_destino_se_rechaza(): void
    {
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen' => $this->general,
            'lineas'     => [['id_producto' => $this->p1, 'cantidad' => 2]],
        ])->assertStatus(422)->assertJsonValidationErrors('id_frente_destino');

        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count());
    }

    public function test_del_general_sin_quien_recibe_no_entra_ni_sale(): void
    {
        $this->actingAs($this->superAdminGlobal())->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen'        => $this->general,
            'id_frente_destino' => $this->frenteConsumo,
            'lineas'            => [['id_producto' => $this->p1, 'cantidad' => 2]],
        ])->assertStatus(422)->assertJsonValidationErrors(['solicitante', 'cargo_recibe'])
            // El transporte es opcional por ahora (03-12-2026).
            ->assertJsonMissingValidationErrors(['transporte_chofer', 'transporte_cedula', 'transporte_vehiculo', 'transporte_placa']);

        $this->assertSame(0, MovimientoInventario::where('ID_ALMACEN', $this->general)->count(), 'Ni la entrada.');
    }
}
