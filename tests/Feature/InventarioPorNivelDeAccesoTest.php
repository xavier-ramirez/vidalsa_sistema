<?php

namespace Tests\Feature;

use App\Http\Middleware\OperacionUnica;
use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use App\Models\Usuario;
use App\Services\InventarioService;
use App\Services\TraspasoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySqlTestCase;

/**
 * Inventario con los TRES tipos de usuario de almacén (11-12-2026):
 *   GLOBAL         → ve y opera todos los almacenes.
 *   LOCAL 1 frente → solo el almacén de su frente.
 *   LOCAL 2 frentes→ los almacenes de sus dos frentes.
 * En cada módulo: pantallas (Almacén, Historial, Notas, Recepción, Entrada por ODC), copia
 * local (/sync/almacen), entrada, salida, despacho de Recepción y recibir un envío. Lo de un
 * almacén ajeno se rechaza y no mueve el stock.
 *
 * No escribe nada permanente: MySqlTestCase revierte la transacción al terminar.
 */
class InventarioPorNivelDeAccesoTest extends MySqlTestCase
{
    private int $f1;
    private int $f2;
    private int $f3;
    private int $f4;   // segundo proyecto del almacén compartido
    private int $a1;   // almacén del frente 1
    private int $a2;   // almacén del frente 2
    private int $g;    // almacén del frente 3 (el del usuario global)
    private int $prod;
    private Usuario $global;
    private Usuario $local1;
    private Usuario $local12;

    protected function setUp(): void
    {
        parent::setUp();

        $libres = DB::table('frentes_trabajo')->where('ESTATUS_FRENTE', 'ACTIVO')->whereNull('deleted_at')
            ->whereNotIn('ID_FRENTE', DB::table('almacen_frentes')->select('ID_FRENTE'))
            ->orderBy('ID_FRENTE')->limit(4)->pluck('ID_FRENTE')->map(fn ($v) => (int) $v)->all();
        if (count($libres) < 4) {
            $this->markTestSkipped('Hacen falta cuatro frentes activos sin almacén.');
        }
        [$this->f1, $this->f2, $this->f3, $this->f4] = $libres;

        $nuevo = function (string $n, string $tipo, int $frente): int {
            $id = (int) Almacen::forceCreate(['NOMBRE' => "PRUEBA NIVELES {$n} " . uniqid(), 'TIPO' => $tipo, 'ESTATUS' => 'ACTIVO'])->ID_ALMACEN;
            DB::table('almacen_frentes')->insert(['ID_ALMACEN' => $id, 'ID_FRENTE' => $frente]);
            return $id;
        };
        $this->a1 = $nuevo('A1', Almacen::TIPO_PROYECTO, $this->f1);
        $this->a2 = $nuevo('A2', Almacen::TIPO_PROYECTO, $this->f2);
        $this->g  = $nuevo('G', Almacen::TIPO_GENERAL, $this->f3);

        $this->prod = (int) ProductoInventario::create([
            'CODIGO' => 'N' . strtoupper(Str::random(7)), 'NOMBRE' => 'PRUEBA NIVELES ' . uniqid(), 'UM' => 'UND',
        ])->ID_PRODUCTO;
        foreach ([$this->a1, $this->a2, $this->g] as $a) {
            app(InventarioService::class)->registrarEntrada($a, $this->prod, 20);
        }

        $this->global  = $this->usuario(1, (string) $this->f3);
        $this->local1  = $this->usuario(2, (string) $this->f1);
        $this->local12 = $this->usuario(2, $this->f1 . ',' . $this->f2);
    }

    private function usuario(int $nivel, string $frentes): Usuario
    {
        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO' => 'PRUEBA NIVELES ALMACEN', 'CORREO_ELECTRONICO' => 'prueba.niveles.' . uniqid() . '@local.test',
            'PASSWORD_HASH' => bcrypt('irrelevante'), 'ID_ROL' => DB::table('roles')->value('ID_ROL'),
            'NIVEL_ACCESO_EQUIPOS' => 1, 'NIVEL_ACCESO_ALMACEN' => $nivel, 'ID_FRENTE_ASIGNADO' => $frentes,
            'ESTATUS' => 'ACTIVO', 'REQUIERE_CAMBIO_CLAVE' => 0, 'PERMISOS' => 'almacen.movimiento',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return Usuario::find($id);
    }

    /** Rechazado con un aviso (403/404/422), nunca con un error del servidor. */
    private function rechazado($r): void
    {
        $this->assertContains($r->status(), [403, 404, 422], 'Debe rechazarse con aviso, no ' . $r->status() . ': ' . substr((string) $r->getContent(), 0, 200));
    }

    private function saldo(int $alm): float
    {
        return (float) AlmacenStock::where('ID_ALMACEN', $alm)->where('ID_PRODUCTO', $this->prod)->sum('CANTIDAD');
    }

