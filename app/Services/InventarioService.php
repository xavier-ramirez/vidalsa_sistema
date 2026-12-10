<?php

namespace App\Services;

use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use InvalidArgumentException;

/**
 * Lógica central del inventario de almacenes.
 *
 * Reglas duras:
 *  - `almacen_stock.CANTIDAD` SOLO se modifica desde aquí.
 *  - Cada cambio de stock genera una fila en `movimientos_inventario` (kardex).
 *  - Toda operación corre dentro de una transacción con `lockForUpdate()` sobre
 *    la fila de stock para evitar carreras (dos salidas simultáneas, etc.).
 *
 * `$opts` admitidas en los métodos públicos (todas opcionales):
 *   - fecha            : string|Carbon (default: hoy)
 *   - id_frente        : int|null   — frente destino/consumo de una salida
 *   - id_usuario       : int|null   — quién registra (default: auth()->id())
 *   - referencia       : string|null— nº guía/factura/orden
 *   - motivo           : string|null
 *   - notas            : string|null
 *   - permitir_negativo: bool       — solo para AJUSTE/SALIDA forzados (default false)
 */
class InventarioService
{
    use \Illuminate\Database\DetectsConcurrencyErrors;

    /** Veces que se prueba una operación que chocó con otra simultánea (ver transaccionAlDia). */
    public const INTENTOS = 3;

    /**
     * Magnitud mínima representable (3 decimales). Pública para que quien compare
     * cantidades del kardex fuera de aquí (DevolucionService, eliminarNota) use la misma.
     */
    public const EPS = 0.0005;

