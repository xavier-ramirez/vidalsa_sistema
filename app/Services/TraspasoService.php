<?php

namespace App\Services;

use App\Models\Almacen;
use App\Models\MovimientoInventario;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use App\Models\TraspasoLinea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Lógica del Pedido de Traspaso (envío entre almacenes con recepción confirmada).
 *
 * Reusa {@see InventarioService} para los movimientos físicos — esta clase NUNCA
 * toca `almacen_stock` directamente; siempre delega para que el kardex, locking,
 * y validación de stock se hagan en un único lugar.
 *
 * Reglas duras:
 *  - Crear / agregar líneas: no toca stock (estado BORRADOR).
 *  - Enviar: bloquea el traspaso por estado, registra TRASPASO_SALIDA por cada línea
 *    (resta del origen), pasa a ENVIADO.
 *  - Recibir: por cada línea registra TRASPASO_ENTRADA en el destino con la cantidad
 *    REAL recibida (puede ser != enviada). Enlaza salida↔entrada con
 *    ID_MOVIMIENTO_RELACIONADO. Queda RECIBIDO_PARCIAL si sobraron líneas SIN confirmar
 *    (no por diferencias de cantidad: una nota aceptada entera pasa a RECIBIDO aunque las
 *    cantidades no cuadren). Una nota RECIBIDO_PARCIAL puede volver a recibirse para
 *    completar lo que falta; las líneas ya confirmadas se ignoran (no duplican stock).
 *  - Cancelar (ENVIADO): registra ENTRADA de retorno al origen por lo que sigue en camino,
 *    por producto y bolsa de la que salió; el stock vuelve y el pedido queda CANCELADO con
 *    trazo completo.
 *  - Deshacer un movimiento desde el kardex (super.admin): la línea sale del envío y el
 *    envío se recalcula, en la misma transacción (prepararDeshacer / quitarLineasDeshechas).
 */
class TraspasoService
{
    /** Tolerancia para comparar cantidades: la del kardex (InventarioService::EPS). */
    private const EPS = InventarioService::EPS;

    /** Valor de efectoAlQuitarLineas() cuando el envío se queda sin líneas y se borra. */
    public const EFECTO_BORRAR = 'BORRAR';

    public function __construct(private InventarioService $inventario) {}

    // ─────────────────────────────────────────────────────────────
    //  Crear / editar borrador
    // ─────────────────────────────────────────────────────────────

    /**
     * Crea un traspaso en estado BORRADOR. NO toca stock.
     *
     * @param  array  $datos  ['id_almacen_origen', 'id_almacen_destino', 'id_frente_destino'?,
     *                         'referencia'?, 'motivo'?, 'notas'?, 'id_usuario', 'numero'? (TR ya apartado)]
     * @param  array  $lineas [['id_producto' => int, 'cantidad' => float], ...]  (opcional)
     */
    public function crearBorrador(array $datos, array $lineas = []): Traspaso
    {
        $this->validarOrigenDestino((int) $datos['id_almacen_origen'], (int) $datos['id_almacen_destino']);
        $this->validarProyectoDestino((int) $datos['id_almacen_destino'], $datos['id_frente_destino'] ?? null);

        return DB::transaction(function () use ($datos, $lineas) {
            $traspaso = new Traspaso();
            // El número puede venir ya apartado (despacho de varias notas: se aparta antes de
            // bloquear el stock, para tomar los candados en el mismo orden que un envío suelto).
            $traspaso->NUMERO              = $datos['numero'] ?? Traspaso::generarNumero();
            $traspaso->ID_ALMACEN_ORIGEN   = (int) $datos['id_almacen_origen'];
            $traspaso->ID_ALMACEN_DESTINO  = (int) $datos['id_almacen_destino'];
            $traspaso->ID_FRENTE_DESTINO   = $datos['id_frente_destino'] ?? null;
            $traspaso->ESTADO              = Traspaso::ESTADO_BORRADOR;
            $traspaso->ID_USUARIO_CREO     = (int) $datos['id_usuario'];
            $traspaso->REFERENCIA          = $datos['referencia'] ?? null;
            $traspaso->MOTIVO              = $datos['motivo'] ?? null;
            $traspaso->NOTAS               = $datos['notas'] ?? null;
            $traspaso->save();

            $this->reemplazarLineas($traspaso, $lineas);

            return $traspaso->fresh('lineas');
        });
    }

    /**
     * Sustituye TODAS las líneas del borrador por la nueva lista (modo "guardar
     * formulario"). Solo permitido en BORRADOR — una vez enviado las cantidades
     * son inmutables (lo que se firmó es lo que se firmó).
     */
    public function reemplazarLineas(Traspaso $traspaso, array $lineas): Traspaso
    {
        if (!$traspaso->esBorrador()) {
            throw new RuntimeException("Solo se pueden editar líneas en estado BORRADOR (actual: {$traspaso->ESTADO}).");
        }

        return DB::transaction(function () use ($traspaso, $lineas) {
            $traspaso->lineas()->delete();

            foreach ($lineas as $linea) {
                $idProducto = (int) ($linea['id_producto'] ?? 0);
                $cantidad   = (float) ($linea['cantidad'] ?? 0);
                if ($idProducto <= 0 || $cantidad <= 0) {
                    throw new InvalidArgumentException('Cada línea necesita id_producto y cantidad > 0.');
                }
                // Verificamos que el producto exista y esté activo — falla fuerte si no.
                $producto = ProductoInventario::withTrashed()->find($idProducto);
                if ($producto?->trashed()) {
                    throw new InvalidArgumentException($producto->avisoPapelera());
                }
                if (!$producto || $producto->ESTATUS !== 'ACTIVO') {
                    throw new InvalidArgumentException("Producto #{$idProducto} no existe o está inactivo.");
                }

                TraspasoLinea::create([
                    'ID_TRASPASO'      => $traspaso->ID_TRASPASO,
                    'ID_PRODUCTO'      => $idProducto,
                    'CANTIDAD_ENVIADA' => round($cantidad, 3),
                    'ESTADO_LINEA'     => TraspasoLinea::ESTADO_PENDIENTE,
                ]);
            }

            return $traspaso->fresh('lineas');
        });
    }