    private function lote(Usuario $u, string $tipo, int $alm, float $cant)
    {
        return $this->actingAs($u)->postJson(route('almacen.movimientos.lote'), [
            'tipo' => $tipo, 'id_almacen' => $alm,
            'lineas' => [['id_producto' => $this->prod, 'cantidad' => $cant]],
        ] + ($tipo === 'SALIDA' ? self::MOVILIZACION : []), [OperacionUnica::CABECERA => (string) Str::uuid()]);
    }

    /** Almacenes que la copia local le da al usuario (de su stock). */
    private function almacenesEnCopia(Usuario $u): array
    {
        $r = $this->actingAs($u)->getJson('/sync/almacen')->assertOk();
        $nuestros = [$this->a1, $this->a2, $this->g];
        $vistos = array_map('intval', array_unique(array_column($r->json('datos.stock'), 'alm')));
        $vistos = array_values(array_intersect($nuestros, $vistos));
        sort($vistos);
        return $vistos;
    }

    public function test_las_pantallas_del_inventario_abren_para_los_tres(): void
    {
        foreach ([$this->global, $this->local1, $this->local12] as $u) {
            foreach (['/admin/almacen', '/admin/almacen/movimientos', '/admin/almacen/notas',
                      '/admin/almacen/recepcion', '/admin/almacen/recepcion/nueva'] as $url) {
                // Recepción sin nada por recibir pasa a «Nueva entrada» (a propósito): se sigue.
                $this->actingAs($u)->followingRedirects()->get($url)->assertOk();
            }
        }
    }

    public function test_cada_uno_ve_en_su_copia_solo_sus_almacenes(): void
    {
        $todos = [$this->a1, $this->a2, $this->g];
        sort($todos);
        $this->assertSame($todos, $this->almacenesEnCopia($this->global));
        $this->assertSame([$this->a1], $this->almacenesEnCopia($this->local1));
        $dos = [$this->a1, $this->a2];
        sort($dos);
        $this->assertSame($dos, $this->almacenesEnCopia($this->local12));
    }

    public function test_entrada_solo_en_almacenes_propios(): void
    {
        $this->lote($this->local1, 'ENTRADA', $this->a1, 5)->assertSuccessful();
        $this->assertSame(25.0, $this->saldo($this->a1));

        $this->rechazado($this->lote($this->local1, 'ENTRADA', $this->a2, 5));
        $this->assertSame(20.0, $this->saldo($this->a2), 'Un local no mete material en un almacén ajeno.');

        $this->lote($this->local12, 'ENTRADA', $this->a2, 5)->assertSuccessful();
        $this->assertSame(25.0, $this->saldo($this->a2), 'Con dos frentes opera los dos almacenes.');

        $this->lote($this->global, 'ENTRADA', $this->a1, 1)->assertSuccessful();
        $this->assertSame(26.0, $this->saldo($this->a1));
    }

    public function test_salida_solo_de_almacenes_propios(): void
    {
        $this->lote($this->local1, 'SALIDA', $this->a1, 3)->assertSuccessful();
        $this->assertSame(17.0, $this->saldo($this->a1));

        $this->rechazado($this->lote($this->local1, 'SALIDA', $this->g, 3));
        $this->assertSame(20.0, $this->saldo($this->g), 'Un local no saca de un almacén ajeno.');

        $this->lote($this->local12, 'SALIDA', $this->a2, 4)->assertSuccessful();
        $this->assertSame(16.0, $this->saldo($this->a2));

        $this->lote($this->global, 'SALIDA', $this->g, 2)->assertSuccessful();
        $this->assertSame(18.0, $this->saldo($this->g));
    }

    public function test_despacho_de_recepcion_solo_desde_almacen_propio(): void
    {
        $despachar = fn (Usuario $u, int $alm) => $this->actingAs($u)->postJson(route('almacen.recepcion.despacho'), [
            'id_almacen' => $alm, 'id_frente_destino' => $this->f1,
            'lineas' => [['id_producto' => $this->prod, 'cantidad' => 2]],
        ] + self::MOVILIZACION, [OperacionUnica::CABECERA => (string) Str::uuid()]);

        $this->rechazado($despachar($this->local1, $this->g));
        $this->assertSame(20.0, $this->saldo($this->g), 'Un local no despacha desde un almacén ajeno.');

        $this->assertLessThan(400, $despachar($this->global, $this->g)->status(), 'El global despacha desde cualquiera.');
    }