    /** 5 → "5", 2.5 → "2,5": como se escriben las cantidades en los mensajes y el kardex. */
    public static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, ',', '.'), '0'), ',') ?: '0';
    }

    // ─────────────────────────────────────────────────────────────
    //  API pública
    // ─────────────────────────────────────────────────────────────

    /** Registra un ingreso de mercancía. */
    public function registrarEntrada(int $idAlmacen, int $idProducto, float $cantidad, array $opts = []): MovimientoInventario
    {
        $this->assertCantidadPositiva($cantidad);

        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidad, $opts) {
            return $this->aplicarMovimiento($idAlmacen, $idProducto, MovimientoInventario::TIPO_ENTRADA, $cantidad, $opts);
        });
    }

    /**
     * Registra una salida de mercancía. Falla si no hay stock suficiente
     * (a menos que $opts['permitir_negativo'] === true).
     */
    public function registrarSalida(int $idAlmacen, int $idProducto, float $cantidad, array $opts = []): MovimientoInventario
    {
        $this->assertCantidadPositiva($cantidad);

        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidad, $opts) {
            return $this->aplicarSalidaConCascada($idAlmacen, $idProducto, MovimientoInventario::TIPO_SALIDA, $cantidad, $opts);
        });
    }

    /**
     * Ajuste de inventario: deja el saldo del producto en $cantidadObjetivo
     * (conteo físico, corrección, etc.). Registra el delta en el kardex.
     */
    public function registrarAjuste(int $idAlmacen, int $idProducto, float $cantidadObjetivo, array $opts = []): MovimientoInventario
    {
        if ($cantidadObjetivo < 0 && empty($opts['permitir_negativo'])) {
            throw new InvalidArgumentException('La cantidad objetivo del ajuste no puede ser negativa.');
        }

        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidadObjetivo, $opts) {
            return $this->aplicarMovimiento($idAlmacen, $idProducto, MovimientoInventario::TIPO_AJUSTE, $cantidadObjetivo, $opts);
        });
    }

    /**
     * Registra SOLO la salida de un traspaso (origen) — usado por TraspasoService
     * cuando un pedido pasa a ENVIADO. La entrada al destino llegará más tarde
     * con `registrarTraspasoEntrada()` cuando el receptor confirme.
     *
     * Difiere de un SALIDA normal en que el movimiento queda con TIPO=TRASPASO_SALIDA,
     * apunta al almacén contraparte y al pedido padre.
     */
    public function registrarTraspasoSalida(
        int $idAlmacen,
        int $idProducto,
        float $cantidad,
        int $idTraspaso,
        int $idAlmacenDestino,
        array $opts = [],
    ): MovimientoInventario {
        $this->assertCantidadPositiva($cantidad);
        if ($idAlmacen === $idAlmacenDestino) {
            throw new InvalidArgumentException('El almacén de origen y destino no pueden ser el mismo.');
        }
        $optsCompletas = $opts + [
            'id_almacen_contraparte' => $idAlmacenDestino,
            'id_traspaso'            => $idTraspaso,
        ];
        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidad, $optsCompletas) {
            return $this->aplicarSalidaConCascada($idAlmacen, $idProducto, MovimientoInventario::TIPO_TRASPASO_SALIDA, $cantidad, $optsCompletas);
        });
    }

    /**
     * Registra SOLO la entrada de un traspaso (destino) — usado por TraspasoService
     * cuando el receptor confirma la recepción. Si se pasa $idMovimientoSalida,
     * el movimiento queda enlazado bidireccionalmente con la salida original.
     */
    public function registrarTraspasoEntrada(
        int $idAlmacen,
        int $idProducto,
        float $cantidad,
        int $idTraspaso,
        int $idAlmacenOrigen,
        ?int $idMovimientoSalida = null,
        array $opts = [],
    ): MovimientoInventario {
        $this->assertCantidadPositiva($cantidad);
        $optsCompletas = $opts + [
            'id_almacen_contraparte'    => $idAlmacenOrigen,
            'id_traspaso'               => $idTraspaso,
            'id_movimiento_relacionado' => $idMovimientoSalida,
            // Recibir lo que ya salió: vale aunque el producto pasara después a la papelera.
            self::SIGUE_LO_MOVIDO       => true,
        ];
        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidad, $optsCompletas) {
            return $this->aplicarMovimiento($idAlmacen, $idProducto, MovimientoInventario::TIPO_TRASPASO_ENTRADA, $cantidad, $optsCompletas);
        });
    }

    /**
     * Devolución de material: vuelve al almacén parte (o todo) lo que salió con $salida.
     *
     * Deja una fila DEVOLUCION que suma al stock en el MISMO almacén, producto y bolsa de
     * la salida —si la salida tomó material prestado de otro proyecto, vuelve a ese
     * proyecto— y que apunta a la salida por ID_MOVIMIENTO_RELACIONADO. Con ese enlace el
     * consumo resta lo devuelto (MovimientoInventario::scopeConDevuelto) y deshacer la
     * salida se lleva también sus devoluciones (idsMovimientoYContraparte).
     *
     * Que no se devuelva más de lo que salió lo controla quien llama
     * (DevolucionService), que es quien tiene la nota entera bloqueada.
     */
    public function registrarDevolucion(MovimientoInventario $salida, float $cantidad, array $opts = []): MovimientoInventario
    {
        $this->assertCantidadPositiva($cantidad);
        if (!in_array($salida->TIPO, MovimientoInventario::TIPOS_SALIDA, true)) {
            throw new InvalidArgumentException('Solo se puede devolver material de una salida.');
        }

        // La bolsa de la que se descontó; las filas anteriores a ID_FRENTE_SALDO que no la
        // tuvieran caen a la del proyecto, que es de donde salían entonces.
        $bolsa = $salida->ID_FRENTE_SALDO ?? $salida->ID_FRENTE ?? self::FRENTE_BOLSA_COMUN;

        $optsDevolucion = [
            'id_frente'                 => $salida->ID_FRENTE,
            '_frente_saldo'             => (int) $bolsa,
            'id_movimiento_relacionado' => (int) $salida->ID_MOVIMIENTO,
            'referencia'                => $salida->NUMERO_NOTA,
            self::SIGUE_LO_MOVIDO       => true,
        ] + $opts;

        return DB::transaction(function () use ($salida, $cantidad, $optsDevolucion) {
            return $this->aplicarMovimiento(
                (int) $salida->ID_ALMACEN,
                (int) $salida->ID_PRODUCTO,
                MovimientoInventario::TIPO_DEVOLUCION,
                $cantidad,
                $optsDevolucion
            );
        });
    }

    /**
     * Lado del DESTINO de la devolución de un envío: el material sale del almacén que lo
     * recibió (TRASPASO_SALIDA hacia el origen), de la MISMA bolsa a la que entró, por lo que
     * vuelve al origen con $devolucion. Queda enlazada a esa DEVOLUCION, así que deshacer
     * cualquiera de las dos se lleva la otra (idsMovimientoYContraparte). Sin cascada: si el
     * destino ya no lo tiene, es "Stock insuficiente".
     *
     * SIN ID_TRASPASO a propósito: TraspasoService::movimientosDelItem junta por envío +
     * producto, y deshacer esta fila se llevaría el envío entero.
     */
    public function registrarRetornoEnvio(MovimientoInventario $entrada, MovimientoInventario $devolucion, array $opts = []): MovimientoInventario
    {
        if ($entrada->TIPO !== MovimientoInventario::TIPO_TRASPASO_ENTRADA) {
            throw new InvalidArgumentException('El retorno de un envío sale de lo que entró al destino.');
        }
        $bolsa = $entrada->ID_FRENTE_SALDO ?? $entrada->ID_FRENTE ?? self::FRENTE_BOLSA_COMUN;

        return DB::transaction(fn () => $this->aplicarMovimiento(
            (int) $entrada->ID_ALMACEN,
            (int) $entrada->ID_PRODUCTO,
            MovimientoInventario::TIPO_TRASPASO_SALIDA,
            (float) $devolucion->CANTIDAD,
            [
                'id_frente'                 => $entrada->ID_FRENTE,
                '_frente_saldo'             => (int) $bolsa,
                'id_almacen_contraparte'    => (int) $devolucion->ID_ALMACEN,
                'id_movimiento_relacionado' => (int) $devolucion->ID_MOVIMIENTO,
                self::SIGUE_LO_MOVIDO       => true,
                'referencia'                => $devolucion->REFERENCIA,
                // Sin motivo escrito, el de siempre: $opts trae la clave 'motivo' aunque sea null,
                // y en la unión de arrays gana la izquierda.
                'motivo'                    => ($opts['motivo'] ?? null) ?: 'Devolución de la Nota ' . $devolucion->REFERENCIA,
            ] + $opts,
        ));
    }

    /**
     * Asegura que exista la fila de stock para (almacén, producto). Útil para
     * que un almacén pueda "dar de alta" un producto con saldo 0.
     *
     * Por defecto $cantidadMinima=null no toca el campo (compat con llamadas que
     * solo quieren la fila creada). Si pasas $forzarMinimo=true, se aplica el
     * valor tal cual — incluyendo `null` para BORRAR el mínimo. Lo usa
     * AlmacenController::actualizarMinimo para evitar el patrón viejo
     * "asegurarStock + save() manual".
     */
    public function asegurarStock(int $idAlmacen, int $idProducto, ?float $cantidadMinima = null, bool $forzarMinimo = false): AlmacenStock
    {
        return DB::transaction(function () use ($idAlmacen, $idProducto, $cantidadMinima, $forzarMinimo) {
            $this->cargarAlmacen($idAlmacen);
            $this->cargarProducto($idProducto);

            // El MÍNIMO de reposición es del producto EN EL ALMACÉN, no de cada proyecto:
            // se guarda siempre en la fila de la bolsa común (frente 0), que hace de fila
            // base del producto. Si se buscara sin filtrar por frente, en un almacén que
            // separa por proyecto `firstOrFail()` devolvería una fila cualquiera de las
            // que haya y el mínimo acabaría en el proyecto que tocara primero.
            $this->crearFilaSaldoSiFalta($idAlmacen, $idProducto, self::FRENTE_BOLSA_COMUN);

            $stock = AlmacenStock::where('ID_ALMACEN', $idAlmacen)
                ->where('ID_PRODUCTO', $idProducto)
                ->where('ID_FRENTE', self::FRENTE_BOLSA_COMUN)
                ->firstOrFail();

            if ($forzarMinimo) {
                $stock->CANTIDAD_MINIMA = $cantidadMinima;
                $stock->save();
            } elseif ($cantidadMinima !== null) {
                $stock->CANTIDAD_MINIMA = $cantidadMinima;
                $stock->save();
            }
            return $stock;
        });
    }

    /**
     * Deshace un movimiento del kardex con BORRADO DURO (sin rastro) y deja el stock
     * coherente — operación EXCLUSIVA de super.admin (el gate vive en la ruta).
     *
     * A diferencia de una reversión por contrapartida (que añade una fila inversa y
     * CONSERVA el rastro, como eliminarNota), aquí la fila se ELIMINA físicamente: el
     * movimiento desaparece "como si nunca hubiera ocurrido". Para que el saldo no quede
     * con un salto, se RECALCULA CANTIDAD_ANTERIOR/RESULTANTE de todos los movimientos
     * posteriores del mismo (almacén, producto) y se reescribe almacen_stock.CANTIDAD.
     *
     * Traspasos: un traspaso son DOS filas (salida en origen + entrada en destino)
     * enlazadas por ID_MOVIMIENTO_RELACIONADO. Deshacer una sola dejaría medio traspaso
     * colgando, así que se borran AMBAS patas y se recalcula cada almacén afectado. El
     * pedido de Traspaso (tabla `traspasos`) NO se toca aquí: lo ajusta quien llama, en la
     * misma transacción (TraspasoService::prepararDeshacer / quitarLineasDeshechas).
     *
     * $idsArrastrados: filas que forman unidad con $mov sin estar enlazadas a él en el kardex
     * (los demás tramos, la entrada y el retorno del mismo ítem de envío, ver
     * TraspasoService::prepararDeshacer).
     *
     * Irreversible: no deja registro en ninguna parte.
     *
     * @param  int[]  $idsArrastrados
     * @return array{eliminados:int, afectados:array<int,array{id_almacen:int,id_producto:int,saldo:float}>}
     */
    public function eliminarMovimientoConReverso(int $idMovimiento, array $idsArrastrados = []): array
    {
        return DB::transaction(function () use ($idMovimiento, $idsArrastrados) {
            $mov = MovimientoInventario::lockForUpdate()->find($idMovimiento);
            if (! $mov) {
                throw new InvalidArgumentException("El movimiento #{$idMovimiento} no existe o ya fue eliminado.");
            }
            if ($motivo = $this->motivoNoDeshacer($mov)) {
                throw new InvalidArgumentException($motivo);
            }

            // Reunir las filas a borrar: la propia + su contraparte de traspaso (helper
            // compartido con el borrado SIN reverso, para no duplicar la lógica del enlace)
            // + las que se arrastran sin enlace.
            $ids = $this->idsMovimientoYContraparte($mov, $idsArrastrados);

            // Los saldos de cada almacén tocado, en el orden de cualquier salida, ANTES de leer
            // el kardex: una salida del mismo producto confirmada mientras tanto entra en el
            // recálculo en vez de perderse (quien llama abre con transaccionAlDia).
            $porAlmacen = MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->get(['ID_ALMACEN', 'ID_PRODUCTO'])
                ->groupBy('ID_ALMACEN')->sortKeys();
            foreach ($porAlmacen as $idAlmacen => $filas) {
                $this->bloquearSaldos((int) $idAlmacen, $filas->pluck('ID_PRODUCTO')->all());
            }

            $movs = MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->get();

            // Las aperturas se capturan ANTES de borrar (ver aperturasDeBolsas).
            [$pares, $bolsasPorPar, $aperturas] = $this->aperturasDeBolsas($movs);

            // Borrado duro de las filas del kardex.
            MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->delete();

            $afectados = $this->recalcularBolsas($pares, $bolsasPorPar, $aperturas);

            return ['eliminados' => $movs->count(), 'afectados' => $afectados];
        });
    }

    /**
     * Por qué NO se puede deshacer $mov, o null. Una DEVOLUCION de una nota ya ELIMINADA (su
     * salida perdió el NUMERO_NOTA): eliminarNota devolvió solo lo que faltaba, así que quitar
     * una de sus devoluciones —o la propia reversión— dejaba esa nota anulada contando como
     * consumo, sin botón para arreglarlo. La que se deshace es la salida, que se las lleva.
     * La usan el deshacer y su aviso previo.
     */
    public function motivoNoDeshacer(MovimientoInventario $mov): ?string
    {
        if ($mov->TIPO !== MovimientoInventario::TIPO_DEVOLUCION || !$mov->ID_MOVIMIENTO_RELACIONADO) {
            return null;
        }
        $salida = MovimientoInventario::find($mov->ID_MOVIMIENTO_RELACIONADO);
        if (!$salida || $salida->NUMERO_NOTA) {
            return null;
        }
        $nota = $mov->REFERENCIA ? " {$mov->REFERENCIA}" : '';
        return "La Nota{$nota} fue eliminada: esta devolución no se deshace sola. Deshaz la salida #{$salida->ID_MOVIMIENTO}, que se la lleva junto con la nota.";
    }

    /**
     * Corre $fn en una transacción que, en cada lectura, ve lo último CONFIRMADO (READ
     * COMMITTED). Para las operaciones que REESCRIBEN el kardex a partir de lo que leen (la
     * corrección de una nota): con el aislamiento por defecto de MySQL (REPEATABLE READ) las
     * lecturas normales ven la "foto" de la primera lectura de la transacción, y una salida
     * del mismo producto confirmada entre esa foto y el bloqueo de su saldo quedaría fuera
     * del recálculo — el saldo se reescribiría sin ella. Con esto, una vez tomados los saldos
     * (bloquearSaldos), lo leído es lo real, sin tener que bloquear el historial entero.
     *
     * Solo se puede fijar al ABRIR la transacción: dentro de otra ya abierta (p. ej. las
     * pruebas, que envuelven cada una en la suya) se usa la de afuera tal cual.
     */
    public function transaccionAlDia(\Closure $fn)
    {
        // Si choca con otra operación del mismo producto (InnoDB 1213/1205) se repite entera,
        // hasta INTENTOS veces: no se escribió nada. El nivel se fija en cada intento porque
        // SET TRANSACTION vale solo para la transacción siguiente.
        for ($intento = 1; ; $intento++) {
            $abre = DB::transactionLevel() === 0;
            if ($abre && DB::getDriverName() === 'mysql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            try {
                return DB::transaction($fn);
            } catch (\Throwable $e) {
                // Dentro de una transacción anidada Laravel lo relanza como DeadlockException
                // (no QueryException): se reconoce por el error, no por la clase.
                if (!$abre || $intento >= self::INTENTOS || !$this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Bloquea, para la transacción en curso, TODAS las filas de saldo de $idsProducto en el
     * almacén, en el orden en que las toma cualquier salida: ID_PRODUCTO y luego ID_FRENTE (la
     * cascada de aplicarSalidaConCascada). Con $bolsa, esa fila se crea antes si no existía,
     * como en aplicarMovimiento. Lo usan también la corrección de una nota (antes de leer y
     * recalcular el kardex).
     *
     * Para quien encadena una ENTRADA y una SALIDA del mismo producto en una transacción (el
     * "Registrar y despachar" de la recepción): la entrada bloquearía primero (p, proyecto) y la
     * cascada después (p, 0), al revés que una salida normal simultánea del mismo producto, que
     * toma (p, 0) primero — y las dos se trabarían (InnoDB 1213). Tomándolas aquí en el orden
     * de todos, lo que viene después ya las tiene. Debe llamarse dentro de una transacción.
     *
     * @param  int[]  $idsProducto
     */
    public function bloquearSaldos(int $idAlmacen, array $idsProducto, ?int $bolsa = null): void
    {
        $idsProducto = array_values(array_unique(array_map('intval', $idsProducto)));
        sort($idsProducto);
        foreach ($idsProducto as $idProducto) {
            // La fila de la bolsa se crea ANTES del bloqueo, si falta: así el bloqueo de abajo
            // la incluye en su orden.
            if ($bolsa !== null) {
                $this->crearFilaSaldoSiFalta($idAlmacen, $idProducto, $bolsa);
            }
            AlmacenStock::where('ID_ALMACEN', $idAlmacen)
                ->where('ID_PRODUCTO', $idProducto)
                ->orderBy('ID_FRENTE')
                ->lockForUpdate()
                ->get(['ID_STOCK']);
        }
    }

    /**
     * Crea la fila de saldo (almacén, producto, bolsa) en 0 si no existe, SIN romper en
     * carreras: insertOrIgnore no lanza excepción si otra transacción ya la creó (choca con el
     * índice único). Un solo sitio para todos los que la necesitan.
     *
     * Primero se MIRA sin bloquear y solo se inserta si falta. Un INSERT IGNORE sobre una fila
     * que ya existe le pone un candado compartido; dos operaciones simultáneas del mismo saldo
     * (dos entradas, o una entrada y una devolución) lo tomaban las dos y se trababan al
     * pedir el exclusivo (InnoDB 1213, reproducido con procesos en paralelo).
     */
    private function crearFilaSaldoSiFalta(int $idAlmacen, int $idProducto, int $idFrente): void
    {
        if (AlmacenStock::where('ID_ALMACEN', $idAlmacen)->where('ID_PRODUCTO', $idProducto)
                ->where('ID_FRENTE', $idFrente)->exists()) {
            return;
        }
        DB::table((new AlmacenStock())->getTable())->insertOrIgnore([
            'ID_ALMACEN'  => $idAlmacen,
            'ID_PRODUCTO' => $idProducto,
            'ID_FRENTE'   => $idFrente,
            'CANTIDAD'    => 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    /**
     * Cambia la cantidad de filas SALIDA ya registradas y deja el kardex y el stock como si
     * hubieran salido así desde el principio: la corrección de una Nota de Entrega mal
     * cargada (salieron 100 y se tecleó 180). Lo usa CorreccionNotaService, que es quien
     * decide cuánto le toca a cada fila y deja el rastro de la corrección.
     *
     * $nuevas = [ID_MOVIMIENTO => cantidad nueva]. Una fila que queda en 0 se BORRA: una
     * salida de cero no es una salida (quien llama ya comprobó que no tenía devoluciones).
     *
     * También acepta la TRASPASO_ENTRADA de un envío ya recibido, que solo BAJA (la corrección
     * de la nota baja lo que el destino dio por recibido, ver CorreccionNotaService) y nunca a
     * 0. Para ella lo peligroso es bajar: el destino pudo haber gastado ese material.
     *
     * Si una fila SUBE y su bolsa queda en negativo —al final o en CUALQUIER punto del kardex
     * desde esa salida, porque la corrección es retroactiva: subir la salida del día 1 exige
     * que el día 1 hubiera ese material—, se aborta: es material que no había, y una salida
     * corregida no puede permitir lo que una salida nueva no permite. Un negativo que el
     * kardex YA traía (saldos viejos importados) no bloquea, mientras no empeore.
     *
     * Debe llamarse dentro de una transacción (la de quien llama, que bloquea la nota).
     *
     * @param  array<int,float>  $nuevas
     */
    public function corregirCantidadesSalida(array $nuevas): void
    {
        $movs = MovimientoInventario::whereIn('ID_MOVIMIENTO', array_keys($nuevas))->lockForUpdate()->get();
        if ($movs->count() !== count($nuevas)) {
            throw new RuntimeException('Una de las líneas de la nota ya no existe: vuelve a abrir la corrección.');
        }
        $esEntrada = fn ($m) => $m->TIPO === MovimientoInventario::TIPO_TRASPASO_ENTRADA;
        if ($movs->contains(fn ($m) => !$esEntrada($m) && !in_array($m->TIPO, MovimientoInventario::TIPOS_SALIDA, true))) {
            throw new InvalidArgumentException('Solo se puede corregir la cantidad de una salida.');
        }
        if ($movs->contains(fn ($m) => $esEntrada($m)
                && round((float) $nuevas[$m->ID_MOVIMIENTO], 3) <= self::EPS)) {
            throw new InvalidArgumentException('Lo recibido en el destino no puede quedar en 0: usa «Deshacer».');
        }
        // La fila deja la bolsa MÁS BAJA que antes: una salida que sube o una entrada que baja.
        $empeora = fn ($m) => $esEntrada($m)
            ? round((float) $nuevas[$m->ID_MOVIMIENTO], 3) < (float) $m->CANTIDAD - self::EPS
            : round((float) $nuevas[$m->ID_MOVIMIENTO], 3) > (float) $m->CANTIDAD + self::EPS;

        // Todas las filas de saldo de los productos, YA y en el orden de siempre (ver
        // bloquearSaldos): desde aquí ningún movimiento de estos productos entra a medias, y
        // los recálculos de abajo no las toman en otro orden.
        foreach ($movs->groupBy('ID_ALMACEN')->sortKeys() as $idAlmacen => $delAlmacen) {
            $this->bloquearSaldos((int) $idAlmacen, $delAlmacen->pluck('ID_PRODUCTO')->all());
        }

        [$pares, $bolsasPorPar, $aperturas] = $this->aperturasDeBolsas($movs);

        // El kardex de las bolsas de las filas que SUBEN, ANTES de tocarlo, recalculado (y no
        // leído de las columnas guardadas, que pueden traer saltos de borrados "solo del
        // historial" hechos antes de que esos pasaran al saldo de partida): con él se distingue
        // un negativo que ya estaba de uno que crea la corrección.
        $antes = [];
        foreach ($movs as $m) {
            if ($empeora($m)) {
                [$clave, $bolsa] = $this->bolsaDeFila($m);
                if (!isset($antes[$clave . '|' . $bolsa])) {
                    $foto = [];
                    $this->recalcularSaldoProducto((int) $m->ID_ALMACEN, (int) $m->ID_PRODUCTO,
                        $aperturas[$clave][$bolsa] ?? 0.0, $bolsa, true, $foto);
                    $antes[$clave . '|' . $bolsa] = $foto;
                }
            }
        }

        $suben  = [];
        $borrar = [];
        foreach ($movs as $m) {
            $nueva = round((float) $nuevas[$m->ID_MOVIMIENTO], 3);
            if ($nueva < 0) {
                throw new InvalidArgumentException('La cantidad corregida no puede ser negativa.');
            }
            if ($empeora($m)) {
                $suben[] = $m;
            }
            if ($nueva <= self::EPS) {
                $borrar[] = (int) $m->ID_MOVIMIENTO;
                continue;
            }
            // El recálculo de abajo reescribe ANTERIOR/RESULTANTE de esta fila y de las
            // siguientes con la cantidad nueva.
            $m->CANTIDAD = $nueva;
            $m->save();
        }
        if ($borrar) {
            MovimientoInventario::whereIn('ID_MOVIMIENTO', $borrar)->delete();
        }

        $despues = [];
        $this->recalcularBolsas($pares, $bolsasPorPar, $aperturas, $despues);

        // Fila por fila, desde cada salida que subió: ningún saldo puede quedar por debajo de
        // lo que ya tenía (y nunca por debajo de 0 si no lo estaba).
        foreach ($suben as $m) {
            [$clave, $bolsa] = $this->bolsaDeFila($m);
            $foto   = $antes[$clave . '|' . $bolsa] ?? [];
            $faltan = 0.0;
            foreach ($despues[$clave . '|' . $bolsa] ?? [] as $id => $resultante) {
                if ($id < (int) $m->ID_MOVIMIENTO) {
                    continue;
                }
                $piso   = min(0.0, (float) ($foto[$id] ?? 0.0));
                $faltan = max($faltan, round($piso - $resultante, 3));
            }
            if ($faltan > self::EPS) {
                throw new RuntimeException(sprintf(
                    $esEntrada($m)
                        ? 'El almacén que lo recibió ya usó parte de ese material: faltan %s %s para bajar lo recibido.'
                        : 'En el inventario no alcanza para subir la cantidad: faltan %s %s. Si de verdad salieron, registra primero su entrada.',
                    self::num($faltan),
                    $m->producto?->UM ?? ''
                ));
            }
        }
    }

    /**
     * Las filas del kardex que pertenecen a una BOLSA (saldo de un proyecto o común): si el
     * almacén separa por proyecto, las de ese ID_FRENTE_SALDO; si no, TODO el kardex del
     * producto es de su única bolsa, aunque las filas lleven el frente del destino (ahí es
     * solo el dato de a quién se le entregó). Un solo sitio para esa regla: la usan las
     * aperturas, el recálculo y la corrección.
     *
     * Sin COALESCE sobre la columna: las filas viejas ya la tienen rellenada (migración
     * backfill_id_frente_saldo_movimientos), y envolverla en una función anulaba el índice
     * mov_inv_alm_prod_frsaldo_idx y MySQL se iba a un index_merge.
     */
    private function kardexDeBolsa(int $idAlmacen, int $idProducto, int $bolsa): \Illuminate\Database\Eloquent\Builder
    {
        return MovimientoInventario::where('ID_ALMACEN', $idAlmacen)
            ->where('ID_PRODUCTO', $idProducto)
            ->when($this->almacenSepara($idAlmacen), fn ($q) => $q->where('ID_FRENTE_SALDO', $bolsa));
    }

    /** [clave "almacén-producto", bolsa] de una fila del kardex, como las agrupa aperturasDeBolsas. */
    public function bolsaDeFila(MovimientoInventario $m): array
    {
        $bolsa = $this->almacenSepara((int) $m->ID_ALMACEN)
            ? (int) ($m->ID_FRENTE_SALDO ?? self::FRENTE_BOLSA_COMUN)
            : self::FRENTE_BOLSA_COMUN;
        return [$m->ID_ALMACEN . '-' . $m->ID_PRODUCTO, $bolsa];
    }

    /**
     * Saldo de APERTURA de cada bolsa de los (almacén, producto) de $movs. Se captura ANTES
     * de tocar el kardex: es el CANTIDAD_ANTERIOR de su movimiento más antiguo (menor ID).
     * El kardex NO siempre arranca en 0 — puede haber un saldo inicial de migración o
     * movimientos previos ya archivados — así que recalcular desde 0 destrozaría el stock.
     * Sirve igual si el movimiento borrado ERA el más antiguo: la apertura describe el saldo
     * de ANTES de él, así que el replay lo deja fuera y da el número justo.
     *
     * Y si una bolsa no tiene NI UN movimiento (saldo cargado por importación, típico en los
     * almacenes que ya venían con inventario), su apertura es su saldo ACTUAL: el kardex no
     * lo explica, pero existe, y recalcularlo desde 0 lo borraría.
     *
     * Las bolsas se listan aquí una sola vez y las reutiliza recalcularBolsas: dos listados
     * separados podían recalcular una bolsa con la apertura de otra.
     *
     * @return array{0:\Illuminate\Support\Collection,1:array,2:array} [pares, bolsasPorPar, aperturas]
     */
    private function aperturasDeBolsas(\Illuminate\Support\Collection $movs): array
    {
        // (almacén, producto) únicos afectados — hay que recalcular el saldo de cada uno.
        $pares = $movs->map(fn ($m) => ['a' => (int) $m->ID_ALMACEN, 'p' => (int) $m->ID_PRODUCTO])
            ->unique(fn ($x) => $x['a'] . '-' . $x['p'])
            ->values();

        $bolsasPorPar = [];
        $aperturas    = [];
        foreach ($pares as $par) {
            $clave  = $par['a'] . '-' . $par['p'];

            $bolsas = AlmacenStock::where('ID_ALMACEN', $par['a'])
                ->where('ID_PRODUCTO', $par['p'])
                ->pluck('ID_FRENTE')
                ->map(fn ($v) => (int) $v)
                ->all();
            if ($bolsas === []) {
                $bolsas = [self::FRENTE_BOLSA_COMUN];
            }
            $bolsasPorPar[$clave] = $bolsas;

            foreach ($bolsas as $bolsa) {
                // MISMO criterio de pertenencia que usa el recálculo (kardexDeBolsa).
                $anterior = $this->kardexDeBolsa($par['a'], $par['p'], $bolsa)
                    ->orderBy('ID_MOVIMIENTO')
                    ->value('CANTIDAD_ANTERIOR');

                $aperturas[$clave][$bolsa] = $anterior !== null
                    ? (float) $anterior
                    : (float) (AlmacenStock::where('ID_ALMACEN', $par['a'])
                        ->where('ID_PRODUCTO', $par['p'])
                        ->where('ID_FRENTE', $bolsa)
                        ->value('CANTIDAD') ?? 0);
            }
        }

        return [$pares, $bolsasPorPar, $aperturas];
    }

    /**
     * Recalcula el saldo de cada (almacén, producto) desde el kardex que queda, partiendo
     * de las aperturas de aperturasDeBolsas. Un producto puede tener VARIOS saldos en el
     * mismo almacén (uno por proyecto), y cada uno se reconstruye con los movimientos de su
     * propio frente: recalcular solo uno dejaría los demás con el valor viejo.
     *
     * @return array<int,array{id_almacen:int,id_producto:int,saldo:float}>
     */
    private function recalcularBolsas(\Illuminate\Support\Collection $pares, array $bolsasPorPar, array $aperturas, ?array &$resultantes = null): array
    {
        // $resultantes, si se pasa, recibe el saldo resultante de cada fila recalculada,
        // por bolsa: ["almacén-producto|bolsa" => [ID_MOVIMIENTO => resultante]].
        $afectados = [];
        foreach ($pares as $par) {
            $clave = $par['a'] . '-' . $par['p'];
            $total = 0.0;
            foreach ($bolsasPorPar[$clave] as $idFrente) {
                $filas = $resultantes !== null ? [] : null;
                $total += $this->recalcularSaldoProducto(
                    $par['a'],
                    $par['p'],
                    $aperturas[$clave][$idFrente] ?? 0.0,
                    $idFrente,
                    false,
                    $filas
                );
                if ($resultantes !== null) {
                    $resultantes[$clave . '|' . $idFrente] = $filas;
                }
            }
            $afectados[] = ['id_almacen' => $par['a'], 'id_producto' => $par['p'], 'saldo' => $total];
        }
        return $afectados;
    }

    /**
     * Borra un movimiento SOLO del historial (kardex) SIN tocar el stock — el reverso de
     * eliminarMovimientoConReverso() para el caso "depurar el registro pero NO mover el
     * saldo". El stock de almacen_stock queda EXACTAMENTE como está; solo desaparece la
     * fila (o el par de traspaso) del kardex. Se usa cuando el saldo físico ya es correcto
     * y la entrada/salida NO debe revertirse, solo borrarse del historial.
     *
     * Lo que hizo la fila pasa al saldo de PARTIDA de su bolsa: las filas anteriores a ella
     * suben (o bajan) en lo que movió y las posteriores quedan igual. Así el kardex sigue
     * encadenado y el stock se mantiene también cuando algo recalcula después (una
     * corrección, otro deshacer), que parte del «anterior» de la fila más vieja
     * (aperturasDeBolsas). Antes la fila solo se borraba y dejaba un salto en los saldos, y
     * el primer recálculo lo cerraba moviendo el stock en esa cantidad sin avisar.
     *
     * Irreversible: no deja registro en ninguna parte.
     *
     * @return array{eliminados:int}
     */
    public function eliminarMovimientoSinReverso(int $idMovimiento, ?callable $antesDeBorrar = null): array
    {
        return DB::transaction(function () use ($idMovimiento, $antesDeBorrar) {
            $mov = MovimientoInventario::lockForUpdate()->find($idMovimiento);
            if (! $mov) {
                throw new InvalidArgumentException("El movimiento #{$idMovimiento} no existe o ya fue eliminado.");
            }

            // Mismo conjunto de filas que el reverso (la propia + su contraparte de
            // traspaso) para no dejar media pata colgando — pero aquí NO se toca el stock.
            $ids = $this->idsMovimientoYContraparte($mov);
            // Se bloquean TODAS (la contraparte, sus devoluciones y retornos), no solo $mov: así
            // quien llama revisa las mismas filas que después se borran.
            MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->orderBy('ID_MOVIMIENTO')->lockForUpdate()->pluck('ID_MOVIMIENTO');
            // Quien llama revisa esas filas ya bloqueadas (p. ej. que el usuario vea todos sus
            // almacenes); si lanza, la transacción se deshace y no se borra nada.
            if ($antesDeBorrar) $antesDeBorrar($ids->all());

            foreach (MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->orderBy('ID_MOVIMIENTO')->get() as $fila) {
                $efecto = round((float) $fila->CANTIDAD_RESULTANTE - (float) $fila->CANTIDAD_ANTERIOR, 3);
                if (abs($efecto) > self::EPS) {
                    $suma = sprintf('%.3F', $efecto);
                    $this->kardexDeBolsa((int) $fila->ID_ALMACEN, (int) $fila->ID_PRODUCTO, $this->bolsaDeFila($fila)[1])
                        ->where('ID_MOVIMIENTO', '<', $fila->ID_MOVIMIENTO)
                        ->update([
                            'CANTIDAD_ANTERIOR'   => DB::raw("CANTIDAD_ANTERIOR + ({$suma})"),
                            'CANTIDAD_RESULTANTE' => DB::raw("CANTIDAD_RESULTANTE + ({$suma})"),
                        ]);
                }
            }

            return ['eliminados' => MovimientoInventario::whereIn('ID_MOVIMIENTO', $ids)->delete()];
        });
    }

    /**
     * IDs de las filas del kardex que forman una unidad atómica con $mov: la propia más su
     * contraparte de traspaso (enlace ID_MOVIMIENTO_RELACIONADO en AMBOS sentidos). La
     * comparten el borrado CON reverso y el borrado SIN reverso, y es pública porque
     * TraspasoService::prepararDeshacer la necesita para saber qué líneas de envío se van:
     * una sola regla de qué borra el deshacer.
     *
     * Devoluciones: el enlace va en UN solo sentido. Borrar una SALIDA se lleva sus
     * devoluciones (sin la salida, devolver material que nunca salió inflaría el stock),
     * pero borrar una DEVOLUCION no toca la salida: esa entrega sí ocurrió.
     *
     * $arrastrados: las demás filas del ítem de envío (TraspasoService::movimientosDelItem).
     * Entran ANTES de buscar lo que cuelga, para que las devoluciones de CUALQUIER tramo del
     * envío —y sus retornos— se vayan con él, no solo las del tramo pulsado.
     */
    public function idsMovimientoYContraparte(MovimientoInventario $mov, array $arrastrados = []): \Illuminate\Support\Collection
    {
        $ids = collect([(int) $mov->ID_MOVIMIENTO]);
        if ($mov->ID_MOVIMIENTO_RELACIONADO && $mov->TIPO !== MovimientoInventario::TIPO_DEVOLUCION) {
            $ids->push((int) $mov->ID_MOVIMIENTO_RELACIONADO);
        }
        $ids = $ids->merge($arrastrados)->map(fn ($v) => (int) $v)->unique()->values();
        // Las filas que cuelgan de esas: la entrada de un envío y las devoluciones. Se miran
        // las de la contraparte también, para que deshacer la ENTRADA de un envío se lleve las
        // devoluciones de su salida (la salida se va con ella).
        $hijos = MovimientoInventario::whereIn('ID_MOVIMIENTO_RELACIONADO', $ids)->get(['ID_MOVIMIENTO', 'TIPO']);
        $ids = $ids->merge($hijos->pluck('ID_MOVIMIENTO'));
        // Y el retorno del destino de cada devolución de un envío (registrarRetornoEnvio).
        $devoluciones = $hijos->where('TIPO', MovimientoInventario::TIPO_DEVOLUCION)->pluck('ID_MOVIMIENTO');
        if ($mov->TIPO === MovimientoInventario::TIPO_DEVOLUCION) {
            $devoluciones->push($mov->ID_MOVIMIENTO);
        }
        if ($devoluciones->isNotEmpty()) {
            $ids = $ids->merge(MovimientoInventario::whereIn('ID_MOVIMIENTO_RELACIONADO', $devoluciones)
                ->where('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)->pluck('ID_MOVIMIENTO'));
        }
        return $ids->map(fn ($v) => (int) $v)->unique()->values();
    }

    /**
     * Reconstruye el saldo de un (almacén, producto) recorriendo su kardex en orden de
     * inserción (ID_MOVIMIENTO ASC) y reescribiendo CANTIDAD_ANTERIOR / CANTIDAD_RESULTANTE
     * (y la magnitud, para AJUSTE) de cada fila. Persiste el saldo final en
     * almacen_stock.CANTIDAD y lo devuelve. DEBE llamarse dentro de una transacción.
     *
     * $apertura = saldo previo al primer movimiento (el kardex puede no arrancar en 0). Si
     * ya no quedan movimientos, el stock vuelve a esa apertura.
     *
     * Reglas por tipo (las mismas que aplicarMovimiento, recorridas a posteriori):
     *  - TIPOS_ENTRADA (ENTRADA / TRASPASO_ENTRADA / DEVOLUCION) : resultante = anterior + CANTIDAD
     *  - SALIDA  / TRASPASO_SALIDA  : resultante = anterior − CANTIDAD
     *  - AJUSTE  : CANTIDAD_RESULTANTE es un saldo OBJETIVO absoluto (conteo físico) y se
     *              conserva tal cual; se recalcula anterior y la magnitud = |resultante − anterior|.
     */
    private function recalcularSaldoProducto(int $idAlmacen, int $idProducto, float $apertura = 0.0, int $idFrente = self::FRENTE_BOLSA_COMUN, bool $simular = false, ?array &$resultantes = null): float
    {
        // $simular: calcula sin escribir nada (ni el kardex ni el saldo) — lo usa la corrección
        // para ver el kardex ANTES de tocarlo. $resultantes, si se pasa, recibe el saldo
        // resultante de cada fila: [ID_MOVIMIENTO => resultante].
        // Bloquear la fila de stock PRIMERO: es el mismo cerrojo que toma aplicarMovimiento,
        // así el recálculo se serializa contra una entrada/salida simultánea del producto.
        //
        // El filtro por ID_FRENTE es imprescindible desde que el saldo se lleva por
        // proyecto: sin él, `first()` devolvía una fila cualquiera de las que tuviera el
        // producto y le escribía la suma de TODOS los proyectos, dejando el stock del
        // almacén inflado y las demás filas congeladas en su valor viejo.
        $stock = AlmacenStock::where('ID_ALMACEN', $idAlmacen)
            ->where('ID_PRODUCTO', $idProducto)
            ->where('ID_FRENTE', $idFrente)
            ->lockForUpdate()
            ->first();

        // Solo los movimientos DE ESE MISMO saldo: cada bolsa se reconstruye con su propio
        // kardex, y la bolsa la dice ID_FRENTE_SALDO y nada más. Las filas anteriores a esa
        // columna ya la tienen rellenada (migración backfill_id_frente_saldo_movimientos),
        // así que aquí NO va un COALESCE: envolver la columna en una función anulaba el
        // índice mov_inv_alm_prod_frsaldo_idx y MySQL se iba a un index_merge.
        //
        // El filtro solo aplica si el almacén separa por proyecto: en el resto TODO su
        // kardex pertenece a la única bolsa (la común) aunque las filas lleven el frente
        // del destino, que ahí es solo el dato de a quién se le entregó.
        $movs = $this->kardexDeBolsa($idAlmacen, $idProducto, $idFrente)
            ->orderBy('ID_MOVIMIENTO')
            ->get();

        $saldo = round($apertura, 3);
        // Magnitud de la ÚLTIMA entrada / salida que sobrevive — se recomputa aquí para que
        // no queden apuntando a un movimiento ya borrado (quedaban stale tras un borrado duro).
        // Solo ENTRADA/SALIDA las tocan (igual que aplicarMovimiento); el AJUSTE no. Si ya no
        // queda ninguna del tipo, la fija en null (limpia el valor viejo).
        $ultEntrada = null;
        $ultSalida  = null;
        foreach ($movs as $m) {
            $anterior = $saldo;
            if ($m->TIPO === MovimientoInventario::TIPO_AJUSTE) {
                $resultante = round((float) $m->CANTIDAD_RESULTANTE, 3); // objetivo absoluto: se respeta
                $magnitud   = round(abs($resultante - $anterior), 3);
            } elseif (in_array($m->TIPO, MovimientoInventario::TIPOS_ENTRADA, true)) {
                $magnitud   = round((float) $m->CANTIDAD, 3);
                $resultante = round($anterior + $magnitud, 3);
                $ultEntrada = $magnitud;
            } else { // TIPOS_SALIDA
                $magnitud   = round((float) $m->CANTIDAD, 3);
                $resultante = round($anterior - $magnitud, 3);
                $ultSalida  = $magnitud;
            }

            $m->CANTIDAD_ANTERIOR   = $anterior;
            $m->CANTIDAD_RESULTANTE = $resultante;
            $m->CANTIDAD            = $magnitud;
            if (!$simular) {
                $m->save();
            }
            if ($resultantes !== null) {
                $resultantes[(int) $m->ID_MOVIMIENTO] = $resultante;
            }

            $saldo = $resultante;
        }

        // Persistir el acumulador (la fila ya quedó bloqueada arriba). Si ya no quedan
        // movimientos, el saldo vuelve a la APERTURA ($apertura), no a 0 (ver docblock arriba).
        if ($stock && !$simular) {
            $stock->CANTIDAD             = $saldo;
            $stock->FECHA_ULT_MOVIMIENTO = now();
            $stock->ULTIMA_ENTRADA       = $ultEntrada;
            $stock->ULTIMA_SALIDA        = $ultSalida;
            $stock->save();
        }

        return $saldo;
    }

    // ─────────────────────────────────────────────────────────────
    //  Núcleo
    // ─────────────────────────────────────────────────────────────

    /**
     * ¿A qué saldo (proyecto) va este movimiento?
     *
     * Solo los almacenes que sirven a VARIOS proyectos separan el saldo — ver
     * Almacen::separaPorProyecto(). En el resto todo va a la bolsa común (0), que es lo
     * que hace que BARCELONA y cualquier almacén mono-frente se comporten exactamente
     * igual que antes de existir esta columna.
     *
     * En un almacén que sí separa, un movimiento SIN frente (un AJUSTE de conteo, que
     * nunca lo lleva) también cae en la bolsa común: es material del almacén que todavía
     * no está atribuido a ningún proyecto, y desde ahí cualquiera puede consumirlo.
     */
    public const FRENTE_BOLSA_COMUN = 0;

    /**
     * Clave de $opts para lo que termina o devuelve material ya movido (recibir, cancelar o
     * devolver): deja pasar un producto que después fue a la papelera. Ver cargarProducto().
     */
    public const SIGUE_LO_MOVIDO = '_sigue_lo_movido';

    /**
     * Bolsas PROPIAS de una salida: la de $bolsaPreferente y la común, en el orden en que
     * se consumen. De ahí sale material sin tocar el de nadie más.
     *
     * $bolsaPreferente es la bolsa por la que EMPIEZA el despacho: normalmente la del
     * proyecto destino, o la que el usuario eligió en el modal «¿De qué proyecto sale?» de esa
     * fila cuando un proyecto le presta material a otro (ver frenteDelSaldo). Quien llama ya
     * resolvió cuál de las dos es — aquí solo se ordena.
     *
     * FUENTE ÚNICA de ese criterio: lo usan la cascada al despachar (aplicarSalidaConCascada,
     * que no toma de otras) y la vista previa de la Nota, que comprueba con ellas si alcanza.
     * Si los dos no coinciden, la vista previa deja pasar lo que el registro rechaza.
     */
    public static function bolsasPropias(?int $bolsaPreferente): array
    {
        return array_values(array_unique([
            (int) ($bolsaPreferente ?? self::FRENTE_BOLSA_COMUN),
            self::FRENTE_BOLSA_COMUN,
        ]));
    }

    /**
     * Cómo se NOMBRA la bolsa común en pantalla. Dos redacciones porque se lee en dos
     * sitios distintos —una lista de proyectos y una frase—, pero viven aquí juntas para
     * que no se puedan desincronizar: hasta ahora estaban escritas a mano en la vista del
     * panel, en el kardex, en el export de la bitácora y en el detalle del producto.
     */
    public const ROTULO_BOLSA_COMUN          = 'Sin proyecto (común)';   // columna o lista
    public const ROTULO_BOLSA_COMUN_EN_FRASE = 'material sin asignar';   // "del saldo de …"

    /**
     * ¿Esta fila de saldo es la bolsa común? Frente 0 es el centinela; NULL en el nombre
     * es la misma cosa vista desde un LEFT JOIN que no encontró frente (o un frente
     * borrado). Los dos casos son saldo del almacén sin proyecto asignado.
     *
     * El nombre es OBLIGATORIO, sin valor por defecto: con `= null` una llamada de un solo
     * argumento —esBolsaComun(5)— devolvía true y rotulaba un proyecto real como bolsa
     * común, sin error. Quien solo tenga el id y no el nombre debe pasar explícitamente el
     * que haya (o cadena vacía), no omitirlo.
     */
    public static function esBolsaComun(?int $idFrente, ?string $nombreFrente): bool
    {
        return (int) $idFrente === self::FRENTE_BOLSA_COMUN || $nombreFrente === null;
    }

    /**
     * Nombre a mostrar de la bolsa PRESTADA de un movimiento (la que devuelve
     * MovimientoInventario::bolsaPrestada), resolviendo el id contra el mapa de nombres de
     * MovimientoInventario::nombresDeBolsa. Lo usan el kardex en pantalla y el export.
     *
     * $rotuloComun deja elegir la redacción de la bolsa 0 según dónde se lea: la de lista
     * por defecto, o ROTULO_BOLSA_COMUN_EN_FRASE cuando va dentro de "del saldo de …".
     * El resto —incluido el respaldo por si el frente ya no existe— es igual en los dos.
     */
    public static function rotuloBolsaPrestada(int $bolsa, $nombres, ?string $rotuloComun = null): string
    {
        return $bolsa === self::FRENTE_BOLSA_COMUN
            ? ($rotuloComun ?? self::ROTULO_BOLSA_COMUN)
            : ($nombres[$bolsa] ?? ('proyecto #' . $bolsa));
    }

    /** Nombre a mostrar de una bolsa: el del proyecto, o el rótulo de la común. */
    public static function rotuloBolsa(?int $idFrente, ?string $nombreFrente): string
    {
        return self::esBolsaComun($idFrente, $nombreFrente)
            ? self::ROTULO_BOLSA_COMUN
            : $nombreFrente;
    }

    /** ¿El almacén lleva saldo por proyecto? Cacheado: el recálculo pregunta por cada fila. */
    private array $separaCache = [];

    private function almacenSepara(int $idAlmacen): bool
    {
        return $this->separaCache[$idAlmacen] ??= Almacen::with('frentes:ID_FRENTE')
            ->find($idAlmacen)?->separaPorProyecto() ?? false;
    }

    /**
     * Junta en la bolsa común los saldos que ya no tienen proyecto en este almacén: TODOS los
     * de proyecto si dejó de separar (se le marcó «Un solo inventario», le quedó un solo frente
     * o pasó a General), o los de los frentes que se le quitaron si sigue separando. Sin esto
     * esas filas quedan fuera de todo: nada las puede elegir. El total no cambia.
     *
     * El kardex de esas bolsas también pasa a la común (ID_FRENTE_SALDO = 0), para que el
     * recálculo de la común lo encuentre entero. ID_FRENTE —a quién se le entregó— no se toca.
     *
     * Devuelve cuántos productos se juntaron. Va dentro de la transacción del llamador, que ya
     * guardó el cambio de configuración.
     */
    public function juntarSaldosEnComun(Almacen $almacen): int
    {
        $id = (int) $almacen->ID_ALMACEN;
        unset($this->separaCache[$id]);
        // Proyectos que siguen teniendo bolsa propia aquí (ninguno si ya no separa).
        $vivos = $almacen->separaPorProyecto()
            ? $almacen->frentes->pluck('ID_FRENTE')->map(fn ($f) => (int) $f)->all()
            : [];
        $sueltas = fn ($q, string $col) => $q->where($col, '!=', self::FRENTE_BOLSA_COMUN)->whereNotIn($col, $vivos);

        // Sin bolsas sueltas no hay nada que juntar ni que bloquear (el caso de casi todas las
        // ediciones: BARCELONA tiene cientos de filas, todas comunes).
        $productos = $sueltas(AlmacenStock::where('ID_ALMACEN', $id), 'ID_FRENTE')->distinct()->pluck('ID_PRODUCTO');
        if ($productos->isEmpty()) {
            return 0;
        }

        // Las filas de esos productos, en el orden de los demás bloqueos (producto y bolsa).
        $porProducto = AlmacenStock::where('ID_ALMACEN', $id)
            ->whereIn('ID_PRODUCTO', $productos)
            ->orderBy('ID_PRODUCTO')->orderBy('ID_FRENTE')
            ->lockForUpdate()
            ->get()
            ->groupBy('ID_PRODUCTO');

        foreach ($porProducto as $idProducto => $g) {
            $comun = $g->first(fn ($s) => (int) $s->ID_FRENTE === self::FRENTE_BOLSA_COMUN);
            $otras = $g->filter(fn ($s) => (int) $s->ID_FRENTE !== self::FRENTE_BOLSA_COMUN && !in_array((int) $s->ID_FRENTE, $vivos, true));
            $juntas = $comun ? $otras->concat([$comun]) : $otras;   // concat: $otras no cambia
            $comun ??= new AlmacenStock(['ID_ALMACEN' => $id, 'ID_PRODUCTO' => $idProducto, 'ID_FRENTE' => self::FRENTE_BOLSA_COMUN]);

            $comun->CANTIDAD             = round((float) $juntas->sum('CANTIDAD'), 3);
            $comun->CANTIDAD_MINIMA      = $juntas->max('CANTIDAD_MINIMA');
            $comun->FECHA_ULT_MOVIMIENTO = $juntas->max('FECHA_ULT_MOVIMIENTO');
            // Lo último que entró o salió es de la bolsa que se movió más tarde.
            $ultima = $juntas->sortByDesc(fn ($s) => (string) $s->FECHA_ULT_MOVIMIENTO)->first();
            $comun->ULTIMA_ENTRADA       = $ultima->ULTIMA_ENTRADA;
            $comun->ULTIMA_SALIDA        = $ultima->ULTIMA_SALIDA;
            AlmacenStock::whereIn('ID_STOCK', $otras->pluck('ID_STOCK'))->delete();
            $comun->save();
        }

        $sueltas(MovimientoInventario::where('ID_ALMACEN', $id), 'ID_FRENTE_SALDO')
            ->update(['ID_FRENTE_SALDO' => self::FRENTE_BOLSA_COMUN]);

        return $porProducto->count();
    }

    protected function frenteDelSaldo(Almacen $almacen, array $opts): int
    {
        if (!$almacen->separaPorProyecto()) {
            return self::FRENTE_BOLSA_COMUN;
        }

        // `_frente_saldo` separa DE QUÉ SALDO sale el material de A QUIÉN se le entrega.
        // Lo usa la salida en cascada: cuando el proyecto no tiene suficiente y el resto
        // se toma de la bolsa común, ese tramo descuenta del saldo 0 pero el movimiento
        // sigue registrando en el kardex el proyecto que recibió (id_frente). Sin esta
        // distinción, el material entregado a un proyecto aparecería en la bitácora como
        // si no fuera de nadie.
        //
        // La misma clave llega desde FUERA cuando el usuario elige el proyecto en el modal
        // «¿De qué proyecto sale?» de la tabla: es el mismo dato —de qué bolsa se descuenta—, y
        // así una entrega de apoyo (sale del saldo de un proyecto y se entrega a otro)
        // sale de la bolsa elegida en vez de la del destino. Desde ahí la cascada solo sigue con
        // la común: si no alcanza se rechaza, nunca se toma de otro proyecto por su cuenta.
        if (array_key_exists('_frente_saldo', $opts)) {
            return (int) $opts['_frente_saldo'];
        }

        return (int) ($opts['id_frente'] ?? self::FRENTE_BOLSA_COMUN);
    }

    /**
     * Salida que consume las bolsas del almacén EN ORDEN hasta completar la cantidad:
     *
     *   1. La bolsa de SALIDA       — la que eligió la línea en el modal de proyecto de su
     *                                 fila y, si no eligió, la del proyecto destino de la nota
     *                                 (ver frenteDelSaldo).
     *   2. La COMÚN (frente 0)      — material del almacén que aún no es de nadie.
     *
     * NUNCA otro proyecto por su cuenta (10-12-2026). Apoyar a otro frente es normal en obra,
     * pero lo decide la persona: elige ese proyecto en «¿De qué proyecto sale?» y la línea
     * llega con su `_frente_saldo`. Antes había un paso 3 que tomaba en silencio del proyecto
     * con más saldo cuando el elegido ya no alcanzaba (otra salida en medio, o una salida que
     * esperaba sin internet): ahora se rechaza diciendo qué proyectos tienen saldo.
     *
     * Un movimiento por tramo (y no uno solo por la cantidad total) para que las
     * cantidades anterior/resultante de CADA bolsa cuadren y el recálculo
     * (recalcularSaldoProducto) pueda reconstruirlas fila por fila.
     *
     * Devuelve el movimiento del primer tramo. Si entre las dos no alcanza, falla antes de
     * mover nada (mensajeSinSaldoDelProyecto).
     */
    protected function aplicarSalidaConCascada(int $idAlmacen, int $idProducto, string $tipo, float $cantidad, array $opts): MovimientoInventario
    {
        $almacen = $this->cargarAlmacen($idAlmacen);
        $frente  = $this->frenteDelSaldo($almacen, $opts);

        // Sin separación por proyecto el almacén es UNA sola bolsa (la común): no hay nada
        // que repartir y el camino es el de siempre, un movimiento y listo.
        if (!$almacen->separaPorProyecto()) {
            return $this->aplicarMovimiento($idAlmacen, $idProducto, $tipo, $cantidad, $opts);
        }

        // Saldos por bolsa de ESTE producto. Son pocas filas (una por proyecto del almacén),
        // así que una consulta basta para planificar todos los tramos.
        //
        // SE BLOQUEAN TODAS, y en orden ASCENDENTE de ID_FRENTE, ANTES de tocar ninguna:
        //
        //  1) Sin esto hay DEADLOCK. Cada salida pedía primero la bolsa de SU proyecto, así
        //     que dos salidas simultáneas del mismo producto a proyectos distintos pedían
        //     las mismas filas en orden opuesto (A: 5→11, B: 11→5) y MySQL mataba una con
        //     "1213 Deadlock found" (reproducido). Pidiendo siempre en el mismo orden, la
        //     segunda espera a la primera en vez de morir.
        //  2) Los saldos que se leen aquí ya están bloqueados, así que el reparto en tramos
        //     se calcula sobre números que nadie puede mover por debajo. Antes se leían
        //     sueltos y otra salida podía vaciar una bolsa entre el plan y su ejecución.
        //
        // El filtro de "tiene saldo" va en PHP y NO en el WHERE a propósito: el conjunto de
        // filas bloqueadas tiene que ser el MISMO para todas las salidas de este producto
        // (todas sus bolsas), o el orden canónico deja de serlo. El índice único
        // (ID_ALMACEN, ID_PRODUCTO, ID_FRENTE) hace que el recorrido ya venga en ese orden.
        $saldos = AlmacenStock::where('ID_ALMACEN', $idAlmacen)
            ->where('ID_PRODUCTO', $idProducto)
            ->orderBy('ID_FRENTE')
            ->lockForUpdate()
            ->get(['ID_FRENTE', 'CANTIDAD'])
            ->mapWithKeys(fn ($r) => [(int) $r->ID_FRENTE => (float) $r->CANTIDAD])
            ->filter(fn ($cant) => $cant > 0);

        // Orden de consumo: el proyecto elegido (o el destino) y después la común —material que
        // no es de nadie—. NUNCA otro proyecto por su cuenta: apoyar a otro proyecto lo decide
        // la persona en «¿De qué proyecto sale?» (llega en `_frente_saldo`). Si el saldo cambió
        // desde que lo vio (otra salida, o esperaba sin internet), se rechaza y dice quién tiene.
        $orden = collect(self::bolsasPropias($frente));
        if (empty($opts['permitir_negativo'])) {
            $disponible = round($orden->sum(fn ($b) => $saldos[$b] ?? 0.0), 3);
            if ($disponible + self::EPS < round($cantidad, 3)) {
                throw new RuntimeException($this->mensajeSinSaldoDelProyecto($idProducto, $frente, $disponible, $saldos->except($orden->all())));
            }
        }

        $pendiente = round($cantidad, 3);
        $primero   = null;

        foreach ($orden as $i => $bolsa) {
            if ($pendiente <= self::EPS) {
                break;
            }
            // La ÚLTIMA bolsa se lleva todo lo que falte aunque no alcance: así el "Stock
            // insuficiente" lo lanza aplicarMovimiento con los números reales de esa bolsa,
            // en vez de duplicar aquí el mensaje y la tolerancia.
            $tramo = $i === $orden->count() - 1
                ? $pendiente
                : round(min($pendiente, max(0.0, $saldos[$bolsa] ?? 0.0)), 3);
            if ($tramo <= self::EPS) {
                continue;
            }

            // ID_FRENTE (a quién se le entrega) es el MISMO en todos los tramos: el proyecto
            // destino. Lo que cambia es la BOLSA de la que se descuenta, que viaja en
            // _frente_saldo y queda escrita en ID_FRENTE_SALDO. Antes, el tramo de la bolsa
            // común tenía que falsear ID_FRENTE a NULL para que el recálculo lo sumara donde
            // iba; con la columna propia ya no hace falta y la Nota de Entrega imprime
            // siempre el proyecto real, salga de la bolsa que salga.
            //
            // La bolsa NO se repite en las NOTAS: el dato vive en la columna y la bitácora
            // la pinta bajo el destino ("del saldo de …"). Un texto derivado además se
            // desactualiza solo — al renombrar un proyecto quedaría diciendo el nombre viejo.
            $optsTramo = ['_frente_saldo' => (int) $bolsa] + $opts;

            $mov = $this->aplicarMovimiento($idAlmacen, $idProducto, $tipo, $tramo, $optsTramo);
            $primero ??= $mov;
            $pendiente = round($pendiente - $tramo, 3);
        }

        // Solo quedaría null con cantidad 0, y eso lo rechaza antes assertCantidadPositiva.
        return $primero ?? $this->aplicarMovimiento($idAlmacen, $idProducto, $tipo, $cantidad, $opts);
    }

    /** «Stock insuficiente» de una salida por proyecto: cuánto tiene el suyo y quién más tiene. */
    private function mensajeSinSaldoDelProyecto(int $idProducto, int $frente, float $disponible, \Illuminate\Support\Collection $otros): string
    {
        $producto = ProductoInventario::whereKey($idProducto)->value('NOMBRE');
        $nombres  = \App\Models\FrenteTrabajo::whereIn('ID_FRENTE', $otros->keys()->push($frente)->all())->pluck('NOMBRE_FRENTE', 'ID_FRENTE');
        $suyo     = $frente === self::FRENTE_BOLSA_COMUN ? self::ROTULO_BOLSA_COMUN : ($nombres[$frente] ?? 'el proyecto');
        $msg = sprintf('Stock insuficiente de "%s" en %s: tiene %s.', $producto, $suyo, rtrim(rtrim(number_format($disponible, 3, '.', ''), '0'), '.'));
        $conSaldo = $otros->filter(fn ($q) => $q > self::EPS)->sortDesc()
            ->map(fn ($q, $f) => ($nombres[$f] ?? '#' . $f) . ' (' . rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.') . ')');
        if ($conSaldo->isNotEmpty()) {
            $msg .= ' Tienen saldo: ' . $conSaldo->implode(', ') . '. Si lo van a apoyar, elige ese proyecto en «¿De qué proyecto sale?».';
        }
        return $msg;
    }

    /**
     * Aplica un movimiento dentro de una transacción ya abierta:
     *   1. Valida almacén y producto.
     *   2. Bloquea (FOR UPDATE) la fila de stock DEL PROYECTO — la crea con 0 si no existe.
     *   3. Calcula saldo anterior/resultante; valida que no quede negativo
     *      (salvo $opts['permitir_negativo']).
     *   4. Persiste el nuevo saldo + crea la fila del kardex.
     *
     * Para AJUSTE, $cantidad es el SALDO OBJETIVO; en los demás tipos es la
     * MAGNITUD del movimiento (siempre > 0).
     *
     * El saldo se lleva por (almacén, producto, PROYECTO) — ver frenteDelSaldo(). Este es
     * el único sitio del sistema que escribe `almacen_stock`, así que basta con resolver
     * aquí el proyecto para que entradas, salidas, ajustes y los dos traspasos queden
     * separados sin tocar ninguno de sus métodos.
     */
    protected function aplicarMovimiento(int $idAlmacen, int $idProducto, string $tipo, float $cantidad, array $opts): MovimientoInventario
    {
        $almacen  = $this->cargarAlmacen($idAlmacen);
        $producto = $this->cargarProducto($idProducto, !empty($opts[self::SIGUE_LO_MOVIDO]));
        $idFrente = $this->frenteDelSaldo($almacen, $opts);

        // Garantizar que exista la fila de stock SIN romper en carreras.
        $this->crearFilaSaldoSiFalta($idAlmacen, $idProducto, $idFrente);

        // Ahora sí: bloquear la fila (FOR UPDATE) para serializar los movimientos.
        $stock = AlmacenStock::where('ID_ALMACEN', $idAlmacen)
            ->where('ID_PRODUCTO', $idProducto)
            ->where('ID_FRENTE', $idFrente)
            ->lockForUpdate()
            ->firstOrFail();

        $anterior = (float) $stock->CANTIDAD;

        // Determinar saldo resultante y la magnitud que se guarda en el kardex.
        if ($tipo === MovimientoInventario::TIPO_AJUSTE) {
            $resultante = round($cantidad, 3);
            $magnitud   = round(abs($resultante - $anterior), 3);
        } elseif (in_array($tipo, MovimientoInventario::TIPOS_ENTRADA, true)) {
            $magnitud   = round($cantidad, 3);
            $resultante = round($anterior + $magnitud, 3);
        } elseif (in_array($tipo, MovimientoInventario::TIPOS_SALIDA, true)) {
            $magnitud   = round($cantidad, 3);
            $resultante = round($anterior - $magnitud, 3);
        } else {
            throw new InvalidArgumentException("Tipo de movimiento no soportado: {$tipo}");
        }

        $permitirNegativo = (bool) ($opts['permitir_negativo'] ?? false);
        if ($resultante < -self::EPS && !$permitirNegativo) {
            throw new RuntimeException(sprintf(
                'Stock insuficiente de "%s" en "%s": saldo %.3f, se intentó dejar en %.3f.',
                $producto->NOMBRE, $almacen->NOMBRE, $anterior, $resultante
            ));
        }
        if ($resultante < 0 && $resultante > -self::EPS) {
            $resultante = 0.0; // absorber ruido de redondeo
        }

        // Movimiento AJUSTE sin cambio neto: no genera kardex (sería ruido).
        if ($tipo === MovimientoInventario::TIPO_AJUSTE && $magnitud < self::EPS) {
            throw new InvalidArgumentException('El ajuste no cambia el saldo actual; no se registró ningún movimiento.');
        }

        // Persistir saldo.
        $stock->CANTIDAD             = $resultante;
        $stock->FECHA_ULT_MOVIMIENTO = now();
        if (in_array($tipo, MovimientoInventario::TIPOS_ENTRADA, true)) {
            $stock->ULTIMA_ENTRADA = $magnitud;
        } elseif (in_array($tipo, MovimientoInventario::TIPOS_SALIDA, true)) {
            $stock->ULTIMA_SALIDA = $magnitud;
        }
        $stock->save();

        // Crear kardex.
        return MovimientoInventario::create([
            'ID_ALMACEN'                => $idAlmacen,
            'ID_PRODUCTO'               => $idProducto,
            'TIPO'                      => $tipo,
            'CANTIDAD'                  => $magnitud,
            'CANTIDAD_ANTERIOR'         => $anterior,
            'CANTIDAD_RESULTANTE'       => $resultante,
            'FECHA'                     => $this->resolverFecha($opts['fecha'] ?? null),
            'ID_ALMACEN_CONTRAPARTE'    => $opts['id_almacen_contraparte'] ?? null,
            'ID_MOVIMIENTO_RELACIONADO' => $opts['id_movimiento_relacionado'] ?? null,
            'ID_TRASPASO'               => $opts['id_traspaso'] ?? null,
            'ID_FRENTE'                 => $opts['id_frente'] ?? null,
            // BOLSA de la que se descontó (0 = común). Es lo que separa "a quién se le
            // entrega" (ID_FRENTE) de "de qué saldo salió": una salida a un proyecto puede
            // tomar material de otro (ver aplicarSalidaConCascada) y las dos cosas tienen
            // que quedar escritas. Se guarda SIEMPRE, también cuando coinciden: así el
            // recálculo lee una sola columna y no tiene que adivinar.
            //
            // Se guarda la BOLSA REAL, siempre — la misma que frenteDelSaldo() acaba de usar
            // para descontar. En un almacén que no separa eso es 0 (la común), aunque
            // ID_FRENTE lleve el frente destino: es la verdad de dónde salió el saldo, y el
            // recálculo depende de que lo sea. Guardar ahí el frente destino "para que no se
            // vea un préstamo falso" era torcer el dato: el día que a ese almacén le agreguen
            // un segundo frente y empiece a separar, el recálculo buscaría esas filas en una
            // bolsa que nunca las tuvo y el saldo quedaría inflado.
            //
            // Que la fila SOLA no baste para decidir si hubo préstamo se resuelve donde toca,
            // al pintarlo: ver MovimientoInventario::prestamosPorMovimiento().
            'ID_FRENTE_SALDO'           => $idFrente,
            'ID_USUARIO'                => $opts['id_usuario'] ?? optional(auth())->id(),
            'REFERENCIA'                => $opts['referencia'] ?? null,
            // Nº de parte específico entregado (filtros): lo elige el usuario en la salida.
            'NUMERO_PARTE'              => $opts['numero_parte'] ?? null,
            // Destino del renglón en la nota horizontal (columna DESTINO).
            'DESTINO_ITEM'              => $opts['destino_item'] ?? null,
            // Nota de Entrega (solo se llenan en SALIDA — para los demás tipos quedan NULL).
            'NUMERO_CONTRATO'           => $opts['numero_contrato'] ?? null,
            'NUMERO_RQ'                 => $opts['numero_rq'] ?? null,
            'SOLICITANTE'               => $opts['solicitante'] ?? null,
            'DEPARTAMENTO'              => $opts['departamento'] ?? null,
            'HORA_EMISION'              => $opts['hora_emision'] ?? null,
            // Vehículo y chofer de la nota (MovimientoInventario::CAMPOS_TRANSPORTE).
            ...array_combine(
                array_values(MovimientoInventario::CAMPOS_TRANSPORTE),
                array_map(fn ($campo) => $opts[$campo] ?? null, array_keys(MovimientoInventario::CAMPOS_TRANSPORTE))
            ),
            // RECIBIDO POR de la nota y si fue consumo del propio almacén (sin transporte).
            'RECIBIDO_POR'              => $opts['recibido_por'] ?? null,
            'CARGO_RECIBE'              => $opts['cargo_recibe'] ?? null,
            'CONSUMO_INTERNO'           => !empty($opts['consumo_interno']),
            'NUMERO_NOTA'               => $opts['numero_nota'] ?? null,
            // Formato de la Nota CONGELADO al momento de la operación. Se toma del almacén
            // que despacha —el mismo que ya está cargado aquí— y solo cuando hay NUMERO_NOTA:
            // sin nota no hay hoja que congelar. Se resuelve en este único sitio (y no en
            // cada caller) para que salida directa y envío a otro almacén no puedan guardar
            // formatos distintos, y para que agregar mañana otro flujo con nota no obligue a
            // acordarse de estampar nada.
            'FORMATO_NOTA'              => ($opts['numero_nota'] ?? null) ? $almacen->formatoNota() : null,
            'MOTIVO'                    => $opts['motivo'] ?? null,
            'NOTAS'                     => $opts['notas'] ?? null,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  Helpers privados
    // ─────────────────────────────────────────────────────────────

    private function assertCantidadPositiva(float $cantidad): void
    {
        if ($cantidad <= 0) {
            throw new InvalidArgumentException('La cantidad debe ser mayor que cero.');
        }
    }

    /**
     * Almacenes y productos ya leídos por esta instancia (vive lo que la petición): una salida
     * de N renglones leía el almacén 2N veces y cada producto una vez. Mismo criterio que
     * separaCache. Los saldos NO se guardan aquí: se leen siempre, bloqueados (aplicarMovimiento).
     */
    private array $almacenesLeidos = [];
    private array $productosLeidos = [];

    /** Lee de una vez los productos de un lote (los que falten): luego cargarProducto no consulta. */
    public function precargarProductos(array $ids): void
    {
        $faltan = array_diff(array_unique(array_map('intval', $ids)), array_keys($this->productosLeidos));
        if ($faltan) {
            $this->productosLeidos += ProductoInventario::whereIn('ID_PRODUCTO', $faltan)->get()->keyBy('ID_PRODUCTO')->all();
        }
    }

    private function cargarAlmacen(int $id): Almacen
    {
        $almacen = $this->almacenesLeidos[$id] ??= Almacen::find($id);
        if (!$almacen) {
            throw new InvalidArgumentException("El almacén #{$id} no existe.");
        }
        if ($almacen->ESTATUS !== 'ACTIVO') {
            throw new RuntimeException("El almacén \"{$almacen->NOMBRE}\" está inactivo.");
        }
        return $almacen;
    }

    /**
     * El producto de un movimiento. Uno en la papelera o inactivo no entra en operaciones
     * NUEVAS, con un mensaje que lo dice (antes "no existe", y la persona lo veía en el
     * kardex). Lo que solo TERMINA o DEVUELVE algo ya movido ($sigueLoMovido: recibir un
     * envío, cancelarlo, devolver material) sí pasa: si no, un envío en camino de un producto
     * que se mandó a la papelera quedaba en tránsito para siempre, sin poder recibirse ni
     * cancelarse.
     */
    private function cargarProducto(int $id, bool $sigueLoMovido = false): ProductoInventario
    {
        $producto = $this->productosLeidos[$id] ??= ProductoInventario::withTrashed()->find($id);
        if (!$producto) {
            throw new InvalidArgumentException("El producto #{$id} no existe.");
        }
        if ($sigueLoMovido) {
            return $producto;
        }
        if ($producto->trashed()) {
            throw new RuntimeException($producto->avisoPapelera());
        }
        if ($producto->ESTATUS !== 'ACTIVO') {
            throw new RuntimeException("El producto \"{$producto->NOMBRE}\" está inactivo.");
        }
        return $producto;
    }

    private function resolverFecha($fecha): Carbon
    {
        if ($fecha instanceof Carbon) {
            return $fecha->copy()->startOfDay();
        }
        if (is_string($fecha) && trim($fecha) !== '') {
            return Carbon::parse($fecha)->startOfDay();
        }
        return Carbon::now()->startOfDay();
    }
}