    // ─────────────────────────────────────────────────────────────
    //  Enviar (BORRADOR → ENVIADO): descontar stock del origen
    // ─────────────────────────────────────────────────────────────

    /**
     * Marca el traspaso como ENVIADO y descuenta el stock del origen.
     * Si CUALQUIER línea falla (stock insuficiente, producto inactivo, etc.),
     * la transacción se aborta y nada queda parcialmente aplicado.
     *
     * @param  array  $opts  ['id_usuario_envio', 'fecha_envio'?, 'permitir_negativo'?,
     *                        'bolsa_por_producto'? ([ID_PRODUCTO => bolsa del origen de la que
     *                        se descuenta esa línea]),
     *                        campos de la Nota de Entrega: 'numero_nota'?, 'numero_contrato'?,
     *                        'numero_rq'?, 'solicitante'?, 'departamento'?, 'recibido_por'?,
     *                        'cargo_recibe'? y el transporte
     *                        (MovimientoInventario::CAMPOS_TRANSPORTE)]
     */
    public function enviar(Traspaso $traspaso, array $opts = []): Traspaso
    {
        if (!$traspaso->esBorrador()) {
            throw new RuntimeException("Solo un BORRADOR puede pasar a ENVIADO (actual: {$traspaso->ESTADO}).");
        }
        if ($traspaso->lineas()->count() === 0) {
            throw new RuntimeException('No se puede enviar un traspaso sin líneas.');
        }

        return DB::transaction(function () use ($traspaso, $opts) {
            // Bloquear el traspaso para evitar doble envío concurrente.
            $traspasoLock = Traspaso::where('ID_TRASPASO', $traspaso->ID_TRASPASO)->lockForUpdate()->first();
            if (!$traspasoLock || !$traspasoLock->esBorrador()) {
                throw new RuntimeException('El traspaso cambió de estado mientras se intentaba enviar.');
            }

            $opUser = (int) ($opts['id_usuario_envio'] ?? $traspasoLock->ID_USUARIO_CREO);
            $fecha  = $opts['fecha_envio'] ?? null;
            $permitirNegativo = !empty($opts['permitir_negativo']);

            // Campos de la Nota de Entrega (VID-FO-GEN-019). Si vienen en $opts, se
            // estampan en CADA TRASPASO_SALIDA — el flujo unificado de "Registrar salida"
            // (botón único en /admin/almacen) los pasa para que el envío genere PDF NE-YYYY-NNNN
            // igual que una SALIDA normal. Si no vienen, los movimientos quedan sin Nota
            // (caso del flujo legacy de /admin/almacen/recepcion).
            $notaOpts = [
                'numero_nota'     => $opts['numero_nota']     ?? null,
                'numero_contrato' => $opts['numero_contrato'] ?? null,
                'numero_rq'       => $opts['numero_rq']       ?? null,
                'solicitante'     => $opts['solicitante']     ?? null,
                'departamento'    => $opts['departamento']    ?? null,
                'recibido_por'    => $opts['recibido_por']    ?? null,
                'cargo_recibe'    => $opts['cargo_recibe']    ?? null,
                'hora_emision'    => $opts['hora_emision']    ?? null,
            ] + array_intersect_key($opts, \App\Models\MovimientoInventario::CAMPOS_TRANSPORTE);

            // Bolsa del almacén ORIGEN de la que se descuenta cada producto, cuando se eligió en
            // el modal de proyecto de la fila. Es POR PRODUCTO —una entrega puede
            // llevar material de pilas distintas—, así que se resuelve dentro del bucle. La
            // clave solo se pasa si esa línea eligió: quien la lee
            // (InventarioService::frenteDelSaldo) usa array_key_exists, y mandarla en null
            // significaría "bolsa común" en vez de "no eligió, usa la del destino".
            $bolsaPorProducto = $opts['bolsa_por_producto'] ?? [];

            // Las dos reglas del inventario por proyecto, también aquí y no solo al crear el
            // borrador: un borrador viejo o hecho por la API podía saltárselas.
            //  · Destino que separa: el envío va a uno de sus proyectos, o entraría «sin asignar».
            //  · Origen que separa: sin bolsa elegida, la salida buscaría el saldo en el proyecto
            //    DESTINO, que en el origen no tiene nada (salvo que ese proyecto esté en los dos).
            $this->validarProyectoDestino((int) $traspasoLock->ID_ALMACEN_DESTINO, $traspasoLock->ID_FRENTE_DESTINO);
            $almOrigen = Almacen::with('frentes:ID_FRENTE')->find((int) $traspasoLock->ID_ALMACEN_ORIGEN);
            if ($almOrigen?->separaPorProyecto() && ! $almOrigen->frentes->contains('ID_FRENTE', (int) $traspasoLock->ID_FRENTE_DESTINO)) {
                $sinBolsa = $traspasoLock->lineas()->pluck('ID_PRODUCTO')
                    ->reject(fn ($idp) => array_key_exists((int) $idp, $bolsaPorProducto));
                if ($sinBolsa->isNotEmpty()) {
                    throw new InvalidArgumentException('«' . $almOrigen->NOMBRE . '» lleva el inventario por proyecto: elige de qué proyecto sale cada material del envío.');
                }
            }
            // Destino escrito en cada renglón de la nota horizontal (columna DESTINO).
            $destinoPorProducto = $opts['destino_por_producto'] ?? [];
            // Nº de parte (equivalencia) entregado de cada producto, el que imprime la Nota.
            $partePorProducto = $opts['parte_por_producto'] ?? [];

            // Por cada línea: TRASPASO_SALIDA en el almacén origen + guardar el ID del movimiento
            // en la línea (para enlazar con la entrada cuando se reciba).
            foreach ($traspasoLock->lineas()->lockForUpdate()->get() as $linea) {
                $bolsa     = $bolsaPorProducto[(int) $linea->ID_PRODUCTO] ?? null;
                $saldoOpts = $bolsa === null ? [] : ['_frente_saldo' => (int) $bolsa];
                if (isset($destinoPorProducto[(int) $linea->ID_PRODUCTO])) {
                    $saldoOpts['destino_item'] = $destinoPorProducto[(int) $linea->ID_PRODUCTO];
                }
                if (isset($partePorProducto[(int) $linea->ID_PRODUCTO])) {
                    $saldoOpts['numero_parte'] = $partePorProducto[(int) $linea->ID_PRODUCTO];
                }

                $salida = $this->inventario->registrarTraspasoSalida(
                    idAlmacen:        (int) $traspasoLock->ID_ALMACEN_ORIGEN,
                    idProducto:       (int) $linea->ID_PRODUCTO,
                    cantidad:         (float) $linea->CANTIDAD_ENVIADA,
                    idTraspaso:       (int) $traspasoLock->ID_TRASPASO,
                    idAlmacenDestino: (int) $traspasoLock->ID_ALMACEN_DESTINO,
                    opts: array_merge([
                        'fecha'             => $fecha,
                        'id_frente'         => $traspasoLock->ID_FRENTE_DESTINO,
                        'id_usuario'        => $opUser ?: null,
                        // La REFERENCIA del movimiento NO debe duplicar la Nota de Entrega: si el
                        // envío trae numero_nota (NE-YYYY-NNNN), ese número ya viaja en NUMERO_NOTA.
                        // Antes se copiaba traspaso.REFERENCIA (que en el flujo de salida ES el mismo
                        // NE) → el kardex mostraba el NE dos veces. Solo usamos una referencia propia
                        // si DIFIERE del NE; sin NE (flujo legacy) caemos al NUMERO del traspaso.
                        'referencia'        => ($traspasoLock->REFERENCIA && $traspasoLock->REFERENCIA !== ($notaOpts['numero_nota'] ?? null))
                            ? $traspasoLock->REFERENCIA
                            : (($notaOpts['numero_nota'] ?? null) ? null : $traspasoLock->NUMERO),
                        'motivo'            => $traspasoLock->MOTIVO ?: ('Envío ' . $traspasoLock->NUMERO),
                        'permitir_negativo' => $permitirNegativo,
                    ], $notaOpts, $saldoOpts),
                );
                $linea->ID_MOVIMIENTO_SALIDA = $salida->ID_MOVIMIENTO;
                $linea->save();
            }

            $traspasoLock->ESTADO            = Traspaso::ESTADO_ENVIADO;
            $traspasoLock->FECHA_ENVIO       = $this->resolverFechaHora($fecha);
            $traspasoLock->ID_USUARIO_ENVIO  = $opUser ?: null;
            $traspasoLock->save();

            return $traspasoLock->fresh('lineas');
        });
    }