    public function test_recibir_un_envio_lo_hace_quien_ve_el_destino(): void
    {
        $ts = app(TraspasoService::class);
        $t = $ts->crearBorrador(['id_almacen_origen' => $this->g, 'id_almacen_destino' => $this->a2,
            'id_usuario' => $this->global->ID_USUARIO], [['id_producto' => $this->prod, 'cantidad' => 4]]);
        $t = $ts->enviar($t, ['id_usuario_envio' => $this->global->ID_USUARIO, 'numero_nota' => 'NE-NIVELES-' . $t->ID_TRASPASO]);
        $linea = $t->lineas()->firstOrFail();
        $recibir = fn (Usuario $u) => $this->actingAs($u)->postJson("/admin/almacen/recepcion/{$t->ID_TRASPASO}/recibir",
            ['lineas' => [['id_linea' => $linea->ID_LINEA, 'cantidad_recibida' => 4]]]);

        // El local del frente 1 no ve el almacén 2: ni el detalle ni recibir.
        $this->rechazado($this->actingAs($this->local1)->get("/admin/almacen/recepcion/{$t->ID_TRASPASO}"));
        $this->rechazado($recibir($this->local1));
        $this->assertSame(Traspaso::ESTADO_ENVIADO, Traspaso::find($t->ID_TRASPASO)->ESTADO);
        $this->assertSame(20.0, $this->saldo($this->a2));

        // El de los dos frentes sí.
        $this->actingAs($this->local12)->get("/admin/almacen/recepcion/{$t->ID_TRASPASO}")->assertOk();
        $recibir($this->local12)->assertOk();
        $this->assertSame(24.0, $this->saldo($this->a2));
    }

    public function test_el_historial_de_un_local_no_trae_movimientos_ajenos(): void
    {
        $this->lote($this->global, 'SALIDA', $this->a2, 1)->assertSuccessful();
        $idAjeno = (int) MovimientoInventario::where('ID_ALMACEN', $this->a2)->latest('ID_MOVIMIENTO')->value('ID_MOVIMIENTO');

        $r = $this->actingAs($this->local1)->getJson('/sync/almacen')->assertOk();
        $this->assertNotContains($idAjeno, array_map('intval', array_column($r->json('datos.movimientos'), 'id')));

        $r = $this->actingAs($this->local12)->getJson('/sync/almacen')->assertOk();
        $this->assertContains($idAjeno, array_map('intval', array_column($r->json('datos.movimientos'), 'id')));

        // Pedir el historial del almacén ajeno por la URL no se lo enseña.
        $html = $this->actingAs($this->local1)->get('/admin/almacen/movimientos?id_almacen=' . $this->a2)->getContent();
        $nombreA2 = Almacen::find($this->a2)->NOMBRE;
        $this->assertStringNotContainsString($nombreA2, $html);
    }

    public function test_almacen_de_dos_proyectos_con_un_local_de_un_solo_frente(): void
    {
        // Almacén que reparte el inventario entre el frente 1 (del local) y el frente 4 (ajeno).
        $ab = (int) Almacen::forceCreate(['NOMBRE' => 'PRUEBA NIVELES AB ' . uniqid(), 'TIPO' => Almacen::TIPO_PROYECTO, 'ESTATUS' => 'ACTIVO'])->ID_ALMACEN;
        DB::table('almacen_frentes')->insert([['ID_ALMACEN' => $ab, 'ID_FRENTE' => $this->f1], ['ID_ALMACEN' => $ab, 'ID_FRENTE' => $this->f4]]);
        $this->assertTrue(Almacen::find($ab)->separaPorProyecto());
        $bolsa = fn (int $f) => (float) AlmacenStock::where('ID_ALMACEN', $ab)->where('ID_PRODUCTO', $this->prod)->where('ID_FRENTE', $f)->value('CANTIDAD');

        // Entrada a SU proyecto: entra en esa bolsa.
        $this->actingAs($this->local1)->postJson(route('almacen.movimientos.lote'), [
            'tipo' => 'ENTRADA', 'id_almacen' => $ab, 'id_frente' => $this->f1,
            'lineas' => [['id_producto' => $this->prod, 'cantidad' => 6]],
        ], [OperacionUnica::CABECERA => (string) Str::uuid()])->assertSuccessful();
        $this->assertSame(6.0, $bolsa($this->f1));

        // Lo ve en su copia aunque el almacén también sea de otro frente.
        $r = $this->actingAs($this->local1)->getJson('/sync/almacen')->assertOk();
        $this->assertContains($ab, array_map('intval', array_column($r->json('datos.stock'), 'alm')));

        // Salida eligiendo su proyecto: sale de esa bolsa.
        $this->actingAs($this->local1)->postJson(route('almacen.movimientos.lote'), [
            'tipo' => 'SALIDA', 'id_almacen' => $ab,
            'lineas' => [['id_producto' => $this->prod, 'cantidad' => 2, 'id_frente_saldo' => $this->f1]],
        ] + self::MOVILIZACION, [OperacionUnica::CABECERA => (string) Str::uuid()])->assertSuccessful();
        $this->assertSame(4.0, $bolsa($this->f1));
    }
}
