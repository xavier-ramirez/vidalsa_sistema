<?php

namespace Tests\Feature;

use App\Http\Middleware\OperacionUnica;
use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Models\Usuario;
use App\Services\InventarioService;
use App\Support\NotasReservadas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AlmacenLocal;
use Tests\MySqlTestCase;

/**
 * Lo que el servidor le garantiza a la bandeja sin internet (public/js/offline/bandeja.js):
 *  - una operación con clave (X-Clave-Operacion) se aplica UNA sola vez, aunque llegue repetida;
 *  - una salida hecha sin internet sale con el número de Nota apartado para el dispositivo, y
 *    ese número no se puede usar dos veces ni por otro usuario;
 *  - una salida sin stock se rechaza igual que con internet (422): queda en rojo en la bandeja;
 *  - una movilización que al subir encuentra todo ya en el destino se da por hecha (200);
 *  - mientras espera, la pantalla ya cuenta con ella: el stock de la copia la descuenta.
 * Todo corre en la transacción de la prueba.
 */
class BandejaServidorTest extends MySqlTestCase
{
    use AlmacenLocal;

    private string $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = 'PRUEBA BANDEJA ' . strtoupper(Str::random(6));
    }

    private function usuario(): Usuario
    {
        $u = Usuario::all()->first(fn ($u) => $u->can('almacen.movimiento') && Almacen::usuarioEsGlobal($u));
        $this->assertNotNull($u, 'Hace falta un usuario GLOBAL con almacen.movimiento.');
        return $u;
    }

    /** Un almacén general con un producto de 10 unidades. */
    private function almacenConStock(): array
    {
        $alm = Almacen::create(['NOMBRE' => 'ALMACEN ' . $this->marca, 'TIPO' => Almacen::TIPO_GENERAL]);
        $p = ProductoInventario::create(['CODIGO' => 'C' . strtoupper(Str::random(7)), 'NOMBRE' => 'TORNILLO ' . $this->marca, 'UM' => 'UND']);
        app(InventarioService::class)->registrarEntrada($alm->ID_ALMACEN, $p->ID_PRODUCTO, 10);
        return [$alm, $p];
    }

    private function salida(Usuario $u, Almacen $alm, ProductoInventario $p, float $cant, array $extra = [], array $cab = [])
    {
        return $this->actingAs($u)->postJson(route('almacen.movimientos.lote'), [
            'tipo' => 'SALIDA', 'id_almacen' => $alm->ID_ALMACEN,
            'lineas' => [['id_producto' => $p->ID_PRODUCTO, 'cantidad' => $cant]],
        ] + $extra + self::MOVILIZACION, $cab);
    }

    private function saldo(Almacen $alm, ProductoInventario $p): float
    {
        return (float) AlmacenStock::where('ID_ALMACEN', $alm->ID_ALMACEN)->where('ID_PRODUCTO', $p->ID_PRODUCTO)->sum('CANTIDAD');
    }

    public function test_la_misma_operacion_repetida_se_aplica_una_sola_vez(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $cab = [OperacionUnica::CABECERA => (string) Str::uuid()];

        $primera = $this->salida($u, $alm, $p, 3, [], $cab)->assertCreated();
        $segunda = $this->salida($u, $alm, $p, 3, [], $cab)->assertCreated()->assertHeader('X-Operacion-Repetida', '1');

        $this->assertSame($primera->json('numero_nota'), $segunda->json('numero_nota'), 'Devuelve la MISMA nota.');
        $this->assertSame(7.0, $this->saldo($alm, $p), 'Descontó una sola vez.');
        $this->assertSame(1, MovimientoInventario::where('ID_ALMACEN', $alm->ID_ALMACEN)->where('TIPO', 'SALIDA')->count());
    }

    public function test_un_rechazo_tambien_se_recuerda_pero_un_error_del_servidor_no(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $cab = [OperacionUnica::CABECERA => (string) Str::uuid()];

        // Sin stock: 422, y repetirla da el mismo 422 sin intentarlo otra vez.
        $this->salida($u, $alm, $p, 50, [], $cab)->assertStatus(422);
        $this->salida($u, $alm, $p, 50, [], $cab)->assertStatus(422)->assertHeader('X-Operacion-Repetida', '1');
        $this->assertSame(10.0, $this->saldo($alm, $p));

        // Una clave sin terminar (la primera aún se aplica) responde 409 "en curso".
        $clave = (string) Str::uuid();
        DB::table(OperacionUnica::TABLA)->insert(['CLAVE' => $clave, 'ID_USUARIO' => $u->ID_USUARIO, 'RUTA' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->salida($u, $alm, $p, 1, [], [OperacionUnica::CABECERA => $clave])->assertStatus(409)->assertHeader('X-Operacion-En-Curso', '1');
        $this->assertSame(10.0, $this->saldo($alm, $p));
    }

    public function test_sin_clave_todo_sigue_como_siempre(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $this->salida($u, $alm, $p, 2)->assertCreated();
        $this->salida($u, $alm, $p, 2)->assertCreated();
        $this->assertSame(6.0, $this->saldo($alm, $p));
    }

    public function test_el_dispositivo_recibe_un_bloque_y_la_salida_usa_su_numero(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $disp = (string) Str::uuid();

        $numeros = $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => $disp])
            ->assertOk()->json('numeros');
        $this->assertCount(NotasReservadas::BLOQUE, $numeros);
        // Pedirlo otra vez no aparta más: todavía tiene de sobra.
        $this->assertSame($numeros, $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => $disp])->json('numeros'));

        $nota = $numeros[0];
        $this->salida($u, $alm, $p, 4, ['numero_nota_reservado' => $nota])->assertCreated()->assertJsonPath('numero_nota', $nota);
        $this->assertSame(4.0, (float) MovimientoInventario::where('NUMERO_NOTA', $nota)->sum('CANTIDAD'));

        // Ya usado: otra salida con el mismo número se rechaza y no descuenta.
        $this->salida($u, $alm, $p, 1, ['numero_nota_reservado' => $nota])->assertStatus(422);
        $this->assertSame(6.0, $this->saldo($alm, $p));

        // Una nota normal (con internet) nunca choca con el bloque apartado.
        $normal = $this->salida($u, $alm, $p, 1)->assertCreated()->json('numero_nota');
        $this->assertNotContains($normal, $numeros);
    }

    public function test_un_numero_reservado_de_otro_usuario_no_vale(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $otro = Usuario::where('ID_USUARIO', '!=', $u->ID_USUARIO)->value('ID_USUARIO');
        $nota = DB::transaction(fn () => NotasReservadas::paraDispositivo((int) $otro, (string) Str::uuid()))[0];

        $this->salida($u, $alm, $p, 1, ['numero_nota_reservado' => $nota])->assertStatus(422);
        $this->assertSame(10.0, $this->saldo($alm, $p));
    }

    /**
     * El alta de /admin/equipos/create sin internet sube como formulario (multipart) con su
     * clave: si la respuesta se pierde y la bandeja la manda otra vez, el equipo o el auxiliar
     * se registra UNA vez y la segunda recibe la misma respuesta.
     */
    public function test_el_alta_de_equipo_o_auxiliar_repetida_se_registra_una_sola_vez(): void
    {
        $u = Usuario::all()->first(fn ($u) => $u->can('equipos.create') && $u->veTodosLosFrentesEquipos());
        $this->assertNotNull($u, 'Hace falta un usuario con equipos.create que vea todos los frentes.');
        $serial = 'BANDEJA-' . strtoupper(Str::random(8));
        $alta = fn (array $datos, string $clave) => $this->actingAs($u)
            ->withHeaders(['Accept' => 'application/json', OperacionUnica::CABECERA => $clave])
            ->post(route('equipos.storeUnified'), $datos);

        $equipo = [
            '__modo' => 'equipo', 'CATEGORIA_FLOTA' => 'FLOTA LIVIANA', 'TIPO_EQUIPO' => DB::table('tipo_equipos')->value('nombre'),
            'MARCA' => $this->marca, 'MODELO' => 'M1', 'ANIO' => 2020, 'SERIAL_CHASIS' => $serial, 'ESTADO_OPERATIVO' => 'OPERATIVO',
        ];
        $clave = (string) Str::uuid();
        $alta($equipo, $clave)->assertOk();
        $alta($equipo, $clave)->assertOk()->assertHeader('X-Operacion-Repetida', '1');
        $this->assertSame(1, DB::table('equipos')->where('SERIAL_CHASIS', $serial)->count());

        $auxiliar = [
            '__modo' => 'auxiliar', 'TIPO' => 'COMPRESOR', 'MARCA' => $this->marca, 'MODELO' => 'M1', 'SERIAL' => $serial,
            'ESTADO_OPERATIVO' => 'OPERATIVO',
            'ID_FRENTE_ACTUAL' => DB::table('frentes_trabajo')->whereNull('deleted_at')->where('ESTATUS_FRENTE', 'ACTIVO')->value('ID_FRENTE'),
        ];
        $clave = (string) Str::uuid();
        $alta($auxiliar, $clave)->assertOk();
        $alta($auxiliar, $clave)->assertOk()->assertHeader('X-Operacion-Repetida', '1');
        $this->assertSame(1, DB::table('equipos_auxiliares')->where('SERIAL', $serial)->count());

        // Con OTRA clave ya no es una repetición: es un serial ocupado, y se rechaza (422).
        $alta($equipo, (string) Str::uuid())->assertStatus(422)->assertJsonValidationErrors('SERIAL_CHASIS');
    }

    public function test_movilizar_desde_la_bandeja_a_donde_ya_esta_cuenta_como_hecho(): void
    {
        // Sin frentes bloqueados: así cualquier equipo con frente sirve para la prueba.
        $u = Usuario::all()->first(fn ($u) => $u->can('equipos.assign') && $u->veTodosLosFrentesEquipos() && ! $u->getFrentesBloqueadosIds());
        $this->assertNotNull($u, 'Hace falta un usuario con equipos.assign, que vea todos los frentes y sin frentes bloqueados.');
        $equipo = DB::table('equipos')
            ->join('frentes_trabajo', 'frentes_trabajo.ID_FRENTE', '=', 'equipos.ID_FRENTE_ACTUAL')
            ->whereNull('equipos.deleted_at')->whereNull('frentes_trabajo.deleted_at')
            ->first(['equipos.ID_EQUIPO', 'frentes_trabajo.NOMBRE_FRENTE']);
        $this->assertNotNull($equipo, 'Hace falta un equipo ubicado en un frente.');
        $cuerpo = ['ids' => [$equipo->ID_EQUIPO], 'destination' => $equipo->NOMBRE_FRENTE, 'generar_pdf' => false];
        $antes = DB::table('movilizacion_historial')->count();

        // Desde la bandeja (con clave): ya está hecho, se da por subido y no queda en rojo.
        $this->actingAs($u)->postJson(route('equipos.bulkMobilize'), $cuerpo, [OperacionUnica::CABECERA => (string) Str::uuid()])
            ->assertOk()->assertJson(['success' => true]);
        // Con internet (sin clave) sigue avisando que no hay nada que movilizar.
        $this->actingAs($u)->postJson(route('equipos.bulkMobilize'), $cuerpo)->assertStatus(422);
        $this->assertSame($antes, DB::table('movilizacion_historial')->count());
    }

    public function test_lo_que_espera_en_la_bandeja_ya_se_descuenta_en_pantalla(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $item = fn (string $tipo, float $cant, string $estado = 'pendiente') => [
            'estado' => $estado, 'tipo' => $tipo,
            'datos' => ['id_almacen' => $alm->ID_ALMACEN, 'lineas' => [['id_producto' => $p->ID_PRODUCTO, 'cantidad' => $cant]]],
        ];
        $total = fn (array $filas) => array_sum(array_column(array_filter($filas, fn ($s) => $s['alm'] === $alm->ID_ALMACEN && $s['prod'] === $p->ID_PRODUCTO), 'cant'));

        $this->assertEqualsWithDelta(7, $total($this->stockLocal($u, [$item('salida', 3)])), 1e-9);
        // Lo rechazado no cuenta: no se registró.
        $this->assertEqualsWithDelta(10, $total($this->stockLocal($u, [$item('salida', 3, 'rechazada')])), 1e-9);
        // La auditoría deja el total en lo contado, y lo que sale después se resta de ahí.
        $this->assertEqualsWithDelta(2, $total($this->stockLocal($u, [$item('salida', 3), $item('ajuste', 4), $item('salida', 2)])), 1e-9);
    }
    /** Descartar en la bandeja una salida rechazada con su Nota ya impresa: ese número no se vuelve a dar. */
    public function test_la_nota_de_una_salida_descartada_queda_anulada(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $disp = (string) Str::uuid();
        $numeros = $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => $disp])->json('numeros');
        $nota = $numeros[0];

        // Sin stock: rechazada, el número sigue libre (rollback).
        $this->salida($u, $alm, $p, 50, ['numero_nota_reservado' => $nota])->assertStatus(422);
        $this->actingAs($u)->postJson(route('almacen.notas-reservadas.anular'), ['numero' => $nota])
            ->assertOk()->assertJsonPath('anulada', true);

        $this->assertNotContains($nota, $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => $disp])->json('numeros'));
        $this->salida($u, $alm, $p, 1, ['numero_nota_reservado' => $nota])->assertStatus(422);
        $this->assertSame(10.0, $this->saldo($alm, $p));

        // Uno de otro usuario no se puede anular.
        $otro = Usuario::where('ID_USUARIO', '!=', $u->ID_USUARIO)->value('ID_USUARIO');
        $ajeno = DB::transaction(fn () => NotasReservadas::paraDispositivo((int) $otro, (string) Str::uuid()))[0];
        $this->actingAs($u)->postJson(route('almacen.notas-reservadas.anular'), ['numero' => $ajeno])->assertJsonPath('anulada', false);
    }

    /** Un bloque apartado el año pasado ya no se reparte. */
    public function test_los_numeros_de_otro_anio_no_se_reparten(): void
    {
        $u = $this->usuario();
        $disp = (string) Str::uuid();
        DB::table(NotasReservadas::TABLA)->insert([
            'NUMERO_NOTA' => 'NE-' . (date('Y') - 1) . '-99' . random_int(100, 999), 'ID_USUARIO' => $u->ID_USUARIO,
            'DISPOSITIVO' => $disp, 'created_at' => now(),
        ]);
        $numeros = $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => $disp])->json('numeros');
        $this->assertCount(NotasReservadas::BLOQUE, $numeros);
        foreach ($numeros as $n) {
            $this->assertStringStartsWith('NE-' . date('Y') . '-', $n);
        }
    }

    /** La bandeja de A no se aplica con la sesión de B (equipo compartido): 401 y nada cambia. */
    public function test_la_operacion_de_otro_usuario_no_se_aplica_con_esta_sesion(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $cab = [OperacionUnica::CABECERA => (string) Str::uuid(), 'X-Usuario-Esperado' => (string) ($u->ID_USUARIO + 999999)];

        $this->salida($u, $alm, $p, 3, [], $cab)->assertStatus(401);
        $this->assertSame(10.0, $this->saldo($alm, $p));

        $cab['X-Usuario-Esperado'] = (string) $u->ID_USUARIO;
        $this->salida($u, $alm, $p, 3, [], $cab)->assertCreated();
        $this->assertSame(7.0, $this->saldo($alm, $p));
    }

    /** Una clave que quedó «en curso» porque PHP murió a mitad ya no frena la bandeja para siempre. */
    public function test_una_operacion_que_murio_a_mitad_se_vuelve_a_aplicar(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $clave = (string) Str::uuid();
        DB::table(OperacionUnica::TABLA)->insert([
            'CLAVE' => $clave, 'ID_USUARIO' => $u->ID_USUARIO, 'RUTA' => 'x',
            'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5),
        ]);
        $this->salida($u, $alm, $p, 3, [], [OperacionUnica::CABECERA => $clave])->assertStatus(409);

        DB::table(OperacionUnica::TABLA)->where('CLAVE', $clave)->update(['created_at' => now()->subMinutes(20)]);
        $this->salida($u, $alm, $p, 3, [], [OperacionUnica::CABECERA => $clave])->assertCreated();
        $this->assertSame(7.0, $this->saldo($alm, $p));
    }

    /**
     * Pero si murió DESPUÉS de guardar (el commit ya pasó: PDF, Drive, tiempo máximo), la clave
     * quedó marcada en esa transacción y repetirla no la aplica otra vez.
     */
    public function test_una_operacion_que_murio_despues_de_guardar_no_se_repite(): void
    {
        $u = $this->usuario();
        $veces = 0;
        \Illuminate\Support\Facades\Route::post('/_prueba_operacion_unica', function () use (&$veces) {
            $veces++;
            // Lo que hace el commit de la transacción de negocio (en las pruebas todo va dentro
            // de la transacción de la prueba y el commit real no llega a dispararse).
            event(new \Illuminate\Database\Events\TransactionCommitting(DB::connection()));
            throw new \RuntimeException('murió después de guardar');
        })->middleware(['web', 'auth', OperacionUnica::class]);
        $clave = (string) Str::uuid();

        $this->actingAs($u)->postJson('/_prueba_operacion_unica', [], [OperacionUnica::CABECERA => $clave])->assertStatus(500);
        DB::table(OperacionUnica::TABLA)->where('CLAVE', $clave)->update(['created_at' => now()->subMinutes(20)]);
        $this->actingAs($u)->postJson('/_prueba_operacion_unica', [], [OperacionUnica::CABECERA => $clave])
            ->assertOk()->assertHeader('X-Operacion-Repetida', '1')->assertJson(['success' => true]);
        $this->assertSame(1, $veces);
    }

    /**
     * Una Auditoría que esperó sin internet: si mientras tanto otro registró una salida, no
     * la borra (se rechaza para recontar). Con internet, o con el saldo igual, se aplica.
     */
    public function test_una_auditoria_sin_internet_no_borra_lo_que_otro_movio_despues(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $ajuste = fn (float $contado, array $extra = []) => $this->actingAs($u)->postJson(route('almacen.movimientos.lote'), [
            'tipo' => 'AJUSTE', 'id_almacen' => $alm->ID_ALMACEN, 'motivo' => 'Auditoría de Inventario',
            'lineas' => [['id_producto' => $p->ID_PRODUCTO, 'cantidad' => $contado, 'saldo_visto' => 10]],
        ] + $extra);

        // Contó 9 viendo 10, sin internet; otro saca 4 con internet antes de que suba.
        $this->salida($u, $alm, $p, 4)->assertCreated();
        $ajuste(9, ['en_diferido' => true])->assertStatus(422)->assertJsonFragment(['message' => 'Mientras esta auditoría esperaba sin internet el saldo cambió (de 10 a 6): vuelve a contar.']);
        $this->assertSame(6.0, $this->saldo($alm, $p));

        // Con internet el conteo es de ahora: manda.
        $ajuste(5)->assertCreated();
        $this->assertSame(5.0, $this->saldo($alm, $p));

        // Contó 5 viendo 10 y al subir el saldo ya es 5: hecha, sin ajuste ni rechazo (si no,
        // «Reintentar» la rechazaba siempre).
        $antes = MovimientoInventario::count();
        $ajuste(5, ['en_diferido' => true])->assertCreated()->assertJsonFragment(['message' => 'Auditoría: el saldo ya coincidía con lo contado, no hubo que ajustar.']);
        $this->assertSame($antes, MovimientoInventario::count());
        $this->assertSame(5.0, $this->saldo($alm, $p));
    }

    /** Una salida solo va a un proyecto ACTIVO: a uno FINALIZADO se rechaza y no descuenta nada. */
    public function test_la_salida_a_un_proyecto_finalizado_se_rechaza(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $id = DB::table('frentes_trabajo')->insertGetId([
            'NOMBRE_FRENTE' => 'FIN ' . $this->marca, 'UBICACION' => 'X', 'TIPO_FRENTE' => 'OPERACION',
            'ESTATUS_FRENTE' => 'FINALIZADO', 'created_at' => now(), 'updated_at' => now(),
        ], 'ID_FRENTE');

        $this->salida($u, $alm, $p, 2, ['id_frente_destino' => $id])->assertStatus(422)
            ->assertJsonFragment(['El proyecto destino no está activo (finalizado o borrado): elige uno activo.']);
        // Tampoco con el otro nombre del campo, ni con los dos (uno activo y el otro no:
        // id_frente decide el proyecto del movimiento).
        $this->salida($u, $alm, $p, 2, ['id_frente' => $id])->assertStatus(422);
        $activo = DB::table('frentes_trabajo')->insertGetId([
            'NOMBRE_FRENTE' => 'ACT ' . $this->marca, 'UBICACION' => 'X', 'TIPO_FRENTE' => 'OPERACION',
            'ESTATUS_FRENTE' => 'ACTIVO', 'created_at' => now(), 'updated_at' => now(),
        ], 'ID_FRENTE');
        $this->salida($u, $alm, $p, 2, ['id_frente_destino' => $activo, 'id_frente' => $id])->assertStatus(422);
        $this->assertSame(10.0, $this->saldo($alm, $p));

        // La hecha SIN internet sí entra: su Nota ya se imprimió cuando el proyecto estaba
        // activo, y rechazarla dejaría el papel firmado sin registro.
        $numero = NotasReservadas::paraDispositivo($u->ID_USUARIO, 'disp-' . $this->marca)[0];
        $this->salida($u, $alm, $p, 1, ['id_frente_destino' => $id, 'numero_nota_reservado' => $numero])->assertCreated();
        $this->assertSame(9.0, $this->saldo($alm, $p));

        DB::table('frentes_trabajo')->where('ID_FRENTE', $id)->update(['ESTATUS_FRENTE' => 'ACTIVO']);
        $this->salida($u, $alm, $p, 2, ['id_frente_destino' => $id])->assertCreated();
        $this->assertSame(7.0, $this->saldo($alm, $p));
    }

    /** La Nota hecha sin internet guarda la hora de su papel; con internet vale la del registro. */
    public function test_la_salida_sin_internet_guarda_la_hora_impresa_en_su_nota(): void
    {
        [$alm, $p] = $this->almacenConStock();
        $u = $this->usuario();
        $nota = $this->actingAs($u)->postJson(route('almacen.notas-reservadas'), ['dispositivo' => (string) Str::uuid()])->json('numeros')[0];

        $this->salida($u, $alm, $p, 1, ['numero_nota_reservado' => $nota, 'hora_emision' => '07:05 AM'])->assertCreated();
        $this->assertSame('07:05 AM', MovimientoInventario::where('NUMERO_NOTA', $nota)->value('HORA_EMISION'));

        // Sin número apartado (con internet) no se acepta una hora de fuera.
        $n2 = $this->salida($u, $alm, $p, 1, ['hora_emision' => '07:05 AM'])->assertCreated()->json('numero_nota');
        $this->assertNull(MovimientoInventario::where('NUMERO_NOTA', $n2)->value('HORA_EMISION'));

        $this->salida($u, $alm, $p, 1, ['numero_nota_reservado' => $nota, 'hora_emision' => '7:05'])->assertStatus(422);
    }

    /** Un cursor de la copia por encima de lo anotado (base restaurada o importada) recarga entero. */
    public function test_un_cursor_mas_alto_que_el_registro_recarga_entero(): void
    {
        $ultimo = \App\Support\RegistroCambios::ultimo();
        $this->assertTrue(\App\Support\RegistroCambios::cubre($ultimo));
        $this->assertFalse(\App\Support\RegistroCambios::cubre($ultimo + 1000));
    }
}