    /**
     * FECHA_ENVIO y FECHA_RECEPCION son DATETIME, pero los formularios mandan la fecha SIN
     * hora: usan <input type="date"> y llega "2026-07-10". Carbon::parse la fija a las
     * 00:00:00, así que una nota enviada a las 08:54 quedaba grabada como enviada a
     * medianoche — nueve horas más vieja de lo real.
     *
     * No es cosmético: de FECHA_ENVIO dependen el orden de la bandeja, el "hace X" de cada
     * fila y los KPIs "Recientes 24h" / "Urgentes +3d". Con todo a medianoche, las notas del
     * mismo día empataban y los KPIs se disparaban hasta un día antes de tiempo.
     *
     * Si la fecha recibida trae hora, se respeta tal cual (un envío retroactivo con hora
     * exacta debe guardarse como se pidió). Si viene sólo el día, se le pega la hora actual:
     * el día es el que eligió el usuario, la hora es cuándo pulsó el botón.
     *
     * OJO: NO usar esto para movimientos_inventario.FECHA — esa columna es DATE y su
     * InventarioService::resolverFecha() aplica startOfDay() a propósito.
     */
    private function resolverFechaHora(mixed $fecha): Carbon
    {
        if (!$fecha) {
            return now();
        }

        $c = Carbon::parse($fecha);

        // "2026-07-10" no lleva hora; "2026-07-10 08:54" o un Carbon/DateTime sí. Sólo en el
        // primer caso completamos con la hora actual (parse ya la dejó en 00:00:00).
        $traeHora = !is_string($fecha) || preg_match('/\d{1,2}:\d{2}/', $fecha);
        if (!$traeHora) {
            $ahora = now();
            $c->setTime($ahora->hour, $ahora->minute, $ahora->second);
        }

        return $c;
    }

    // ─────────────────────────────────────────────────────────────
    //  Recibir (ENVIADO → RECIBIDO / RECIBIDO_PARCIAL)
    // ─────────────────────────────────────────────────────────────

    /**
     * Confirma la recepción. El destino dice cuánto recibió de cada línea
     * (puede ser 0 si no llegó nada de ese producto) y opcionalmente marca
     * estados especiales (DANADO, etc.).
     *
     * @param  array  $lineasRecibidas  [
     *     [ 'id_linea' => int, 'cantidad_recibida' => float, 'estado'? => string, 'notas'? => string ],
     *     ...
     * ]
     * @param  array  $opts  ['id_usuario_recepcion', 'fecha_recepcion'?]
     */
    public function recibir(Traspaso $traspaso, array $lineasRecibidas, array $opts = []): Traspaso
    {
        if (!$traspaso->puedeRecibirse()) {
            throw new RuntimeException("Solo un traspaso ENVIADO o con líneas pendientes puede recibirse (actual: {$traspaso->ESTADO}).");
        }

        return DB::transaction(function () use ($traspaso, $lineasRecibidas, $opts) {
            $lock = Traspaso::where('ID_TRASPASO', $traspaso->ID_TRASPASO)->lockForUpdate()->first();
            // MISMA regla que la guarda de arriba (puedeRecibirse), no esEnviado(): esta es la
            // comprobación real bajo lock —contra dos recepciones simultáneas— y si aquí se
            // exigiera ENVIADO, completar una nota RECIBIDO_PARCIAL fallaría igual dentro de la
            // transacción por más que la guarda previa la dejara pasar.
            if (!$lock || !$lock->puedeRecibirse()) {
                throw new RuntimeException('El traspaso cambió de estado mientras se intentaba recibir.');
            }

            $opUser = (int) ($opts['id_usuario_recepcion'] ?? 0);
            $fecha  = $opts['fecha_recepcion'] ?? null;

            // Indexar líneas por ID para emparejarlas con lo que llega del request.
            $lineas = $traspaso->lineas()->lockForUpdate()->get()->keyBy('ID_LINEA');

            $vistos = []; // id_linea ya procesados → rechazar duplicados en el payload

            // ── ORDEN DE BLOQUEO: siempre por ID_PRODUCTO ─────────────────────────────────
            // Cada línea recibida acaba bloqueando la fila de `almacen_stock` de su producto
            // en el almacén destino. El lock del traspaso de arriba serializa a dos personas
            // recibiendo LA MISMA nota, pero no a dos traspasos DISTINTOS que traen los
            // mismos productos: si sus payloads vienen en orden contrario, una toma A y
            // espera B mientras la otra toma B y espera A → "1213 Deadlock found" y una
            // recepción se cae a mitad. Recorriendo siempre en el mismo orden, la segunda
            // solo espera. Mismo criterio que el lote de salidas en AlmacenController.
            // Las líneas que no pertenecen al traspaso quedan al final y siguen lanzando su
            // error dentro del bucle, igual que antes.
            usort($lineasRecibidas, function ($a, $b) use ($lineas) {
                $pa = $lineas->get((int) ($a['id_linea'] ?? 0))->ID_PRODUCTO ?? PHP_INT_MAX;
                $pb = $lineas->get((int) ($b['id_linea'] ?? 0))->ID_PRODUCTO ?? PHP_INT_MAX;
                return (int) $pa <=> (int) $pb;
            });

            foreach ($lineasRecibidas as $rec) {
                $idLinea = (int) ($rec['id_linea'] ?? 0);
                $linea = $lineas->get($idLinea);
                if (!$linea) {
                    throw new InvalidArgumentException("La línea #{$idLinea} no pertenece a este traspaso.");
                }
                // Sin esto, dos entradas con el mismo id_linea aplicaban la entrada al destino
                // DOS veces (stock duplicado) y dejaban el primer movimiento huérfano.
                if (isset($vistos[$idLinea])) {
                    throw new InvalidArgumentException("La línea #{$idLinea} viene duplicada en la recepción.");
                }
                $vistos[$idLinea] = true;

                // Línea YA confirmada en una recepción anterior (nota en RECIBIDO_PARCIAL que
                // vuelve a la bandeja para completar lo pendiente): se SALTA. Sin esto, volver a
                // tildarla aplicaría la entrada al destino por segunda vez → stock duplicado y el
                // movimiento anterior huérfano. Es el mismo riesgo que cubre $vistos, pero ENTRE
                // recepciones distintas en vez de dentro del mismo payload. Se ignora en silencio
                // (no es un error del usuario: la vista ya las muestra confirmadas y solo se
                // envían las pendientes; esto es la red de seguridad del servidor).
                if ($linea->estaConfirmada()) {
                    continue;
                }
                $recibida = max(0.0, (float) ($rec['cantidad_recibida'] ?? 0));
                $estado   = $rec['estado'] ?? null; // opcional: DANADO sobrescribe el cálculo automático
                $notas    = $rec['notas'] ?? null;

                // Comparación enviada vs recibida (tolerancia EPS).
                // El estado de la LÍNEA sí registra la diferencia (alimenta el filtro
                // "Con discrepancias"); lo que ya NO hace es decidir el estado de la NOTA.
                $diff = round($recibida - (float) $linea->CANTIDAD_ENVIADA, 3);
                if ($estado === TraspasoLinea::ESTADO_DANADO) {
                    $estadoFinal = TraspasoLinea::ESTADO_DANADO;
                } elseif (abs($diff) < self::EPS) {
                    $estadoFinal = TraspasoLinea::ESTADO_OK;
                } elseif ($diff < 0) {
                    $estadoFinal = TraspasoLinea::ESTADO_FALTANTE;
                } else {
                    $estadoFinal = TraspasoLinea::ESTADO_SOBRANTE;
                }

                // Aplicamos la entrada al destino — SOLO si la cantidad recibida > 0 y la línea
                // NO está DAÑADA. Lo dañado NO suma al inventario disponible: la mercancía llegó
                // rota/inservible, así que se registra la línea como DAÑADO (con su cantidad, para
                // auditoría) pero sin entrada de stock. Si llegó 0, tampoco hay entrada.
                $entrada = null;
                if ($recibida > self::EPS && $estadoFinal !== TraspasoLinea::ESTADO_DANADO) {
                    $entrada = $this->inventario->registrarTraspasoEntrada(
                        idAlmacen:          (int) $traspaso->ID_ALMACEN_DESTINO,
                        idProducto:         (int) $linea->ID_PRODUCTO,
                        cantidad:           $recibida,
                        idTraspaso:         (int) $traspaso->ID_TRASPASO,
                        idAlmacenOrigen:    (int) $traspaso->ID_ALMACEN_ORIGEN,
                        idMovimientoSalida: $linea->ID_MOVIMIENTO_SALIDA ? (int) $linea->ID_MOVIMIENTO_SALIDA : null,
                        opts: [
                            'fecha'      => $fecha,
                            'id_frente'  => $traspaso->ID_FRENTE_DESTINO,
                            'id_usuario' => $opUser ?: null,
                            'referencia' => $traspaso->REFERENCIA,
                            'motivo'     => $traspaso->MOTIVO ?: ('Recepción ' . $traspaso->NUMERO),
                            'notas'      => $notas,
                        ],
                    );

                    // Enlace bidireccional con la salida si existe.
                    if ($linea->ID_MOVIMIENTO_SALIDA) {
                        MovimientoInventario::where('ID_MOVIMIENTO', $linea->ID_MOVIMIENTO_SALIDA)
                            ->update(['ID_MOVIMIENTO_RELACIONADO' => $entrada->ID_MOVIMIENTO]);
                        $entrada->ID_MOVIMIENTO_RELACIONADO = $linea->ID_MOVIMIENTO_SALIDA;
                        $entrada->save();
                    }
                }

                $linea->CANTIDAD_RECIBIDA    = $recibida;
                $linea->ESTADO_LINEA         = $estadoFinal;
                $linea->NOTAS_LINEA          = $notas;
                $linea->ID_MOVIMIENTO_ENTRADA = $entrada?->ID_MOVIMIENTO;
                $linea->save();
            }

            // Líneas que NO se reportaron: el usuario no las tildó, así que se quedan en
            // PENDIENTE con CANTIDAD_RECIBIDA en NULL. Antes se les forzaba 0 + FALTANTE, y eso
            // borraba la diferencia entre "no la confirmé" y "confirmé que llegaron 0": las dos
            // quedaban idénticas en la base. Las vistas ya pintan "—" cuando la cantidad es NULL.
            // No hace falta cruzar contra los ids del payload: toda línea reportada sale del
            // bucle de arriba con su CANTIDAD_RECIBIDA puesta, así que "sin confirmar" ya las
            // excluye. $lineas son los MISMOS objetos que se acaban de guardar.
            $quedaronPendientes = $lineas->contains(fn ($l) => !$l->estaConfirmada());

            // "Confirmada parcial" = QUEDARON PRODUCTOS SIN CONFIRMAR, no "hubo diferencias de
            // cantidad". Antes bastaba un faltante para marcar la nota como parcial y dejarla
            // atascada en la bandeja aunque el usuario hubiera revisado y aceptado la lista
            // entera. Las diferencias de cantidad se siguen viendo en el estado de cada línea
            // y por el filtro "Con discrepancias" — no retienen la nota en la bandeja.
            $traspaso->ESTADO              = $quedaronPendientes ? Traspaso::ESTADO_RECIBIDO_PARCIAL : Traspaso::ESTADO_RECIBIDO;
            $traspaso->FECHA_RECEPCION     = $this->resolverFechaHora($fecha);
            $traspaso->ID_USUARIO_RECEPCION = $opUser ?: null;
            $traspaso->save();

            return $traspaso->fresh('lineas');
        });
    }

    // ─────────────────────────────────────────────────────────────
    //  Cancelar
    // ─────────────────────────────────────────────────────────────

    /**
     * Cancela el traspaso.
     *  - Si está BORRADOR: simple cambio de estado.
     *  - Si está ENVIADO:  reversa el stock al origen (ENTRADA por la cantidad que
     *                      no se haya recibido aún) y marca CANCELADO.
     *  - Si está RECIBIDO / RECIBIDO_PARCIAL / CANCELADO: error — no se cancela algo terminal.
     */
    public function cancelar(Traspaso $traspaso, array $opts = []): Traspaso
    {
        if ($traspaso->esFinal()) {
            throw new RuntimeException("No se puede cancelar un traspaso en estado {$traspaso->ESTADO}.");
        }

        return DB::transaction(function () use ($traspaso, $opts) {
            $lock = Traspaso::where('ID_TRASPASO', $traspaso->ID_TRASPASO)->lockForUpdate()->first();
            if (!$lock || $lock->esFinal()) {
                throw new RuntimeException('El traspaso cambió de estado mientras se intentaba cancelar.');
            }

            $opUser = (int) ($opts['id_usuario'] ?? 0);

            if ($lock->esEnviado()) {
                // Reversa: ENTRADA de retorno al origen por lo que sigue en camino, A LA MISMA
                // BOLSA de la que salió.
                //
                // CUÁNTO vuelve lo dice la línea (CANTIDAD_ENVIADA): las devoluciones y las
                // correcciones de la nota ya la rebajan. A DÓNDE vuelve, los movimientos: en un
                // almacén que separa por proyecto la salida de UNA línea puede haberse partido
                // en tramos (InventarioService::aplicarSalidaConCascada) —lo que tenía el
                // proyecto y el resto prestado de la común o de otro—, un movimiento por bolsa.
                // La línea solo guarda el ID del PRIMER tramo, y antes TODO volvía a esa bolsa:
                // el proyecto que prestó quedaba corto para siempre. Ahora se reparte por bolsa
                // según lo que salió de cada una menos lo ya devuelto a ella. Si aun así sobra
                // algo (datos que no cuadran), va a la bolsa del primer tramo; sin movimientos
                // de salida, a la bolsa por defecto, como antes.
                $lineas = $lock->lineas()->lockForUpdate()->get();
                // Todas las bolsas de los productos, tomadas YA y en el orden de cualquier salida
                // (producto y bolsa ascendentes): el retorno escribe varias bolsas de un mismo
                // producto, en el orden de los tramos, y sin esto se cruzaba con una salida
                // simultánea del mismo producto (deadlock).
                $this->inventario->bloquearSaldos((int) $lock->ID_ALMACEN_ORIGEN, $lineas->pluck('ID_PRODUCTO')->all());
                $salidas = MovimientoInventario::where('ID_TRASPASO', $lock->ID_TRASPASO)
                    ->where('ID_ALMACEN', $lock->ID_ALMACEN_ORIGEN)
                    ->where('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)
                    ->orderBy('ID_MOVIMIENTO')
                    ->get(['ID_MOVIMIENTO', 'ID_PRODUCTO', 'ID_FRENTE_SALDO', 'CANTIDAD']);
                $devuelto = MovimientoInventario::whereIn('ID_MOVIMIENTO_RELACIONADO', $salidas->pluck('ID_MOVIMIENTO')->all() ?: [0])
                    ->where('TIPO', MovimientoInventario::TIPO_DEVOLUCION)
                    ->selectRaw('ID_MOVIMIENTO_RELACIONADO AS ID, SUM(CANTIDAD) AS CANT')
                    ->groupBy('ID_MOVIMIENTO_RELACIONADO')
                    ->pluck('CANT', 'ID');

                $retornos = [];   // [id_producto, cantidad, opts de bolsa]
                foreach ($lineas->groupBy('ID_PRODUCTO') as $idProducto => $delProducto) {
                    $pendiente = round((float) $delProducto->sum('CANTIDAD_ENVIADA'), 3);
                    // Bolsa => lo que salió de ella y aún no volvió. null = sin bolsa (fila vieja).
                    $porBolsa = [];
                    foreach ($salidas->where('ID_PRODUCTO', (int) $idProducto) as $m) {
                        $clave = $m->ID_FRENTE_SALDO === null ? '' : (string) (int) $m->ID_FRENTE_SALDO;
                        $porBolsa[$clave] = ($porBolsa[$clave] ?? 0) + max(0.0, (float) $m->CANTIDAD - (float) ($devuelto[$m->ID_MOVIMIENTO] ?? 0));
                    }
                    if (!$porBolsa) {
                        $porBolsa = ['' => $pendiente];
                    }
                    $primera = array_key_first($porBolsa);
                    foreach ($porBolsa as $clave => $cant) {
                        $tramo = round(min($pendiente, $cant), 3);
                        if ($tramo > self::EPS) {
                            $retornos[] = [(int) $idProducto, $tramo, (string) $clave];
                            $pendiente = round($pendiente - $tramo, 3);
                        }
                    }
                    if ($pendiente > self::EPS) {
                        $retornos[] = [(int) $idProducto, $pendiente, (string) $primera];
                    }
                }
                // array_key_exists, no ??: mandar `_frente_saldo` en null significa "bolsa
                // común", y no pasarlo significa "no se eligió". Sin bolsa no se pasa.
                $retornos = array_map(fn ($r) => [$r[0], $r[1], $r[2] === '' ? [] : ['_frente_saldo' => (int) $r[2]]], $retornos);

                foreach ($retornos as [$idProducto, $cant, $saldoOpts]) {
                    if ($cant <= self::EPS) continue;

                    $this->inventario->registrarEntrada(
                        (int) $lock->ID_ALMACEN_ORIGEN,
                        $idProducto,
                        $cant,
                        array_merge([
                            'id_usuario' => $opUser ?: null,
                            'referencia' => $lock->NUMERO,
                            'motivo'     => 'Retorno por cancelación de ' . $lock->NUMERO,
                            'notas'      => $opts['notas'] ?? null,
                            // El frente destino frustrado, para que el kardex del retorno no
                            // muestre "—" en Destino como pasaba antes.
                            'id_frente'  => $lock->ID_FRENTE_DESTINO,
                            // Ligar la entrada de retorno al pedido y al destino frustrado, para
                            // que el kardex del pedido (consultas por ID_TRASPASO) la incluya y el
                            // pedido cancelado muestre el trazo COMPLETO (salida + retorno).
                            'id_traspaso'            => (int) $lock->ID_TRASPASO,
                            'id_almacen_contraparte' => (int) $lock->ID_ALMACEN_DESTINO,
                            // Devuelve lo que ya salió: vale aunque el producto esté en la papelera.
                            InventarioService::SIGUE_LO_MOVIDO => true,
                        ], $saldoOpts),
                    );
                }
            }

            $lock->ESTADO = Traspaso::ESTADO_CANCELADO;
            $lock->save();
            return $lock->fresh('lineas');
        });
    }

    // ─────────────────────────────────────────────────────────────
    //  Deshacer desde el kardex (AlmacenController::eliminarMovimiento)
    // ─────────────────────────────────────────────────────────────

    /**
     * Lo que el deshacer de $mov toca en los envíos, averiguado ANTES de borrar nada: las FK
     * de traspaso_lineas hacia movimientos_inventario son ON DELETE SET NULL, así que después
     * del borrado la línea ya no dice de qué movimiento era.
     *
     *  - arrastrados: filas que el deshacer tiene que llevarse sin estar enlazadas a $mov
     *    en el kardex (ver movimientosDelItem) → InventarioService::eliminarMovimientoConReverso.
     *  - ids: TODAS las filas que borra (la misma lista que el deshacer), para el aviso previo.
     *  - lineas: líneas de envío cuya salida o entrada va a desaparecer →
     *    quitarLineasDeshechas(), después del borrado y en la misma transacción.
     *
     *  - reponer: [ID_LINEA => cantidad] que vuelve a quedar por recibir en el envío
     *    (reponerAlDeshacer) → reponerLineas().
     *
     * @return array{arrastrados:int[], ids:int[], lineas:int[], reponer:array<int,float>}
     */
    public function prepararDeshacer(MovimientoInventario $mov): array
    {
        $arrastrados = $this->movimientosDelItem($mov);
        // Las filas que el deshacer va a borrar, con la MISMA regla que usa él.
        $ids = $this->inventario->idsMovimientoYContraparte($mov, $arrastrados)->all();

        return [
            'arrastrados' => $arrastrados,
            'ids'         => $ids,
            'lineas'      => TraspasoLinea::whereIn('ID_MOVIMIENTO_SALIDA', $ids)
                ->orWhereIn('ID_MOVIMIENTO_ENTRADA', $ids)
                ->pluck('ID_LINEA')
                ->map(fn ($v) => (int) $v)
                ->all(),
            'reponer'     => $this->reponerAlDeshacer($mov),
        ];
    }

    /**
     * Deshacer la devolución de un envío que el destino todavía no había recibido
     * (DevolucionService: esa devolución bajó la línea, CANTIDAD_ENVIADA) vuelve a dejar
     * pendiente por recibir lo que había bajado: [ID_LINEA => cantidad] → reponerLineas().
     * Si mientras tanto el envío se recibió o se canceló, ya se contó sin eso y deshacerla
     * dejaría el material fuera de los dos almacenes: se rechaza.
     *
     * @return array<int, float>
     */
    private function reponerAlDeshacer(MovimientoInventario $mov): array
    {
        if ($mov->TIPO !== MovimientoInventario::TIPO_DEVOLUCION || ! $mov->ID_MOVIMIENTO_RELACIONADO) {
            return [];
        }
        $salida = MovimientoInventario::find($mov->ID_MOVIMIENTO_RELACIONADO);
        if (! $salida || $salida->TIPO !== MovimientoInventario::TIPO_TRASPASO_SALIDA || ! $salida->ID_TRASPASO) {
            return [];
        }
        // La devolución de lo ya recibido lleva su retorno desde el destino: no tocó la línea.
        $conRetorno = MovimientoInventario::where('ID_MOVIMIENTO_RELACIONADO', $mov->ID_MOVIMIENTO)
            ->where('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)->exists();
        if ($conRetorno) {
            return [];
        }
        $envio = Traspaso::withTrashed()->with('almacenDestino:ID_ALMACEN,NOMBRE')->find($salida->ID_TRASPASO);
        $linea = $envio?->lineas()->where('ID_PRODUCTO', $salida->ID_PRODUCTO)->first();
        if (! $envio || ! $linea) {
            return [];
        }
        if ($envio->esCancelado() || $linea->estaConfirmada()) {
            $destino = $envio->almacenDestino?->NOMBRE ?? 'el almacén destino';
            throw new RuntimeException($envio->esCancelado()
                ? "Esta devolución es de antes de cancelar el envío {$envio->NUMERO}: ya no se puede deshacer."
                : "Esta devolución es de antes de que {$destino} recibiera el envío {$envio->NUMERO}, y ya lo recibió: no se puede deshacer.");
        }

        return [(int) $linea->ID_LINEA => round((float) $mov->CANTIDAD, 3)];
    }

    /**
     * Devuelve a cada línea de envío lo que tenía antes de una devolución deshecha
     * ('reponer' de prepararDeshacer). En la MISMA transacción que el borrado del kardex.
     *
     * @param  array<int, float>  $reponer
     */
    public function reponerLineas(array $reponer): void
    {
        foreach ($reponer as $idLinea => $cantidad) {
            $linea = TraspasoLinea::whereKey($idLinea)->lockForUpdate()->first();
            if ($linea && ! $linea->estaConfirmada()) {
                $linea->CANTIDAD_ENVIADA = round((float) $linea->CANTIDAD_ENVIADA + $cantidad, 3);
                $linea->save();
            }
        }
    }

    /**
     * TODO lo que un ítem de envío dejó en el kardex, para que el deshacer se lo lleve
     * entero aunque solo se pulse una de sus filas. Un ítem no es siempre una fila:
     *  - en un almacén que reparte por proyecto, su salida se parte en un TRASPASO_SALIDA
     *    por bolsa (InventarioService::aplicarSalidaConCascada) y la línea solo apunta al
     *    primero;
     *  - la entrada del destino se enlaza con ese primer tramo, no con los demás;
     *  - si el envío se canceló, el retorno es UNA ENTRADA al origen por la cantidad total,
     *    sin enlace a ningún tramo.
     * Deshacer una sola de esas filas dejaba tramos descontados sin envío, o borraba el
     * retorno entero por un tramo y el origen quedaba corto.
     *
     * El ítem se reconoce por envío + producto (todas esas filas llevan ID_TRASPASO). Si el
     * envío tuviera dos líneas del mismo producto no se sabría qué filas son de cuál, y se
     * rechaza antes que adivinar.
     *
     * @return int[]
     */
    private function movimientosDelItem(MovimientoInventario $mov): array
    {
        $delEnvio = [
            MovimientoInventario::TIPO_TRASPASO_SALIDA,
            MovimientoInventario::TIPO_TRASPASO_ENTRADA,
            MovimientoInventario::TIPO_ENTRADA,        // el retorno de una cancelación
        ];
        if (! $mov->ID_TRASPASO || ! in_array($mov->TIPO, $delEnvio, true)) {
            return [];
        }
        $envio = Traspaso::withTrashed()->find($mov->ID_TRASPASO);
        if (! $envio) {
            return [];
        }
        if ($envio->lineas()->where('ID_PRODUCTO', $mov->ID_PRODUCTO)->count() > 1) {
            throw new RuntimeException("El envío {$envio->NUMERO} tiene dos líneas del mismo producto: no se puede saber qué movimientos son de cuál. Anúlalo desde Recepción.");
        }

        return MovimientoInventario::where('ID_TRASPASO', $envio->ID_TRASPASO)
            ->where('ID_PRODUCTO', $mov->ID_PRODUCTO)
            ->whereIn('TIPO', $delEnvio)
            ->pluck('ID_MOVIMIENTO')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Deja los envíos coherentes después de deshacer (borrado DURO) movimientos del kardex.
     * El deshacer devuelve el stock pero no conoce Recepción: la línea seguía en el envío y
     * ese material se recibía en el destino, o volvía al origen al cancelar, las dos veces
     * sobre stock que ya había vuelto.
     *
     * Las líneas de prepararDeshacer() (su salida o su entrada acaba de borrarse) se quitan
     * del envío —el movimiento dejó de existir, sin rastro, igual que en el kardex— y el
     * envío se recalcula:
     *  - sin líneas → se borra: ya no movió nada, igual que un borrador
     *    (TraspasoController::destroy), y deja de salir en Recepción;
     *  - RECIBIDO_PARCIAL sin líneas pendientes → RECIBIDO (lo que faltaba era lo deshecho).
     * ENVIADO, RECIBIDO y CANCELADO conservan su estado con las líneas que quedan.
     *
     * Debe correr en la MISMA transacción que el borrado del kardex. Bloquea primero los
     * envíos y después sus líneas, en el mismo orden que recibir() y cancelar().
     *
     * @param  int[]  $idsLinea  las 'lineas' de prepararDeshacer()
     * @return array<int, array{numero:string, borrado:bool}>  envíos tocados
     */
    public function quitarLineasDeshechas(array $idsLinea): array
    {
        if ($idsLinea === []) {
            return [];
        }

        $tocados = [];
        $idsEnvio = TraspasoLinea::whereIn('ID_LINEA', $idsLinea)->distinct()->orderBy('ID_TRASPASO')->pluck('ID_TRASPASO');
        foreach ($idsEnvio as $idEnvio) {
            $envio = Traspaso::withTrashed()->where('ID_TRASPASO', $idEnvio)->lockForUpdate()->first();
            if (! $envio) {
                continue;
            }
            $envio->lineas()->whereIn('ID_LINEA', $idsLinea)->lockForUpdate()->get()->each->delete();

            $efecto = $this->efectoAlQuitarLineas($envio, $envio->lineas()->get());
            if ($efecto === self::EFECTO_BORRAR) {
                $envio->forceDelete();
            } elseif ($efecto !== null) {
                $envio->ESTADO = $efecto;
                $envio->save();
            }
            $tocados[] = ['numero' => (string) $envio->NUMERO, 'borrado' => $efecto === self::EFECTO_BORRAR];
        }

        return $tocados;
    }

    /**
     * Lo que el deshacer de $mov le haría a su envío, para el aviso previo. Solo lee, con
     * las mismas piezas que el deshacer de verdad: prepararDeshacer() para saber qué línea
     * se va y efectoAlQuitarLineas() para saber cómo queda el envío.
     *
     * @return array{numero:string, destino:?string, cancelado:bool, recibida:bool, con_entrada:bool, efecto:?string}|null
     */
    public function resumenDeshacer(MovimientoInventario $mov, ?array $preparado = null): ?array
    {
        $envio = $mov->ID_TRASPASO
            ? Traspaso::withTrashed()->with('almacenDestino:ID_ALMACEN,NOMBRE')->find($mov->ID_TRASPASO)
            : null;
        if (! $envio) {
            return null;
        }

        // $preparado: el prepararDeshacer($mov) que ya tenga quien llama (no se repite).
        $quitadas  = ($preparado ?? $this->prepararDeshacer($mov))['lineas'];
        $lineas    = $envio->lineas()->get();
        $esQuitada = fn ($l) => in_array((int) $l->ID_LINEA, $quitadas, true);
        $linea     = $lineas->first($esQuitada);

        return [
            'numero'      => (string) $envio->NUMERO,
            'destino'     => $envio->almacenDestino?->NOMBRE,
            'cancelado'   => $envio->esCancelado(),
            'recibida'    => (bool) $linea?->estaConfirmada(),
            'con_entrada' => (bool) $linea?->ID_MOVIMIENTO_ENTRADA,
            'efecto'      => $linea ? $this->efectoAlQuitarLineas($envio, $lineas->reject($esQuitada)) : null,
        ];
    }

    /**
     * Regla ÚNICA de qué le pasa a un envío al que le quedan $quedan líneas después de un
     * deshacer: EFECTO_BORRAR si no le queda ninguna; ESTADO_RECIBIDO si estaba parcial y
     * ya no tiene nada pendiente; null si conserva su estado.
     */
    private function efectoAlQuitarLineas(Traspaso $envio, Collection $quedan): ?string
    {
        if ($quedan->isEmpty()) {
            return self::EFECTO_BORRAR;
        }
        if ($envio->ESTADO === Traspaso::ESTADO_RECIBIDO_PARCIAL
            && ! $quedan->contains(fn ($l) => ! $l->estaConfirmada())) {
            return Traspaso::ESTADO_RECIBIDO;
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    //  Helpers
    // ─────────────────────────────────────────────────────────────

    /**
     * Público porque TraspasoController::update() también lo necesita: en modo parcial no
     * puede apoyarse en `different:id_almacen_origen` (el origen no viaja en el PATCH), y sin
     * este chequeo se podía guardar un borrador con origen == destino que solo reventaba al
     * enviarlo. Fuente única de la regla, en vez de repetirla en el controller.
     */
    public function validarOrigenDestino(int $origen, int $destino): void
    {
        if ($origen === $destino) {
            throw new InvalidArgumentException('El almacén de origen y destino no pueden ser el mismo.');
        }
        $almOrigen  = Almacen::find($origen);
        $almDestino = Almacen::find($destino);
        if (!$almOrigen)  throw new InvalidArgumentException("Almacén origen #{$origen} no existe.");
        if (!$almDestino) throw new InvalidArgumentException("Almacén destino #{$destino} no existe.");
        if ($almOrigen->ESTATUS !== 'ACTIVO' || $almDestino->ESTATUS !== 'ACTIVO') {
            throw new RuntimeException('Ambos almacenes deben estar ACTIVOS para registrar un traspaso.');
        }
    }

    /**
     * Un envío a un almacén que separa por proyecto va a uno de SUS proyectos (el consumo
     * interno también es uno): si no, al recibirlo quedaría material «sin asignar».
     */
    public function validarProyectoDestino(int $destino, $idFrente): void
    {
        $almDestino = Almacen::with('frentes:ID_FRENTE')->find($destino);
        if ($almDestino?->separaPorProyecto() && ! $almDestino->frentes->contains('ID_FRENTE', (int) $idFrente)) {
            throw new InvalidArgumentException('«' . $almDestino->NOMBRE . '» lleva el inventario por proyecto: indica a cuál de sus proyectos va el envío.');
        }
    }
}
