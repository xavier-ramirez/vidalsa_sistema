<?php

namespace App\Http\Controllers;

use App\Models\Almacen;
use App\Models\AlmacenStock;
use App\Models\MovimientoInventario;
use App\Models\ProductoEquivalencia;
use App\Models\ProductoInventario;
use App\Models\Traspaso;
use App\Services\InventarioService;
use App\Support\NotasReservadas;
use App\Support\TandasNota;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Traits\ExcelLogoCorporativo;
use App\Traits\ConvertsImageToWebp;
use RuntimeException;
use Throwable;
use App\Support\MensajeError;
use App\Support\IdsEnviados;

/**
 * Módulo de Almacén / Inventario.
 *
 *  - Almacenes principales (TIPO=GENERAL) y de proyecto (TIPO=PROYECTO). AMBOS se
 *    ligan a frentes vía el pivote `almacen_frentes` — la asociación a frentes define
 *    QUÉ usuarios LOCAL ven el almacén, sin importar el TIPO.
 *  - Catálogo global de productos (CODIGO, PRODUCTO/NOMBRE, UM, CATEGORIA).
 *  - Stock por almacén + movimientos (entradas/salidas/ajustes/traspasos) vía InventarioService.
 *
 * Visibilidad (depende de `usuarios.NIVEL_ACCESO_ALMACEN` + los frentes, ver Almacen::visiblesPara):
 *  - GLOBAL (NIVEL_ACCESO_ALMACEN=1) → ve todos los almacenes. La UI abre preseleccionada en el
 *    almacén ligado a su frente (Usuario::almacenPorDefecto) pero puede filtrar a otros.
 *  - LOCAL  (NIVEL_ACCESO_ALMACEN=2) → los almacenes (GENERAL o PROYECTO) asociados a alguno de
 *    sus frentes — los que comparten frente con el usuario.
 *  - NO depende del rol ni de permisos (super.admin / almacen.view.all no influyen aquí).
 *
 * Permisos (claves en la columna PERMISOS):
 *  - (consulta)         : cualquier usuario autenticado (alcance limitado por visiblesPara()).
 *  - super.admin        : crear / editar / eliminar almacenes (warehouses). NO concede
 *                         por sí solo `almacen.productos` ni `almacen.movimiento` — ambas
 *                         son claves EXCLUSIVAS (ver Usuario::PERMISOS_EXPLICITOS).
 *  - almacen.productos  : registrar y editar productos del catálogo. Clave EXCLUSIVA: ni
 *                         siquiera super.admin pasa este gate sin la clave literal en PERMISOS.
 *  - almacen.movimiento : registrar entradas, salidas, ajustes, traspasos, mínimo y
 *                         confirmar recepción de traspasos. Clave EXCLUSIVA: ni siquiera
 *                         super.admin pasa sin la clave literal en PERMISOS.
 *  - almacen.foto       : subir, cambiar y eliminar la foto de un producto. EXCLUSIVA.
 */
class AlmacenController extends Controller
{
    use ConvertsImageToWebp;

    use ExcelLogoCorporativo;

    /**
     * Renglones oficiales de la tabla de items de la Nota de Entrega: los que trae el
     * formulario impreso (el vertical, 20; el horizontal, acostado, 12). Se rellena con
     * renglones vacios hasta este numero SOLO si caben en la hoja: ver
     * renderNotaEntregaPdfBinary, que mide y quita relleno para que la nota no se parta.
     */
    private const NOTA_FILAS_VERTICAL = 20;
    private const NOTA_FILAS_HORIZONTAL = 12;

    // Filtro «Tipo» de la bitácora: clave que viaja → rótulo. Entradas y Salidas son grupos
    // (AlmacenLocal.filtrarMovimientos); Auditoría y Devoluciones, el TIPO exacto. Lo usan el
    // desplegable (movimientos.blade.php) y la cabecera del Excel.
    public const TIPOS_BITACORA = [
        'ENTRADAS'   => 'Entradas',
        'SALIDAS'    => 'Salidas',
        'AJUSTE'     => 'Auditoría',
        'DEVOLUCION' => 'Devoluciones',
    ];

    // Ancho tope (px) de la foto del inventario: se ve en un círculo y en el visor, así que
    // 600 basta y pesa poco. La que llega más grande (la IA da ~1024) se achica.
    private const FOTO_PRODUCTO_ANCHO = 600;
    // Ancho con el que se le manda la foto a la IA (y se guarda la copia _original).
    private const FOTO_IA_ANCHO = 1024;

    /**
     * Cuantos productos entran en el grafico "Top N productos consumidos" del Dashboard
     * de Consumo. Es PUBLIC a proposito: el titulo del grafico lo lee de aqui
     * (partials/consumo_dashboard_modal.blade.php). El numero estaba escrito dos veces
     * —en la consulta y en el rotulo— y cambiar solo uno dejaba el grafico diciendo una
     * cosa y pintando otra.
     *
     * No afecta al Excel: consumoDashboardExport() llama a consumoPorProducto() SIN
     * limite, porque ahi se descarga el consumo completo, no un top.
     */
    public const TOP_PRODUCTOS_GRAFICO = 20;   // 20 desde el 24-11-2026 (antes 30, 25, 60 y 40), pedido del usuario

    public function __construct(
        private InventarioService $inventario,
        private \App\Services\TraspasoService $traspasos,
        private \App\Services\CompatibilidadProductoService $compatibilidad,
        private \App\Services\LogisticaAlmacenService $logistica,
    ) {
        // La consulta queda bajo 'auth' (lo aplica el grupo de rutas padre). Gates:
        //   super.admin        → CRUD de almacenes (warehouses).
        //   almacen.productos  → CRUD del catalogo de productos.
        //   almacen.movimiento → registrar lotes (entradas/salidas/ajustes/traspasos)
        //                        y confirmar recepciones.
        //   almacen.foto       → foto del producto (subir, cambiar, eliminar).
        $this->middleware('can:super.admin')->only([
            'storeAlmacen', 'updateAlmacen', 'destroyAlmacen',
            // Borrado PERMANENTE de un producto desde la papelera (irreversible).
            'eliminarPermanenteProducto',
        ]);
        // storeProducto NO entra en este middleware estricto — el flujo "Recepcion
        // ODC" (/admin/almacen/recepcion/nueva) crea productos al vuelo cuando llega
        // material nuevo, y el usuario tipico tiene SOLO almacen.movimiento (no
        // almacen.productos). El chequeo se hace dentro del metodo aceptando cualquiera
        // de los dos permisos. updateProducto requiere almacen.productos.
        $this->middleware('can:almacen.productos')->only([
            'updateProducto',
            // Botones + / × de la compatibilidad en "Detalles del producto".
            'agregarEquivalencia', 'quitarEquivalencia', 'opcionesEquipo', 'vincularEquipo', 'desvincularEquipo',
        ]);
        // Foto del producto: clave propia (almacen.foto). El @can de la vista solo esconde la
        // cámara y los botones del visor; la puerta de verdad es esta.
        $this->middleware('can:almacen.foto')->only(['subirFotoProducto', 'eliminarFotoProducto']);
        // destroyProducto: borrar un producto del catalogo exige almacen.nota.eliminar
        // (la misma clave que elimina Notas de Entrega) — decision del cliente: una
        // unica clave gobierna los borrados del modulo Almacen.
        $this->middleware('can:almacen.nota.eliminar')->only([
            'destroyProducto', 'papeleraProductos', 'restaurarProducto',
        ]);
        // registrarMovimientoLote NO entra en este middleware: valida 'almacen.movimiento'
        // con un guard al inicio del metodo para poder devolver un mensaje que NOMBRA la
        // clave faltante (el middleware `can:` solo da el generico "no tienes permiso").
        $this->middleware('can:almacen.movimiento')->only([
            'actualizarMinimo', 'previewSalidaPdf',
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  Vista principal: tabla de inventario (estilo /admin/equipos)
    // ─────────────────────────────────────────────────────────────

    /**
     * Inventario de un almacén: solo el marco de la página (almacenes, filtros, sidebar
     * "Consolidado de Inventario"). Las filas, los totales y la distribución los pinta el
     * navegador con la copia local (AlmacenLocal.inventario).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $almacenes = Almacen::visiblesPara($user)
            ->orderBy('TIPO')       // GENERAL antes que PROYECTO (orden alfabético)
            ->orderBy('NOMBRE')
            ->withCount('frentes')
            ->with('frentes') // para el modal de edición de almacén (lista de frentes asociados)
            ->get();

        // Guard: usuario LOCAL (restringido) sin almacenes visibles → redirigir al menu
        // con notificacion. El LOCAL NO puede crear almacenes (esa accion es solo super.admin),
        // asi que entrar a una pantalla vacia donde no puede hacer nada era frustrante. El
        // GLOBAL sigue entrando aunque no haya almacenes (puede crearlos con "Nuevo almacén").
        // "Restringido" = criterio ÚNICO Almacen::usuarioEsGlobal (== Usuario::veTodosLosAlmacenes).
        if ($almacenes->isEmpty() && !Almacen::usuarioEsGlobal($user)) {
            return redirect()->route('menu')->with('flash_toast', [
                'type'    => 'error',
                'message' => 'Tu frente no tiene un almacén registrado. Avisa al administrador para que asocie un almacén a tu frente.',
            ]);
        }

        // Almacén seleccionado:
        //   1. El de la request si es visible (el usuario lo eligió explícitamente o llegó por link).
        //   2. El almacén PROYECTO ligado al frente del usuario (ver Usuario::almacenPorDefecto)
        //      — así un usuario de proyecto entra DIRECTO a su almacén sin tener que filtrarlo.
        //   3. El primer almacén visible (fallback histórico — útil para super.admin sin frente).
        $almacenSel = null;
        if ($request->filled('id_almacen')) {
            $almacenSel = $almacenes->firstWhere('ID_ALMACEN', (int) $request->input('id_almacen'));
        }
        if (!$almacenSel && ($idDef = $user?->almacenPorDefecto())) {
            $almacenSel = $almacenes->firstWhere('ID_ALMACEN', $idDef);
        }
        if (!$almacenSel) {
            // Fallback final: para usuarios GLOBAL sin frente o sin almacén ligado.
            $almacenSel = $almacenes->first();
        }

        // La tabla, el Consolidado y el panel lateral los pinta el navegador desde la copia
        // local (almacen_local.js, GET /sync/almacen); aquí solo va el marco de la pantalla.
        $categorias    = $this->categoriasDistintas();
        // Unidades de medida distintas ya registradas — alimentan el autocomplete del campo UM del modal de
        // producto y el filtro "Unidad de medida" del panel de filtros avanzados.
        $unidadesMedida = ProductoInventario::activos()
            ->select('UM')->distinct()->orderBy('UM')->pluck('UM')->filter()->values();
        // Proyectos (con sus contratos) y almacenes de cada proyecto del modal "Registrar
        // salida": los mismos que ofrece "Registrar y despachar" de la recepción.
        $frentesLista       = \App\Support\DatosNotaSalida::frentes();
        $almacenesPorFrente = \App\Support\DatosNotaSalida::almacenesPorFrente();

        // CONTEO de notas de entrega pendientes de confirmar — alimenta el banner rojo
        // "N por confirmar" que enlaza a la bandeja. Recepción es PERSONAL: se cuenta SOLO
        // contra los almacenes ASOCIADOS al usuario (Almacen::asociadosIdsDe = ligados a sus
        // frentes), NO visiblesPara (= TODOS para un GLOBAL) — si no, una cuenta que solo
        // EMITE veía notas de otros almacenes que no recibe. Mismo criterio que el badge.
        $notasPendientes = Traspaso::whereIn('ESTADO', Traspaso::ESTADOS_RECIBIBLES)
            ->whereIn('ID_ALMACEN_DESTINO', Almacen::asociadosIdsDe($user))
            ->count();

        return view('admin.almacen.index', [
            'almacenes'          => $almacenes,
            // Pill de "Despachos" en el menú Acciones (igual que en la bitácora).
            'porRecibirPry'      => $this->porRecibirDeProyectos($almacenes),
            'almacenSel'         => $almacenSel,
            'categorias'         => $categorias,
            'frentesLista'       => $frentesLista,
            // Mapa frente → almacenes PROYECTO (ver arriba): el modal de salida lo usa para
            // pedir el almacén destino solo cuando el frente elegido tiene más de uno.
            'almacenesPorFrente' => $almacenesPorFrente,
            'unidadesMedida'     => $unidadesMedida,
            'notasPendientes'    => $notasPendientes,
        ]);
    }

    /**
     * Catálogo de productos para el buscador FuzzySearch de la recepción. El inventario y la
     * bitácora arman el suyo desde la copia local (AlmacenLocal.listaProductos, misma forma que
     * ProductoInventario::listaAutocomplete()).
     * Read-only (solo lectura del catálogo activo), sin permiso extra — igual que el índice.
     *
     * Con ETag: el navegador guarda la lista y en cada apertura pregunta si cambió; si es la
     * misma recibe un 304 vacío en vez de bajarla entera (~30 KB comprimida). Es solo catálogo
     * (sin stock) y se valida SIEMPRE (no-cache), así que nunca se muestra uno viejo.
     * El servidor web reescribe el ETag al comprimir: nginx lo vuelve débil (W/"…"), que
     * Symfony ya acepta, y Apache le añade el códec al final ("-gzip", "-br"…), que se quita
     * aquí antes de comparar — si no, en Apache la lista se volvía a bajar siempre. Nuestro
     * ETag es un hash hexadecimal, así que nunca lleva guion propio.
     */
    public function productosAutocomplete(Request $request)
    {
        $respuesta = response()->json(ProductoInventario::listaAutocomplete());
        $respuesta->setEtag(hash('xxh128', $respuesta->getContent()))->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-cache');

        $pedidos = array_map(fn ($e) => preg_replace('/-[a-z]+"$/', '"', $e), $request->getETags());
        if ($pedidos) {
            $request->headers->set('If-None-Match', implode(', ', $pedidos));
        }
        $respuesta->isNotModified($request);

        return $respuesta;
    }

    /**
     * "Despachos": notas que el general despacho y los almacenes de PROYECTO
     * visibles todavia no terminan de recibir. Mismo criterio que "Por revisar" de la
     * bandeja de Recepcion (Traspaso::ESTADOS_RECIBIBLES).
     *
     * Vive aqui porque el mismo numero sale en el menu Acciones de DOS pantallas —la
     * bitacora y el inventario—: escrito dos veces, un dia dirian cosas distintas.
     */
    private function porRecibirDeProyectos($almacenes): int
    {
        $proyectos = $almacenes->where('TIPO', Almacen::TIPO_PROYECTO)->pluck('ID_ALMACEN');
        if ($proyectos->isEmpty()) return 0;

        return Traspaso::whereIn('ESTADO', Traspaso::ESTADOS_RECIBIBLES)
            ->whereIn('ID_ALMACEN_DESTINO', $proyectos)
            ->count();
    }

    /**
     * Foto del producto: sube la imagen a Drive y deja el enlace en productos_inventario.FOTO.
     *
     * Misma forma que el resto de archivos de la app —"/storage/google/<id>"— y el mismo
     * camino que las fotos de equipos y del catalogo: el archivo vive en Drive y la app lo
     * sirve por esa ruta, asi que la carpeta NO necesita ser publica.
     *
     * Antes de guardarla, la IA la rehace con fondo blanco tipo catálogo (FotoProductoIA,
     * Cloudflare), con el nombre y la categoría del producto para que sepa qué objeto dejar.
     * Se le manda ya achicada a FOTO_IA_ANCHO (no hace falta más y el envío es liviano).
     * Respuesta `fondo_blanco`: true = la rehizo; false = no pudo (sin cupo, sin red) y quedó
     * la foto tal como vino; null = no hay IA configurada. Cuando sí la rehace, la ORIGINAL
     * también se guarda en la carpeta (sufijo _original): la IA puede cambiar un detalle del
     * producto y así no se pierde la foto real.
     *
     * Lo que se guarda va en WebP a FOTO_PRODUCTO_ANCHO (ConvertsImageToWebp): una foto de
     * telefono de 4 MB queda en unas decenas de KB y la tabla no se vuelve lenta.
     */
    public function subirFotoProducto(Request $request, $id, \App\Services\FotoProductoIA $ia)
    {
        $request->validate([
            'foto' => 'required|image|mimes:jpeg,jpg,png,webp|max:8192',
        ], [
            'foto.required' => 'Debe seleccionar una imagen.',
            'foto.image'    => 'El archivo no es una imagen.',
            'foto.mimes'    => 'Se aceptan JPG, PNG o WebP.',
            'foto.max'      => 'La imagen supera el tamaño máximo permitido (8 MB).',
        ]);

        $producto = ProductoInventario::findOrFail($id);
        // La IA puede tardar hasta su timeout (60 s, con un reintento) más la subida a Drive:
        // el tope de 30 s de PHP (XAMPP) cortaría la petición a la mitad.
        @set_time_limit(150);

        $temporales = [];
        try {
            // La original, achicada para la IA y para la copia _original.
            $previa       = $this->convertToWebp($request->file('foto'), self::FOTO_IA_ANCHO);
            $temporales[] = $previa['tempPath'];

            // Fondo blanco con la IA. Lo que devuelve se escribe a un temporal y sigue como si
            // el usuario hubiera subido esa imagen; sin respuesta, sigue la original.
            $foto   = $previa['file'];
            $blanca = $ia->fondoBlanco($foto->getRealPath(),
                trim($producto->NOMBRE . ($producto->CATEGORIA ? ' (' . $producto->CATEGORIA . ')' : '')));
            if ($blanca) {
                $tmp = tempnam(sys_get_temp_dir(), 'ia_');
                if ($tmp !== false && file_put_contents($tmp, $blanca['binario']) !== false) {
                    $temporales[] = $tmp;
                    $foto = new \Illuminate\Http\UploadedFile($tmp, 'ia', $blanca['mime'], null, true);
                } else {
                    if ($tmp !== false) @unlink($tmp);
                    $blanca = null;   // sin disco para el temporal: se guarda la original
                }
            }
            $convertida   = $this->convertToWebp($foto, self::FOTO_PRODUCTO_ANCHO);
            $temporales[] = $convertida['tempPath'];

            $drive  = \App\Services\GoogleDriveService::getInstance();
            $folder = config('filesystems.disks.google.product_folder');
            $nombre = 'producto_' . $producto->ID_PRODUCTO . '_' . (int) (microtime(true) * 1000);

            try {
                $subido = $drive->uploadFile($folder, $convertida['file'], $nombre . '.webp', 'image/webp');
            } catch (\Google\Service\Exception $e) {
                // Lo tipico: la cuenta del sistema no es editora de la carpeta de fotos
                // (filesystems.disks.google.product_folder). Se anota y se dice claro.
                Log::error('Foto de producto: Drive rechazo la subida', ['carpeta' => $folder, 'error' => $e->getMessage()]);
                return response()->json(['success' => false, 'message' => 'Drive no dejó guardar la foto en su carpeta. Avisa al administrador.'], 503);
            }
            if (!$subido || !isset($subido->id)) {
                return response()->json(['success' => false, 'message' => 'Drive no aceptó la imagen. Inténtalo de nuevo.'], 503);
            }

            // Apuntar a la nueva ANTES de tocar la anterior.
            $anterior = $producto->FOTO;
            $producto->update(['FOTO' => '/storage/google/' . $subido->id]);

            $this->borrarFotoAnterior($anterior, $subido->id);

            // La copia en el disco del servidor, ya: la primera persona que abra la foto la
            // recibe de ahi y no de Drive (las miniaturas las deja fotos:preparar esta noche,
            // y si alguien las pide antes, el proxy). Si el disco falla, la foto vale igual.
            $bytes = @file_get_contents($convertida['file']->getRealPath());
            if ($bytes) {
                \App\Services\GoogleDriveService::prepararCopiaLocal($subido->id, $bytes);
            }

            // La foto real, de respaldo, solo cuando la que se muestra la hizo la IA. Si esta
            // copia falla, la foto ya quedó guardada: solo se anota.
            if ($blanca) {
                try {
                    $original = $previa['file'];   // WebP salvo que GD no la haya podido convertir
                    $drive->uploadFile($folder, $original, $nombre . '_original.' . ($original->guessExtension() ?: 'webp'), $original->getMimeType());
                } catch (\Throwable $e) {
                    Log::warning('Foto de producto: no se guardó la copia original', ['producto' => $producto->ID_PRODUCTO, 'error' => $e->getMessage()]);
                }
            }

            return response()->json([
                'success'      => true,
                'foto'         => $producto->FOTO,
                'fondo_blanco' => $ia->activo() ? (bool) $blanca : null,
            ]);
        } finally {
            foreach (array_filter($temporales) as $tmp) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Papelera del visor: el producto se queda sin foto y el archivo va a la papelera de Drive
     * (borrarFotoAnterior: en local no se toca Drive).
     */
    public function eliminarFotoProducto($id)
    {
        $producto = ProductoInventario::findOrFail($id);
        $anterior = $producto->FOTO;
        if ($anterior) {
            $producto->update(['FOTO' => null]);
            $this->borrarFotoAnterior($anterior, '');
        }
        return response()->json(['success' => true, 'foto' => null]);
    }

    /**
     * Borra de Drive la foto que acaba de dejar de usarse.
     *
     * EN LOCAL NO SE BORRA: el .env de desarrollo apunta al Drive REAL (mismas credenciales
     * y carpetas que el servidor) aunque la base sea una copia, asi que borrar aqui se
     * llevaria por delante la foto que el servidor sigue mostrando. Se deja huerfana, que no
     * le hace daño a nadie, y queda anotada. Mismo criterio que CargaMasivaDocumentos.
     */
    private function borrarFotoAnterior(?string $anterior, string $nuevoId): void
    {
        $idAnterior = \App\Models\DocumentoAnexo::driveIdDeLink($anterior);
        if (!$idAnterior || $idAnterior === $nuevoId) return;

        // Otro producto con la MISMA foto: se queda (el job de Drive solo mira documentos, no
        // productos, y la mandaría a la papelera dejando a ese otro sin foto).
        if (ProductoInventario::where('FOTO', 'like', '/storage/google/' . $idAnterior . '%')->exists()) {
            Log::info('Foto de producto: la anterior la sigue usando otro producto; no se toca', ['drive_id' => $idAnterior]);
            return;
        }

        if (app()->environment('local')) {
            Log::info('Foto de producto en local: NO se borra de Drive la anterior', ['drive_id' => $idAnterior]);
            return;
        }

        \App\Services\GoogleDriveService::borrarTrasResponder($idAnterior);
    }

    /**
     * Reparto por proyecto (bolsa) de UN producto dentro de UN almacén, con el nombre del
     * frente, de la bolsa más grande a la más chica. Lo pide «Detalles del producto».
     *
     * Descarta los saldos en cero (filas base de asegurarStock, que llenarían la lista de
     * proyectos sin nada).
     */
    private function repartoPorProyecto(int $idAlmacen, int $idProducto)
    {
        return AlmacenStock::query()
            ->leftJoin('frentes_trabajo as f', 'f.ID_FRENTE', '=', 'almacen_stock.ID_FRENTE')
            ->where('almacen_stock.ID_ALMACEN', $idAlmacen)
            ->where('almacen_stock.ID_PRODUCTO', $idProducto)
            ->where('almacen_stock.CANTIDAD', '>', 0)
            ->select('almacen_stock.ID_FRENTE', 'almacen_stock.CANTIDAD', 'f.NOMBRE_FRENTE')
            ->orderByDesc('almacen_stock.CANTIDAD')
            ->orderBy('f.NOMBRE_FRENTE')
            ->get();
    }

    /**
     * Frente al que se atribuye implícitamente un movimiento cuando el formulario
     * no trae frente destino explícito. Devuelve el ID solo si el almacén es
     * PROYECTO y tiene EXACTAMENTE UN frente asociado — en ese caso atribuir el
     * movimiento a ese frente es inequívoco y la bitácora muestra el nombre del
     * frente en la columna "Destino" en lugar de "—".
     *
     * Para almacenes GENERAL o PROYECTO multi-frente devuelve null (el movimiento
     * queda como "del almacén" sin proyecto específico, que es lo correcto:
     * no podemos adivinar a cuál de los frentes pertenece).
     *
     * Llamador: registrarMovimientoLote (ENTRADA/AJUSTE). La Recepción (compra directa,
     * Entrada por ODC, «Registrar y despachar») y el stock inicial usan
     * Almacen::frenteImplicito, que además rotula los almacenes GENERAL. Los dos
     * coinciden en lo esencial — cuando el almacén reparte entre varios proyectos,
     * ninguno adivina.
     */
    private function frenteImplicitoDelAlmacen(int $idAlmacen): ?int
    {
        $alm = Almacen::with('frentes:ID_FRENTE')->find($idAlmacen);
        if ($alm && $alm->TIPO === Almacen::TIPO_PROYECTO && $alm->frentes->count() === 1) {
            return (int) $alm->frentes->first()->ID_FRENTE;
        }
        return null;
    }

    /**
     * Bolsa de la que SALE el material de UNA LÍNEA de la salida, cuando el usuario la eligió
     * en el modal «¿De qué proyecto sale?» al seleccionar la fila (`lineas.*.id_frente_saldo`).
     *
     * Es por línea y no por nota porque en un almacén multi-proyecto el material de cada
     * frente está separado también físicamente: una misma entrega puede llevar aceite de la
     * pila de un proyecto y filtros de la de otro, y cada línea debe registrar de cuál salió.
     *
     * Es INDEPENDIENTE del proyecto destino: un frente puede prestarle material a otro (apoyo),
     * y sin este dato el despacho empezaba SIEMPRE por la bolsa del destino, sin forma de decir
     * "esto descuéntalo del saldo de Ayacucho".
     *
     * Devuelve null cuando no aplica —el almacén no separa por proyecto, o la línea no eligió
     * (quien la manda no eligió proyecto)—: ahí manda el criterio de siempre, la bolsa del destino
     * primero. FRENTE_BOLSA_COMUN (0) sí es una elección: el material sin proyecto asignado.
     *
     * Lo usan el registro real (registrarMovimientoLote, que la pasa a la cascada) y la vista
     * previa (previewSalidaPdf, que comprueba con ella si alcanza). Una sola resolución para
     * los dos, o la vista previa dejaría pasar lo que el registro rechaza.
     */
    private function bolsaOrigenElegida(?Almacen $almacen, $pedida): ?int
    {
        if ($pedida === null || !($almacen?->separaPorProyecto() ?? false)) {
            return null;
        }

        $bolsa = (int) $pedida;
        if ($bolsa !== InventarioService::FRENTE_BOLSA_COMUN
            && !$almacen->frentes->contains('ID_FRENTE', $bolsa)) {
            throw ValidationException::withMessages([
                'id_frente_saldo' => ['El proyecto del que sale el material no pertenece al almacén «' . $almacen->NOMBRE . '».'],
            ]);
        }

        return $bolsa;
    }

    // ─────────────────────────────────────────────────────────────
    //  Almacenes
    // ─────────────────────────────────────────────────────────────

    public function storeAlmacen(Request $request)
    {
        $data = $this->validarAlmacen($request);
        $data['CREADO_POR'] = optional($request->user())->ID_USUARIO;

        $logistica = $this->validarLogistica($request);

        $almacen = DB::transaction(function () use ($data, $request, $logistica) {
            $almacen = Almacen::create($data);
            $this->syncFrentes($almacen, $request->input('frentes', []));
            if ($logistica !== null) {
                $this->logistica->sincronizar($almacen->ID_ALMACEN, $logistica['choferes'] ?? [], $logistica['vehiculos'] ?? []);
            }
            return $almacen;
        });

        return response()->json([
            'message' => 'Almacén creado.',
            'almacen' => $almacen->load('frentes'),
        ], 201);
    }

    public function updateAlmacen(Request $request, int $id)
    {
        $almacen = Almacen::findOrFail($id);
        $data    = $this->validarAlmacen($request, $almacen->ID_ALMACEN);
        $logistica = $this->validarLogistica($request);

        $juntados = DB::transaction(function () use ($almacen, $data, $request, $logistica) {
            $almacen->update($data);
            if ($request->has('frentes')) {
                $this->syncFrentes($almacen, $request->input('frentes', []));
            }
            if ($logistica !== null) {
                $this->logistica->sincronizar($almacen->ID_ALMACEN, $logistica['choferes'] ?? [], $logistica['vehiculos'] ?? []);
            }
            // Si con este cambio dejó de separar por proyecto (Un solo inventario, un solo
            // frente o tipo General), su saldo por proyecto pasa a uno solo.
            return $this->inventario->juntarSaldosEnComun($almacen->load('frentes'));
        });

        return response()->json([
            // Sigue separando = solo se juntó lo de los frentes que se le quitaron.
            'message' => 'Almacén actualizado.' . ($juntados
                ? " El saldo de {$juntados} " . ($juntados === 1 ? 'producto' : 'productos')
                    . ($almacen->separaPorProyecto() ? ' de los frentes quitados pasó al común.' : ' quedó en un solo inventario.')
                : ''),
            'almacen' => $almacen->fresh()->load('frentes'),
        ]);
    }

    /**
     * Choferes y vehículos del modal "Editar almacén" ({choferes: [{nombre, documento}],
     * vehiculos: [...]}). null si no vinieron: guardar sin la lista no la toca.
     */
    private function validarLogistica(Request $request): ?array
    {
        if (!$request->has('logistica')) {
            return null;
        }
        return $request->validate([
            'logistica'                       => 'array',
            'logistica.choferes'              => 'array|max:200',
            'logistica.choferes.*.nombre'     => 'nullable|string|max:150',
            'logistica.choferes.*.documento'  => 'nullable|string|max:30',
            'logistica.vehiculos'             => 'array|max:200',
            'logistica.vehiculos.*.nombre'    => 'nullable|string|max:150',
            'logistica.vehiculos.*.documento' => 'nullable|string|max:30',
        ])['logistica'] ?? [];
    }

    /**
     * GET almacen/almacenes/{id}/logistica → {choferes, vehiculos}: lo que sugiere el bloque de
     * transporte de la salida (y lo que muestra "Editar almacén", las de origen "almacen").
     */
    public function logisticaAlmacen(Request $request, int $id)
    {
        abort_unless($request->user()?->can('almacen.movimiento') || $request->user()?->can('super.admin'), 403);
        $this->assertPuedeVerAlmacen($request, $id);
        return response()->json($this->logistica->sugerencias(Almacen::findOrFail($id)));
    }

    /**
     * Guarda en la lista del almacén el chofer y el vehículo de una nota ya registrada. Si
     * falla solo se anota en el log: la salida ya está hecha y no se le dice al usuario que
     * no se registró.
     */
    private function recordarTransporte(int $idAlmacen, array $transporte): void
    {
        try {
            $this->logistica->recordar($idAlmacen, $transporte);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Reglas del transporte de la Nota (MovimientoInventario::CAMPOS_TRANSPORTE). */
    private function reglasTransporte(): array
    {
        return [
            'transporte_vehiculo' => 'nullable|string|max:150',
            'transporte_placa'    => 'nullable|string|max:30',
            'transporte_chofer'   => 'nullable|string|max:150',
            'transporte_cedula'   => 'nullable|string|max:30',
        ];
    }

    public function destroyAlmacen(int $id)
    {
        $almacen = Almacen::findOrFail($id);

        if ($almacen->movimientos()->exists()) {
            // Tiene historial: no se borra, se desactiva.
            $almacen->update(['ESTATUS' => 'INACTIVO']);
            return response()->json(['message' => 'El almacén tiene movimientos registrados; se marcó como INACTIVO en lugar de eliminarse.']);
        }

        $almacen->delete(); // soft delete
        return response()->json(['message' => 'Almacén eliminado.']);
    }

    // ─────────────────────────────────────────────────────────────
    //  Productos (catálogo global)
    // ─────────────────────────────────────────────────────────────

    /**
     * Lista (Collection) de categorías distintas del catálogo, ordenadas.
     *
     * Con ->activos(), igual que el resto de listas que alimentan los desplegables
     * (unidades de medida, export, etiquetas, escaneo). Era la unica sin el filtro: sin
     * el, el desplegable de categoria ofrece categorias que solo existen en productos
     * inactivos, y elegirlas devuelve la tabla vacia sin explicar por que.
     */
    private function categoriasDistintas()
    {
        return ProductoInventario::activos()
            ->whereNotNull('CATEGORIA')->where('CATEGORIA', '!=', '')
            ->distinct()->orderBy('CATEGORIA')->pluck('CATEGORIA');
    }

    public function storeProducto(Request $request)
    {
        // Permiso: aceptamos `almacen.productos` (admin del catalogo) O `almacen.movimiento`
        // (creacion al vuelo desde Recepcion ODC). Antes el middleware exigia estrictamente
        // almacen.productos y bloqueaba a los almacenistas que solo tienen almacen.movimiento,
        // rompiendo el flujo de /admin/almacen/recepcion/nueva cuando llega material nuevo
        // (pedido del cliente 2026-05-19).
        $user = $request->user();
        if (!$user || (!$user->can('almacen.productos') && !$user->can('almacen.movimiento'))) {
            return response()->json([
                'message' => 'No tienes permiso para crear productos.',
            ], 403);
        }

        $data = $this->validarProducto($request);

        // Stock inicial opcional: si el cliente pasa `id_almacen`, el producto queda
        // registrado en ese almacén (fila en almacen_stock) — así aparece de inmediato
        // en la tabla de inventario aunque tenga saldo 0, sin esperar a un primer
        // movimiento. Si además pasa `cantidad_inicial > 0`, se registra una ENTRADA
        // en el kardex (requiere permiso almacen.movimiento).
        $extra = $request->validate([
            'id_almacen'       => 'nullable|integer|exists:almacenes,ID_ALMACEN',
            'cantidad_inicial' => 'nullable|numeric|min:0',
            'id_frente'        => 'nullable|integer',
        ]);
        $idAlmacen   = $extra['id_almacen']       ?? null;
        $cantInicial = (float) ($extra['cantidad_inicial'] ?? 0);

        // Si se pasó un almacén de contexto, DEBE ser visible para el usuario. Sin esto,
        // `exists:almacenes` dejaba que un LOCAL con almacen.movimiento inyectara stock
        // inicial + movimiento de kardex en un almacén ajeno (que ni siquiera ve) vía
        // id_almacen+cantidad_inicial. Mismo gate que registrarMovimientoLote/actualizarMinimo.
        if ($idAlmacen) {
            $this->assertPuedeVerAlmacen($request, (int) $idAlmacen);
        }

        if ($cantInicial > 0 && ! $request->user()?->can('almacen.movimiento')) {
            return response()->json([
                'message' => 'No tienes permiso para registrar movimientos de inventario (cantidad inicial > 0).',
            ], 403);
        }

        // En un almacén que separa por proyecto no entra material «sin asignar»: la cantidad
        // inicial va a uno de SUS proyectos (el consumo interno también es uno).
        $idFrenteInicial = null;
        if ($idAlmacen && $cantInicial > 0) {
            $almInicial = Almacen::with('frentes:ID_FRENTE')->find($idAlmacen);
            if ($almInicial?->separaPorProyecto()) {
                $idFrenteInicial = (int) ($extra['id_frente'] ?? 0);
                if (! $almInicial->frentes->contains('ID_FRENTE', $idFrenteInicial)) {
                    $msg = 'Elige el proyecto que recibe la cantidad: «' . $almInicial->NOMBRE . '» lleva el inventario por proyecto.';
                    return response()->json(['message' => $msg, 'errors' => ['id_frente' => [$msg]]], 422);
                }
            } else {
                $idFrenteInicial = $almInicial?->frenteImplicito();
            }
        }

        $data['CREADO_POR'] = optional($request->user())->ID_USUARIO;

        $producto = DB::transaction(function () use ($data, $idAlmacen, $cantInicial, $idFrenteInicial, $request) {
            // El código lo pone SIEMPRE el sistema (numérico de 6 dígitos, ver
            // generarCodigoProducto): no se acepta uno escrito por la persona. Dentro de la
            // transacción: si el alta falla, el número vuelve al contador.
            $data['CODIGO'] = $this->generarCodigoProducto();
            $producto = ProductoInventario::create($data);

            // INVARIANTE DEL SISTEMA (pedido del cliente 2026-05-19): todo producto del
            // catalogo debe aparecer en la tabla de inventario de CUALQUIER almacen activo
            // con stock=0, hasta que llegue una entrada que lo incremente. Asi el buscador
            // de cualquier modulo lo encuentra desde el momento de creacion, sin importar
            // si el producto fue registrado desde un almacen especifico o sin contexto.
            // Llamamos a asegurarStock (idempotente — usa insertOrIgnore internamente)
            // para preservar la logica del service (locking, eventos, no pisar filas
            // existentes con CANTIDAD > 0).
            $idsAlmacenes = Almacen::where('ESTATUS', 'ACTIVO')->pluck('ID_ALMACEN');
            foreach ($idsAlmacenes as $idAlm) {
                $this->inventario->asegurarStock((int) $idAlm, $producto->ID_PRODUCTO);
            }

            // STOCK INICIAL: solo si el cliente paso EXPLICITAMENTE id_almacen y una
            // cantidad > 0 (caso tipico: modal "Nuevo producto" de /admin/almacen con
            // el campo "Cantidad inicial" lleno). Otros flujos (creacion al vuelo en
            // recepcion/nueva) pasan id_almacen pero cantidad_inicial=0 — solo crean
            // las filas de stock, sin movimiento.
            if ($idAlmacen && $cantInicial > 0) {
                // STOCK INICIAL: va al proyecto elegido si el almacén separa por proyecto; si no,
                // se rotula con su frente (Almacen::frenteImplicito) para que el "Destino" del
                // kardex no se vea "—". Ver la validación de arriba.
                $this->inventario->registrarEntrada(
                    $idAlmacen,
                    $producto->ID_PRODUCTO,
                    $cantInicial,
                    // Sin 'motivo': en una ENTRADA el kardex lo pinta como PROVEEDOR (ícono de
                    // camión) y un stock inicial no tiene. Antes llevaba "Stock inicial al crear
                    // el producto", que repetía la referencia en el sitio del proveedor.
                    [
                        'id_frente'  => $idFrenteInicial,
                        'referencia' => MovimientoInventario::REF_STOCK_INICIAL,
                    ]
                );
            }

            return $producto;
        });

        return response()->json(['message' => 'Producto creado.', 'producto' => $producto], 201);
    }

    public function updateProducto(Request $request, int $id)
    {
        $producto = ProductoInventario::findOrFail($id);
        // Sin CODIGO: el que puso el sistema al crear no se cambia (validarProducto no lo lee).
        $data = $this->validarProducto($request, editando: true);
        $producto->update($data);

        // Equivalencias (nº de parte): SOLO si el front mandó la lista (la de "Editar producto"
        // la manda completa y aquí se sincroniza). No dependen de la categoría: hay repuestos,
        // lubricantes y productos sin categoría con números de parte reales, y antes cualquier
        // edición de uno de ellos —hasta guardar la ubicación desde "Detalles"— los borraba.
        if ($request->has('equivalencias')) {
            $request->validate([
                'equivalencias'   => 'array|max:100',
                'equivalencias.*' => 'nullable|string|max:100',
            ]);
            $this->compatibilidad->sincronizarEquivalencias($producto, (array) $request->input('equivalencias', []));
        }

        return response()->json(['message' => 'Producto actualizado.', 'producto' => $producto->fresh()]);
    }

    /**
     * Genera el siguiente código automático para un producto: cadena de SOLO
     * dígitos con padding a 6 cifras (formato del catálogo: 000001..000992).
     * Lo da App\Support\Contador, con el mayor código numérico usado como mínimo:
     * antes era "el mayor + 1" sin candado y dos altas a la vez chocaban en el UNIQUE.
     * Incluye la papelera porque el índice UNIQUE de CODIGO también la ocupa. Es la
     * ÚNICA fuente de códigos de producto: nadie los escribe a mano (ni al crear ni al
     * editar). Va dentro de la transacción del alta.
     */
    private function generarCodigoProducto(): string
    {
        // El maximo lo calcula SQL. Antes se traia a PHP los codigos del catalogo entero
        // (1.469 hoy) en CADA alta de producto solo para quedarse con el mayor. El REGEXP
        // deja fuera los codigos no numericos, igual que hacia el ctype_digit.
        $maxNum = (int) ProductoInventario::withTrashed()
            ->whereNotNull('CODIGO')
            ->whereRaw("CODIGO REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(CODIGO AS UNSIGNED)'));

        // El contador nunca baja del mayor usado, así que el código sale libre siempre.
        return str_pad((string) \App\Support\Contador::siguiente('PRODUCTO', $maxNum), 6, '0', STR_PAD_LEFT);
    }

    public function destroyProducto(int $id)
    {
        // Soft-delete siempre (Laravel SoftDeletes pone deleted_at). El producto
        // desaparece de las vistas pero las FKs de stock/movimientos siguen
        // validas. La rama vieja que marcaba ESTATUS=INACTIVO se elimino — no
        // habia UI para reactivar y duplicaba el efecto del soft-delete.
        $producto = ProductoInventario::findOrFail($id);
        $producto->delete();
        return response()->json(['message' => 'Producto eliminado.']);
    }

    /**
     * Papelera de productos: lista los productos SOFT-deleted (deleted_at != null) para
     * poder buscarlos y restaurarlos. Búsqueda opcional por CODIGO o NOMBRE. El producto
     * no se borró de verdad — solo está oculto, y su stock en almacen_stock sigue intacto.
     */
    public function papeleraProductos(Request $request)
    {
        $term = trim((string) $request->input('search', ''));

        $productos = ProductoInventario::onlyTrashed()
            ->whereNull('FUERA_PAPELERA_AT')   // los que se «eliminaron permanentemente» con historial
            ->when($term !== '', function ($q) use ($term) {
                $q->where(function ($w) use ($term) {
                    $w->where('CODIGO', 'like', "%{$term}%")
                      ->orWhere('NOMBRE', 'like', "%{$term}%");
                });
            })
            ->orderByDesc('deleted_at')
            ->limit(200)
            ->get(['ID_PRODUCTO', 'CODIGO', 'NOMBRE', 'UM', 'CATEGORIA', 'deleted_at']);

        return response()->json(['productos' => $productos]);
    }

    /**
     * Restaura un producto de la papelera (deleted_at → null). Reaparece en el catálogo
     * con su stock intacto (almacen_stock nunca se borró al eliminarlo).
     */
    public function restaurarProducto(int $id)
    {
        $producto = ProductoInventario::onlyTrashed()->whereNull('FUERA_PAPELERA_AT')->findOrFail($id);
        $producto->restore();
        return response()->json(['message' => 'Producto restaurado.', 'producto' => $producto->fresh()]);
    }

    /**
     * «Eliminar permanentemente» desde la papelera — EXCLUSIVO super.admin (gate en el constructor).
     *
     * Sin historial, se borra de verdad (forceDelete). Con historial (kardex, y con él los
     * renglones de las Notas de Entrega ya emitidas) NO se borra: las FK de movimientos y stock
     * son ON DELETE CASCADE y el motor se lo llevaría en silencio. Ese producto sale de la
     * papelera para siempre (FUERA_PAPELERA_AT) y sigue borrado (deleted_at): no vuelve al
     * catálogo ni se puede restaurar, y su historial queda intacto. Lo mismo si otra tabla
     * (líneas de traspaso, RESTRICT) impide el borrado.
     */
    public function eliminarPermanenteProducto(int $id)
    {
        $producto = ProductoInventario::onlyTrashed()->whereNull('FUERA_PAPELERA_AT')->findOrFail($id);

        if (!$producto->movimientos()->exists()) {
            try {
                DB::transaction(function () use ($producto) {
                    $producto->stock()->delete();   // sin movimientos, el stock que quede es huérfano
                    $producto->forceDelete();
                });

                return response()->json(['message' => 'Producto eliminado permanentemente.']);
            } catch (\Illuminate\Database\QueryException) {
                // Otra tabla lo usa (RESTRICT): se saca de la papelera como uno con historial.
            }
        }

        $producto->forceFill(['FUERA_PAPELERA_AT' => now()])->saveQuietly();

        return response()->json(['message' => 'Producto eliminado. Su historial (kardex y Notas de Entrega) se conserva.']);
    }

    // ─────────────────────────────────────────────────────────────
    //  Stock por almacén
    // ─────────────────────────────────────────────────────────────

    /** Define / quita el stock mínimo (umbral de alerta) de un producto en un almacén. */
    public function actualizarMinimo(Request $request, int $idAlmacen)
    {
        $request->validate([
            // Sin los de la papelera: asegurarStock los rechaza y antes eso era un error 500.
            'id_producto'     => 'required|integer|exists:productos_inventario,ID_PRODUCTO,deleted_at,NULL',
            // El mínimo de alerta debe ser > 0 si se especifica. Para "sin alerta" se manda null.
            'cantidad_minima' => 'nullable|numeric|gt:0',
        ], [
            'id_producto.exists' => 'El producto no existe o está en la papelera.',
        ]);
        $this->assertPuedeVerAlmacen($request, $idAlmacen);

        // asegurarStock() crea (si no existe) la fila y aplica el mínimo en la misma transacción.
        // Pasar null borra el mínimo; pasar un float lo fija.
        $minimo = $request->filled('cantidad_minima') ? (float) $request->input('cantidad_minima') : null;
        try {
            $stock = $this->inventario->asegurarStock($idAlmacen, $request->integer('id_producto'), $minimo, /*forzarMinimo*/ true);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            // Producto o almacén inactivo o inexistente: se dice, en vez de un error 500.
            // Un fallo de la base (QueryException, deadlock, conexión) sigue siendo un 500.
            if (! MensajeError::esNuestro($e)) {
                throw $e;
            }
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Stock mínimo actualizado.', 'stock' => $stock->load('producto')]);
    }

    // ─────────────────────────────────────────────────────────────
    //  Movimientos (kardex) — módulo aparte: /admin/almacen/movimientos
    // ─────────────────────────────────────────────────────────────

    /**
     * Opciones del filtro «Frente» del Historial y de las Notas: los frentes ACTIVOS (todos para
     * un usuario GLOBAL; los de sus almacenes para uno LOCAL) MÁS los que tienen movimientos en
     * los almacenes que ve, aunque estén finalizados o sean de otro proyecto. Antes solo salían
     * los activos: el historial mostraba consumos de un frente finalizado que no se podían filtrar.
     * Los que no están activos llevan su estado en el nombre.
     */
    private function frentesDelFiltro(Request $request, $visiblesIds)
    {
        $conMovimientos = MovimientoInventario::whereIn('ID_ALMACEN', $visiblesIds)
            ->whereNotNull('ID_FRENTE')->where('ID_FRENTE', '>', 0)->distinct()->pluck('ID_FRENTE');

        return \App\Models\FrenteTrabajo::query()
            ->where(function ($q) use ($request, $visiblesIds, $conMovimientos) {
                $q->whereIn('ID_FRENTE', $conMovimientos)
                  ->orWhere(fn ($a) => $a->where('ESTATUS_FRENTE', 'ACTIVO')
                      ->when(! Almacen::usuarioEsGlobal($request->user()),
                          fn ($l) => $l->whereHas('almacenes', fn ($w) => $w->whereIn('almacenes.ID_ALMACEN', $visiblesIds))));
            })
            ->orderBy('NOMBRE_FRENTE')->get(['ID_FRENTE', 'NOMBRE_FRENTE', 'ESTATUS_FRENTE'])
            ->each(function ($f) {
                if ($f->ESTATUS_FRENTE !== 'ACTIVO') $f->NOMBRE_FRENTE .= ' (' . mb_strtolower((string) $f->ESTATUS_FRENTE) . ')';
            });
    }

    /**
     * Default suave del filtro de almacén — TODOS los usuarios abren con UN almacén
     * preseleccionado, nunca con "Todos". El que quiere ver todos elige el valor explícito.
     *   1) Si el cliente mandó id_almacen (filled), se respeta.
     *   2) Si no, el almacén ligado al frente (almacenPorDefecto).
     *   3) Fallback: el PRIMER almacén visible — cubre a los GLOBAL sin frente (super.admin),
     *      que si no abrirían con "Todos" (no es lo que quiere el cliente).
     * Se valida que el default sea VISIBLE para no dejar un filtro fantasma que oculte los
     * movimientos del usuario. Escribe en el request, así el resto del flujo lo ve.
     */
    private function resolverAlmacenPorDefecto(Request $request, $visiblesIds): void
    {
        // Un almacén que el usuario ya no ve (dirección vieja, frente quitado) cuenta como no
        // pedido: si no, el encabezado decía «Todos los almacenes» con la tabla vacía.
        $pedido = $request->input('id_almacen');
        if ($request->filled('id_almacen') && $pedido !== 'all' && ! $visiblesIds->contains((int) $pedido)) {
            $request->merge(['id_almacen' => null]);
        }
        if ($request->filled('id_almacen')) return;

        $idDef = $request->user()?->almacenPorDefecto();
        if (!$idDef && $visiblesIds->isNotEmpty()) {
            $idDef = (int) $visiblesIds->first();
        }
        if ($idDef && $visiblesIds->contains((int) $idDef)) {
            $request->merge(['id_almacen' => $idDef]);
        }
    }

    /**
     * Bitácora de movimientos de inventario: el marco de la página (filtros, almacén por
     * defecto, frentes). Las filas las pinta el navegador desde la copia local.
     */
    public function movimientos(Request $request)
    {
        // Lista de almacenes visibles para el usuario: valida el default-por-frente y pinta el
        // dropdown de filtro. La tabla, el total y el ranking de consumo los pinta el navegador
        // desde la copia local (almacen_movimientos.js → almacen_local.js).
        $almacenes    = Almacen::visiblesPara($request->user())->orderBy('TIPO')->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);
        $visiblesIds  = $almacenes->pluck('ID_ALMACEN');

        // Guard: LOCAL sin almacenes visibles → redirigir al menu con notificacion.
        // (Mismo razonamiento que index(): un LOCAL sin almacen asignado no puede tomar
        // ninguna accion util en la bitacora, mejor avisarle que falta configuracion.)
        // "Restringido" = criterio ÚNICO Almacen::usuarioEsGlobal (== Usuario::veTodosLosAlmacenes).
        if ($almacenes->isEmpty() && !Almacen::usuarioEsGlobal($request->user())) {
            return redirect()->route('menu')->with('flash_toast', [
                'type'    => 'error',
                'message' => 'Tu frente no tiene un almacén registrado. Avisa al administrador para que asocie un almacén a tu frente.',
            ]);
        }

        $this->resolverAlmacenPorDefecto($request, $visiblesIds);

        // `idAlmacenActivo`: el valor REAL del filtro tras el default-merge del controller —
        // se lo pasamos a la vista para que el dropdown del header NO dependa del helper
        // request() (que en algunos entornos no refleja el merge al renderizar el blade).
        $idAlmacenActivo = ($request->filled('id_almacen') && $request->input('id_almacen') !== 'all')
            ? (int) $request->input('id_almacen')
            : null;
        $frentesMovimientos = $this->frentesDelFiltro($request, $visiblesIds);

        $porRecibirPry = $this->porRecibirDeProyectos($almacenes);

        return view('admin.almacen.movimientos', [
            'porRecibirPry'   => $porRecibirPry,
            'almacenes'       => $almacenes,
            'idAlmacenActivo' => $idAlmacenActivo,
            // «Todos los almacenes» pedido (?id_almacen=all): la vista lo deja en el filtro;
            // si no, al recargar el JS no mandaba nada y caía al almacén por defecto.
            'todosAlmacenes'  => $request->input('id_almacen') === 'all',
            'frentesLista'    => $frentesMovimientos,
        ]);
    }

    /**
     * Vista alterna de la bitácora — agrupada por NUMERO_NOTA (una fila por
     * Nota de Entrega de Materiales). Sólo lista movimientos SALIDA / TRASPASO_SALIDA
     * con N° NE-YYYY-NNNN asignado (los que tienen PDF de Nota de Entrega).
     * El clic en una fila abre el PDF en el visor in-page (window.openPdfPreview).
     *
     * Filtros aceptados: id_almacen, id_frente, tipo (SALIDA|TRASPASO_SALIDA), search
     * (NUMERO_NOTA / NUMERO_RQ / NUMERO_CONTRATO / SOLICITANTE), desde, hasta.
     */
    public function notas(Request $request)
    {
        $almacenes   = Almacen::visiblesPara($request->user())->orderBy('TIPO')->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);
        $visiblesIds = $almacenes->pluck('ID_ALMACEN');

        // Default-merge por almacén — TODOS los usuarios abren con UN almacén (mismo patrón que
        // movimientos()). Las notas, su total y el ranking de consumo los pinta el navegador
        // desde la copia local (AlmacenLocal.notas / consumo).
        $this->resolverAlmacenPorDefecto($request, $visiblesIds);

        $idAlmacenActivo = ($request->filled('id_almacen') && $request->input('id_almacen') !== 'all')
            ? (int) $request->input('id_almacen')
            : null;

        $frentesNotas = $this->frentesDelFiltro($request, $visiblesIds);

        return view('admin.almacen.notas', [
            'almacenes'       => $almacenes,
            'idAlmacenActivo' => $idAlmacenActivo,
            'todosAlmacenes'  => $request->input('id_almacen') === 'all',
            'frentesLista'    => $frentesNotas,
            // Lista de categorías para el filtro avanzado (mismo helper que /admin/almacen).
            'categorias'      => $this->categoriasDistintas(),
        ]);
    }

    /**
     * Dashboard de Consumo (JSON para Chart.js). Devuelve las series de los gráficos del
     * modal: por_mes, por_mes_frente (lo que apila cada barra), top_productos, por_almacen
     * (+ la lista de categorías del filtro).
     * "Consumo" = movimientos TIPO 'SALIDA' menos lo que se devolvió de cada uno (los
     * TRASPASO_SALIDA son movimientos internos entre almacenes, NO consumo).
     *
     * ALCANCE: el ALMACÉN ABIERTO. El modal manda id_almacen y aquí se acota a ese, para
     * que lo que muestra cuadre con el Historial de ese mismo almacén; antes sumaba todos
     * los almacenes visibles y aparecían proyectos que no habían consumido nada allí
     * (cambio pedido por el cliente el 16-09-2026). Sin id_almacen vuelve a ser global.
     *
     * Del resto de filtros del módulo (frente, producto, búsqueda) sigue siendo
     * INDEPENDIENTE: usa los suyos — rango de fechas (desde/hasta en YYYY-MM-DD; YYYY-MM también sirve) y categoría.
     * Los nombres se pasan por MojibakeFix porque las queries crudas (con JOIN) NO aplican
     * el cast del modelo.
     */
    /**
     * Compatibilidad de un producto para el modal "Detalles del producto": sus
     * números de parte (equivalencias, el principal primero) y los EQUIPOS (tipo +
     * modelo + ETAPA + cantidad) que lo usan, tomados de modelo_filtro, más su reparto
     * por proyecto en el almacén abierto. Ligero: se llama al abrir el detalle (la ficha
     * solo muestra la compatibilidad en filtros y repuestos, ver almLlevaCompat).
     *
     * La ETAPA viaja por equipo, no por producto: el mismo filtro es PRIMARIO en
     * una máquina y SECUNDARIO en otra. Vacía = sin confirmar.
     */
    public function productoCompatibilidad(Request $request, $id)
    {
        // ── Reparto por proyecto DENTRO del almacén abierto ────────────────────────────
        // Responde la pregunta que la tabla no puede: su columna STOCK suma todas las bolsas
        // (95) sin decir de quién es cada parte. Cada salida sale de su proyecto y la común; para
        // apoyarse en otro hay que elegirlo en «¿De qué proyecto sale?» (ver
        // aplicarSalidaConCascada), y para eso quien despacha necesita ver quién tiene. Solo en almacenes
        // que separan por proyecto — en el resto todo vive en la bolsa común y la lista
        // repetiría el total en una línea.
        $idAlmacen = (int) $request->integer('id_almacen');
        $proyectos = collect();
        if ($idAlmacen > 0) {
            $this->assertPuedeVerAlmacen($request, $idAlmacen);
            $alm = Almacen::with('frentes:ID_FRENTE')->find($idAlmacen);
            if ($alm?->separaPorProyecto()) {
                $proyectos = $this->repartoPorProyecto($idAlmacen, (int) $id)
                    ->map(fn ($r) => [
                        // Rótulo y regla de "bolsa común" salen de InventarioService, el mismo
                        // punto que usan el panel lateral y el export: material del almacén que
                        // todavía no es de ningún proyecto y que CUALQUIER salida puede consumir.
                        'proyecto' => InventarioService::rotuloBolsa($r->ID_FRENTE, $r->NOMBRE_FRENTE),
                        'comun'    => InventarioService::esBolsaComun($r->ID_FRENTE, $r->NOMBRE_FRENTE),
                        'cantidad' => (float) $r->CANTIDAD,
                    ])->values();
            }
        }

        $equivalencias = $this->compatibilidad->equivalencias((int) $id);
        $equipos       = $this->compatibilidad->equipos((int) $id);

        return response()->json([
            'equivalencias' => $equivalencias,
            'equipos'       => $equipos,
            'proyectos'     => $proyectos,
        ]);
    }

    /** POST almacen/productos/{id}/equivalencias  {numero_parte} → la compatibilidad al día. */
    public function agregarEquivalencia(Request $request, int $id)
    {
        $data = $request->validate(['numero_parte' => 'required|string|max:100']);
        return $this->cambiarCompatibilidad($id, fn ($p) => $this->compatibilidad->agregarEquivalencia($p, $data['numero_parte']));
    }

    /** DELETE almacen/productos/{id}/equivalencias  {numero_parte}. */
    public function quitarEquivalencia(Request $request, int $id)
    {
        $data = $request->validate(['numero_parte' => 'required|string|max:100']);
        return $this->cambiarCompatibilidad($id, fn ($p) => $this->compatibilidad->quitarEquivalencia($p, $data['numero_parte']));
    }

    /** GET almacen/productos/{id}/equipos/opciones?q= → equipos que se le pueden vincular. */
    public function opcionesEquipo(Request $request, int $id)
    {
        ProductoInventario::findOrFail($id);
        return response()->json(['opciones' => $this->compatibilidad->opcionesEquipo($id, (string) $request->query('q', ''))]);
    }

    /** POST almacen/productos/{id}/equipos  {origen: modelo|aux, refs: [...]} (los `refs` de una opción). */
    public function vincularEquipo(Request $request, int $id)
    {
        $data = $request->validate([
            'origen' => 'required|in:modelo,aux',
            'refs'   => 'required|array|min:1|max:20',
            'refs.*' => 'required|string|max:200',
        ]);
        return $this->cambiarCompatibilidad($id, fn ($p) => $this->compatibilidad->vincularEquipo($p, $data['origen'], $data['refs']));
    }

    /** DELETE almacen/productos/{id}/equipos  {origen: modelo|aux, ids: [...]} (los `ids` de una fila). */
    public function desvincularEquipo(Request $request, int $id)
    {
        $data = $request->validate([
            'origen' => 'required|in:modelo,aux',
            'ids'    => 'required|array|min:1|max:50',
            'ids.*'  => 'required|integer',
        ]);
        return $this->cambiarCompatibilidad($id, fn ($p) => $this->compatibilidad->desvincularEquipo($p, $data['origen'], array_map('intval', $data['ids'])));
    }

    /**
     * Aplica un cambio de compatibilidad al producto y responde con sus equivalencias y
     * equipos ya actualizados, para que la ficha se repinte sin volver a pedirlos.
     */
    private function cambiarCompatibilidad(int $id, callable $cambio)
    {
        $producto = ProductoInventario::findOrFail($id);
        try {
            DB::transaction(fn () => $cambio($producto));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos pestañas agregando lo mismo a la vez: el índice único de la base lo frena.
            return response()->json(['message' => 'Eso ya está en este producto.'], 422);
        }
        return response()->json([
            'equivalencias' => $this->compatibilidad->equivalencias($id),
            'equipos'       => $this->compatibilidad->equipos($id),
        ]);
    }

    /**
     * Query base del Dashboard de Consumo: SALIDAS de los almacenes visibles, con los
     * filtros propios del modal (descripcion, categoria, frente y rango de fechas).
     *
     * FUENTE UNICA del filtro — la usan consumoDashboard() y consumoDashboardExport().
     * Si cada uno armara el suyo, el Excel podria traer un universo distinto al que el
     * usuario esta viendo en los graficos.
     *
     * Las columnas van PREFIJADAS con `movimientos_inventario.`: las agregaciones hacen
     * JOIN con productos_inventario y almacenes, que tienen columnas homonimas (almacenes
     * tambien tiene TIPO e ID_ALMACEN) → sin prefijo, MySQL lanza el error 1052.
     */
    private function consumoDashboardQuery(Request $request, $idsVisibles, $desde, $hasta)
    {
        // conDevuelto: cada salida trae lo que se devolvió de ella, y las agregaciones de
        // abajo suman SQL_CANTIDAD_NETA (lo entregado menos lo devuelto).
        $q = MovimientoInventario::query()
            ->conDevuelto()
            ->where('movimientos_inventario.TIPO', 'SALIDA')
            ->whereIn('movimientos_inventario.ID_ALMACEN', $idsVisibles);

        // Un solo almacen: el que el usuario tiene abierto. Asi el dashboard cuadra con el
        // Historial de ESE almacen; antes sumaba todos los visibles y salian proyectos que
        // no habian consumido nada aqui (p. ej. CARACAS, cuyas 3 salidas son de Patio El
        // Tigre). Se valida el permiso: el id llega por la URL.
        // Un almacén que el usuario no ve (URL vieja, frente quitado) da vacío: antes se
        // ignoraba y el dashboard sumaba TODOS los visibles sin decirlo. 'all' = todos.
        if ($request->filled('id_almacen') && $request->input('id_almacen') !== 'all') {
            $idAlm = (int) $request->integer('id_almacen');
            $q->where('movimientos_inventario.ID_ALMACEN', $idsVisibles->contains($idAlm) ? $idAlm : 0);
        }

        // Descripcion: coincidencia parcial sobre el NOMBRE del producto. whereExists
        // evita ambiguedad de columnas con los JOIN de las agregaciones.
        if ($request->filled('descripcion')) {
            $desc = trim((string) $request->input('descripcion'));
            $q->whereExists(function ($sub) use ($desc) {
                $sub->select(DB::raw(1))
                    ->from('productos_inventario as pd')
                    ->whereColumn('pd.ID_PRODUCTO', 'movimientos_inventario.ID_PRODUCTO')
                    ->where('pd.NOMBRE', 'like', "%{$desc}%");
            });
        }

        if ($request->filled('categoria') && $request->input('categoria') !== 'all') {
            $cat = trim((string) $request->input('categoria'));
            $q->whereExists(function ($sub) use ($cat) {
                $sub->select(DB::raw(1))
                    ->from('productos_inventario as pc')
                    ->whereColumn('pc.ID_PRODUCTO', 'movimientos_inventario.ID_PRODUCTO')
                    ->where('pc.CATEGORIA', 'like', "%{$cat}%");
            });
        }

        // Frente de DESTINO del consumo (la salida se despacho hacia ese proyecto).
        if ($request->filled('frente') && $request->input('frente') !== 'all') {
            $q->where('movimientos_inventario.ID_FRENTE', (int) $request->input('frente'));
        }

        return $q->periodo($desde, $hasta);
    }

    /**
     * Consumo agrupado por MES. Devuelve [['mes' => 'YYYY-MM', 'total' => float], ...].
     *
     * FUENTE UNICA: la comparten el grafico del dashboard y su exportacion a Excel.
     * Cuando estaba escrita en los dos sitios, cualquier ajuste habia que hacerlo dos
     * veces o los numeros dejaban de coincidir.
     */
    private function consumoPorMes(callable $base)
    {
        return $base()
            ->selectRaw("DATE_FORMAT(FECHA, '%Y-%m') as mes, SUM(" . MovimientoInventario::SQL_CANTIDAD_NETA . ') as total')
            ->groupBy('mes')->orderBy('mes')->get()
            ->map(fn ($r) => ['mes' => $r->mes, 'total' => (float) $r->total])
            ->values();
    }

    /**
     * El MISMO consumo por mes, partido por PROYECTO (el frente que recibió el material): es
     * lo que apila cada barra del gráfico, para ver de un vistazo cuánto puso cada proyecto en
     * el mes. Solo PROYECTOS: lo que salió sin frente (bolsa común del almacén) no entra, ni
     * en las barras ni en la leyenda (pedido del cliente, 07-10-2026; antes salía como
     * "Sin proyecto").
     */
    private function consumoPorMesFrente(callable $base)
    {
        return $base()
            ->join('frentes_trabajo as f', 'f.ID_FRENTE', '=', 'movimientos_inventario.ID_FRENTE')
            ->selectRaw("DATE_FORMAT(movimientos_inventario.FECHA, '%Y-%m') as mes")
            ->selectRaw('f.NOMBRE_FRENTE as proyecto')
            ->selectRaw('SUM(' . MovimientoInventario::SQL_CANTIDAD_NETA . ') as total')
            ->groupBy('mes', 'proyecto')->orderBy('mes')->get()
            ->map(fn ($r) => ['mes' => $r->mes, 'proyecto' => $r->proyecto, 'total' => (float) $r->total])
            ->filter(fn ($x) => $x['total'] > 0)
            ->values();
    }

    /**
     * Consumo agrupado por PRODUCTO, de mayor a menor.
     *
     * @param  int|null  $limite  Tope de filas. El grafico pide 20 (mas barras no se
     *                            leen); el Excel no pasa nada y se lleva la lista entera.
     */
    private function consumoPorProducto(callable $base, ?int $limite = null)
    {
        $neto = 'SUM(' . MovimientoInventario::SQL_CANTIDAD_NETA . ')';
        $q = $base()
            ->join('productos_inventario as p', 'p.ID_PRODUCTO', '=', 'movimientos_inventario.ID_PRODUCTO')
            ->groupBy('p.ID_PRODUCTO', 'p.NOMBRE', 'p.UM')
            // Devuelto entero = no se consumió: no es una barra en 0.
            ->havingRaw("{$neto} > 0")
            ->orderByDesc(DB::raw($neto));

        if ($limite !== null) {
            $q->limit($limite);
        }

        return $q->get([
                'p.ID_PRODUCTO as id', 'p.NOMBRE as nombre', 'p.UM as um',
                DB::raw("{$neto} as total"),
            ])
            ->map(fn ($r) => (object) [
                'id'     => $r->id,
                'nombre' => \App\Casts\MojibakeFix::fix($r->nombre),
                'um'     => $r->um ?: 'UND',
                'total'  => (float) $r->total,
            ]);
    }

    /**
     * Consumo agrupado por MES y, dentro de cada mes, por PRODUCTO de mayor a menor.
     *
     * Lo usa el Excel para sacar una hoja por mes. Va en UNA sola consulta y no en un
     * bucle que llame a consumoPorProducto() mes a mes: con un rango de un año eso serian
     * doce viajes a la base de datos para responder a un solo boton.
     *
     * Devuelve ['2026-04' => [ {nombre, um, total}, ... ], '2026-05' => [...] ], con los
     * meses en orden ascendente y las filas de cada mes ya ordenadas por cantidad.
     */
    private function consumoPorProductoPorMes(callable $base): array
    {
        $neto  = 'SUM(' . MovimientoInventario::SQL_CANTIDAD_NETA . ')';
        $filas = $base()
            ->join('productos_inventario as p', 'p.ID_PRODUCTO', '=', 'movimientos_inventario.ID_PRODUCTO')
            ->selectRaw("DATE_FORMAT(movimientos_inventario.FECHA, '%Y-%m') as mes")
            ->addSelect(['p.NOMBRE as nombre', 'p.UM as um'])
            ->selectRaw("{$neto} as total")
            ->groupBy('mes', 'p.ID_PRODUCTO', 'p.NOMBRE', 'p.UM')
            ->havingRaw("{$neto} > 0")
            ->orderBy('mes')
            ->orderByDesc(DB::raw($neto))
            ->get();

        $porMes = [];
        foreach ($filas as $r) {
            $porMes[$r->mes][] = [
                \App\Casts\MojibakeFix::fix($r->nombre),
                $r->um ?: 'UND',
                (float) $r->total,
            ];
        }

        return $porMes;
    }

    /** Consumo agrupado por ALMACEN, de mayor a menor. */
    private function consumoPorAlmacen(callable $base)
    {
        $neto = 'SUM(' . MovimientoInventario::SQL_CANTIDAD_NETA . ')';
        return $base()
            ->join('almacenes as a', 'a.ID_ALMACEN', '=', 'movimientos_inventario.ID_ALMACEN')
            ->groupBy('a.ID_ALMACEN', 'a.NOMBRE')
            ->havingRaw("{$neto} > 0")
            ->orderByDesc(DB::raw($neto))
            ->get(['a.NOMBRE as nombre', DB::raw("{$neto} as total")])
            ->map(fn ($r) => ['nombre' => \App\Casts\MojibakeFix::fix($r->nombre), 'total' => (float) $r->total])
            ->values();
    }

    /**
     * Exporta a XLSX lo MISMO que muestra el Dashboard de Consumo, con sus filtros.
     *
     * UNA HOJA POR VISTA, todas con el mismo encabezado —título y EDICIÓN/REVISIÓN/FECHA,
     * sin logo— que les escribe hojaDeConsumo():
     *
     *   · GENERAL  — todo el consumo del rango por producto, de mayor a menor. Aquí salen
     *                TODOS los productos: el gráfico recorta a TOP_PRODUCTOS_GRAFICO
     *                barras porque más no se leen, pero el archivo se lleva la lista
     *                entera, que es para lo que se descarga.
     *   · YYYY-MM  — una por cada mes del rango, con el consumo de ESE mes. Solo si el
     *                rango abarca más de uno: filtrando un único mes la hoja mensual
     *                sería una copia exacta de la general.
     *
     * El desglose POR ALMACÉN no va en el archivo (sí sigue en la pantalla, el dashboard
     * lo recibe como 'por_almacen'): repetía el mismo total. Tampoco se escriben filas
     * TOTAL — cada tabla tiene su propio número de filas y los totales acababan cayendo
     * junto a datos con los que no tenían nada que ver.
     *
     * Reutiliza consumoDashboardQuery(), la misma fábrica de filtros que alimenta los
     * gráficos, para que el archivo no pueda traer un universo distinto al de pantalla.
     *
     * Son TOTALES, no un historico: al filtrar "BRAGAS" salen "BRAGA TALLA 40 → 30" y
     * "BRAGA TALLA 50 → 60", igual que en la grafica. El movimiento a movimiento no va
     * aqui — para eso esta el Kardex del modulo.
     *
     * RENDIMIENTO: se escribe con fromArray() en bloque, nunca celda por celda, y no se
     * pintan bordes sobre rangos grandes. Ambas cosas son las que hacian lenta la
     * descarga: PhpSpreadsheet mide y estila celda por celda.
     */
    /** '2026-04' → 'ABRIL 2026'. Para el titulo de cada hoja mensual. */
    private function mesEnLetras(string $ym): string
    {
        static $meses = [
            '01' => 'ENERO', '02' => 'FEBRERO', '03' => 'MARZO',      '04' => 'ABRIL',
            '05' => 'MAYO',  '06' => 'JUNIO',   '07' => 'JULIO',      '08' => 'AGOSTO',
            '09' => 'SEPTIEMBRE', '10' => 'OCTUBRE', '11' => 'NOVIEMBRE', '12' => 'DICIEMBRE',
        ];
        [$anio, $mm] = array_pad(explode('-', $ym), 2, '');

        return ($meses[$mm] ?? $ym) . ' ' . $anio;
    }

    /**
     * Crea una hoja de consumo con su encabezado y la tabla de productos.
     *
     * El encabezado cabe en la FILA 1: el titulo en A1:C1 (las tres columnas de la tabla) y
     * el bloque EDICION / REVISION / FECHA en D1, sus tres lineas en una sola celda.
     *
     * VA SIN LOGO, a diferencia del resto de los Excel del sistema (listado de equipos,
     * auxiliares, movilizaciones), donde la imagen va arriba a la izquierda via el trait
     * ExcelLogoCorporativo. Aqui se quito a peticion del cliente; el trait sigue en uso en
     * el otro export de este mismo controlador, asi que no queda huerfano.
     *
     * Existe como metodo aparte porque el libro tiene N hojas con la MISMA forma (la
     * general y una por mes) y escribir el encabezado en cada una a mano acabaria con
     * hojas ligeramente distintas entre si.
     *
     * @param  string  $nombre    Titulo de la pestaña (max 31 car., sin : / \ ? * [ ]).
     * @param  string  $titulo    Rotulo grande del encabezado.
     * @param  string  $filtros   Linea con los filtros aplicados.
     * @param  array   $filas     [[producto, um, cantidad], ...] ya ordenadas.
     */
    private function hojaDeConsumo(
        \PhpOffice\PhpSpreadsheet\Spreadsheet $libro,
        string $nombre,
        string $titulo,
        string $filtros,
        array $filas
    ): void {
        $SOLIDO = \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID;
        $CENTRO = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER;
        $MEDIO  = \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER;
        $BORDE  = \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN;

        $hoja = $libro->createSheet();
        $hoja->setTitle(mb_substr($nombre, 0, 31));

        $hoja->getColumnDimension('A')->setWidth(52);   // PRODUCTO (descripciones largas)
        $hoja->getColumnDimension('B')->setWidth(12);   // UM
        $hoja->getColumnDimension('C')->setWidth(16);   // CANTIDAD
        $hoja->getColumnDimension('D')->setWidth(34);   // EDICION / REVISION / FECHA, en una linea
        $hoja->getRowDimension(1)->setRowHeight(48);

        // ── ENCABEZADO EN UNA SOLA FILA, SIN LOGO ────────────────────────────
        //   A1:C1  -> titulo, sobre las tres columnas de la tabla
        //   D1     -> edicion, revision y fecha juntas, una por linea con wrapText
        //
        // SIN imagen a proposito: este archivo no lleva el logo de la empresa. Antes se
        // insertaba en A1 (via el trait ExcelLogoCorporativo, que SIGUE usandose en el otro
        // export de almacen), y al quitarlo el titulo se corre a la columna A y aprovecha
        // todo el ancho. La fila baja de 72 a 48: ya no hay que reservar alto para la
        // imagen, solo para las tres lineas del bloque de la derecha.
        $hoja->mergeCells('A1:C1');
        $hoja->setCellValue('A1', "DASHBOARD DE CONSUMO\n" . $titulo);
        $hoja->getStyle('A1')->getAlignment()->setWrapText(true)->setHorizontal($CENTRO)->setVertical($MEDIO);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->getStyle('A1:C1')->getFill()->setFillType($SOLIDO)->getStartColor()->setARGB('FFFFFFFF');

        // Edicion, revision y fecha en UNA celda, uno por linea con wrapText: siguen
        // leyendose como tres datos pero sin gastar tres filas de la hoja.
        $hoja->setCellValue('D1', "EDICION: 1\nREVISION: 0\nFECHA: " . date('d/m/Y'));
        $hoja->getStyle('D1')->getAlignment()->setWrapText(true)->setHorizontal($CENTRO)->setVertical($MEDIO);
        $hoja->getStyle('D1')->getFont()->setBold(true)->setSize(10);
        $hoja->getStyle('D1')->getFill()->setFillType($SOLIDO)->getStartColor()->setARGB('FFFFFFFF');

        // Fila 2: los filtros con los que se saco el archivo.
        $hoja->mergeCells('A2:D2');
        $hoja->setCellValue('A2', $filtros);
        $hoja->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setARGB('FF64748B');

        // Fila 3: cabecera de la tabla. Fila 4 en adelante: los datos.
        $hoja->fromArray([['PRODUCTO', 'UM', 'CANTIDAD']], null, 'A3', true);
        $hoja->getStyle('A3:C3')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $hoja->getStyle('A3:C3')->getFill()->setFillType($SOLIDO)->getStartColor()->setARGB('FF00004D');
        $hoja->getStyle('A3:C3')->getAlignment()->setHorizontal($CENTRO);

        if ($filas) {
            $hoja->fromArray($filas, null, 'A4', true);
            // Bordes desde la cabecera (3) hasta la ultima fila con datos, y miles solo
            // en las celdas de cantidad (de la 4 en adelante).
            $hoja->getStyle('A3:C' . (3 + count($filas)))->getBorders()->getAllBorders()
                ->setBorderStyle($BORDE)->getColor()->setARGB('FFCBD5E0');
            $hoja->getStyle('C4:C' . (3 + count($filas)))->getNumberFormat()->setFormatCode('#,##0');
        } else {
            $hoja->setCellValue('A4', 'Sin consumo registrado para estos filtros.');
            $hoja->getStyle('A4')->getFont()->setItalic(true)->getColor()->setARGB('FF94A3B8');
        }

        $hoja->freezePane('A4');   // la cabecera queda fija al bajar por la lista
    }

    public function consumoDashboardExport(Request $request)
    {
        [$desde, $hasta] = MovimientoInventario::expandirRangoMes(
            $request->input('desde'),
            $request->input('hasta')
        );
        $idsVisibles = Almacen::visiblesPara($request->user())->pluck('ID_ALMACEN');
        $base = fn () => $this->consumoDashboardQuery($request, $idsVisibles, $desde, $hasta);

        $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $libro->removeSheetByIndex(0);

        // Los filtros aplicados, en texto: el archivo tiene que explicarse solo cuando se
        // comparte por fuera del sistema. Se calculan UNA vez y se repiten en cada hoja.
        $idAlmFiltro = $request->filled('id_almacen') && $request->input('id_almacen') !== 'all' ? (int) $request->input('id_almacen') : null;
        $filtros = array_filter([
            // El almacén también es un filtro: sin decirlo, el archivo parecía el consumo de todos.
            $idAlmFiltro ? 'Almacén: ' . ($idsVisibles->contains($idAlmFiltro) ? Almacen::whereKey($idAlmFiltro)->value('NOMBRE') : 'no disponible') : null,
            $request->input('descripcion') ? 'Descripción: ' . $request->input('descripcion') : null,
            $request->input('categoria')   ? 'Categoría: ' . $request->input('categoria') : null,
            $request->input('frente')      ? 'Frente: ' . (\App\Models\FrenteTrabajo::where('ID_FRENTE', (int) $request->input('frente'))->value('NOMBRE_FRENTE') ?: $request->input('frente')) : null,
            $desde ? 'Desde: ' . $desde : null,
            $hasta ? 'Hasta: ' . $hasta : null,
        ]);
        $pieFiltros = $filtros ? implode('   ·   ', $filtros) : 'Sin filtros: todo el consumo visible';

        // Consumo por producto de TODO el rango, de mayor a menor. Sin limite: el grafico
        // recorta a TOP_PRODUCTOS_GRAFICO barras para poder dibujarse, el Excel se lleva la
        // lista entera. El numero no se repite aqui a proposito — si cambia, este
        // comentario no se queda mintiendo.
        $general = $this->consumoPorProducto($base)
            ->map(fn ($r) => [$r->nombre, $r->um, $r->total])->all();

        // Y el mismo desglose partido por mes, para las hojas siguientes.
        $porMes = $this->consumoPorProductoPorMes($base);

        // ── HOJA 1: CONSUMO GENERAL ─────────────────────────────────────────────
        $this->hojaDeConsumo($libro, 'GENERAL', 'CONSUMO GENERAL', $pieFiltros, $general);

        // ── UNA HOJA POR MES ────────────────────────────────────────────────────
        // Solo si el rango abarca MAS de un mes: filtrando "abril 2026" la hoja del mes
        // seria una copia exacta de la general, y el libro tendria dos veces lo mismo.
        if (count($porMes) > 1) {
            foreach ($porMes as $mes => $filas) {
                // Titulo de hoja = el propio mes (2026-04). Excel no admite ':' ni '/' en
                // los nombres de hoja y limita a 31 caracteres; 'YYYY-MM' cumple los dos.
                $this->hojaDeConsumo($libro, $mes, 'CONSUMO DE ' . $this->mesEnLetras($mes), $pieFiltros, $filas);
            }
        }

        $libro->setActiveSheetIndex(0);

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($libro, 'Xlsx');
        $writer->setPreCalculateFormulas(false);
        $tmp = tempnam(sys_get_temp_dir(), 'cdash_');
        $writer->save($tmp);

        return response()->download($tmp, 'Dashboard_Consumo_' . date('Y-m-d_H-i') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function consumoDashboard(Request $request)
    {
        // El dashboard es INDEPENDIENTE de los filtros generales del módulo
        // (búsqueda, frente, producto). Usa sus propios filtros: rango de fechas
        // (desde/hasta por día, YYYY-MM-DD) y categoría. Del almacén SÍ depende: el modal
        // manda id_almacen y consumoDashboardQuery acota a ese, para que cuadre con el
        // Historial de ese almacén (ver la nota alli).
        // Mide consumo REAL = movimientos TIPO 'SALIDA' menos lo devuelto (los
        // TRASPASO_SALIDA son movimientos internos entre almacenes, no consumo).

        // Rango Desde/Hasta → límites de fecha. Idiom centralizado (FUENTE ÚNICA) en
        // MovimientoInventario::expandirRangoMes, el mismo que usa scopePeriodo.
        [$desde, $hasta] = MovimientoInventario::expandirRangoMes(
            $request->input('desde'),
            $request->input('hasta')
        );

        $idsVisibles = Almacen::visiblesPara($request->user())->pluck('ID_ALMACEN');

        // Fábrica de query base: cada agregación necesita su propio builder (sum/count
        // ejecutan la consulta), por eso devolvemos uno nuevo en cada llamada.
        // IMPORTANTE: las columnas de movimientos van PREFIJADAS con
        // `movimientos_inventario.` — las queries top_productos/por_almacen hacen JOIN
        // con productos_inventario y almacenes, que tienen columnas homónimas (almacenes
        // también tiene TIPO e ID_ALMACEN) → sin prefijo, MySQL lanza error 1052 (ambiguo).
        // El armado del filtro vive en consumoDashboardQuery(): lo comparten este
        // dashboard y su exportacion a Excel, para que el archivo salga EXACTAMENTE con
        // lo que se ve en pantalla. Cada agregacion necesita su propio builder (sum/count
        // ejecutan la consulta), por eso es una fabrica y no una query suelta.
        $base = fn () => $this->consumoDashboardQuery($request, $idsVisibles, $desde, $hasta);

        // ── Consumo por mes ── (todos los meses del rango; sin filtro, últimos 12)
        $porMes = $this->consumoPorMes($base);
        if (!$desde && !$hasta) {
            $porMes = $porMes->slice(-12)->values();
        }
        // El mismo consumo partido por proyecto: con eso el gráfico apila cada mes. Se acota a
        // los meses que se van a dibujar (arriba se recortó a los últimos 12 sin filtro).
        $mesesGrafico = $porMes->pluck('mes')->all();
        $porMesFrente = $this->consumoPorMesFrente($base)
            ->filter(fn ($x) => in_array($x['mes'], $mesesGrafico, true))->values();

        // ── Top N productos mas consumidos (N = self::TOP_PRODUCTOS_GRAFICO) ────────────────────────────────────
        // Se enriquece con el nº de parte PRINCIPAL (+ alternos) y los EQUIPOS que
        // usan el filtro, para mostrarlos en el tooltip del gráfico (al pasar el mouse).
        $topRows = $this->consumoPorProducto($base, self::TOP_PRODUCTOS_GRAFICO);

        $idsTop = $topRows->pluck('id')->all();

        // Nº de parte por producto (principal primero).
        $partesPorProd = ProductoEquivalencia::whereIn('ID_PRODUCTO', $idsTop)
            ->orderByDesc('ES_PRINCIPAL')
            ->get(['ID_PRODUCTO', 'NUMERO_PARTE'])
            ->groupBy('ID_PRODUCTO');

        // Equipos VEHÍCULO (modelo_filtro) que usan cada filtro.
        $equiposPorProd = DB::table('modelo_filtro as mf')
            ->join('caracteristicas_modelo as cm', 'cm.ID_ESPEC', '=', 'mf.ID_ESPEC')
            ->whereIn('mf.ID_PRODUCTO', $idsTop)
            ->get(['mf.ID_PRODUCTO as id', 'mf.ID_ESPEC as espec', 'cm.TIPO', 'cm.MODELO'])
            ->groupBy('id');

        // Marca real por modelo (de los equipos de ese modelo).
        $especsTop = DB::table('modelo_filtro')->whereIn('ID_PRODUCTO', $idsTop)->pluck('ID_ESPEC');
        $marcaPorEspec = DB::table('equipos')
            ->whereIn('ID_ESPEC', $especsTop)->whereNotNull('ID_ESPEC')->whereNull('deleted_at')
            ->select('ID_ESPEC', 'MARCA', DB::raw('COUNT(*) as n'))
            ->groupBy('ID_ESPEC', 'MARCA')->orderByDesc('n')
            ->get()->groupBy('ID_ESPEC')->map(fn ($g) => $g->first()->MARCA);

        // Equipos AUXILIARES (generador/soldadora/compresor) que usan cada filtro.
        $auxPorProd = DB::table('auxiliar_filtro')
            ->whereIn('ID_PRODUCTO', $idsTop)
            ->get(['ID_PRODUCTO as id', 'TIPO', 'MARCA', 'MODELO'])
            ->groupBy('id');

        $topProductos = $topRows->map(function ($r) use ($partesPorProd, $equiposPorProd, $auxPorProd, $marcaPorEspec) {
            $pp = $partesPorProd->get($r->id);
            $partes = $pp ? $pp->pluck('NUMERO_PARTE')->take(8)->values()->all() : [];
            $eq = $equiposPorProd->get($r->id);
            $vehic = $eq ? $eq->map(function ($x) use ($marcaPorEspec) {
                $m = $marcaPorEspec->get($x->espec);
                return trim(($x->TIPO ? $x->TIPO.' ' : '').($m ? $m.' ' : '').$x->MODELO);
            }) : collect();
            $ax = $auxPorProd->get($r->id);
            $auxs = $ax ? $ax->map(fn ($x) => trim(str_replace('_', ' ', (string) $x->TIPO).' '.trim(((string) $x->MARCA).' '.((string) $x->MODELO)))) : collect();
            $equipos = collect($vehic)->concat($auxs)->filter()->unique()->take(8)->values()->all();
            return [
                'nombre'  => $r->nombre,
                'total'   => $r->total,
                'um'      => $r->um,
                'parte'   => $partes[0] ?? null,
                'partes'  => $partes,
                'equipos' => $equipos,
            ];
        })->values();

        // ── Consumo por almacén ─────────────────────────────────────────────────
        $porAlmacen = $this->consumoPorAlmacen($base);

        // Frentes de destino con consumo (para el filtro del panel avanzado). Independiente
        // de los filtros activos, para que el <select> siempre tenga todas las opciones.
        $frentesLista = DB::table('movimientos_inventario as m')
            ->join('frentes_trabajo as f', 'f.ID_FRENTE', '=', 'm.ID_FRENTE')
            ->where('m.TIPO', 'SALIDA')
            ->whereIn('m.ID_ALMACEN', $idsVisibles)
            ->whereNotNull('m.ID_FRENTE')
            ->distinct()->orderBy('f.NOMBRE_FRENTE')
            ->get(['f.ID_FRENTE as id', 'f.NOMBRE_FRENTE as nombre'])
            ->map(fn ($x) => ['id' => (int) $x->id, 'nombre' => \App\Casts\MojibakeFix::fix($x->nombre)]);

        return response()->json([
            'categorias'    => $this->categoriasDistintas()->values(),
            'frentes'       => $frentesLista,
            // Nombres (descripciones) DISTINTOS para las recomendaciones del filtro
            // "Descripción". Se envían SOLO cuando el modal los pide (con_productos=1, una
            // vez al abrir) para no re-transmitir el catálogo completo en cada cambio de
            // filtro; el front los cachea. MojibakeFix::fix porque pluck() no hidrata el cast.
            'productos'     => $request->boolean('con_productos')
                ? ProductoInventario::activos()->orderBy('NOMBRE')->distinct()->pluck('NOMBRE')
                    ->map(fn ($n) => \App\Casts\MojibakeFix::fix($n))->filter()->unique()->values()
                : null,
            'por_mes'       => $porMes,
            'por_mes_frente' => $porMesFrente,
            // Mes en curso con el reloj del SERVIDOR (el mismo que agrupa por_mes_frente),
            // no el del navegador: lo usa el ranking "Proyecto con mayor volumen de material despachado".
            'mes_actual'    => now()->format('Y-m'),
            'top_productos' => $topProductos,
            'por_almacen'   => $porAlmacen,
        ]);
    }

    /**
     * XLSX de la BITÁCORA de movimientos: exactamente las filas que el usuario está viendo,
     * porque los ids los resuelve la misma copia local que pinta la pantalla.
     */
    public function movimientosExport(Request $request)
    {
        $visiblesIds = Almacen::visiblesPara($request->user())->pluck('ID_ALMACEN');
        // Solo para nombrar el almacén en la cabecera: los filtros ya los aplicó la copia local.
        $this->resolverAlmacenPorDefecto($request, $visiblesIds);

        // Los movimientos que filtra la bitácora: el navegador los resuelve en su copia local y
        // manda sus ids en un solo campo separado por comas (ids[] se cortaría en
        // max_input_vars). Igual se acota a los almacenes que el usuario puede ver.
        $movs = MovimientoInventario::query()
            ->with(['producto:ID_PRODUCTO,CODIGO,NOMBRE,UM', 'almacen:ID_ALMACEN,NOMBRE', 'almacenContraparte:ID_ALMACEN,NOMBRE', 'frente:ID_FRENTE,NOMBRE_FRENTE'])
            ->whereIn('ID_MOVIMIENTO', IdsEnviados::leer($request->input('ids')))
            ->whereIn('ID_ALMACEN', $visiblesIds)
            ->orderByDesc('ID_MOVIMIENTO')   // el orden de la tabla (AlmacenLocal.movimientos)
            ->get();

        $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $hoja  = $libro->getActiveSheet();
        $hoja->setTitle('MOVIMIENTOS');

        $AZUL   = 'FF00004D';
        $SOLIDO = \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID;
        $CENTRO = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER;

        // Cabecera con los filtros aplicados: el archivo se explica solo cuando se comparte
        // por fuera del sistema (mismo criterio que el export del dashboard de consumo).
        $nombreAlmacen = ($request->filled('id_almacen') && $request->input('id_almacen') !== 'all')
            ? (Almacen::where('ID_ALMACEN', $request->integer('id_almacen'))->value('NOMBRE') ?: $request->input('id_almacen'))
            : 'Todos los visibles';
        $filtros = array_filter([
            'Almacén: ' . $nombreAlmacen,
            $request->filled('tipo') && $request->input('tipo') !== 'all'
                ? 'Tipo: ' . (self::TIPOS_BITACORA[$request->input('tipo')] ?? $request->input('tipo')) : null,
            // Producto elegido en una sugerencia o en el ranking (ids, sin texto de búsqueda).
            $request->filled('id_producto_in')
                ? 'Producto: ' . ProductoInventario::whereIn('ID_PRODUCTO', IdsEnviados::leer($request->input('id_producto_in')))
                    ->pluck('NOMBRE')->unique()->implode(' / ')
                : null,
            $request->filled('nota')   ? 'Nota: ' . $request->input('nota') : null,
            $request->filled('search') ? 'Búsqueda: ' . $request->input('search') : null,
            $request->filled('id_frente') && $request->input('id_frente') !== 'all'
                ? 'Frente: ' . (\App\Models\FrenteTrabajo::where('ID_FRENTE', $request->integer('id_frente'))->value('NOMBRE_FRENTE') ?: $request->input('id_frente')) : null,
            $request->filled('desde') ? 'Desde: ' . $request->input('desde') : null,
            $request->filled('hasta') ? 'Hasta: ' . $request->input('hasta') : null,
        ]);

        // Sin N° NOTA, REFERENCIA, SOLICITANTE, MOTIVO ni USUARIO: son el papeleo del
        // movimiento, no el movimiento. La bitácora que se comparte responde qué salió o
        // entró, cuánto y de dónde a dónde.
        //
        // Nada se pierde por quitarlos del archivo: en la pantalla, N° NOTA / REFERENCIA /
        // MOTIVO siguen en la columna "Ref", y el usuario sale al pasar el mouse por la
        // fila, en la burbuja .tooltip-bubble anclada a la celda Producto (no es un
        // atributo title: ver filasKardex en almacen_local.js). SOLICITANTE nunca estuvo en la
        // bitácora: vive en la vista de Notas y en el PDF de la nota de entrega.
        // SALDO DE = bolsa de la que se descontó cuando NO es la del frente al que se
        // entregó (apoyo entre proyectos elegido en «¿De qué proyecto sale?»).
        // En una DEVOLUCION es la bolsa a la que vuelve: la que había prestado el material.
        // Va como columna propia y no dentro de FRENTE: son dos datos distintos y mezclarlos
        // rompería cualquier tabla dinámica hecha sobre el export.
        $cols = ['FECHA', 'TIPO', 'CÓDIGO', 'PRODUCTO', 'UM', 'CANTIDAD', 'ANTERIOR', 'RESULTANTE',
                 'ALMACÉN', 'CONTRAPARTE', 'FRENTE', 'SALDO DE'];
        $ultima = 'L';   // 12 columnas

        // Nombres de las bolsas y qué filas son realmente un préstamo, en consultas por
        // lote (la misma regla que pinta el kardex en pantalla, AlmacenLocal).
        $nombreBolsa = MovimientoInventario::nombresDeBolsa($movs);
        $prestamos   = MovimientoInventario::prestamosPorMovimiento($movs);

        $hoja->setCellValue('A1', 'BITÁCORA DE MOVIMIENTOS');
        $hoja->mergeCells("A1:{$ultima}1");
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13)->getColor()->setARGB('FFFFFFFF');
        $hoja->getStyle('A1')->getFill()->setFillType($SOLIDO)->getStartColor()->setARGB($AZUL);
        $hoja->getStyle('A1')->getAlignment()->setHorizontal($CENTRO);

        $hoja->setCellValue('A2', implode('   ·   ', $filtros) . '   ·   ' . $movs->count() . ' movimiento(s)');
        $hoja->mergeCells("A2:{$ultima}2");
        $hoja->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setARGB('FF64748B');

        $hoja->fromArray($cols, null, 'A4');
        $hoja->getStyle("A4:{$ultima}4")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $hoja->getStyle("A4:{$ultima}4")->getFill()->setFillType($SOLIDO)->getStartColor()->setARGB($AZUL);

        // Ancho de cada columna = su texto más largo, medido aquí al escribir. setAutoSize()
        // hacía lo mismo al guardar, pero midiendo celda por celda: 2,4 s de los 6,8 s de la
        // bitácora entera (8.000 movimientos).
        $largos = array_map('mb_strlen', $cols);
        $fila = 5;
        foreach ($movs as $m) {
            $valores = [
                optional($m->FECHA)->format('d/m/Y H:i') ?: (string) $m->FECHA,
                $m->TIPO,
                $m->producto->CODIGO ?? '',
                $m->producto->NOMBRE ?? '',
                $m->producto->UM ?? '',
                (float) $m->CANTIDAD,
                (float) $m->CANTIDAD_ANTERIOR,
                (float) $m->CANTIDAD_RESULTANTE,
                $m->almacen->NOMBRE ?? '',
                $m->almacenContraparte->NOMBRE ?? '',
                $m->frente->NOMBRE_FRENTE ?? '',
                // Sin préstamo —el caso normal— la celda va vacía.
                ($b = $prestamos[$m->ID_MOVIMIENTO] ?? null) === null
                    ? ''
                    : InventarioService::rotuloBolsaPrestada($b, $nombreBolsa),
            ];
            $hoja->fromArray($valores, null, 'A' . $fila++);
            foreach ($valores as $i => $v) {
                $largos[$i] = max($largos[$i], mb_strlen((string) $v));
            }
        }

        foreach (range('A', $ultima) as $i => $c) {
            $hoja->getColumnDimension($c)->setWidth(min(80, round($largos[$i] * 1.1) + 2));
        }
        $hoja->freezePane('A5');

        $nombre = 'movimientos_' . now()->format('Y-m-d_Hi') . '.xlsx';
        return response()->streamDownload(function () use ($libro) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');
        }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * Exporta el inventario a XLSX (PhpSpreadsheet).
     *
     * Estructura del archivo (sigue el patrón de /admin/equipos):
     *  Fila 1-3 : logo (A1:B3) · título "COPIA DE INVENTARIO – <ALMACÉN>" (C1:E3) · EDICION/REV/FECHA (F1:..3)
     *  Fila 4   : "Exportado por: Sistema de Gestión …"
     *  Fila 5   : headers   [N°, CÓDIGO, DESCRIPCIÓN, UND, CATEGORÍA, STOCK (por almacén visible), TOTAL]
     *  Fila 6+  : datos
     *
     * Si el usuario filtró un almacén, sólo se exporta la columna de stock de ESE almacén
     * (sin TOTAL — el saldo es el mismo). Si no hay filtro, se exporta una columna STOCK por
     * cada almacén visible al usuario más una columna TOTAL a la derecha.
     * Solo se incluyen productos con saldo total > 0 (los de stock 0 o negativo se omiten),
     * salvo con incluir_cero=1 («Todo el catálogo» al pulsar el botón): ahí van todos los ids.
     */
    public function export(Request $request)
    {
        $almacenesVisibles = Almacen::visiblesPara($request->user())
            ->orderBy('TIPO')->orderBy('NOMBRE')
            ->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);

        if ($almacenesVisibles->isEmpty()) {
            return redirect()->back()->with('error', 'No hay almacenes visibles para exportar.');
        }

        // Determinar el almacén seleccionado (si lo hay) y su nombre para el título.
        $idAlmacenSel = $request->filled('id_almacen') && $request->input('id_almacen') !== 'all'
            ? $request->integer('id_almacen')
            : null;
        if ($idAlmacenSel !== null) {
            $this->assertPuedeVerAlmacen($request, $idAlmacenSel);
            $almacenSel = $almacenesVisibles->firstWhere('ID_ALMACEN', $idAlmacenSel);
            if (!$almacenSel) {
                return redirect()->back()->with('error', 'Almacén no accesible.');
            }
            $almacenesEnExport = collect([$almacenSel]);
            $tituloFrente = mb_strtoupper($almacenSel->NOMBRE);
        } else {
            $almacenesEnExport = $almacenesVisibles;
            $tituloFrente = 'GLOBAL';
        }

        // Productos a exportar = los que filtra la tabla: el navegador los resuelve en su copia
        // local (AlmacenLocal.idsInventario) y manda sus ids en un solo campo separado por comas
        // (como ids[] se cortaría en max_input_vars, 1000). El Excel va alfabético a propósito
        // (se lee y se filtra con Excel) y salta las filas en saldo 0 (a pedido del cliente),
        // salvo «Todo el catálogo» (incluir_cero).
        $conCero = $request->boolean('incluir_cero');
        $productos = ProductoInventario::whereIn('ID_PRODUCTO', IdsEnviados::leer($request->input('ids')))
            ->orderBy('NOMBRE')
            ->get(['ID_PRODUCTO', 'CODIGO', 'NOMBRE', 'UM', 'CATEGORIA']);

        // AGRUPADO por producto+almacén, no fila por fila: desde que el saldo se lleva por
        // proyecto, un producto tiene VARIAS filas dentro del mismo almacén. Recorrerlas
        // sueltas y asignar $stockMap[producto][almacen] hacía que la última pisara a las
        // anteriores, así que la columna del almacén exportaba el saldo de UN proyecto (o
        // un 0 de la fila base que crea asegurarStock) en vez del total. Mismo criterio de
        // agregación que la tabla del módulo y que el Consolidado.
        $stocks = AlmacenStock::query()
            ->whereIn('ID_ALMACEN', $almacenesEnExport->pluck('ID_ALMACEN'))
            ->groupBy('ID_ALMACEN', 'ID_PRODUCTO')
            ->selectRaw('ID_ALMACEN, ID_PRODUCTO, SUM(CANTIDAD) as CANTIDAD, MAX(CANTIDAD_MINIMA) as CANTIDAD_MINIMA')
            ->get();
        $stockMap = [];
        $minimoMap = [];
        // Filas a resaltar. Se llenan dentro del bucle de productos y se pintan DESPUÉS,
        // todas de una (ver el pintado por lotes tras el bucle).
        $filasBajoMinimo = [];
        $filasAlternas   = [];
        foreach ($stocks as $s) {
            $stockMap[$s->ID_PRODUCTO][$s->ID_ALMACEN] = (float) $s->CANTIDAD;
            // El mínimo se toma del primer almacén que lo tenga (cada par producto/almacén
            // tiene su mínimo). Ya NO se exporta como columna; solo se usa para resaltar en
            // amarillo las filas cuyo saldo total quede en o por debajo del mínimo.
            if (!isset($minimoMap[$s->ID_PRODUCTO]) && $s->CANTIDAD_MINIMA !== null) {
                $minimoMap[$s->ID_PRODUCTO] = (float) $s->CANTIDAD_MINIMA;
            }
        }

        // Construir el archivo.
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventario');

        $spreadsheet->getProperties()
            ->setCreator('Sistema de Gestión de Equipos Operacionales')
            ->setLastModifiedBy('Sistema de Gestión de Equipos Operacionales')
            ->setTitle('Copia de Inventario')
            ->setSubject('Exportación de Inventario - ' . $tituloFrente)
            ->setCompany('Constructora Vidalsa 27, C.A.');
        $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);

        // Layout: las primeras 5 columnas fijas (A..E = N°, CÓDIGO, DESCRIPCIÓN, UND, CATEGORÍA),
        // luego N columnas para los stocks por almacén, y si hay >1 almacén una columna TOTAL al final.
        // Usamos Coordinate::stringFromColumnIndex (1-indexed) en vez de range('A','Z') para no
        // quedarnos cortos si algún día hay >20 almacenes visibles (a partir de la 21 vendría AA, AB…).
        $col = fn (int $idx1) => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx1);
        $fixedCols = array_map($col, range(1, 5));            // A..E
        $almCount  = $almacenesEnExport->count();
        // Guard: range(6, 5) en PHP devuelve [6,5] (descendente). Si por algún motivo almCount=0,
        // stockCols debe quedar vacío en vez de ['F','E'].
        $stockCols = $almCount > 0 ? array_map($col, range(6, 5 + $almCount)) : [];
        $totalCol  = $almCount > 1 ? $col(6 + $almCount) : null;
        $lastCol   = $totalCol ?: ($stockCols ? end($stockCols) : 'E');

        // ── Encabezado: logo + título + meta ───────────────────────────────────
        foreach ([1, 2, 3] as $r) $sheet->getRowDimension($r)->setRowHeight(40);
        $sheet->mergeCells('A1:B3');
        $sheet->getStyle('A1:B3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFFFF');
        $this->insertarLogoCorporativo($sheet, ['A','B'], [1,2,3]);

        $sheet->mergeCells('C1:E3');
        $titleText = ($conCero ? "CATÁLOGO DE INVENTARIO\n" : "COPIA DE INVENTARIO\n")
            . ($idAlmacenSel ? 'FRENTE DE TRABAJO: "' . $tituloFrente . '"' : 'COPIA DE BASE DE DATOS DEL INVENTARIO');
        $sheet->setCellValue('C1', $titleText);
        $sheet->getStyle('C1')->getAlignment()->setWrapText(true);
        $sheet->getStyle('C1')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('C1')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
        $sheet->getStyle('C1')->getFont()->setBold(true)->setSize(14)->getColor()->setARGB(\PhpOffice\PhpSpreadsheet\Style\Color::COLOR_BLACK);
        $sheet->getStyle('C1:E3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFFFF');

        $sheet->mergeCells('F1:' . $lastCol . '1');
        $sheet->setCellValue('F1', 'EDICION: 1');
        $sheet->mergeCells('F2:' . $lastCol . '2');
        $sheet->setCellValue('F2', 'REVISION: 0');
        $sheet->mergeCells('F3:' . $lastCol . '3');
        $sheet->setCellValue('F3', 'FECHA: ' . date('d/m/Y'));
        foreach (['F1','F2','F3'] as $cell) {
            $sheet->getStyle($cell)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle($cell)->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
            $sheet->getStyle($cell)->getFont()->setBold(true)->setSize(11);
        }
        $sheet->getStyle('F1:' . $lastCol . '3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFFFF');

        $sheet->mergeCells('A4:' . $lastCol . '4');
        $sheet->setCellValue('A4', 'Exportado por: Sistema de Gestión de Equipos Operacionales — ' . optional($request->user())->NOMBRE_COMPLETO);
        $sheet->getStyle('A4:' . $lastCol . '4')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A4:' . $lastCol . '4')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle('A4:' . $lastCol . '4')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A4:' . $lastCol . '4')->getFont()->setItalic(true)->setSize(9)->getColor()->setARGB('FF333333');
        $sheet->getRowDimension(4)->setRowHeight(20);

        $sheet->getStyle('A1:' . $lastCol . '4')->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)
            ->getColor()->setARGB('FF000000');

        // ── Fila 5 — encabezados de tabla ──────────────────────────────────────
        $headers = ['N°', 'CÓDIGO', 'DESCRIPCIÓN DEL PRODUCTO', 'UND', 'CATEGORÍA'];
        // Cada columna de stock por almacén se titula simplemente "STOCK" (a pedido del
        // cliente). En la vista global se repite el encabezado por cada almacén; el TOTAL
        // al final consolida el saldo.
        $headers = array_merge($headers, array_fill(0, $almCount, 'STOCK'));
        if ($totalCol) $headers[] = 'TOTAL';

        $colMap = array_merge($fixedCols, $stockCols, $totalCol ? [$totalCol] : []);
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($colMap[$i] . '5', $h);
        }
        $sheet->getStyle('A5:' . $lastCol . '5')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A5:' . $lastCol . '5')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A5:' . $lastCol . '5')->getAlignment()->setWrapText(true);
        $sheet->getStyle('A5:' . $lastCol . '5')->getFont()->setBold(true)->setSize(10)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A5:' . $lastCol . '5')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FF1B365D');
        $sheet->getRowDimension(5)->setRowHeight(40);

        // Anchos de columna
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(16);
        $sheet->getColumnDimension('C')->setWidth(45);
        $sheet->getColumnDimension('D')->setWidth(8);
        $sheet->getColumnDimension('E')->setWidth(22);
        foreach ($stockCols as $col) $sheet->getColumnDimension($col)->setWidth(18);
        if ($totalCol) $sheet->getColumnDimension($totalCol)->setWidth(12);
        // Con un solo almacén, EDICION / REVISION / FECHA quedan en UNA columna: a 18 la
        // «FECHA: dd/mm/aaaa» (negrita 11) salía cortada. 23 la deja entera, una debajo de otra.
        if (!$totalCol && count($stockCols) === 1) $sheet->getColumnDimension($stockCols[0])->setWidth(23);

        // ── Filas de datos ────────────────────────────────────────────────────
        $rowNum = 6;
        $n = 1;
        foreach ($productos as $p) {
            $stocksFila = [];
            $total = 0.0;
            foreach ($almacenesEnExport as $a) {
                $v = $stockMap[$p->ID_PRODUCTO][$a->ID_ALMACEN] ?? 0.0;
                $stocksFila[] = $v;
                $total += $v;
            }

            // Solo se exportan productos con saldo positivo: si el stock total es 0 o
            // negativo, la fila se omite (a pedido del cliente). El mínimo se sigue
            // calculando para resaltar las filas bajo mínimo, aunque su columna ya no
            // se muestre en el archivo.
            // «Todo el catálogo» (incluir_cero, 22-12-2026): el usuario lo elige al pulsar el
            // botón y trae también las descripciones sin saldo.
            if ($total <= 0 && !$conCero) {
                continue;
            }

            $minimo = $minimoMap[$p->ID_PRODUCTO] ?? null;

            $sheet->setCellValue('A' . $rowNum, $n);
            $sheet->setCellValue('B' . $rowNum, $p->CODIGO ?? '');
            $sheet->setCellValue('C' . $rowNum, $p->NOMBRE ?? '');
            $sheet->setCellValue('D' . $rowNum, $p->UM ?? '');
            $sheet->setCellValue('E' . $rowNum, $p->CATEGORIA ?? '');

            foreach ($stocksFila as $i => $v) {
                $sheet->setCellValue($stockCols[$i] . $rowNum, $v);
            }
            if ($totalCol) {
                $sheet->setCellValue($totalCol . $rowNum, $total);
            }

            // Solo se ANOTA de qué color va la fila; el relleno se aplica en bloque al
            // salir del bucle. getStyle() construye el objeto de estilo de un rango y es
            // caro: llamarlo una vez por fila costaba ~400 ms con el catálogo completo,
            // más de un tercio de todo el export. Ver el pintado más abajo.
            if ($minimo !== null && $total <= $minimo) {
                $filasBajoMinimo[] = $rowNum;
            } elseif ($rowNum % 2 === 0) {
                $filasAlternas[] = $rowNum;
            }

            $rowNum++;
            $n++;
        }

        if ($rowNum > 6) {
            $ultimaFila = $rowNum - 1;

            // ── Relleno de filas — PRIMERO y por lotes (rellenarFilas): copia el estilo entero,
            // así que va antes de las alineaciones y la negrita de abajo, que se suman encima.
            $this->rellenarFilas($sheet, $filasAlternas,   $lastCol, 'FFF8FAFC');   // gris muy claro alternado
            $this->rellenarFilas($sheet, $filasBajoMinimo, $lastCol, 'FFFEF3C7');   // amarillo suave: saldo en o bajo el mínimo

            // ── Estilos por COLUMNA — UNA pasada, no celda-por-celda ───────────
            // getStyle() es costoso en PhpSpreadsheet; aplicarlo por rango de
            // columna completo (en vez de ~7 llamadas por fila dentro del loop)
            // acelera mucho la exportación cuando hay cientos de productos.
            foreach (['A', 'B', 'D'] as $c) {
                $sheet->getStyle($c . '6:' . $c . $ultimaFila)->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            }
            foreach (array_merge($stockCols, $totalCol ? [$totalCol] : []) as $c) {
                $sheet->getStyle($c . '6:' . $c . $ultimaFila)->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
            }
            if ($totalCol) {
                $sheet->getStyle($totalCol . '6:' . $totalCol . $ultimaFila)->getFont()->setBold(true);
            }

            // Bordes a toda la zona de datos.
            $sheet->getStyle('A5:' . $lastCol . $ultimaFila)->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)
                ->getColor()->setARGB('FFCBD5E0');
        } else {
            $sheet->setCellValue('A6', 'Sin productos para exportar.');
            $sheet->mergeCells('A6:' . $lastCol . '6');
            $sheet->getStyle('A6')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        }

        // Freeze panes (header + columna N°/CÓDIGO).
        $sheet->freezePane('C6');

        // Salida.
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        // No hay fórmulas en la hoja (TOTAL se calcula en PHP) — saltar el pase de
        // pre-cálculo de fórmulas ahorra tiempo de escritura.
        $writer->setPreCalculateFormulas(false);
        $tempFile = tempnam(sys_get_temp_dir(), 'inv_');
        $writer->save($tempFile);

        $fileName = ($conCero ? 'Catalogo_Inventario_' : 'Copia_Inventario_') . str_replace([' ', '/'], '_', $tituloFrente) . '_' . date('Y-m-d_H-i') . '.xlsx';

        return response()->download($tempFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Una Auditoría hecha SIN internet sube cuando vuelve la red, quizás horas después. El
     * conteo físico valía para el saldo que la pantalla mostraba en ese momento: si mientras
     * tanto alguien registró otra salida o entrada, dejar el saldo en lo contado se comería
     * ese movimiento sin aviso. Se rechaza (queda en rojo en la bandeja) para volver a contar.
     * Con internet no aplica: el conteo es de ahora y manda sobre el sistema.
     *
     * @param float $actual saldo actual, ya bloqueado
     */
    private function comprobarSaldoVisto(array $data, array $linea, float $actual): void
    {
        if (empty($data['en_diferido']) || !isset($linea['saldo_visto'])) {
            return;
        }
        $visto  = (float) $linea['saldo_visto'];
        if (abs($actual - $visto) >= InventarioService::EPS) {
            throw new \InvalidArgumentException(
                'Mientras esta auditoría esperaba sin internet el saldo cambió (de ' . $visto . ' a ' . $actual . '): vuelve a contar.'
            );
        }
    }

    /**
     * Registra un MOVIMIENTO con varias líneas — un "documento" de inventario al
     * estilo de un ERP de tienda: ENTRADA / SALIDA / AJUSTE con N productos, todo
     * en UNA transacción (si una línea falla, no se aplica nada).
     *
     * **Salida unificada**: cuando tipo=SALIDA se acepta `id_frente_destino` (alias
     * `id_frente`). El backend decide automáticamente:
     *   - si el frente destino comparte el almacén origen → SALIDA pura (consumo).
     *   - si el frente destino tiene un almacén DISTINTO → crea un Traspaso, lo envía
     *     (TraspasoService::enviar) y le estampa el mismo NUMERO_NOTA al movimiento
     *     TRASPASO_SALIDA. Así ambos casos generan el PDF de la Nota de Entrega.
     *
     * Body:
     *  - tipo                : ENTRADA | SALIDA | AJUSTE
     *  - id_almacen          : almacén origen del movimiento
     *  - fecha, referencia, motivo, notas : opcionales
     *  - id_frente / id_frente_destino : opcional (SALIDA: frente destino del producto;
     *                          en ENTRADA / AJUSTE se ignora salvo autollenado).
     *  - permitir_negativo   : opcional (sólo super.admin) — se aplica SOLO a AJUSTE. En SALIDA
     *                          se ignora: una salida nunca puede dejar el saldo negativo.
     *  - lineas              : [{ id_producto, cantidad }, ...]   (>= 1)
     *                          en AJUSTE, "cantidad" es el SALDO OBJETIVO de ese producto.
     */
    public function registrarMovimientoLote(Request $request)
    {
        // Permiso: todo movimiento de inventario (ENTRADA/SALIDA/AJUSTE y la rama
        // TRASPASO) exige la clave 'almacen.movimiento'. Se valida aqui — y no por
        // middleware `can:` — para notificar al usuario CUAL clave le falta. El flujo
        // "Registrar entrada" de recepcion/nueva consume este endpoint via fetch y
        // muestra res.b.message como toast; misma forma de respuesta que el handler
        // global de AuthorizationException (success/forbidden/message).
        if ($error = $this->errorSinPermisoMovimiento($request)) {
            return $error;
        }

        $tipos = ['ENTRADA', 'SALIDA', 'AJUSTE'];

        $data = $request->validate([
            'tipo'                 => ['required', Rule::in($tipos)],
            'id_almacen'           => 'required|integer|exists:almacenes,ID_ALMACEN',
            'fecha'                => 'nullable|date',
            'id_frente'            => 'nullable|integer|exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL',
            // Alias del frente destino para el flujo unificado de SALIDA. El frontend lo
            // manda como `id_frente_destino`; si solo viene `id_frente` lo usamos también.
            // Que esté ACTIVO se mira abajo (rama SALIDA), con cualquiera de los dos nombres.
            'id_frente_destino'    => 'nullable|integer|exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL',
            // Almacén destino EXPLÍCITO de la salida a otro proyecto. Solo hace falta
            // cuando el frente destino está asignado a más de un almacén PROYECTO y por
            // tanto no se puede deducir; el formulario lo pregunta en ese caso.
            'id_almacen_destino'   => 'nullable|integer|exists:almacenes,ID_ALMACEN',
            'referencia'           => 'nullable|string|max:100',
            // Los campos de la Nota de Entrega de Materiales (SALIDA y su variante "salida hacia
            // otro proyecto", que internamente crea un Traspaso) van en reglasNotaSalida().
            'notas'                => 'nullable|string',
            'permitir_negativo'    => 'nullable|boolean',
            'lineas'               => 'required|array|min:1',
            'lineas.*.id_producto'  => 'required|integer|exists:productos_inventario,ID_PRODUCTO',
            'lineas.*.cantidad'     => 'required|numeric',
            // Nº de parte específico entregado (filtros) — opcional y por línea.
            'lineas.*.numero_parte' => 'nullable|string|max:100',
            // Bolsa de la que sale ESTA línea, elegida en el modal de proyecto al seleccionar su fila.
            // Sin `exists` a propósito: 0 es la bolsa común, que no es un frente. Que sea una
            // bolsa REAL de este almacén lo comprueba bolsaOrigenElegida().
            'lineas.*.id_frente_saldo' => 'nullable|integer|min:0',
            // Destino de ESE renglón (columna DESTINO de la nota horizontal). Texto libre.
            'lineas.*.destino'      => 'nullable|string|max:150',
            // AJUSTE que esperó en la bandeja sin internet (bandeja.js · marcarDiferido): el
            // saldo que la pantalla mostraba al contar. Ver comprobarSaldoVisto().
            'en_diferido'           => 'nullable|boolean',
            'lineas.*.saldo_visto'  => 'nullable|numeric',
        ] + $this->reglasNotaSalida());
        $data = $this->solicitanteEsQuienRecibe($data);

        $this->assertPuedeVerAlmacen($request, (int) $data['id_almacen']);

        // El almacén del lote (origen si es SALIDA, destino si es ENTRADA) con sus frentes:
        // lo necesitan la bolsa que eligió cada línea de la SALIDA y la exigencia de proyecto
        // de la ENTRADA. Se carga UNA vez porque las dos ramas preguntan lo mismo —qué frentes
        // tiene— y antes cada una hacía su propia consulta.
        $almacenLote = Almacen::with('frentes:ID_FRENTE')->find((int) $data['id_almacen']);

        // Bolsa elegida a mano en cada línea (`bolsa_salida`). Solo tiene sentido en SALIDA: en
        // una ENTRADA el proyecto que recibe ya lo dice `id_frente`, y un AJUSTE es del
        // almacén. Se resuelve AQUÍ, una vez, y no dentro del bucle de la transacción: si una
        // línea trae una bolsa ajena al almacén, la salida se rechaza ANTES de escribir nada.
        //
        // Es POR LÍNEA: el modal «¿De qué proyecto sale?» deja sacar el mismo producto de
        // varios proyectos a la vez, y llega como una línea por proyecto con su cantidad.
        // $bolsasPorProducto ([ID_PRODUCTO => [bolsa => bolsa]], la forma de previewSalidaPdf)
        // es lo que necesita el traspaso, que lleva un solo proyecto por producto.
        $bolsasPorProducto = [];
        $sinEleccion       = [];   // [ID_PRODUCTO => true]: alguna línea suya no eligió proyecto
        if ($data['tipo'] === 'SALIDA') {
            foreach ($data['lineas'] as $i => $linea) {
                $bolsa = $this->bolsaOrigenElegida($almacenLote, $linea['id_frente_saldo'] ?? null);
                if ($bolsa !== null) {
                    $data['lineas'][$i]['bolsa_salida'] = $bolsa;
                    $bolsasPorProducto[(int) $linea['id_producto']][$bolsa] = $bolsa;
                } else {
                    $sinEleccion[(int) $linea['id_producto']] = true;
                }
            }
        }

        // AJUSTE (Auditoría) en un almacén que separa por proyecto: el conteo físico es de UNA
        // bolsa —cada proyecto guarda su material aparte—, así que cada línea dice de cuál. Sin
        // eso el ajuste caía en la bolsa común con el total del almacén y descuadraba los
        // proyectos. Es POR LÍNEA: una auditoría puede contar varios proyectos del mismo
        // producto. Se resuelve aquí, antes de escribir nada.
        if ($data['tipo'] === 'AJUSTE' && ($almacenLote?->separaPorProyecto() ?? false)) {
            foreach ($data['lineas'] as $i => $linea) {
                if (!isset($linea['id_frente_saldo'])) {
                    $error = 'Este almacén lleva el inventario por proyecto: indica de qué proyecto es el conteo.';
                    return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
                }
                $data['lineas'][$i]['bolsa_ajuste'] = $this->bolsaOrigenElegida($almacenLote, $linea['id_frente_saldo']);
            }
        }

        // Destino escrito por renglón (nota HORIZONTAL), [ID_PRODUCTO => texto]. Viaja en
        // $data para que lo lean las dos ramas: la salida en el mismo almacén y el traspaso.
        // Solo SALIDA: una entrada o un ajuste no imprimen nota.
        $data['destino_por_producto'] = $data['tipo'] === 'SALIDA' ? $this->destinosPorProducto($data['lineas']) : [];
        // Nº de parte (equivalencia) elegido por renglón, [ID_PRODUCTO => número]: también para el
        // traspaso, que la Nota (vista previa, PDF y papel sin internet) lo imprime igual.
        $data['parte_por_producto'] = $data['tipo'] === 'SALIDA' ? $this->partesPorProducto($data['lineas']) : [];

        // ── Rama "Salida a otro proyecto" ───────────────────────────────────────
        // Si tipo=SALIDA + frente destino con almacén distinto al origen → delegamos
        // al TraspasoService (crea borrador + envía + asigna NUMERO_NOTA), de modo que
        // el flujo termine con PDF Nota de Entrega igual que una SALIDA pura.
        if ($data['tipo'] === 'SALIDA') {
            $idFrenteDest = $data['id_frente_destino'] ?? $data['id_frente'] ?? null;
            // Solo a un proyecto ACTIVO (el desplegable solo ofrece esos), con CUALQUIERA de los
            // dos nombres: el destino decide el traspaso y id_frente el proyecto del movimiento.
            // Menos la que trae número apartado (la que pasó por la bandeja): su Nota ya está
            // impresa y firmada; rechazarla al subir dejaría ese papel sin registro si entre
            // medias finalizaron el proyecto.
            $frentesPedidos = array_unique(array_filter([$data['id_frente_destino'] ?? null, $data['id_frente'] ?? null]));
            if ($frentesPedidos && empty($data['numero_nota_reservado'])
                && \App\Models\FrenteTrabajo::whereKey($frentesPedidos)->where('ESTATUS_FRENTE', 'ACTIVO')->count() !== count($frentesPedidos)) {
                return response()->json(['message' => __('validation.custom.id_frente_destino.exists')], 422);
            }
            $idAlmDestino = null;
            if ($idFrenteDest) {
                $idAlmDestino = $this->almacenDestinoDeSalida($data, (int) $idFrenteDest);
                if ($idAlmDestino instanceof \Illuminate\Http\JsonResponse) {
                    return $idAlmDestino;
                }
            }
            if ($idAlmDestino !== null) {
                // SALIDA hacia un almacén distinto → vía traspaso.
                if ($error = $this->errorRepartoEnTraspaso($bolsasPorProducto, $sinEleccion)) {
                    return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
                }
                // La misma regla del Nº de parte que la salida en el almacén (y que la vista previa).
                if ($error = $this->errorNumeroParte($data['lineas'])) {
                    return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
                }
                // Sin reparto, cada producto tiene una sola bolsa: [ID_PRODUCTO => bolsa].
                return $this->registrarSalidaViaTraspaso(
                    $request,
                    $data,
                    (int) $idFrenteDest,
                    $idAlmDestino,
                    array_map(fn ($b) => reset($b), $bolsasPorProducto),
                );
            }
            // 0 almacenes distintos → es consumo en el almacén actual (cae al flujo normal).
        }

        // Resolución del frente del movimiento:
        //   - SALIDA  → el usuario elige el frente que CONSUME el producto (proyecto destino).
        //   - ENTRADA/AJUSTE en almacén PROYECTO con UN único frente asociado → autollenamos
        //     con ese frente para que el movimiento aparezca atribuido al proyecto correcto
        //     en la bitácora (de lo contrario quedaba NULL y la columna "Destino" se veía
        //     vacía aunque el almacén perteneciera a un frente claro).
        //   - AJUSTE en almacén GENERAL o PROYECTO multi-frente, o ENTRADA en GENERAL → queda
        //     NULL (el movimiento es "del almacén" sin proyecto específico).
        //   - ENTRADA en PROYECTO multi-frente → el proyecto es obligatorio (bloque de abajo).
        // El frente del movimiento se acepta como `id_frente` o `id_frente_destino` (el
        // formulario unificado de salida envía el segundo; clientes externos pueden mandar
        // cualquiera de los dos). Esto evita atribuir mal el movimiento cuando solo viene
        // el alias.
        $idFrenteRequest = $data['id_frente'] ?? $data['id_frente_destino'] ?? null;
        if ($data['tipo'] === 'SALIDA') {
            $idFrente = $idFrenteRequest;
        } else {
            $idFrente = $idFrenteRequest ?? $this->frenteImplicitoDelAlmacen((int) $data['id_almacen']);
        }

        // ── ENTRADA en un almacén que separa por proyecto: el proyecto es OBLIGATORIO ──
        // El saldo se guarda por proyecto (almacen_stock lleva ID_FRENTE): no se adivina a
        // cuál entra, porque tomar uno cualquiera ensuciaría el saldo de un proyecto ajeno.
        // Se exige aquí, en el backend, y no solo en el formulario: es el punto por el que
        // pasan las vías de entrada (compra directa, Entrada por ODC y cualquier cliente
        // externo). La única excepción es "Registrar y despachar" de la recepción
        // (registrarRecepcionConDespacho): ese material no se queda, así que si el proyecto
        // destino no es de este almacén entra y sale por la bolsa común. Se valida además que el frente sea REALMENTE de este
        // almacén, para que un id inventado no meta stock en un proyecto que no le toca.
        if ($data['tipo'] === 'ENTRADA' && $almacenLote && $almacenLote->separaPorProyecto()) {
            if (!$idFrente) {
                return response()->json([
                    'message' => 'Indica el proyecto que recibe el material: «' . $almacenLote->NOMBRE . '» maneja el inventario separado por proyecto.',
                    'errors'  => ['id_frente' => ['El proyecto que recibe el material es obligatorio en este almacén.']],
                ], 422);
            }
            if (!$almacenLote->frentes->contains('ID_FRENTE', (int) $idFrente)) {
                return response()->json([
                    'message' => 'El proyecto indicado no pertenece al almacén «' . $almacenLote->NOMBRE . '».',
                    'errors'  => ['id_frente' => ['El proyecto no pertenece a este almacén.']],
                ], 422);
            }
        }

        // Los campos de la Nota de Entrega solo se preservan en SALIDA. Para ENTRADA/AJUSTE se ignoran
        // (quedarían NULL en BD de todas formas, pero los limpiamos para que el opts esté coherente).
        $esSalida = $data['tipo'] === 'SALIDA';
        if ($esSalida && ($error = $this->errorNumeroParte($data['lineas']))) {
            return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
        }

        $opts = [
            'fecha'             => $data['fecha'] ?? null,
            'id_frente'         => $idFrente,
            'referencia'        => $data['referencia'] ?? null,
            'motivo'            => $data['motivo'] ?? null,
            'notas'             => $data['notas'] ?? null,
            'id_usuario'        => optional($request->user())->ID_USUARIO,
            // Una SALIDA NUNCA puede dejar el saldo en negativo — ni siquiera super.admin: no se
            // entrega material que no existe físicamente (regla del cliente, coherente con la
            // vista previa de la Nota). El bypass permitir_negativo se conserva SOLO para AJUSTE
            // (conteo físico / corrección), donde un objetivo negativo puede ser legítimo.
            'permitir_negativo' => $data['tipo'] !== 'SALIDA'
                && $request->boolean('permitir_negativo')
                && $request->user()->can('super.admin'),
        ];
        // Los datos de la Nota (contrato, RQ, solicitante, departamento) y el vehículo y el
        // chofer: solo en SALIDA.
        $opts += $this->datosNotaSalida($esSalida ? $data : []);
        $transporte = $esSalida ? $this->logistica->transporteDe($data) : [];
        $opts += $transporte;
        // Aquí ya no hay traspaso (esa rama salió arriba): es consumo, y si el proyecto es de
        // este almacén la nota vertical va sin el bloque del transporte.
        $opts['consumo_interno'] = $esSalida && $this->esConsumoInterno($almacenLote, $idFrente);

        try {
            // En SALIDA generamos el NUMERO_NOTA (NE-YYYY-NNNN) DENTRO de la transacción
            // y lo estampamos en los movimientos de su nota para identificar la Nota de
            // Entrega. Permite reimprimir/eliminar la nota completa por código desde
            // /admin/almacen/movimientos. Con más de TandasNota::RENGLONES renglones son
            // varias notas, una por tanda y cada una con su número: [renglón => número].
            // Si choca con otra operación simultánea (InnoDB 1213) se repite entera: todo lo de
            // dentro sale de la base, y el número de nota también se deshace.
            $result = DB::transaction(function () use ($data, $opts) {
                $numeroDelRenglon = [];
                $numeros = [];
                if ($data['tipo'] === 'SALIDA') {
                    $tandas  = TandasNota::partir($data['lineas']);
                    $numeros = NotasReservadas::tomarVarias(count($tandas), $data, $opts['id_usuario']);
                    foreach ($tandas as $i => $tanda) {
                        foreach ($tanda as $linea) {
                            $numeroDelRenglon[TandasNota::renglon($linea)] = $numeros[$i];
                        }
                    }
                }
                $ids = [];

                // ── ORDEN DE BLOQUEO: siempre por ID_PRODUCTO ─────────────────────────────
                // Cada línea bloquea la fila de `almacen_stock` de su producto
                // (InventarioService: lockForUpdate). Si dos personas del MISMO almacén
                // despachan los MISMOS productos en orden distinto —cosa normal, el orden lo
                // pone la pantalla— una toma A y espera B mientras la otra toma B y espera A:
                // InnoDB corta con "1213 Deadlock found" y una de las dos salidas se cae.
                // Reproducido: 3 de 3 intentos se trababan; ordenando, 10 de 10 pasan.
                //
                // Recorrer SIEMPRE en el mismo orden hace imposible ese cruce: la segunda
                // petición simplemente espera. No cambia lo que se guarda —el orden de las
                // líneas no altera saldos ni movimientos— y la nota se sigue imprimiendo
                // ordenada por su propio criterio (ver buscarMovimientosDeNota).
                $lineasOrdenadas = $data['lineas'];
                usort($lineasOrdenadas, fn ($a, $b) => (int) $a['id_producto'] <=> (int) $b['id_producto']);
                // Los productos de una vez (no uno por renglón): solo su ficha, no el saldo.
                $this->inventario->precargarProductos(array_column($lineasOrdenadas, 'id_producto'));

                foreach ($lineasOrdenadas as $linea) {
                    $idProducto = (int) $linea['id_producto'];
                    $cantidad   = (float) $linea['cantidad'];
                    // Nº de parte específico entregado — es POR LÍNEA (cada filtro puede llevar
                    // una equivalencia distinta), por eso se mezcla aquí y no en $opts global.
                    $optsLinea = $opts;
                    if ($data['tipo'] === 'SALIDA') {
                        $optsLinea['numero_nota'] = $numeroDelRenglon[TandasNota::renglon($linea)];
                    }
                    if ($data['tipo'] === 'SALIDA' && !empty($linea['numero_parte'])) {
                        $optsLinea['numero_parte'] = trim((string) $linea['numero_parte']);
                    }
                    if (isset($data['destino_por_producto'][$idProducto])) {
                        $optsLinea['destino_item'] = $data['destino_por_producto'][$idProducto];
                    }
                    // De qué bolsa se descuenta ESTA línea. Viaja en la misma clave que usa la
                    // cascada por dentro (_frente_saldo) porque es exactamente el mismo dato.
                    // Solo se pone si la línea eligió: la clave se lee con array_key_exists, así
                    // que mandarla en null significaría "bolsa común" en vez de "no eligió".
                    if (isset($linea['bolsa_salida'])) {
                        $optsLinea['_frente_saldo'] = $linea['bolsa_salida'];
                    }
                    // Auditoría de un proyecto: ajusta SU bolsa y el kardex lo nombra (la común, sin proyecto).
                    if (isset($linea['bolsa_ajuste'])) {
                        $optsLinea['_frente_saldo'] = $linea['bolsa_ajuste'];
                        $optsLinea['id_frente']     = $linea['bolsa_ajuste'] ?: null;
                        // La pantalla manda TODO lo contado (su copia puede ir atrás del servidor),
                        // así que la bolsa que ya está en ese saldo se salta aquí, con el saldo real
                        // y bloqueado: un ajuste sin diferencia no se registra y tumbaría el lote.
                        $actual = (float) AlmacenStock::where('ID_ALMACEN', (int) $data['id_almacen'])
                            ->where('ID_PRODUCTO', $idProducto)->where('ID_FRENTE', $linea['bolsa_ajuste'])
                            ->lockForUpdate()->value('CANTIDAD');
                        // Si ya coincide con lo contado no hay nada que pisar: se salta antes de
                        // mirar el saldo visto (si no, rechazaba un conteo que ya era correcto).
                        if (abs($actual - $cantidad) < InventarioService::EPS) {
                            continue;
                        }
                        // Material «sin asignar»: se puede contar a la baja (lo que ya hay), pero no
                        // subir: en un almacén que separa por proyecto no entra material sin proyecto.
                        // Si quedó en negativo (salida con permitir_negativo), sí se lleva hasta 0.
                        if ((int) $linea['bolsa_ajuste'] === InventarioService::FRENTE_BOLSA_COMUN
                            && $cantidad > max($actual, 0) + InventarioService::EPS) {
                            throw new \InvalidArgumentException(
                                'Este almacén lleva el inventario por proyecto: el material que sobra cuéntalo en el proyecto al que pertenece, no en «sin asignar».'
                            );
                        }
                        $this->comprobarSaldoVisto($data, $linea, $actual);
                    }

                    if ($data['tipo'] === 'AJUSTE' && !array_key_exists('bolsa_ajuste', $linea) && !empty($data['en_diferido'])) {
                        $actual = (float) AlmacenStock::where('ID_ALMACEN', (int) $data['id_almacen'])
                            ->where('ID_PRODUCTO', $idProducto)->lockForUpdate()->sum('CANTIDAD');
                        // Lo contado sin internet ya es el saldo de hoy: nada que ajustar ni que
                        // rechazar (como la bolsa de arriba).
                        if (abs($actual - $cantidad) < InventarioService::EPS) {
                            continue;
                        }
                        $this->comprobarSaldoVisto($data, $linea, $actual);
                    }

                    $mov = match ($data['tipo']) {
                        'ENTRADA' => $this->inventario->registrarEntrada((int) $data['id_almacen'], $idProducto, $cantidad, $optsLinea),
                        'SALIDA'  => $this->inventario->registrarSalida((int) $data['id_almacen'], $idProducto, $cantidad, $optsLinea),
                        'AJUSTE'  => $this->inventario->registrarAjuste((int) $data['id_almacen'], $idProducto, $cantidad, $optsLinea),
                    };
                    $ids[] = $mov->ID_MOVIMIENTO;
                }
                if (!$ids) {
                    // Una Auditoría que esperó sin internet y al subir ya coincide: hecha (si se
                    // rechazara, «Reintentar» la volvería a rechazar siempre).
                    if (!empty($data['en_diferido'])) {
                        return ['ids' => [], 'numeros' => [], 'ya_coincidia' => true];
                    }
                    throw new \InvalidArgumentException('El conteo coincide con el sistema: no hay nada que ajustar.');
                }
                return ['ids' => $ids, 'numeros' => $numeros];
            }, InventarioService::INTENTOS);
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        // Productos DISTINTOS: una auditoría por proyecto manda varias líneas del mismo producto.
        $n = count(array_unique(array_map(fn ($l) => (int) $l['id_producto'], $data['lineas'])));
        // Etiqueta visible en el toast: usa el rename de UI (AJUSTE → "Auditoría")
        // para que el mensaje sea coherente con el modal "Auditoría de Inventario"
        // y la pill del kardex. El TIPO en BD se mantiene como AJUSTE.
        $etiqueta = [
            'ENTRADA' => 'Entrada registrada',
            'SALIDA'  => 'Salida registrada',
            'AJUSTE'  => 'Auditoría registrada',
        ][$data['tipo']] ?? 'Movimiento registrado';

        $payload = ['message' => !empty($result['ya_coincidia'])
            ? 'Auditoría: el saldo ya coincidía con lo contado, no hubo que ajustar.'
            : "{$etiqueta} ({$n} producto" . ($n === 1 ? '' : 's') . ')'];
        // Sólo en SALIDA devolvemos las Notas de Entrega (conNotas): el frontend las descarga.
        if ($data['tipo'] === 'SALIDA') {
            $this->recordarTransporte((int) $data['id_almacen'], $transporte);
            $payload = $this->conNotas($payload, $result['numeros']);
        }

        return response()->json($payload, 201);
    }

    /**
     * Rama de "Salida hacia otro proyecto": crea un Traspaso (BORRADOR), reemplaza
     * sus líneas y lo envía en una sola transacción. Estampa la Nota de Entrega
     * (NUMERO_NOTA + contrato/RQ/solicitante/dpto) en los movimientos TRASPASO_SALIDA
     * para que sea reimprimible desde la bitácora, idéntico a una SALIDA pura.
     *
     * $bolsaPorProducto son las bolsas elegidas en el modal de proyecto de cada fila, [ID_PRODUCTO =>
     * bolsa]; los productos que no aparecen van en automático (la del destino, como siempre).
     * Esta rama las necesita tanto como la SALIDA pura: el material sigue saliendo del almacén
     * de origen, y de qué proyecto se descuenta es la misma decisión.
     *
     * Devuelve la misma forma de respuesta que SALIDA: { message, nota_url, numero_nota }.
     */
    private function registrarSalidaViaTraspaso(Request $request, array $data, int $idFrenteDestino, int $idAlmacenDestino, array $bolsaPorProducto = []): \Illuminate\Http\JsonResponse
    {
        $idUsuario  = optional($request->user())->ID_USUARIO;
        $transporte = $this->logistica->transporteDe($data);

        try {
            $resultado = $this->enviarEnTraspasos($data, $idFrenteDestino, $idAlmacenDestino, $idUsuario, $data['lineas'], $bolsaPorProducto, $transporte);
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        $this->recordarTransporte((int) $data['id_almacen'], $transporte);

        $n = count($data['lineas']);
        return response()->json($this->conNotas([
            // Texto plano: showToast (uicomponents.js) pinta el message con textContent.
            'message'         => "Salida hacia otro proyecto enviada ({$n} producto" . ($n === 1 ? '' : 's') . '), pendiente de recepción.',
            'numero_traspaso' => $resultado['traspasos'][0],
        ], $resultado['numeros'], $resultado['traspasos']), 201);
    }

    /**
     * "Registrar y despachar" de la pantalla Recepción de materiales.
     *
     * Mucho de lo que llega no se queda: llega de la compra y sale de una vez al proyecto.
     * Lo ofrecen la Entrada por ODC (almacén general) y el menú Acciones de la bandeja
     * (almacenes de proyecto), y hace las dos cosas con lo capturado, en UNA transacción:
     *
     *   1. La ENTRADA de todas las líneas.
     *   2. La SALIDA de todo al proyecto elegido, con su NOTA DE ENTREGA (NE-AAAA-NNNN): los
     *      mismos datos que pide la salida del módulo de Stock (formulario compartido
     *      partials/salida_nota_campos), el mismo formato del almacén (vertical u
     *      horizontal) y el mismo camino: consumo si el proyecto se atiende desde este
     *      almacén, traspaso enviado si tiene almacén propio.
     *
     * Si algo falla no queda nada a medias. Lo despachado sale de la MISMA bolsa a la que
     * acaba de entrar: material comprado para un proyecto no se descuenta del saldo de otro.
     *
     * "Registrar entrada" (lo de siempre) sigue yendo por registrarMovimientoLote.
     */
    public function registrarRecepcionConDespacho(Request $request)
    {
        // Mismo permiso y misma forma de respuesta que registrarMovimientoLote.
        if ($error = $this->errorSinPermisoMovimiento($request)) {
            return $error;
        }

        $valido = $this->validarRecepcionConDespacho($request);
        if ($valido instanceof \Illuminate\Http\JsonResponse) {
            return $valido;
        }
        [$data, $lineas, $idAlmDestino] = $valido;
        $idAlmacen = (int) $data['id_almacen'];
        $idFrente  = (int) $data['id_frente_destino'];

        // Bolsa a la que entra el material y de la que sale. En un almacén que separa por
        // proyecto, la del proyecto destino si es de este almacén; si no (o si el almacén no
        // separa), la común (0): el material no se queda, así que no es de ningún proyecto de aquí.
        $almacen = Almacen::with('frentes:ID_FRENTE')->find($idAlmacen);
        $separa  = $almacen && $almacen->separaPorProyecto();
        $bolsa   = ($separa && $almacen->frentes->contains('ID_FRENTE', $idFrente)) ? $idFrente : 0;
        // Si el material se queda (sin almacén destino) en un proyecto de este almacén, la nota
        // vertical va sin el bloque del transporte.
        $consumoInterno = $idAlmDestino === null && $this->esConsumoInterno($almacen, $idFrente);

        $idUsuario  = optional($request->user())->ID_USUARIO;
        $transporte = $this->logistica->transporteDe($data);
        // La entrada va sin nota ni proveedor de la compra (el modal ya no los pide); las
        // observaciones de la Nota de Entrega (motivo) son de la salida.
        $optsEntrada = [
            'fecha'             => $data['fecha'] ?? null,
            // Mismo rótulo que la compra directa (Almacen::frenteImplicito, regla única de Recepción).
            'id_frente'         => $separa ? ($bolsa ?: null) : $almacen?->frenteImplicito(),
            'id_usuario'        => $idUsuario,
            'permitir_negativo' => false,
        ];

        try {
            $resultado = DB::transaction(function () use ($idAlmacen, $idFrente, $idAlmDestino, $data, $lineas, $optsEntrada, $bolsa, $idUsuario, $transporte, $consumoInterno) {
                // Primero los números (nota y, si va a otro almacén, envío) y después el stock: el
                // mismo orden que cualquier salida, para no trabarse con un despacho simultáneo.
                $tandas    = TandasNota::partir($lineas);
                $apartados = $this->apartarNumeros($data, $tandas, $idUsuario, $idAlmDestino !== null);
                // Las filas de saldo, todas de una vez y en el orden de siempre: la entrada y la
                // salida en cascada de abajo las tocan en otro orden (ver bloquearSaldos).
                $this->inventario->bloquearSaldos($idAlmacen, array_values(array_unique(array_column($lineas, 'id_producto'))), $bolsa);

                // La entrada, UNA por producto: lo que llegó es un solo ingreso aunque al salir
                // se reparta entre varios destinos (una línea de salida por destino).
                $entraPorProducto = [];
                foreach ($lineas as $l) {
                    $entraPorProducto[$l['id_producto']] = ($entraPorProducto[$l['id_producto']] ?? 0) + $l['cantidad'];
                }
                foreach ($entraPorProducto as $idProducto => $cantidad) {
                    $this->inventario->registrarEntrada($idAlmacen, $idProducto, $cantidad, $optsEntrada);
                }

                if ($idAlmDestino !== null) {
                    // El proyecto tiene almacén propio: traspaso enviado, como la salida normal.
                    return $this->enviarEnTraspasos($data, $idFrente, $idAlmDestino, $idUsuario, $lineas,
                        array_fill_keys(array_column($lineas, 'id_producto'), $bolsa), $transporte, $apartados);
                }

                // El proyecto se atiende desde este almacén: salida (consumo) con su nota, o sus
                // notas si pasa de TandasNota::RENGLONES (cada tanda con su número).
                $opts = [
                    'fecha'             => $data['fecha'] ?? null,
                    'id_frente'         => $idFrente,
                    'motivo'            => $data['motivo'] ?? null,
                    'id_usuario'        => $idUsuario,
                    'permitir_negativo' => false,
                    '_frente_saldo'     => $bolsa,
                    'consumo_interno'   => $consumoInterno,
                ] + $this->datosNotaSalida($data) + $transporte;
                [$numeros] = $apartados;
                foreach ($tandas as $i => $tanda) {
                    foreach ($tanda as $l) {
                        // Destino del renglón (nota horizontal): sale en su columna DESTINO.
                        $optsLinea = ['numero_nota' => $numeros[$i]] + ($l['destino'] !== null ? ['destino_item' => $l['destino']] : []) + $opts;
                        $this->inventario->registrarSalida($idAlmacen, $l['id_producto'], $l['cantidad'], $optsLinea);
                    }
                }
                return ['numeros' => $numeros, 'traspasos' => []];
            }, InventarioService::INTENTOS);   // choque simultáneo (1213): se repite entera
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        $this->recordarTransporte($idAlmacen, $transporte);

        $n = count($lineas);
        return response()->json($this->conNotas([
            'message'         => "Entrada registrada y despachada ({$n} producto" . ($n === 1 ? '' : 's') . ') — Nota ' . $resultado['numeros'][0]
                . ($resultado['traspasos'] ? ', pendiente de recepción en el almacén del proyecto.' : '.'),
            'numero_traspaso' => $resultado['traspasos'][0] ?? null,
        ], $resultado['numeros'], $resultado['traspasos']), 201);
    }

    /**
     * Vista previa de la Nota de Entrega de "Registrar y despachar" (recepción), antes de
     * registrar — el mismo paso que la salida de /admin/almacen (previewSalidaPdf). No toca
     * BD. No revisa el saldo: el material todavía no ha entrado; entra y sale en la misma
     * transacción de registrarRecepcionConDespacho, que es quien lo valida todo al registrar.
     */
    public function previewRecepcionDespacho(Request $request)
    {
        if ($error = $this->errorSinPermisoMovimiento($request)) {
            return $error;
        }
        $valido = $this->validarRecepcionConDespacho($request);
        if ($valido instanceof \Illuminate\Http\JsonResponse) {
            return $valido;
        }
        [$data, $lineas] = $valido;
        // El PDF imprime las líneas ya sumadas por producto y en el orden en que se registran.
        $data['lineas'] = $lineas;

        $productos = ProductoInventario::whereIn('ID_PRODUCTO', array_column($lineas, 'id_producto'))
            ->get(['ID_PRODUCTO', 'CODIGO', 'NOMBRE', 'UM'])->keyBy('ID_PRODUCTO');

        return $this->respuestaVistaPreviaNota($data, $productos, Almacen::find((int) $data['id_almacen']));
    }

    /**
     * Validación de "Registrar y despachar", la MISMA para la vista previa y el registro:
     * todo lo que se puede rechazar se rechaza antes de escribir nada. Devuelve
     * [$data, $lineas, $idAlmDestino] o la respuesta de error.
     *   · $lineas: una por producto y DESTINO (sumando repetidos), en el orden de bloqueo de
     *     almacen_stock: por ID_PRODUCTO (ver registrarMovimientoLote). El destino es lo que
     *     imprime la columna DESTINO de la nota horizontal; null si no se indicó.
     *   · $idAlmDestino: almacén propio del proyecto (traspaso) o null (consumo).
     */
    private function validarRecepcionConDespacho(Request $request)
    {
        $data = $request->validate([
            'id_almacen'           => 'required|integer|exists:almacenes,ID_ALMACEN',
            'fecha'                => 'nullable|date',
            'id_frente_destino'    => 'required|integer|exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL,ESTATUS_FRENTE,ACTIVO',
            'id_almacen_destino'   => 'nullable|integer|exists:almacenes,ID_ALMACEN',
            'lineas'               => 'required|array|min:1',
            'lineas.*.id_producto' => 'required|integer|exists:productos_inventario,ID_PRODUCTO',
            'lineas.*.cantidad'    => 'required|numeric|gt:0',
            'lineas.*.destino'     => 'nullable|string|max:150',
        ] + $this->reglasNotaSalida());
        $data = $this->solicitanteEsQuienRecibe($data);

        $this->assertPuedeVerAlmacen($request, (int) $data['id_almacen']);

        $idAlmDestino = $this->almacenDestinoDeSalida($data, (int) $data['id_frente_destino']);
        if ($idAlmDestino instanceof \Illuminate\Http\JsonResponse) {
            return $idAlmDestino;
        }

        $porClave = [];
        foreach ($data['lineas'] as $l) {
            $idp     = (int) $l['id_producto'];
            $destino = TandasNota::destino($l['destino'] ?? null);
            $clave   = $idp . '|' . $destino;
            $porClave[$clave] ??= ['id_producto' => $idp, 'cantidad' => 0.0, 'destino' => $destino];
            $porClave[$clave]['cantidad'] += (float) $l['cantidad'];
        }
        $lineas = array_values($porClave);
        usort($lineas, fn ($a, $b) => [$a['id_producto'], (string) $a['destino']] <=> [$b['id_producto'], (string) $b['destino']]);

        // Hacia el almacén propio del proyecto viaja un traspaso, y ahí cada producto es UNA
        // línea con un solo destino: repartirlo entre varios no se podría recibir por partes.
        if ($idAlmDestino !== null && count($lineas) > count(array_unique(array_column($lineas, 'id_producto')))) {
            $error = 'El proyecto elegido recibe por su propio almacén y ahí cada producto lleva un solo destino. '
                . 'Deja cada producto en un destino o despáchalo en dos notas.';
            return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
        }
        $data['destino_por_producto'] = $this->destinosPorProducto($lineas);

        // Un filtro con varias equivalencias necesita que se diga qué número de parte se
        // entrega, y esta pantalla no lo pregunta: ese producto se despacha desde Salida.
        if ($idAlmDestino === null && ($error = $this->errorNumeroParte($lineas))) {
            $error .= ' Regístralo con «Registrar entrada» y despáchalo desde Salida, donde se elige.';
            return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
        }

        return [$data, $lineas, $idAlmDestino];
    }

    /**
     * Envía una salida hacia el almacén de otro proyecto: UN traspaso por Nota de Entrega
     * (TandasNota: con más de RENGLONES renglones son varias notas y cada una viaja y se recibe
     * como su propio traspaso), todo en UNA transacción. Lo usan la salida normal
     * (registrarSalidaViaTraspaso) y el despacho directo de la recepción
     * (registrarRecepcionConDespacho), que corre dentro de su propia transacción: ahí esta
     * queda anidada (savepoint) y, si algo falla después, se deshace con todo lo demás.
     *
     * $apartados: los números [notas, envíos] que quien llama ya apartó antes de bloquear el
     * stock (apartarNumeros); sin ellos se apartan aquí, también antes del stock.
     *
     * @return array{numeros: list<string>, traspasos: list<string>}
     */
    private function enviarEnTraspasos(array $data, int $idFrenteDestino, int $idAlmacenDestino, ?int $idUsuario, array $lineas, array $bolsaPorProducto, array $transporte, ?array $apartados = null): array
    {
        return DB::transaction(function () use ($data, $idFrenteDestino, $idAlmacenDestino, $idUsuario, $lineas, $bolsaPorProducto, $transporte, $apartados) {
            $tandas = TandasNota::partir($lineas);
            [$numeros, $numerosTr] = $apartados ?? $this->apartarNumeros($data, $tandas, $idUsuario, true);
            // Varias notas = varios envíos seguidos, cada uno bloqueando sus productos: se toman
            // TODOS antes, en el orden de cualquier salida, para no cruzarse con otro despacho.
            if (count($tandas) > 1) {
                $this->inventario->bloquearSaldos((int) $data['id_almacen'], array_column($lineas, 'id_producto'));
            }
            $traspasos = [];
            foreach ($tandas as $i => $tanda) {
                $deLaTanda = array_map(fn ($l) => ['id_producto' => (int) $l['id_producto'], 'cantidad' => (float) $l['cantidad']], $tanda);
                // ORDEN DE BLOQUEO por ID_PRODUCTO, por el mismo motivo que en la rama de SALIDA
                // pura (ver el comentario del bucle en registrarMovimientoLote): dos despachos
                // simultáneos del MISMO almacén con los mismos productos en orden contrario se
                // traban entre sí.
                usort($deLaTanda, fn ($a, $b) => $a['id_producto'] <=> $b['id_producto']);
                $traspasos[] = $this->crearYEnviarTraspaso($data, $idFrenteDestino, $idAlmacenDestino, $idUsuario, $deLaTanda, $bolsaPorProducto, $transporte, $numeros[$i], $numerosTr[$i]);
            }

            return ['numeros' => $numeros, 'traspasos' => $traspasos];
        }, InventarioService::INTENTOS);   // choque simultáneo (1213): se repite entera
    }

    /**
     * Los números de una salida, UNO por tanda (TandasNota): el de la Nota de Entrega y, si va
     * a otro almacén ($conEnvio), el del envío TR. Se apartan ANTES de bloquear el stock: todas
     * las salidas toman los contadores y después el stock, en ese orden (al revés se trababan
     * entre sí). Devuelve [notas, envíos]; sin envío, la segunda lista va vacía.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function apartarNumeros(array $data, array $tandas, ?int $idUsuario, bool $conEnvio): array
    {
        $notas = NotasReservadas::tomarVarias(count($tandas), $data, $idUsuario);
        $envios = $conEnvio ? array_map(fn () => \App\Models\Traspaso::generarNumero(), $tandas) : [];

        return [$notas, $envios];
    }

    /**
     * Crea UN traspaso (una Nota de Entrega, $numeroNota) y lo envía. Solo desde
     * enviarEnTraspasos, que reparte las notas y abre la transacción. $lineas ya vienen
     * ordenadas por ID_PRODUCTO (orden de bloqueo). Devuelve el número del traspaso.
     */
    private function crearYEnviarTraspaso(array $data, int $idFrenteDestino, int $idAlmacenDestino, ?int $idUsuario, array $lineas, array $bolsaPorProducto, array $transporte, string $numeroNota, string $numeroTr): string
    {
        $traspaso = $this->traspasos->crearBorrador(
            datos: [
                'id_almacen_origen'  => (int) $data['id_almacen'],
                'id_almacen_destino' => $idAlmacenDestino,
                'id_frente_destino'  => $idFrenteDestino,
                // El número de nota se usa también como REFERENCIA del traspaso
                // — así el kardex y el documento comparten el mismo identificador
                // visible al usuario (TR-... para auditoría, NE-... para el PDF).
                'referencia'         => $numeroNota,
                'numero'             => $numeroTr,
                'motivo'             => $data['motivo'] ?? null,
                'id_usuario'         => $idUsuario,
            ],
            lineas: $lineas,
        );

        $this->traspasos->enviar($traspaso, [
            // De qué bolsa del almacén ORIGEN se descuenta cada producto. Los que no estén en el
            // mapa salen de la del frente destino; si el origen separa por proyecto y ese frente
            // no es suyo, TraspasoService::enviar exige haberla elegido.
            'bolsa_por_producto' => $bolsaPorProducto,
            // Destino escrito en cada renglón (nota horizontal), mismo mapa por producto.
            'destino_por_producto' => $data['destino_por_producto'] ?? [],
            // Nº de parte elegido de cada producto (filtros con varias equivalencias).
            'parte_por_producto' => $data['parte_por_producto'] ?? [],
            'id_usuario_envio'  => $idUsuario,
            'fecha_envio'       => $data['fecha'] ?? null,
            // Un envío a otro almacén también es una SALIDA física: no se puede enviar
            // material que no existe. No permitimos negativo, ni a super.admin.
            'permitir_negativo' => false,
            'numero_nota'       => $numeroNota,
        ] + $this->datosNotaSalida($data) + $transporte);

        return $traspaso->NUMERO;
    }

    /**
     * Destino escrito por renglón, [ID_PRODUCTO => texto en mayúsculas]. Vacíos fuera; si un
     * producto viene en varias líneas (sale de varios proyectos) manda la primera: la pantalla
     * les pone a todas el mismo destino.
     */
    /** [ID_PRODUCTO => Nº de parte] de las líneas que lo eligieron (el primero de cada producto). */
    private function partesPorProducto(array $lineas): array
    {
        $mapa = [];
        foreach ($lineas as $l) {
            $np = trim((string) ($l['numero_parte'] ?? ''));
            if ($np !== '') {
                $mapa[(int) ($l['id_producto'] ?? 0)] ??= $np;
            }
        }
        return $mapa;
    }

    private function destinosPorProducto(array $lineas): array
    {
        $mapa = [];
        foreach ($lineas as $l) {
            $idp     = (int) ($l['id_producto'] ?? 0);
            $destino = TandasNota::destino($l['destino'] ?? null);
            if ($destino !== null && !array_key_exists($idp, $mapa)) {
                $mapa[$idp] = $destino;
            }
        }
        return $mapa;
    }

    /**
     * Reglas de los datos de la NOTA DE ENTREGA de una salida: los campos del formulario
     * compartido (partials/salida_nota_campos) más el vehículo y el chofer. Las usan la
     * salida normal (registrarMovimientoLote) y la recepción con despacho
     * (registrarRecepcionConDespacho), que piden la misma nota.
     */
    private function reglasNotaSalida(): array
    {
        return [
            'numero_rq'       => 'nullable|string|max:100',
            'solicitante'     => 'nullable|string|max:200',
            'departamento'    => 'nullable|string|max:150',
            'motivo'          => 'nullable|string|max:200',
            // RECIBIDO POR de la nota: quien se lleva el material. El formulario manda aquí el
            // Solicitante (quien pide es quien recibe, almacen_salida_nota.js).
            'recibido_por'    => 'nullable|string|max:150',
            'cargo_recibe'    => 'nullable|string|max:100',
            // Nº apartado para este dispositivo: la salida se hizo sin internet (NotasReservadas).
            'numero_nota_reservado' => 'nullable|string|max:20',
            // Los de las notas siguientes cuando pasa de TandasNota::RENGLONES (NotasReservadas::tomarVarias).
            'numeros_nota_extra'    => 'nullable|array|max:50',
            'numeros_nota_extra.*'  => 'string|max:20',
            // La hora impresa en ese papel (NotaEntregaLocal): la Nota del servidor pone la misma.
            'hora_emision'          => ['nullable', 'regex:/^\d{2}:\d{2} (AM|PM)$/'],
        ] + $this->reglasTransporte();
    }

    /**
     * Quien solicita es quien recibe: el Solicitante va también a la firma RECIBIDO POR. El
     * formulario ya los manda iguales (almacen_salida_nota.js); aquí se completa lo que falte
     * para lo que no pasa por él, y para el formulario viejo (antes del 02-12-2026, con campo
     * «Recibido por» y Solicitante opcional) que siga abierto en alguna pestaña. Si llegan los
     * dos distintos (formulario viejo), se respetan.
     * No toca lo hecho sin internet (número apartado o subido por la bandeja): esa Nota ya se
     * imprimió y firmó, y lo guardado tiene que decir lo mismo que el papel.
     * RECIBIDO_POR es de 150 (el Solicitante, de 200): la copia se corta ahí.
     */
    private function solicitanteEsQuienRecibe(array $data): array
    {
        if (!empty($data['numero_nota_reservado']) || request()->headers->get('X-Desde-Bandeja') === '1') {
            return $data;
        }
        $solicitante = trim((string) ($data['solicitante'] ?? ''));
        $recibe      = trim((string) ($data['recibido_por'] ?? ''));
        if ($solicitante === '' && $recibe !== '') {
            $data['solicitante'] = $recibe;
        } elseif ($recibe === '' && $solicitante !== '') {
            $data['recibido_por'] = mb_substr($solicitante, 0, 150);
        }

        return $data;
    }

    /**
     * Los datos de la Nota que viajan en las opciones del movimiento (vacíos si no vienen). El
     * Contrato N° no lo escribe nadie: es el del proyecto destino.
     */
    private function datosNotaSalida(array $data): array
    {
        return [
            'numero_contrato' => \App\Support\DatosNotaSalida::contratoDe($data['id_frente_destino'] ?? $data['id_frente'] ?? null),
            'numero_rq'       => $data['numero_rq']       ?? null,
            'solicitante'     => $data['solicitante']     ?? null,
            'departamento'    => $data['departamento']    ?? null,
            'recibido_por'    => $data['recibido_por']    ?? null,
            'cargo_recibe'    => $data['cargo_recibe']    ?? null,
            // Solo con número apartado: es la de un papel ya impreso sin internet.
            'hora_emision'    => !empty($data['numero_nota_reservado']) ? ($data['hora_emision'] ?? null) : null,
        ];
    }

    /**
     * La respuesta de una salida con sus Notas de Entrega: `notas` (una por tanda, ver
     * TandasNota) con su número y su PDF, y `nota_url`/`numero_nota` de la primera. La pantalla
     * descarga todas; con más de una, el mensaje dice en cuántas salió.
     */
    private function conNotas(array $payload, array $numeros, array $traspasos = []): array
    {
        $payload['notas'] = array_map(fn ($numero, $i) => array_filter([
            'numero_nota'     => $numero,
            'nota_url'        => route('almacen.nota-entrega', ['numero' => $numero]),
            'numero_traspaso' => $traspasos[$i] ?? null,
        ]), $numeros, array_keys($numeros));
        $payload['numero_nota'] = $numeros[0] ?? null;
        $payload['nota_url']    = $payload['notas'][0]['nota_url'] ?? null;
        if (count($numeros) > 1) {
            $payload['message'] .= ' — en ' . count($numeros) . ' Notas de Entrega (' . implode(', ', $numeros) . '): '
                . TandasNota::RENGLONES . ' materiales por nota.';
        }

        return $payload;
    }

    /**
     * Rechazo de una salida vía TRASPASO con un producto repartido entre varios proyectos
     * (`$bolsasPorProducto` = [ID_PRODUCTO => [bolsa => bolsa]]): cada línea del traspaso es un
     * producto, sale de UNA bolsa y se recibe entera. Una línea sin proyecto elegido
     * (`$sinEleccion` = [ID_PRODUCTO => true]) cuenta como otra procedencia: junto a una con
     * proyecto, el traspaso lo cargaría todo a ese. null = no hay reparto. Lo usan el
     * registro (registrarMovimientoLote) y la vista previa (previewSalidaPdf), para que la
     * vista previa no deje pasar lo que el registro rechazaría.
     */
    private function errorRepartoEnTraspaso(array $bolsasPorProducto, array $sinEleccion): ?string
    {
        $repartidos = array_keys(array_filter($bolsasPorProducto,
            fn ($b, $idp) => count($b) + (isset($sinEleccion[$idp]) ? 1 : 0) > 1, ARRAY_FILTER_USE_BOTH));
        if (!$repartidos) {
            return null;
        }
        return 'El proyecto elegido recibe por su propio almacén y ahí cada producto sale de un solo proyecto. Saca '
            . ProductoInventario::whereIn('ID_PRODUCTO', $repartidos)->pluck('NOMBRE')->implode(', ')
            . ' de un solo proyecto o despáchalo en dos notas.';
    }

    /**
     * Almacén al que va una salida para el frente destino: el que el usuario eligió
     * (`id_almacen_destino`, comprobando que sea REALMENTE de ese frente), o el único
     * almacén PROYECTO que lo maneja. null = ninguno: es consumo en el propio almacén.
     * Si lo manejan varios y no se eligió, devuelve el 422 con la lista para preguntar.
     *
     * Un frente puede quedar asignado a varios almacenes desde el modal "Editar almacén", y
     * antes eso cortaba la salida con un error que obligaba a llamar a un administrador.
     * Ahora el formulario pregunta a cuál va. Lo usan la salida normal y la recepción con
     * despacho.
     *
     * @return int|null|\Illuminate\Http\JsonResponse
     */
    private function almacenDestinoDeSalida(array $data, int $idFrenteDest)
    {
        // Almacenes PROYECTO activos que manejan el frente, sin contar el de origen
        // (mandarse material a uno mismo no es un traspaso).
        $almacenesDelFrente = Almacen::query()
            ->where('TIPO', Almacen::TIPO_PROYECTO)
            ->where('ESTATUS', 'ACTIVO')
            ->where('ID_ALMACEN', '!=', (int) $data['id_almacen'])
            ->whereHas('frentes', fn ($q) => $q->where('frentes_trabajo.ID_FRENTE', $idFrenteDest))
            ->pluck('ID_ALMACEN');
        $idAlmDestino = $data['id_almacen_destino'] ?? null;

        if ($idAlmDestino !== null) {
            if (!$almacenesDelFrente->contains((int) $idAlmDestino)) {
                return response()->json([
                    'message' => 'El almacén destino elegido no pertenece al frente seleccionado.',
                ], 422);
            }
            return (int) $idAlmDestino;
        }
        if ($almacenesDelFrente->count() > 1) {
            // Sin elegir y con varios: se devuelve la lista para que el formulario
            // (o cualquier cliente) pueda preguntar en vez de quedarse trabado.
            return response()->json([
                'message' => 'El frente destino tiene varios almacenes; indica a cuál se envía el material.',
                'almacenes_destino' => Almacen::whereIn('ID_ALMACEN', $almacenesDelFrente)
                    ->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE']),
            ], 422);
        }
        return $almacenesDelFrente->isEmpty() ? null : (int) $almacenesDelFrente->first();
    }

    /**
     * Consumo INTERNO: la salida se queda en un proyecto del propio almacén que despacha (sin
     * traspaso). Su nota vertical no lleva "Datos del vehículo / Datos del chofer": el material
     * no viaja. Solo se pregunta en la rama de consumo (sin almacén destino); la misma regla
     * la aplica el formulario al ocultar Chofer/Vehículo (AlmSalidaNota.consumoInterno).
     */
    private function esConsumoInterno(?Almacen $almacen, $idFrente): bool
    {
        return $almacen !== null && $idFrente
            && $almacen->frentes->contains('ID_FRENTE', (int) $idFrente);
    }

    // ─────────────────────────────────────────────────────────────
    //  Nota de Entrega de Materiales (PDF)
    // ─────────────────────────────────────────────────────────────

    /**
     * Genera el PDF "Nota de Entrega de Materiales" replicando el formulario oficial
     * (Constructora Vidalsa 27, C.A.).
     *
     * Acepta dos modos de búsqueda (mutuamente excluyentes):
     *   ?numero=NE-2026-0001  → recupera todos los SALIDA con ese NUMERO_NOTA (recomendado;
     *                           es el flujo que usa "Generar Nota por código" desde el
     *                           dropdown Acciones de /admin/almacen/movimientos).
     *   ?ids=10,11,12         → recupera los SALIDA con esos IDs (lo que devuelve
     *                           registrarMovimientoLote inmediatamente tras crear la nota;
     *                           el frontend abre el PDF en el visor in-page del modal de
     *                           salida vía window.openPdfPreview).
     *
     * Permisos: lectura. Sólo se valida que el usuario pueda VER el almacén involucrado;
     * no se exige 'almacen.movimiento' (eso es para crear).
     */
    public function notaEntregaPdf(Request $request)
    {
        $movs = $this->buscarMovimientosDeNota($request);
        abort_if($movs === null || $movs->isEmpty(), 404, 'No se encontró la Nota de Entrega solicitada.');

        // Cabecera del documento: todos los movimientos comparten estos campos porque
        // registrarMovimientoLote los stampa en cada línea con el mismo $opts.
        $hd = $movs->first();
        // "Entregado por" = ALMACENISTA + CARGO_ALMACENISTA del almacén origen,
        // ambos configurables en el modal "Editar almacén" (/admin/almacen →
        // Acciones → Gestionar almacenes). Si el almacén no tiene almacenista
        // asignado el campo queda VACIO en el PDF: NO caemos al usuario que
        // registró el movimiento — eso confundia al firmante (el almacenista
        // quien entrega rara vez es la persona que opera el sistema).
        // Todos los campos de texto pasan por el cast App\Casts\MojibakeFix aplicado en
        // los modelos correspondientes (FrenteTrabajo, Almacen, MovimientoInventario,
        // ProductoInventario) — el mojibake legacy ya se decodea automaticamente al
        // leer. NO necesitamos llamar a un helper aqui.
        $datos = [
            'numero_nota'   => $hd->NUMERO_NOTA ?? '',
            'proyecto'      => $hd->frente?->NOMBRE_FRENTE ?? '',
            'contrato'      => $hd->NUMERO_CONTRATO ?? '',
            'fecha'         => optional($hd->FECHA)->format('d/m/Y') ?: now()->format('d/m/Y'),
            // HORA de emision: la pide el formato HORIZONTAL (el vertical no la imprime).
            // Sale de created_at y NO de FECHA: FECHA es la fecha CONTABLE del movimiento
            // (el usuario puede retrofecharla al registrar la salida) y viene casteada a
            // fecha sin hora, asi que su hora seria siempre 00:00.
            // Hecha sin internet: la hora que se imprimió en su papel (HORA_EMISION).
            'hora'          => $hd->HORA_EMISION ?: (optional($hd->created_at)->format('h:i A') ?: ''),
            'rq'            => $hd->NUMERO_RQ ?? '',
            'solicitante'   => $hd->SOLICITANTE ?? '',
            'departamento'  => $hd->DEPARTAMENTO ?? '',
            'almacen'       => $hd->almacen?->NOMBRE ?? '',
            'entregado_por' => trim((string) ($hd->almacen?->ALMACENISTA ?? '')),
            'cargo_entrega' => trim((string) ($hd->almacen?->CARGO_ALMACENISTA ?? '')),
            'motivo'        => $hd->MOTIVO ?? '',
            'recibido_por'  => $hd->RECIBIDO_POR ?? '',
            'cargo_recibe'  => $hd->CARGO_RECIBE ?? '',
            // Congelado al registrar: la nota se reimprime como se firmó.
            'consumo_interno' => (bool) $hd->CONSUMO_INTERNO,
        ];
        // Vehículo y chofer (bloque "Datos del vehículo / Datos del chofer").
        foreach (MovimientoInventario::CAMPOS_TRANSPORTE as $campo => $columna) {
            $datos[$campo] = (string) ($hd->{$columna} ?? '');
        }

        // ?version=original → la nota COMO SALIÓ antes de corregirla, con la corrección en rojo
        // (CorreccionNotaService). Sin correcciones no hay "original" distinto: sale la de siempre.
        $correcciones = collect();
        // Las devoluciones se marcan en el papel firmado: en una nota corregida ese es la
        // ORIGINAL, así que la versión corregida sale sin ellas (pedido del cliente).
        $conDevoluciones = true;
        if ($hd->NUMERO_NOTA) {
            // Solo de los productos que SIGUEN en la nota: si una línea corregida se deshizo
            // después («Deshacer» de super.admin), su corrección queda en el rastro pero no se
            // imprime al pie de una nota en la que ese producto ya no está.
            $deLaNota = \App\Models\CorreccionNota::where('NUMERO_NOTA', $hd->NUMERO_NOTA)
                ->whereIn('ID_PRODUCTO', $movs->pluck('ID_PRODUCTO')->unique()->values());
            if ($request->query('version') === 'original') {
                $correcciones = $deLaNota->with(['producto:ID_PRODUCTO,NOMBRE,UM', 'usuario:ID_USUARIO,NOMBRE_COMPLETO'])
                    ->orderBy('ID_CORRECCION')
                    ->get();
            } else {
                $conDevoluciones = !$deLaNota->exists();
            }
        }

        $slug   = $hd->NUMERO_NOTA ?: ($hd->NUMERO_RQ ?: ('LOTE-' . $hd->ID_MOVIMIENTO));
        if ($correcciones->isNotEmpty()) {
            $slug .= '_ORIGINAL';
        }
        // Reimpresion desde el historial: la hoja es la que se uso el dia de la operacion
        // (movimientos_inventario.FORMATO_NOTA, congelado al registrar), NO la que el almacen
        // emita hoy — cambiar la plantilla de un almacen no puede reescribir documentos ya
        // firmados. Las notas anteriores a esa columna llegan con NULL y el render cae al
        // formato actual del almacen, que es como se comportaban hasta ahora.
        //
        // El ALMACEN se sigue pasando porque de el salen los FIRMANTES del horizontal, y ya
        // viene cargado con los movimientos (buscarMovimientosDeNota -> with([...,'almacen'])):
        // no agrega ni una consulta. Los dos valores van CRUDOS: normalizar es cosa del render.
        $binary = $this->renderNotaEntregaPdfBinary($datos, $movs, false, $hd->almacen, $hd->FORMATO_NOTA, $correcciones, $conDevoluciones);
        // ?descargar=1 → como archivo (botones de descarga de la comparación de la corrección);
        // sin él, en línea para el visor.
        return response($binary, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline')
                . '; filename="Nota_Entrega_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $slug) . '.pdf"',
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  Etiquetas con código de barras + escaneo (estilo etiqueta de supermercado)
    // ─────────────────────────────────────────────────────────────

    /**
     * Lista de etiquetas a imprimir, en JSON: la pantalla (almacen_index.js) las dibuja con
     * código de barras Code 128 del CODIGO —el mismo valor que resuelve resolverPorCodigo() al
     * escanear—, enseña la vista previa e imprime desde el navegador, como las etiquetas de la
     * app de la tienda. Read-only: no toca BD, por eso NO lleva gate de permiso (igual criterio
     * que export()).
     *
     * Selección de productos y cantidades:
     *   ?items=ID:CANT,ID:CANT → cantidad POR producto (cada uno con su nº de copias).
     *                            Tiene prioridad sobre ids/categoria/copias.
     *   ?ids=1,2,3 (+?copias=N) → esos productos, N copias iguales de cada uno (def. 1).
     *   ?categoria=X (+?copias) → todos los activos de esa categoría, N copias c/u.
     *   (sin nada)              → todos los productos activos (con tope de seguridad).
     *
     * Responde { etiquetas: [{ codigo, nombre, um, ubicacion, copias }], total } con un tope
     * total de copias. Solo productos CON código: sin CODIGO no hay código de barras que leer.
     */
    public function etiquetas(Request $request)
    {
        // Tope total de etiquetas — red de seguridad ante combinaciones grandes (muchos
        // productos × muchas copias). Más que suficiente para imprimir de una tanda.
        $MAX  = 2000;
        $cols = ['ID_PRODUCTO', 'CODIGO', 'NOMBRE', 'UM', 'UBICACION'];   // lo que lleva la etiqueta
        $base = fn () => ProductoInventario::activos()->whereNotNull('CODIGO')->where('CODIGO', '!=', '');

        $itemsRaw = trim((string) $request->query('items', ''));
        if ($itemsRaw !== '') {
            // ── Cantidad POR PRODUCTO: ?items=ID:CANT,ID:CANT ──
            $pares = [];
            foreach (explode(',', $itemsRaw) as $tok) {
                $bits = explode(':', $tok, 2);
                $id   = (int) trim($bits[0] ?? '');
                $qty  = isset($bits[1]) ? (int) trim($bits[1]) : 1;
                if ($id > 0 && $qty > 0) {
                    $pares[$id] = max(1, min(200, $qty));   // cap 200 por producto
                }
            }
            abort_if(empty($pares), 404, 'No se indicaron productos válidos para las etiquetas.');
            $productos = $base()->whereIn('ID_PRODUCTO', array_keys($pares))->orderBy('NOMBRE')->get($cols);
            $copiasDe = fn ($p) => $pares[$p->ID_PRODUCTO] ?? 1;
        } else {
            // ── Cantidad UNIFORME (?copias) sobre ids o categoría ──
            $copias = max(1, min(200, (int) $request->query('copias', 1)));
            $q = $base()->orderBy('NOMBRE');
            $idsRaw = trim((string) $request->query('ids', ''));
            if ($idsRaw !== '') {
                $ids = IdsEnviados::leer($idsRaw);
                abort_if(empty($ids), 404, 'No se indicaron productos válidos para las etiquetas.');
                $q->whereIn('ID_PRODUCTO', $ids);
            } elseif ($request->filled('categoria') && $request->query('categoria') !== 'all') {
                // El catálogo guarda la categoría en MAYÚSCULAS (ver validarProducto).
                $q->where('CATEGORIA', mb_strtoupper(trim((string) $request->query('categoria'))));
            }
            // Tope de seguridad para el caso "todos/categoría" sobre catálogos grandes.
            $productos = $q->limit(1000)->get($cols);
            $copiasDe = fn ($p) => $copias;
        }
        abort_if($productos->isEmpty(), 404, 'No hay productos con código para generar etiquetas.');

        // Cada producto con sus copias, sin pasar del tope total.
        $etiquetas = [];
        $total = 0;
        foreach ($productos as $p) {
            $n = min($copiasDe($p), $MAX - $total);
            if ($n <= 0) {
                break;
            }
            $etiquetas[] = [
                'codigo'    => (string) $p->CODIGO,
                'nombre'    => trim((string) $p->NOMBRE),
                'um'        => mb_strtoupper(trim((string) $p->UM)),
                'ubicacion' => mb_strtoupper(trim((string) $p->UBICACION)),
                'copias'    => $n,
            ];
            $total += $n;
        }

        return response()->json(['etiquetas' => $etiquetas, 'total' => $total]);
    }

    /**
     * Resolver de escaneo: traduce un CODIGO (leído del código de barras por cámara o lector USB,
     * o tecleado) al producto del catálogo (ProductoInventario::datosDeEscaneo). Read-only. El
     * saldo NO se calcula aquí: el frontend, tras resolver, reusa el filtro normal del
     * inventario (almBuscarPick), que ya muestra el saldo del producto en el almacén seleccionado.
     *
     *   ?codigo=000123 → { found:true, producto:{id,codigo,nombre,um,categoria,ubicacion} }
     *                    o { found:false, message } si no existe.
     */
    public function resolverPorCodigo(Request $request)
    {
        $codigo = trim((string) $request->query('codigo', ''));
        if ($codigo === '') {
            return response()->json(['found' => false, 'message' => 'Código vacío.'], 422);
        }

        $producto = ProductoInventario::datosDeEscaneo($codigo);
        if (!$producto) {
            return response()->json([
                'found'   => false,
                'message' => ProductoInventario::avisoCodigoInexistente($codigo),
            ]);
        }

        return response()->json(['found' => true, 'producto' => $producto]);
    }

    /**
     * Vista previa del PDF de la Nota de Entrega ANTES de confirmar la salida.
     *
     * Mismo payload que registrarMovimientoLote (rama SALIDA) — valida acceso al
     * almacen y stock disponible IGUAL que el endpoint real, asi un preview
     * exitoso garantiza que el "Confirmar" no va a rebotar. NO escribe en BD:
     * arma los datos y movimientos en memoria desde los lookups (almacen,
     * frente, productos) y delega en renderNotaEntregaPdfBinary().
     *
     * El "Confirmar" del frontend llama al endpoint regular movimientos-lote y
     * obtiene el PDF final por la ruta normal.
     */
    /**
     * Nº de parte de las líneas de una SALIDA: un filtro con varias equivalencias tiene que
     * decir cuál se entrega (la pantalla lo pide antes de dejar poner la cantidad), y el que
     * venga tiene que ser uno de los suyos —si no, la Nota diría una equivalencia que el
     * producto no tiene—. Devuelve el mensaje del primer problema, o null.
     */
    private function errorNumeroParte(array $lineas): ?string
    {
        $ids    = collect($lineas)->pluck('id_producto')->map(fn ($i) => (int) $i)->unique()->all();
        $partes = ProductoEquivalencia::whereIn('ID_PRODUCTO', $ids)->get(['ID_PRODUCTO', 'NUMERO_PARTE'])
            ->groupBy('ID_PRODUCTO')
            ->map(fn ($g) => $g->pluck('NUMERO_PARTE')->map(fn ($np) => trim((string) $np))->all());
        foreach ($lineas as $linea) {
            $propias = $partes[(int) $linea['id_producto']] ?? [];
            $np      = trim((string) ($linea['numero_parte'] ?? ''));
            if (($np === '' && count($propias) > 1) || ($np !== '' && $propias && !in_array($np, $propias, true))) {
                $nombre = ProductoInventario::whereKey((int) $linea['id_producto'])->value('NOMBRE');
                return $np === ''
                    ? "Elige la equivalencia (el número de parte) que se entrega de «{$nombre}»."
                    : "El número de parte {$np} no es una equivalencia de «{$nombre}».";
            }
        }
        return null;
    }

    public function previewSalidaPdf(Request $request)
    {
        if ($error = $this->errorSinPermisoMovimiento($request)) {
            return $error;
        }
        $data = $request->validate([
            'id_almacen'           => 'required|integer|exists:almacenes,ID_ALMACEN',
            'fecha'                => 'nullable|date',
            'id_frente_destino'    => 'nullable|integer|exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL,ESTATUS_FRENTE,ACTIVO',
            // El almacén destino elegido cuando el proyecto lo manejan varios: sin él,
            // almacenDestinoDeSalida no sabe si la salida va por traspaso (ver abajo).
            'id_almacen_destino'   => 'nullable|integer|exists:almacenes,ID_ALMACEN',
            'lineas'               => 'required|array|min:1',
            'lineas.*.id_producto'  => 'required|integer|exists:productos_inventario,ID_PRODUCTO',
            // La vista previa NUNCA debe dejar pasar una salida que deje el saldo en negativo:
            // el material que no existe no se puede entregar. Por eso exigimos gt:0 y validamos
            // el saldo SIEMPRE (sin excepción permitir_negativo) — la revisión de stock es el
            // paso previo obligatorio antes de generar la Nota de Entrega.
            'lineas.*.cantidad'     => 'required|numeric|gt:0',
            'lineas.*.numero_parte' => 'nullable|string|max:100',
            // Bolsa de la que sale ESTA línea. Mismas reglas que en registrarMovimientoLote:
            // 0 es la común y la pertenencia la valida bolsaOrigenElegida(), para que el aviso
            // se calcule sobre exactamente lo que va a pasar al registrar.
            'lineas.*.id_frente_saldo' => 'nullable|integer|min:0',
            // Destino de ESE renglón (columna DESTINO de la nota horizontal). Texto libre.
            'lineas.*.destino'      => 'nullable|string|max:150',
        ] + $this->reglasNotaSalida());   // los mismos datos de la Nota que al registrar
        $data = $this->solicitanteEsQuienRecibe($data);

        $this->assertPuedeVerAlmacen($request, (int) $data['id_almacen']);
        if ($error = $this->errorNumeroParte($data['lineas'])) {
            return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
        }

        $productos = ProductoInventario::whereIn('ID_PRODUCTO',
                collect($data['lineas'])->pluck('id_producto')->map(fn ($n) => (int) $n)->all())
            ->get(['ID_PRODUCTO', 'CODIGO', 'NOMBRE', 'UM'])->keyBy('ID_PRODUCTO');

        // Gate de stock: rechaza cualquier línea que supere el saldo disponible. La Nota de
        // Entrega solo se genera si TODO el material solicitado existe físicamente — NO se
        // permite negativo en este flujo, ni siquiera a super.admin.
        //
        // Dos comprobaciones, las mismas que hará el registro: (1) que haya tanto material en
        // TODO el almacén y (2) que alcance entre la bolsa de la que sale (la elegida, o la del
        // proyecto destino) y la común. De otro proyecto no se toma por su cuenta
        // (InventarioService::aplicarSalidaConCascada): apoyarse en otro se elige en «¿De qué
        // proyecto sale?», y si no alcanza se dice quién tiene saldo.
        $almacenOrigen = Almacen::with('frentes:ID_FRENTE')->find((int) $data['id_almacen']);
        $separaSaldo   = $almacenOrigen?->separaPorProyecto() ?? false;
        // Saldo de estos productos en el almacén, FILA POR FILA (una por bolsa) y con el
        // nombre del proyecto. Una sola consulta y el reparto se calcula abajo en PHP: las
        // bolsas "propias" ya no son las mismas para todo el lote —cada línea elige la suya—
        // así que no se puede agregar en SQL con un único WHERE de bolsas.
        $filasStock = AlmacenStock::where('almacen_stock.ID_ALMACEN', (int) $data['id_almacen'])
            ->whereIn('almacen_stock.ID_PRODUCTO', $productos->keys()->all())
            ->leftJoin('frentes_trabajo as f', 'f.ID_FRENTE', '=', 'almacen_stock.ID_FRENTE')
            ->get(['almacen_stock.ID_PRODUCTO', 'almacen_stock.ID_FRENTE', 'almacen_stock.CANTIDAD', 'f.NOMBRE_FRENTE'])
            ->groupBy('ID_PRODUCTO');

        // Lo pedido y la bolsa elegida, POR PRODUCTO. Las cantidades se agregan antes de
        // comparar: el endpoint real (registrarMovimientoLote → registrarSalida) descuenta
        // línea a línea sobre el mismo saldo bloqueado, así que dos líneas del mismo producto
        // se suman. Comparar cada línea suelta dejaría pasar un preview que el "Registrar"
        // rechazaría. Las bolsas elegidas también se juntan: el mismo producto puede salir de
        // varios proyectos a la vez (una línea por proyecto).
        $pedidoPorProducto = [];
        $bolsasPorProducto = [];
        $sinEleccion       = [];
        foreach ($data['lineas'] as $l) {
            $idp = (int) $l['id_producto'];
            $pedidoPorProducto[$idp] = ($pedidoPorProducto[$idp] ?? 0.0) + (float) $l['cantidad'];

            $bolsa = $this->bolsaOrigenElegida($almacenOrigen, $l['id_frente_saldo'] ?? null);
            if ($bolsa !== null) {
                $bolsasPorProducto[$idp][$bolsa] = $bolsa;
            } else {
                $sinEleccion[$idp] = true;
            }
        }
        // Repartido entre proyectos hacia un destino con almacén propio: el registro lo
        // rechazaría (viaja como traspaso), así que la vista previa tampoco lo deja pasar.
        if (!empty($data['id_frente_destino'])
            && ($error = $this->errorRepartoEnTraspaso($bolsasPorProducto, $sinEleccion))
            && is_int($this->almacenDestinoDeSalida($data, (int) $data['id_frente_destino']))) {
            return response()->json(['message' => $error, 'errors' => ['lineas' => [$error]]], 422);
        }

        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

        $excesos  = [];
        $sinSaldo = [];
        foreach ($pedidoPorProducto as $idp => $pedido) {
            $nombre = $productos[$idp]->NOMBRE ?? ('#' . $idp);
            $filas  = $filasStock->get($idp, collect());
            $disp   = (float) $filas->sum('CANTIDAD');

            // No hay tanto material en TODO el almacén: eso sí es un error.
            if ($pedido > $disp) {
                $excesos[] = $nombre . ' (' . $num($pedido) . ' > ' . $num($disp) . ')';
                continue;
            }

            // Bolsas de las que puede salir ESTE producto: las que eligió su fila y, si no eligió,
            // la del proyecto destino — más la común. De otro proyecto no se toma por su cuenta
            // (ver InventarioService::aplicarSalidaConCascada): si no alcanza, la vista previa lo
            // rechaza igual que el registro, en vez de dejar seguir hasta que falle al guardar.
            // Sin separación por proyecto el almacén es una sola bolsa.
            $propias = array_values(array_unique(array_merge(...array_map(
                fn ($b) => InventarioService::bolsasPropias($b),
                $bolsasPorProducto[$idp] ?? [$data['id_frente_destino'] ?? null],
            ))));
            $propio = !$separaSaldo ? $disp : (float) $filas->whereIn('ID_FRENTE', $propias)->sum('CANTIDAD');

            // El resto está en otros proyectos: se dice quién tiene, para elegirlo como apoyo.
            if (round($pedido - $propio, 3) > 0) {
                $otros = $filas->whereNotIn('ID_FRENTE', $propias)->where('CANTIDAD', '>', 0)->sortByDesc('CANTIDAD')
                    ->map(fn ($o) => ($o->NOMBRE_FRENTE ?: 'sin proyecto') . ' (' . $num($o->CANTIDAD) . ')')->values();
                $sinSaldo[] = $nombre . ' tiene ' . $num($propio) . ' en su proyecto; tienen saldo: ' . $otros->implode(', ');
            }
        }
        if (!empty($excesos)) {
            return response()->json([
                'message' => 'Las cantidades superan el saldo disponible en: ' . implode(', ', $excesos) . '.',
            ], 422);
        }
        if (!empty($sinSaldo)) {
            return response()->json([
                'message' => implode('. ', $sinSaldo) . '. Si lo van a apoyar, elige ese proyecto en «¿De qué proyecto sale?».',
            ], 422);
        }

        // $almacenOrigen ya se cargó arriba para decidir las bolsas de saldo: no se vuelve a consultar.
        return $this->respuestaVistaPreviaNota($data, $productos, $almacenOrigen);
    }

    /**
     * El PDF de la VISTA PREVIA de una Nota de Entrega (NE-VISTA-PREVIA), sin tocar BD. Lo
     * usan las dos pantallas que despachan con nota, cada una después de sus propias
     * validaciones: la salida de /admin/almacen (previewSalidaPdf) y "Registrar y despachar"
     * de la recepción (previewRecepcionDespacho).
     */
    private function respuestaVistaPreviaNota(array $data, $productos, ?Almacen $almacen)
    {
        // ── Armar $datos y $movs en MEMORIA (mismas claves que notaEntregaPdf) ──
        // Los atributos de modelos (frente, almacen, productos) pasan por el cast
        // App\Casts\MojibakeFix automaticamente. Para los campos que vienen del
        // request directamente (numero_rq, solicitante, etc.) NO
        // hay cast, asi que llamamos MojibakeFix::fix() de defensa por si el usuario
        // pega texto con mojibake en el formulario (caso raro pero posible).
        $frente  = !empty($data['id_frente_destino'])
            ? \App\Models\FrenteTrabajo::find((int) $data['id_frente_destino'])
            : null;
        $fixReq = fn ($v) => \App\Casts\MojibakeFix::fix($v) ?? '';

        $datos = [
            'numero_nota'   => 'NE-VISTA-PREVIA',
            'proyecto'      => $frente?->NOMBRE_FRENTE ?? '',
            'contrato'      => $frente ? (\App\Support\DatosNotaSalida::contratoDe($frente->ID_FRENTE) ?? '') : '',
            'fecha'         => !empty($data['fecha'])
                ? \Carbon\Carbon::parse($data['fecha'])->format('d/m/Y')
                : now()->format('d/m/Y'),
            // La nota todavia no existe, asi que su hora de emision es AHORA — es la que
            // llevara cuando se guarde. Mismo formato que el sitio real (ver notaEntregaPdf).
            'hora'          => now()->format('h:i A'),
            'rq'            => $fixReq($data['numero_rq'] ?? ''),
            'solicitante'   => $fixReq($data['solicitante'] ?? ''),
            'departamento'  => $fixReq($data['departamento'] ?? ''),
            'almacen'       => $almacen?->NOMBRE ?? '',
            // trim, como la Nota emitida y la hecha sin internet: la vista previa no difiere.
            'entregado_por' => trim((string) ($almacen?->ALMACENISTA ?? '')),
            'cargo_entrega' => trim((string) ($almacen?->CARGO_ALMACENISTA ?? '')),
            'motivo'        => $fixReq($data['motivo'] ?? ''),
            'recibido_por'  => $fixReq($data['recibido_por'] ?? ''),
            'cargo_recibe'  => $fixReq($data['cargo_recibe'] ?? ''),
            // Lo mismo que decidirá el registro: sin almacén destino (consumo) y el proyecto
            // es de este almacén. Si el destino no se puede deducir, no es consumo interno.
            'consumo_interno' => $frente !== null
                && $this->almacenDestinoDeSalida($data, (int) $frente->ID_FRENTE) === null
                && $this->esConsumoInterno($almacen, $frente->ID_FRENTE),
        ] + array_map(fn ($v) => $fixReq($v ?? ''), $this->logistica->transporteDe($data));

        // Cada $m del blade lee: CANTIDAD, producto->{UM, NOMBRE, CODIGO} y frente->NOMBRE_FRENTE.
        // Armamos stdClass que cumple ese contrato — la coleccion mantiene el orden del
        // payload para que el preview se vea EXACTO al PDF final. NOMBRE pasa por
        // el cast de ProductoInventario, no necesita fix manual.
        //
        // ID_PRODUCTO / ID_FRENTE van aunque el blade no los lea: renderNotaEntregaPdfBinary
        // agrupa los renglones por ellos, y sin los campos PHP avisa "Undefined property" —que
        // en una peticion real Laravel convierte en ErrorException, tumbando la vista previa—
        // y ademas TODAS las lineas caian en la misma clave, dejando la nota en un solo
        // renglon con la suma de todo. Este objeto tiene que cumplir el contrato COMPLETO del
        // movimiento, no solo lo que la vista lee hoy.
        $movs = collect($data['lineas'])->map(function ($l) use ($productos, $frente) {
            return (object) [
                'ID_PRODUCTO'  => (int) $l['id_producto'],
                'ID_FRENTE'    => $frente?->ID_FRENTE,
                'CANTIDAD'     => (float) $l['cantidad'],
                // Nº de parte específico (filtros): el preview también lo muestra, igual que
                // el PDF final. El blade lo lee null-safe, así que si no vino queda vacío.
                'NUMERO_PARTE' => $l['numero_parte'] ?? null,
                'DESTINO_ITEM' => TandasNota::destino($l['destino'] ?? null),
                'producto'     => $productos[(int) $l['id_producto']] ?? null,
                // Frente de ESTA linea — lo lee la columna DESTINO del formato HORIZONTAL.
                // En el preview la nota entera va a un solo frente (el formulario pide uno
                // solo), asi que todas las lineas comparten el mismo; en una nota YA GUARDADA
                // cada movimiento trae el suyo y pueden diferir (ver la vista horizontal).
                'frente'       => $frente,
            ];
        });

        // Mismo almacen de origen que emitira el PDF definitivo -> mismo formato y mismos
        // firmantes. Asi la vista previa nunca miente sobre la hoja que va a salir impresa.
        $binary = $this->renderNotaEntregaPdfBinary($datos, $movs, true, $almacen);
        $headers = [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Vista_Previa_Nota_Entrega.pdf"',
            // No cachear el preview — cada cambio del usuario debe regenerar.
            'Cache-Control'       => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'              => 'no-cache',
        ];

        return response($binary, 200, $headers);
    }

    /**
     * Construye y serializa el PDF de la Nota de Entrega a partir de los datos ya
     * normalizados — NO toca BD. Lo usan dos endpoints:
     *   • notaEntregaPdf()  → con datos cargados de movimientos persistidos.
     *   • previewSalidaPdf() → con datos del request, sin commit (vista previa).
     *
     * El formato decide la HOJA y la PLANTILLA, y es lo ÚNICO que cambia entre las dos notas
     * (ver Almacen::FORMATOS_NOTA):
     *   VERTICAL   → A4 de pie    + admin.almacen.nota_entrega_pdf  (VID-FO-GEN-019)
     *   HORIZONTAL → A4 acostada  + admin.almacen.nota_entrega_horizontal_pdf
     *
     * El cabezote se mide contra el ancho real de la página y el resto (márgenes, fuente,
     * grosor de línea, numeración) es idéntico en los dos, así que ninguno necesita su
     * propia copia de esta función. Elegir formato cuesta una comparación de strings: no
     * hay consulta extra, ni caché, ni rama lenta.
     *
     * Retorna el binario del PDF (string) para que el caller decida headers y
     * disposition. Usa Output('','S') que devuelve el contenido como string sin
     * escribir a stdout/headers.
     */
    private function renderNotaEntregaPdfBinary(
        array $datos,
        $movs,
        bool $esPreview = false,
        ?Almacen $almacen = null,
        ?string $formato = null,
        ?\Illuminate\Support\Collection $correcciones = null,
        bool $conDevoluciones = true
    ): string {
        $correcciones ??= collect();
        // El papel lista PRODUCTOS, no tramos de saldo. Cuando una salida tuvo que tomar de
        // varias bolsas (InventarioService::aplicarSalidaConCascada) el kardex guarda un
        // movimiento por bolsa, y sin esto la Nota imprimia el mismo producto dos veces
        // (60 + 10) por algo que se entrego una sola vez. La bolsa NO se imprime en la nota
        // -es contabilidad interna y vive en el kardex-, asi que sumar los tramos no oculta
        // nada; el total entregado es justamente lo que hay que firmar.
        //
        // La clave es producto + frente + Nº DE PARTE + DESTINO, no solo el producto:
        //  · frente  → el mismo producto entregado a dos frentes son dos entregas.
        //  · nº parte→ en filtros, dos renglones del mismo producto pueden llevar partes
        //              DISTINTAS (el operario elige la equivalencia al despachar). Fundirlos
        //              imprimia una sola linea con la primera parte, y la segunda no aparecia
        //              en el documento firmado.
        //  · destino → lo escrito en el renglón de la nota horizontal (DESTINO_ITEM).
        // Los tramos de una misma cascada comparten los cuatro campos, que es justo lo que hay
        // que sumar. Ninguna de las dos combinaciones sale del flujo normal (una nota va a un
        // frente), pero ?ids= si puede armarlas.
        //
        // Va aqui, el UNICO punto por el que pasan los dos formatos y tambien la vista
        // previa -donde es un no-op, porque alli cada linea ya viene entera-.
        //
        // IDS_TRAMOS lleva los movimientos que suma la línea: lo devuelto de CUALQUIERA de
        // ellos es de esa línea (antes se miraba solo el del primer tramo).
        //
        // Con $correcciones (la nota ORIGINAL, ?version=original) la línea de un producto
        // corregido imprime lo que decía ANTES de su primera corrección, y CANTIDAD_CORREGIDA
        // lo que dice hoy: la vista la pinta en rojo. CorreccionNotaService ya garantiza que
        // un producto corregido va en una sola línea.
        $originales = \App\Models\CorreccionNota::originales($correcciones);
        $movs = collect($movs)
            ->groupBy(fn ($m) => $m->ID_PRODUCTO . '-' . $m->ID_FRENTE . '-' . ($m->NUMERO_PARTE ?? '') . '-' . ($m->DESTINO_ITEM ?? ''))
            ->map(function ($tramos) use ($originales) {
                // Clon: se toca solo la copia que se imprime, nunca el modelo del kardex.
                $fila = clone $tramos->first();
                $fila->CANTIDAD = $tramos->sum('CANTIDAD');
                $fila->IDS_TRAMOS = $tramos->pluck('ID_MOVIMIENTO')->filter()->values()->all();
                if (isset($originales[(int) $fila->ID_PRODUCTO])) {
                    $fila->CANTIDAD_CORREGIDA = $fila->CANTIDAD;
                    $fila->CANTIDAD = $originales[(int) $fila->ID_PRODUCTO];
                }
                return $fila;
            })
            ->values();
        // Se recibe el ALMACEN entero porque de el salen los FIRMANTES del formato horizontal
        // (ver Almacen::firmantesNota()) — esos son siempre los del almacen que despacha, no
        // hay version historica de ellos.
        //
        // UNICO punto donde se normaliza el formato: llega el valor tal cual y cae al vertical
        // de siempre si no es un formato conocido — asi ninguna nota se queda sin PDF por un
        // valor raro (o porque el almacen ya no exista).
        //
        // $formato es el formato CONGELADO de una nota ya emitida
        // (movimientos_inventario.FORMATO_NOTA): una nota firmada se reimprime como salio,
        // aunque el almacen haya cambiado de plantilla despues. Cuando llega null —vista
        // previa, o notas anteriores a esa columna— se usa el formato ACTUAL del almacen,
        // que es lo unico que se puede saber.
        $horizontal = Almacen::normalizarFormatoNota($formato ?? $almacen?->FORMATO_NOTA) === Almacen::FORMATO_NOTA_HORIZONTAL;

        $vista = $horizontal
            ? 'admin.almacen.nota_entrega_horizontal_pdf'
            : 'admin.almacen.nota_entrega_pdf';

        // Lo que VOLVIÓ de esta nota (DevolucionService las liga a su salida con
        // ID_MOVIMIENTO_RELACIONADO). El papel firmado no se toca: si hay devoluciones se
        // añade un bloque al pie que las lista; si no hay, la nota sale igual que siempre.
        // Sin $conDevoluciones (la versión CORREGIDA de una nota corregida) no se marcan:
        // van en la original, que es el papel que se firmó (ver notaEntregaPdf).
        $devoluciones = !$conDevoluciones ? collect() : MovimientoInventario::with('producto:ID_PRODUCTO,CODIGO,NOMBRE,UM')
            ->where('TIPO', MovimientoInventario::TIPO_DEVOLUCION)
            ->whereIn('ID_MOVIMIENTO_RELACIONADO', $movs->pluck('IDS_TRAMOS')->flatten())
            ->orderBy('FECHA')->orderBy('ID_MOVIMIENTO')
            ->get();

        // UNA nota = UNA hoja. El formulario se rellena con renglones vacios hasta su
        // numero oficial (20 de pie, 12 acostada), pero lo que ocupa cada renglon depende de
        // lo que se entrega: un nombre largo o un nº de parte parten la descripcion en dos o
        // tres lineas, y el bloque de devoluciones suma alto al pie. Con numeros fijos eso
        // empujaba el final de la nota a una 2.ª hoja que solo traia el cabezote.
        //
        // Por eso se ARMA y se MIDE: si no cabe en una hoja, se quitan renglones VACIOS (los
        // que haga falta, buscando el mayor numero que aun cabe) y, si ni sin relleno cabe,
        // se pasa la tabla de items a modo compacto (letra y aire de celda menores). Solo si
        // aun asi no entra la nota sigue en mas hojas —nunca se recorta un item—: las de antes
        // de TandasNota con mas de RENGLONES renglones, nombres muy largos en la acostada o un
        // pie de devoluciones muy largo.
        $filasOficiales = $horizontal ? self::NOTA_FILAS_HORIZONTAL : self::NOTA_FILAS_VERTICAL;
        $nuevo = function () use ($horizontal, $datos, $esPreview, $correcciones): NotaEntregaPDF {
            $pdf = new NotaEntregaPDF($horizontal ? 'L' : 'P', 'mm', 'A4', true, 'UTF-8', false);
            // El formato se le DICE, no se deduce. El cabezote arma un sello distinto para cada
            // uno y antes lo averiguaba mirando si $fechaHora venia vacia — un contrato
            // implicito: rellenar esa propiedad para el vertical le habria cambiado el sello sin
            // que nada lo dijera.
            $pdf->horizontal = $horizontal;
            // Fecha y hora al sello, SOLO en horizontal: su cuerpo ya no las imprime (el vertical
            // si, dentro de "FECHA DE ENTREGA"). Se arma aqui —y no en el Header— para no meter
            // formato de fechas dentro de la clase del PDF.
            if ($horizontal) {
                $pdf->fechaHora = trim(
                    'FECHA: ' . ($datos['fecha'] ?? '')
                    . '   HORA: ' . ($datos['hora'] ?? '')
                );
            }
            $pdf->setPrintHeader(true);
            // Footer desactivado: ya no imprimimos "Sistema de Gestión VIDALSA" al pie.
            // La Nota de Entrega es un formulario oficial impreso (VID-FO-GEN-019), no un
            // reporte interno — el footer del sistema sobraba.
            $pdf->setPrintFooter(false);
            // El cabezote arranca en y=16 (16mm de aire desde el borde superior del papel)
            // y mide 24mm/68pt -> bottom = 40mm. top=40 = bottom del cabezote: el body
            // arranca PEGADO al cabezote, sin franja blanca entre ambos. Si subes/bajas
            // $cabY o $headerHeight en NotaEntregaPDF::Header(), recalcular este top
            // (= cabY + cabH).
            $pdf->SetMargins(10, 40, 10);
            $pdf->SetHeaderMargin(16);
            // Borde blanco SIMETRICO arriba/abajo: el cabezote deja 16mm de aire en el
            // tope (y=cabY=16), asi que el margen de quiebre de pagina —que es el blanco
            // inferior cuando el contenido llega al fondo— tambien es 16mm. FooterMargin
            // queda inerte porque setPrintFooter(false) no dibuja pie.
            $pdf->SetFooterMargin(10);
            $pdf->SetAutoPageBreak(true, 16);
            $pdf->SetTitle('Nota de Entrega de Materiales' . ($esPreview ? ' (Vista previa)' : '')
                . ($correcciones->isNotEmpty() ? ' (original, antes de corregir)' : ''));
            $pdf->SetAuthor('Constructora Vidalsa 27, C.A.');
            $pdf->SetCreator('Sistema de Gestión VIDALSA');
            return $pdf;
        };
        // Una nota (sus renglones, $movsNota) en hojas nuevas del $pdf.
        $pintar = function (NotaEntregaPDF $pdf, $movsNota, string $numero, int $filas, bool $compacto) use (
            $horizontal, $datos, $vista, $devoluciones, $almacen, $correcciones
        ): NotaEntregaPDF {
            // El N° de Nota va en el cabezote (esquina derecha, donde antes estaba "CODIGO:").
            // Header() lo lee de esta propiedad pública al abrir cada hoja.
            $pdf->numeroNota = $numero;
            $pdf->empezarNota();
            $pdf->AddPage();
            // Línea fina (0.15mm) para que las tablas HTML del cuerpo usen el mismo
            // grosor que el cabezote — TCPDF usa SetLineWidth como default para los
            // bordes de tablas en writeHTML.
            $pdf->SetLineWidth(0.15);
            $pdf->SetFont('helvetica', '', 9.5);
            // En compacto tambien se cierra el interlineado: el alto minimo de cada renglon lo
            // pone el line-height (1,25 por defecto en TCPDF), no la letra ni el cellpadding.
            // Siempre se pone: la nota anterior del mismo PDF pudo dejarlo en compacto.
            $pdf->setCellHeightRatio($compacto ? 0.9 : K_CELL_HEIGHT_RATIO);

            $html = view($vista, [
                'datos' => $datos,
                'movs'  => $movsNota,
                'devoluciones' => $devoluciones,
                // Solo en la nota ORIGINAL de una nota corregida: el bloque rojo del pie.
                'correcciones' => $correcciones,
                // Solo lo consume la vista horizontal; la vertical lleva sus dos firmas armadas
                // con 'entregado_por'/'cargo_entrega' y nunca lee esto, por eso alli va vacio.
                // Con el formato congelado una nota horizontal SI puede quedarse sin almacen (si
                // lo borraron despues), asi que los bloques caen a un almacen vacio: cinco firmas
                // en blanco, que es un formulario valido, en vez de reventar el PDF.
                'firmantes' => $horizontal ? Almacen::conRecibido(
                    $almacen?->firmantesNota() ?? (new Almacen())->firmantesNota(),
                    $datos['recibido_por'] ?? '',
                    $datos['cargo_recibe'] ?? '',
                ) : [],
                'minFilas'  => $filas,
                'compacto'  => $compacto,
            ])->render();
            $pdf->writeHTML($html, true, false, true, false, '');
            return $pdf;
        };
        // La mejor forma de una nota sola: [el PDF ya armado, relleno, compacto].
        $medir = function ($movsNota, string $numero) use ($nuevo, $pintar, $filasOficiales): array {
            $armar = fn (int $filas, bool $compacto) => $pintar($nuevo(), $movsNota, $numero, $filas, $compacto);
            $items = $movsNota->count();
            [$pdf, $filas, $compacto] = [$armar($filasOficiales, false), $filasOficiales, false];
            if ($pdf->getNumPages() > 1 && $items < $filasOficiales) {
                // Busqueda binaria del mayor relleno que cabe (cada intento es un PDF en memoria).
                $sinRelleno = $armar($items, false);
                [$pdf, $filas] = [$sinRelleno, $items];
                if ($sinRelleno->getNumPages() === 1) {
                    $noCabe = $filasOficiales;
                    while ($noCabe - $filas > 1) {
                        $medio = intdiv($filas + $noCabe, 2);
                        $intento = $armar($medio, false);
                        if ($intento->getNumPages() === 1) { [$filas, $pdf] = [$medio, $intento]; } else { $noCabe = $medio; }
                    }
                }
            }
            if ($pdf->getNumPages() > 1) {
                $enCompacto = $armar($items, true);
                if ($enCompacto->getNumPages() <= $pdf->getNumPages()) {
                    [$pdf, $filas, $compacto] = [$enCompacto, $items, true];
                }
            }
            return [$pdf, $filas, $compacto];
        };

        // Una nota emitida trae solo sus renglones. La VISTA PREVIA de una salida con más de
        // TandasNota::RENGLONES muestra las notas en que se va a emitir, cada una en sus hojas
        // y con su paginación: los renglones ya vienen en el orden en que TandasNota los reparte.
        $tandas = $esPreview ? $movs->chunk(TandasNota::RENGLONES)->map->values()->values() : collect([$movs]);
        $numero = $datos['numero_nota'] ?? '';
        if ($tandas->count() === 1) {
            [$pdf] = $medir($movs, $numero);
        } else {
            $deEsta = fn (int $i) => $numero . ' (' . ($i + 1) . '/' . $tandas->count() . ')';
            // Lo normal: cada nota cabe en una hoja con el relleno oficial (lo primero que prueba
            // $medir). Se pintan todas de una vez; solo si alguna se pasa se mide cada una, que
            // arma cada nota dos veces o más.
            $pdf = $nuevo();
            $cabe = true;
            foreach ($tandas as $i => $tanda) {
                $antes = $pdf->getNumPages();
                $pintar($pdf, $tanda, $deEsta($i), $filasOficiales, false);
                if ($pdf->getNumPages() - $antes > 1) { $cabe = false; break; }
            }
            if (! $cabe) {
                $pdf = $nuevo();
                foreach ($tandas as $i => $tanda) {
                    [, $filas, $compacto] = $medir($tanda, $deEsta($i));
                    $pintar($pdf, $tanda, $deEsta($i), $filas, $compacto);
                }
            }
        }
        // Numeracion de paginas: con el documento ya completo (ver sellarPaginacion).
        $pdf->sellarPaginacion();

        return $pdf->Output('', 'S');
    }

    /**
     * Devuelve los movimientos SALIDA que componen la Nota referenciada por
     * `?numero=` (NUMERO_NOTA) o `?ids=` (lista de ID_MOVIMIENTO). Aplica los
     * mismos chequeos de seguridad que el endpoint público: un único almacén
     * y que el usuario pueda verlo. Devuelve null si no se especificó nada.
     */
    private function buscarMovimientosDeNota(Request $request): ?\Illuminate\Database\Eloquent\Collection
    {
        $numero = trim((string) $request->query('numero', ''));
        $idsRaw = (string) $request->query('ids', '');

        // La Nota de Entrega cubre SALIDAS puras y también las TRASPASO_SALIDA generadas
        // por la rama "salida hacia otro proyecto" del flujo unificado (mismo PDF).
        $q = MovimientoInventario::with(['producto', 'almacen', 'frente', 'usuario'])
            ->whereIn('TIPO', [MovimientoInventario::TIPO_SALIDA, MovimientoInventario::TIPO_TRASPASO_SALIDA])
            ->orderBy('ID_MOVIMIENTO');

        if ($numero !== '') {
            $q->where('NUMERO_NOTA', $numero);
        } elseif ($idsRaw !== '') {
            $ids = IdsEnviados::leer($idsRaw);
            if (empty($ids)) return null;
            $q->whereIn('ID_MOVIMIENTO', $ids);
        } else {
            return null;
        }

        $movs = $q->get();
        if ($movs->isEmpty()) return $movs;

        // Defensa: la cabecera de la nota se construye con $movs->first(), así que
        // mezclar movimientos de almacenes distintos en una sola nota produciría un
        // PDF engañoso → rechazamos. registrarMovimientoLote siempre crea las líneas
        // en un único almacén, pero defendemos contra ?ids= adversariales.
        abort_if(
            $movs->pluck('ID_ALMACEN')->unique()->count() > 1,
            400,
            'Los movimientos de la nota deben pertenecer a un único almacén.'
        );
        $this->assertPuedeVerAlmacen($request, (int) $movs->first()->ID_ALMACEN);
        return $movs;
    }

    /**
     * Elimina TODA la Nota de Entrega identificada por ?numero=NE-YYYY-NNNN.
     * En la misma transacción reversa el stock por cada línea (suma de vuelta
     * lo que la SALIDA había restado) con una DEVOLUCION enlazada a esa salida
     * (InventarioService::registrarDevolucion) — esto crea una fila de kardex
     * que documenta la reversión (auditable) y NO borra los movimientos SALIDA
     * originales (el kardex sigue siendo append-only y verificable).
     *
     * Devolución y no ENTRADA suelta porque una nota anulada es material que no se
     * consumió: con el enlace, el consumo de esas salidas queda en 0 y el material vuelve
     * a la bolsa de la que salió. Si parte ya se había devuelto, solo se revierte lo que
     * falta — revertir la cantidad entera lo sumaría dos veces.
     *
     * Permiso: almacen.nota.eliminar (gateado en routes/web.php). Los movimientos
     * del lote deben pertenecer a un único almacén y el usuario debe poder verlo.
     */
    public function eliminarNota(Request $request)
    {
        $numero = trim((string) $request->query('numero', $request->input('numero', '')));
        if ($numero === '') {
            return response()->json(['message' => 'Ingresa un N° de Nota.'], 422);
        }

        // Pre-chequeos FUERA de la transacción: sirven sólo para devolver un 404/422/400 barato
        // con el mensaje correcto. La lectura autoritativa se repite bajo lock más abajo — sin
        // eso, dos peticiones concurrentes (doble clic / dos pestañas) leerían ambas la misma
        // nota vigente y acreditarían el stock DOS veces.
        //
        // Buscamos por NUMERO_NOTA SIN filtrar el tipo: la misma nota puede ser una SALIDA pura
        // o una TRASPASO_SALIDA (envío a otro almacén/proyecto). Filtrar solo TIPO_SALIDA daba un
        // 404 engañoso para las notas de traspaso, que SÍ existen y se listan con su PDF.
        $previa = MovimientoInventario::where('NUMERO_NOTA', $numero)->get();

        if ($previa->isEmpty()) {
            return response()->json(['message' => 'No se encontró ninguna Nota con ese código.'], 404);
        }

        // Si la nota incluye un ENVÍO (traspaso), NO se revierte aquí: el traspaso movió stock por
        // su propio flujo (salida en origen + entrada al confirmar en destino) y tiene su propia
        // anulación. Revertirlo con una ENTRADA simple lo desincronizaría y duplicaría stock.
        if ($previa->contains(fn ($m) => $m->TIPO === MovimientoInventario::TIPO_TRASPASO_SALIDA)) {
            return response()->json([
                'message' => 'Esta Nota corresponde a un envío a otro almacén/proyecto (traspaso). Para anularla, cancela el traspaso desde Recepción, no desde aquí.',
            ], 422);
        }

        abort_if(
            $previa->pluck('ID_ALMACEN')->unique()->count() > 1,
            400,
            'Los movimientos de la nota deben pertenecer a un único almacén.'
        );
        $this->assertPuedeVerAlmacen($request, (int) $previa->first()->ID_ALMACEN);

        try {
            // transaccionAlDia: si choca con otra operación simultánea del producto, se repite sola.
            $this->inventario->transaccionAlDia(function () use ($request, $numero) {
                // Relectura bajo lock: la primera transacción que llegue aquí gana. La segunda
                // se queda esperando el lock y, cuando entra, ya ve NUMERO_NOTA=null → colección
                // vacía → aborta sin revertir nada por segunda vez.
                $movs = MovimientoInventario::where('NUMERO_NOTA', $numero)
                    ->orderBy('ID_MOVIMIENTO')
                    ->lockForUpdate()
                    ->get();

                if ($movs->isEmpty()) {
                    throw new RuntimeException('Esta Nota ya fue eliminada por otra operación.');
                }
                // Las bolsas de sus productos en el orden de cualquier salida, como la devolución.
                $this->inventario->bloquearSaldos((int) $movs->first()->ID_ALMACEN, $movs->pluck('ID_PRODUCTO')->all());

                $porDevolver = MovimientoInventario::porDevolver($movs);
                foreach ($movs as $m) {
                    // Reversión = DEVOLUCION de lo que falta por volver de esa salida. El
                    // kardex queda con la SALIDA original + su devolución → trazable. El
                    // stock vuelve a su valor previo a la nota.
                    $pendiente = $porDevolver[$m->ID_MOVIMIENTO];
                    if ($pendiente <= InventarioService::EPS) {
                        continue;   // ya se había devuelto entera
                    }
                    $this->inventario->registrarDevolucion($m, $pendiente, [
                        'id_usuario' => optional($request->user())->ID_USUARIO,
                        'motivo'     => "Reversión de Nota {$numero}",
                        'notas'      => "Reversión automática al eliminar la Nota de Entrega {$numero}.",
                    ]);
                }
                // Marcamos los movimientos originales para que no aparezcan más como
                // parte de una nota "vigente": vaciamos NUMERO_NOTA (la fila sigue en
                // el kardex como histórico de la SALIDA, pero no se podrá reimprimir).
                MovimientoInventario::where('NUMERO_NOTA', $numero)->update([
                    'NUMERO_NOTA' => null,
                    // Se va con el número: el formato solo describe una nota emitida, y sin
                    // nota que reimprimir sería metadata muerta (invariante: FORMATO_NOTA
                    // existe si y solo si existe NUMERO_NOTA — ver InventarioService).
                    'FORMATO_NOTA' => null,
                    // El numero se ESCAPA antes de entrar en el SQL: viene de la
                    // peticion (?numero=...) y aqui se interpolaba tal cual dentro de
                    // una cadena SQL. Hoy no es explotable —solo se llega aqui si ese
                    // numero coincide con una nota que existe— pero basta con que
                    // alguien afloje esa busqueda para abrir una inyeccion. quote()
                    // de PDO pone las comillas y escapa lo de dentro.
                    'MOTIVO'      => DB::raw("CONCAT(COALESCE(MOTIVO, ''), "
                                     . DB::getPdo()->quote(" [NOTA {$numero} ELIMINADA]") . ')'),
                ]);
            });
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        return response()->json([
            'message'     => "Nota {$numero} eliminada y stock revertido.",
            'numero_nota' => $numero,
            // $previa, no $movs: $movs solo existe DENTRO del closure de la transacción (se lee
            // bajo lock ahí). Fuera vale null → null->count() lanzaba un 500 tras un borrado que
            // sí había commiteado. $previa (la lectura previa al lock) tiene el mismo recuento.
            'lineas'      => $previa->count(),
        ]);
    }

    /**
     * Deshace un movimiento del kardex — EXCLUSIVO super.admin (gate `can:super.admin`
     * en la ruta). Borrado DURO sin rastro: elimina la fila, revierte el stock y recalcula
     * el saldo de los movimientos posteriores para que el kardex quede coherente. En
     * traspasos deshace ambas patas del par enlazado, y en una salida, sus devoluciones.
     * Si es de un envío, también lo ajusta en Recepción (TraspasoService). Irreversible.
     */
    public function eliminarMovimiento(Request $request, int $id)
    {
        $mov = MovimientoInventario::find($id);
        if (! $mov) {
            return response()->json(['message' => 'El movimiento no existe o ya fue eliminado.'], 404);
        }
        // Coherencia con el resto del módulo: el almacén del movimiento debe ser visible
        // para el usuario (un super.admin GLOBAL los ve todos).
        $this->assertPuedeVerAlmacen($request, (int) $mov->ID_ALMACEN);

        try {
            // Una sola transacción: el kardex y el envío en Recepción cambian juntos o no
            // cambia ninguno. Lo del envío se averigua ANTES de borrar (TraspasoService::
            // prepararDeshacer): después la línea ya no dice de qué movimiento era.
            // transaccionAlDia: el recálculo tiene que ver lo último confirmado (ver ahí).
            [$r, $envios] = $this->inventario->transaccionAlDia(function () use ($id, $request) {
                // El candado va PRIMERO: con REPEATABLE READ la primera lectura normal fija la
                // foto del kardex para toda la transacción. Si prepararDeshacer leyera antes del
                // candado, una devolución de esta salida registrada mientras tanto quedaría fuera
                // del borrado —huérfana— y el recálculo del saldo no la vería.
                $mov = MovimientoInventario::lockForUpdate()->find($id);
                if (! $mov) {
                    throw new RuntimeException('El movimiento no existe o ya fue eliminado.');
                }
                // Y la otra pata del envío: la devolución de un envío bloquea la SALIDA de su
                // nota, no la entrada del destino. Sin esto, deshacer la ENTRADA no esperaba a
                // una devolución en curso y la dejaba fuera del borrado, con su retorno.
                if ($mov->TIPO === MovimientoInventario::TIPO_TRASPASO_ENTRADA && $mov->ID_MOVIMIENTO_RELACIONADO) {
                    MovimientoInventario::whereKey($mov->ID_MOVIMIENTO_RELACIONADO)->lockForUpdate()->first();
                }
                $envio = $this->traspasos->prepararDeshacer($mov);
                // Bajo el candado y con las MISMAS filas que se van a borrar (todos los tramos
                // del ítem, la otra pata, devoluciones y retornos): no puede quedar ninguna en
                // un almacén que el usuario no tiene asignado.
                $this->assertVeAlmacenesDe($request, $envio['ids']);
                $r     = $this->inventario->eliminarMovimientoConReverso($id, $envio['arrastrados']);
                $this->traspasos->reponerLineas($envio['reponer']);

                return [$r, $this->traspasos->quitarLineasDeshechas($envio['lineas'])];
            });
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        // Más de una fila: las patas y tramos de un ítem de envío (con su retorno si se
        // canceló) o una salida con sus devoluciones.
        $msg = $r['eliminados'] > 1
            ? "Movimiento deshecho junto con lo enlazado a él ({$r['eliminados']} filas) y stock recalculado."
            : 'Movimiento deshecho y stock recalculado.';
        foreach ($envios as $envio) {
            $msg .= $envio['borrado']
                ? " El envío {$envio['numero']} se quedó sin ítems y salió de Recepción."
                : " También se quitó del envío {$envio['numero']} en Recepción.";
        }

        return response()->json(['message' => $msg, 'eliminados' => $r['eliminados']]);
    }

    /**
     * Qué se lleva el deshacer de un movimiento, para el aviso de confirmación: el resto de
     * su Nota de Entrega, sus devoluciones y su envío en Recepción. Solo lee. Mismo gate que
     * eliminarMovimiento; lo del envío sale de TraspasoService::resumenDeshacer, que aplica
     * las mismas reglas que el deshacer de verdad.
     */
    public function impactoDeshacerMovimiento(Request $request, int $id)
    {
        $mov = MovimientoInventario::find($id);
        if (! $mov) {
            return response()->json(['message' => 'El movimiento no existe o ya fue eliminado.'], 404);
        }
        $this->assertPuedeVerAlmacen($request, (int) $mov->ID_ALMACEN);

        // Lo que el deshacer va a rechazar se dice antes de confirmar.
        if ($motivo = $this->inventario->motivoNoDeshacer($mov)) {
            return response()->json(['avisos' => [$motivo]]);
        }
        // Y si toca un almacén que el usuario no tiene asignado (misma regla y mismas filas).
        try {
            $ajeno = $this->almacenAjenoDe($request, $this->traspasos->prepararDeshacer($mov)['ids']);
        } catch (Throwable $e) {
            $ajeno = null;   // lo que prepararDeshacer rechace lo dice el deshacer de verdad
        }
        if ($ajeno) {
            return response()->json(['avisos' => [$ajeno]]);
        }

        // Frases cortas: el aviso se lee de un vistazo antes de un paso irreversible.
        $avisos = ['Se revierte el stock y se borra sin dejar rastro.'];

        // La Nota de Entrega la lleva la salida; en un envío recibido, la pata de salida.
        $conNota = match ($mov->TIPO) {
            MovimientoInventario::TIPO_SALIDA, MovimientoInventario::TIPO_TRASPASO_SALIDA => $mov,
            MovimientoInventario::TIPO_TRASPASO_ENTRADA => $mov->ID_MOVIMIENTO_RELACIONADO
                ? MovimientoInventario::find($mov->ID_MOVIMIENTO_RELACIONADO)
                : null,
            default => null,
        };
        if ($conNota?->NUMERO_NOTA) {
            $items = MovimientoInventario::where('NUMERO_NOTA', $conNota->NUMERO_NOTA)->count();
            $avisos[] = $items > 1
                ? "Es 1 de los {$items} ítems de la Nota {$conNota->NUMERO_NOTA}: los demás se quedan."
                : "Es el único ítem de la Nota {$conNota->NUMERO_NOTA}: la nota desaparece.";
        }

        try {
            // Las filas que el deshacer va a borrar, con la MISMA lista que usa él.
            $preparado = $this->traspasos->prepararDeshacer($mov);
            $filas = MovimientoInventario::with('almacen:ID_ALMACEN,NOMBRE')
                ->whereIn('ID_MOVIMIENTO', $preparado['ids'])
                ->where('ID_MOVIMIENTO', '!=', $mov->ID_MOVIMIENTO)
                ->get(['ID_MOVIMIENTO', 'ID_ALMACEN', 'TIPO', 'ID_MOVIMIENTO_RELACIONADO']);
            $envio = $this->traspasos->resumenDeshacer($mov, $preparado);
        } catch (Throwable $e) {
            return response()->json(['avisos' => array_merge($avisos, [MensajeError::para($e)])]);
        }

        // La devolución de un envío y su retorno desde el almacén que lo recibió se deshacen
        // juntos (InventarioService::registrarRetornoEnvio): se dice qué pasa en el otro.
        $otroAlmacen = $filas->first(fn ($f) => (int) $f->ID_ALMACEN !== (int) $mov->ID_ALMACEN)?->almacen?->NOMBRE ?? 'el otro almacén';
        $esRetorno = $mov->TIPO === MovimientoInventario::TIPO_TRASPASO_SALIDA && $mov->ID_MOVIMIENTO_RELACIONADO
            && $filas->contains(fn ($f) => $f->TIPO === MovimientoInventario::TIPO_DEVOLUCION && (int) $f->ID_MOVIMIENTO === (int) $mov->ID_MOVIMIENTO_RELACIONADO);
        if ($esRetorno) {
            $avisos[] = "Es el retorno de una devolución: también se deshace la devolución en {$otroAlmacen}.";
        } elseif ($mov->TIPO === MovimientoInventario::TIPO_DEVOLUCION) {
            if ($filas->contains('TIPO', MovimientoInventario::TIPO_TRASPASO_SALIDA)) {
                $avisos[] = "Es la devolución de un envío: el material vuelve a contarse en {$otroAlmacen}.";
            }
        } else {
            // Sus devoluciones —de una salida o de un envío— se van con él.
            $devoluciones = $filas->where('TIPO', MovimientoInventario::TIPO_DEVOLUCION)->count();
            if ($devoluciones > 0) {
                $avisos[] = $devoluciones === 1
                    ? 'También se deshace su devolución.'
                    : "También se deshacen sus {$devoluciones} devoluciones.";
            }
        }
        if ($envio) {
            $destino = $envio['destino'] ?? 'el almacén destino';
            $avisos[] = match (true) {
                $envio['cancelado']   => "Del envío {$envio['numero']} (cancelado): también se borra su retorno al origen.",
                $envio['con_entrada'] => "Del envío {$envio['numero']}, ya recibido en {$destino}: también se descuenta allá.",
                $envio['recibida']    => "Del envío {$envio['numero']}, ya confirmado en {$destino}: se quita del envío.",
                default               => "Del envío {$envio['numero']} a {$destino}, todavía sin recibir: se quita de Recepción.",
            };
            if ($envio['efecto'] === \App\Services\TraspasoService::EFECTO_BORRAR) {
                $avisos[] = 'Era su único ítem: el envío desaparece.';
            } elseif ($envio['efecto'] === Traspaso::ESTADO_RECIBIDO) {
                $avisos[] = 'El envío queda recibido completo.';
            }
        }

        return response()->json(['avisos' => $avisos]);
    }

    /**
     * Elimina un movimiento SOLO del historial — EXCLUSIVO super.admin (gate `can:super.admin`
     * en la ruta). A diferencia de eliminarMovimiento() (que deshace y recalcula el stock),
     * este NO toca el stock: el saldo de almacen_stock queda igual y solo desaparece la fila
     * del kardex (más su contraparte si es traspaso, o sus devoluciones si es una salida).
     * Irreversible.
     */
    public function eliminarMovimientoSoloHistorial(Request $request, int $id)
    {
        $mov = MovimientoInventario::find($id);
        if (! $mov) {
            return response()->json(['message' => 'El movimiento no existe o ya fue eliminado.'], 404);
        }
        // Mismo control de visibilidad que el deshacer: el almacén del movimiento debe ser
        // visible para el usuario (un super.admin GLOBAL los ve todos).
        $this->assertPuedeVerAlmacen($request, (int) $mov->ID_ALMACEN);

        try {
            $r = $this->inventario->eliminarMovimientoSinReverso($id,
                fn (array $ids) => $this->assertVeAlmacenesDe($request, $ids));
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Throwable $e) {
            return response()->json(['message' => MensajeError::para($e)], 422);
        }

        $msg = $r['eliminados'] > 1
            ? "Registro eliminado del historial junto con lo enlazado a él ({$r['eliminados']} filas). El stock NO se modificó."
            : 'Registro eliminado del historial. El stock NO se modificó.';

        return response()->json(['message' => $msg, 'eliminados' => $r['eliminados']]);
    }

    // ─────────────────────────────────────────────────────────────
    //  Internos
    // ─────────────────────────────────────────────────────────────

    private function validarAlmacen(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'CODIGO'      => ['nullable', 'string', 'max:30', Rule::unique('almacenes', 'CODIGO')->ignore($ignoreId, 'ID_ALMACEN')],
            'NOMBRE'      => ['required', 'string', 'max:150', Rule::unique('almacenes', 'NOMBRE')->ignore($ignoreId, 'ID_ALMACEN')],
            'TIPO'        => ['required', Rule::in([Almacen::TIPO_GENERAL, Almacen::TIPO_PROYECTO])],
            // «Un solo inventario»: ver Almacen::separaPorProyecto. Sin mandarlo, no se toca.
            'INVENTARIO_UNICO' => 'sometimes|boolean',
            'UBICACION'   => 'nullable|string|max:150',
            // ALMACENISTA: nombre del responsable del almacén (aparece como "Entregado por"
            // en la Nota de Entrega). Obligatorio para no dejar el PDF sin
            // firma de quien entrega.
            'ALMACENISTA'       => 'required|string|max:200',
            // CARGO_ALMACENISTA: cargo / titulo (aparece como "CARGO:" en el PDF debajo del
            // NOMBRE del almacenista; sustituye al literal hardcodeado "COORD. DE MATERIALES").
            'CARGO_ALMACENISTA' => 'required|string|max:200',
            // FORMATO_NOTA: que plantilla de Nota de Entrega emite este almacen (VERTICAL =
            // la de siempre, VID-FO-GEN-019 en A4 de pie; HORIZONTAL = A4 acostada).
            // Nullable a proposito: un cliente que no mande el campo NO debe cambiarle el
            // formato al almacen — abajo se resuelve el default al crear y se ignora al
            // editar si no vino.
            'FORMATO_NOTA'      => ['nullable', Rule::in(array_keys(Almacen::FORMATOS_NOTA))],
            // Firmantes fijos del formato HORIZONTAL (ver Almacen::firmantesNota). Todos
            // opcionales: un bloque sin configurar sale como raya en blanco en el PDF, que es
            // un formulario valido. La cedula de ENTREGADO acompaña a ALMACENISTA/CARGO, que
            // ya se validan arriba y los usan LOS DOS formatos.
            'CEDULA_ALMACENISTA' => 'nullable|string|max:20',
            'SOPORTE_1_NOM'      => 'nullable|string|max:120',
            'SOPORTE_1_CAR'      => 'nullable|string|max:120',
            'SOPORTE_1_CED'      => 'nullable|string|max:20',
            'SOPORTE_2_NOM'      => 'nullable|string|max:120',
            'SOPORTE_2_CAR'      => 'nullable|string|max:120',
            'SOPORTE_2_CED'      => 'nullable|string|max:20',
            // SEGURIDAD: persona fija del patio en el formato del cliente. RECIBIDO no tiene
            // campos aquí: cambia en cada entrega y se escribe en la salida (Almacen::conRecibido).
            'SEGURIDAD_NOM'      => 'nullable|string|max:120',
            'SEGURIDAD_CAR'      => 'nullable|string|max:120',
            'SEGURIDAD_CED'      => 'nullable|string|max:20',
            'ESTATUS'           => 'nullable|in:ACTIVO,INACTIVO',
            'NOTAS'             => 'nullable|string',
            // frentes: array de IDs. Obligatorio para AMBOS tipos (GENERAL y PROYECTO) —
            // la asociacion a frentes es la que define que usuarios LOCAL ven el almacen
            // (ver Almacen::visiblesPara). Sin al menos 1 frente, ningun LOCAL lo veria.
            'frentes'           => ['required', 'array', 'min:1'],
            'frentes.*'         => 'integer|exists:frentes_trabajo,ID_FRENTE,deleted_at,NULL',
        ]);

        // Normalizar.
        $data['NOMBRE'] = mb_strtoupper(trim($data['NOMBRE']));
        if (!empty($data['CODIGO']))            $data['CODIGO']            = mb_strtoupper(trim($data['CODIGO']));
        if (!empty($data['UBICACION']))         $data['UBICACION']         = mb_strtoupper(trim($data['UBICACION']));
        if (!empty($data['ALMACENISTA']))       $data['ALMACENISTA']       = mb_strtoupper(trim($data['ALMACENISTA']));
        if (!empty($data['CARGO_ALMACENISTA'])) $data['CARGO_ALMACENISTA'] = mb_strtoupper(trim($data['CARGO_ALMACENISTA']));

        // Firmantes: mismo criterio que ALMACENISTA — MAYUSCULAS, porque asi se imprimen en
        // la nota y asi estan los nombres del resto del sistema. Las cedulas solo se recortan.
        // Un campo que NO viene en el body no se toca (validate() no lo devuelve), asi editar
        // un almacen sin mandar estos campos no borra los firmantes ya configurados.
        foreach (['SOPORTE_1_NOM', 'SOPORTE_1_CAR', 'SOPORTE_2_NOM', 'SOPORTE_2_CAR'] as $campo) {
            if (array_key_exists($campo, $data)) {
                $data[$campo] = mb_strtoupper(trim((string) $data[$campo])) ?: null;
            }
        }
        foreach (['CEDULA_ALMACENISTA', 'SOPORTE_1_CED', 'SOPORTE_2_CED'] as $campo) {
            if (array_key_exists($campo, $data)) {
                $data[$campo] = trim((string) $data[$campo]) ?: null;
            }
        }

        // FORMATO_NOTA: al CREAR se fija siempre (default VERTICAL si no vino); al EDITAR se
        // respeta el actual cuando el campo no viene en el body — mismo criterio que ESTATUS
        // unas lineas mas abajo. La normalizacion vive en el modelo, no se repite aqui.
        if ($ignoreId === null) {
            $data['FORMATO_NOTA'] = Almacen::normalizarFormatoNota($data['FORMATO_NOTA'] ?? null);
        } elseif (!empty($data['FORMATO_NOTA'])) {
            $data['FORMATO_NOTA'] = Almacen::normalizarFormatoNota($data['FORMATO_NOTA']);
        } else {
            unset($data['FORMATO_NOTA']);   // editar sin mandar el campo = no tocar el formato
        }
        
        // Evitar reactivar almacenes inactivos al editarlos sin mandar el campo ESTATUS.
        if ($ignoreId === null) {
            $data['ESTATUS'] = $data['ESTATUS'] ?? 'ACTIVO';
        } else {
            if (empty($data['ESTATUS'])) {
                unset($data['ESTATUS']);
            }
        }

        unset($data['frentes']); // se sincroniza aparte
        return $data;
    }

    private function validarProducto(Request $request, bool $editando = false): array
    {
        // Sin CODIGO: lo pone siempre el sistema (generarCodigoProducto). Como validate()
        // devuelve solo lo validado, un CODIGO que llegara en la petición se descarta.
        $data = $request->validate([
            'NOMBRE'    => 'required|string|max:200',
            'UM'        => 'required|string|max:20',
            'CATEGORIA' => 'nullable|string|max:100',
            // UBICACION: ubicación física en bodega (texto libre, ej. "Estante A3").
            // Se edita en el modal "Editar producto" y se muestra como tooltip al hover de la fila.
            'UBICACION' => 'nullable|string|max:150',
            'ESTATUS'   => 'nullable|in:ACTIVO,INACTIVO',
            'NOTAS'     => 'nullable|string',
        ], [
            'NOMBRE.required'=> 'La descripción del producto es obligatoria.',
            'NOMBRE.max'     => 'La descripción no puede superar los 200 caracteres.',
            'UM.required'    => 'La unidad de medida es obligatoria.',
            'UM.max'         => 'La unidad de medida no puede superar los 20 caracteres.',
            'CATEGORIA.max'  => 'La categoría no puede superar los 100 caracteres.',
            'UBICACION.max'  => 'La ubicación no puede superar los 150 caracteres.',
        ]);

        $data['NOMBRE']    = mb_strtoupper(trim($data['NOMBRE']));
        $data['UM']        = mb_strtoupper(trim($data['UM']));
        $data['CATEGORIA'] = !empty($data['CATEGORIA']) ? mb_strtoupper(trim($data['CATEGORIA'])) : null;
        $data['UBICACION'] = !empty($data['UBICACION']) ? mb_strtoupper(trim($data['UBICACION'])) : null;
        
        // Evitar reactivar productos inactivos al editarlos sin mandar el campo ESTATUS.
        if (!$editando) {
            $data['ESTATUS'] = $data['ESTATUS'] ?? 'ACTIVO';
        } else {
            if (empty($data['ESTATUS'])) {
                unset($data['ESTATUS']);
            }
        }

        return $data;
    }

    private function syncFrentes(Almacen $almacen, array $frenteIds): void
    {
        $ids = collect($frenteIds)->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        // Se asocian frentes a CUALQUIER tipo de almacen (GENERAL o PROYECTO): los
        // frentes definen que usuarios LOCAL ven el almacen (ver Almacen::visiblesPara).
        $almacen->frentes()->sync($ids);
        // Los frentes deciden a qué Recepción entra cada usuario (enlace del menú).
        \App\Support\RecepcionDelUsuario::cambiaronAlmacenes();
    }

    /**
     * Wrapper sobre el helper centralizado Almacen::assertVisibleOrFail.
     * Se mantiene para no tocar las 5 llamadas internas (todas pasan por aquí).
     */
    private function assertPuedeVerAlmacen(Request $request, int $idAlmacen): void
    {
        Almacen::assertVisibleOrFail($request->user(), $idAlmacen);
    }

    /**
     * El borrado de un movimiento se lleva también lo enlazado (la otra pata y los tramos del
     * envío, sus devoluciones y retornos), que puede estar en OTRO almacén. Como en la
     * devolución y la corrección (que exigen ver el destino), hay que ver TODOS los almacenes
     * de esas filas: un super.admin LOCAL no deshace la entrada de un almacén que no tiene
     * asignado. Un almacén borrado o INACTIVO no bloquea (envíos viejos a uno dado de baja).
     * Se llama DENTRO de la transacción del borrado, con las filas ya bloqueadas.
     */
    private function assertVeAlmacenesDe(Request $request, array $idsMovimientos): void
    {
        if ($msg = $this->almacenAjenoDe($request, $idsMovimientos)) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException($msg);
        }
    }

    /** Mensaje si alguna de esas filas está en un almacén ACTIVO que el usuario no ve; si no, null. */
    private function almacenAjenoDe(Request $request, array $idsMovimientos): ?string
    {
        $almacenes = MovimientoInventario::whereIn('ID_MOVIMIENTO', $idsMovimientos)->distinct()->pluck('ID_ALMACEN');
        foreach ($almacenes as $idAlm) {
            $alm = Almacen::find((int) $idAlm);
            if ($alm && $alm->ESTATUS === 'ACTIVO' && ! $alm->visiblePara($request->user())) {
                return "Este movimiento también cambia el almacén «{$alm->NOMBRE}», que no tienes asignado.";
            }
        }
        return null;
    }

}

/**
 * TCPDF subclass para la Nota de Entrega de Materiales de Constructora Vidalsa 27, C.A.
 * Sirve a los DOS formatos (vertical y horizontal): la diferencia esta en el cuerpo, que
 * pone cada vista, y en el sello del cabezote, que arma Header() segun $horizontal.
 * Los datos de control del formulario estan en las constantes FORM_* de abajo.
 *
 * Cabezote (Header(), repetido en cada página):
 *   [LOGO]            [TÍTULO centrado]               [Sello: N° de nota, fechas, PAG.]
 *
 * Nota: este PDF es un FORMULARIO OFICIAL de uso impreso/firmable, no un reporte interno
 * del sistema. Por eso la cabecera es más alta (42mm de margen superior, logo h=28mm,
 * título 15pt) que la de FallaController/MovilizacionController, que son reportes con un
 * encabezado fino. El estilo se calca del Excel "Nueva Nota de entrega de materiales 2025.xlsx"
 * que ya usa la empresa.
 */
class NotaEntregaPDF extends \TCPDF
{
    /**
     * Datos de control del FORMULARIO (no de la nota). Salen en el sello del cabezote del
     * formato VERTICAL, que es el que replica el formulario impreso.
     *
     *   EMISION  → cuando se emitio el formulario por primera vez. NO cambia nunca.
     *   REVISION → en que revision va la plantilla, y de cuando es esa revision.
     *
     * Van como constantes y no escritas dentro del HTML del sello porque son un dato de
     * control documental: cuando se cambia la hoja hay que subir el numero Y poner la fecha,
     * las dos cosas, y aqui estan juntas para que no se haga a medias.
     *
     * REVISION 2 (06/09/26): se quito del sello el CODIGO del formulario, se agrego
     * SEGURIDAD como firmante pre-impreso y RECIBIDO paso al extremo derecho.
     *
     * La fecha es FIJA a proposito: es cuando se reviso la plantilla, no la fecha de hoy.
     * Ponerla dinamica (now()) haria que cada nota dijera que la hoja se reviso el dia en
     * que se imprimio, que es justo lo contrario de lo que significa el campo.
     */
    public const FORM_FECHA_EMISION = '01/10/19';
    public const FORM_REVISION      = '2';
    public const FORM_FECHA_REVISION = '06/09/26';

    /**
     * Formato de la hoja: true = HORIZONTAL (A4 acostada), false = VERTICAL. Lo inyecta
     * renderNotaEntregaPdfBinary(), que es quien ya lo resolvió. Header() arma un sello
     * distinto segun este valor; NO lo deduce de otras propiedades.
     */
    public bool $horizontal = false;

    /** N° de Nota (NE-YYYY-NNNN) — lo inyecta el controller antes de generar el PDF. */
    public string $numeroNota = '';

    /**
     * Fecha y hora del despacho, ya formateadas ("FECHA: 01/09/2026   HORA: 12:34 AM"), para
     * imprimirlas como una fila mas del sello del cabezote.
     *
     * Solo la usa el formato HORIZONTAL: el VERTICAL lleva la fecha dentro del cuerpo
     * ("FECHA DE ENTREGA") y su sello no la repite, asi que alli queda vacia. Quien decide
     * que sello se pinta es $horizontal, NO que esta propiedad este llena.
     */
    public string $fechaHora = '';

    /**
     * Geometría (x, y, ancho, alto en mm) de la celda "PAG. X DE Y" del sello. La fija
     * Header() y la consume sellarPaginacion(), que es quien escribe el texto DESPUÉS de
     * armar el documento — ver el porqué en el comentario de ese método.
     */
    public array $celdaPag = [];

    /**
     * Cuerpo de letra (pt) de la fila "PAG. X DE Y". Lo elige Header() junto con el resto
     * del sello —7 en el vertical, 8 en el horizontal, que lleva menos filas y tiene sitio—
     * y lo aplica sellarPaginacion(). Va como propiedad y no recalculado alla para que el
     * tamaño de esa fila se decida en el MISMO sitio que el de las demas.
     */
    public int $pagPt = 7;

    /**
     * Primera hoja de cada nota del documento. Casi siempre una sola nota; la vista previa de
     * una salida de más de TandasNota::RENGLONES lleva varias, y cada una se pagina aparte.
     */
    private array $iniciosNota = [];

    /** Lo llama renderNotaEntregaPdfBinary antes de abrir la primera hoja de cada nota. */
    public function empezarNota(): void
    {
        $this->iniciosNota[] = $this->getNumPages() + 1;
    }

    public function Header()
    {
        // ── Cabezote de la Nota — UNA tabla HTML con bordes ────────────────────
        //    [LOGO 20%]  |  NOTA DE ENTREGA DE MATERIALES (52%)  |  [SELLO 28%]
        //    Se hace en una sola writeHTMLCell para que el grosor de las líneas
        //    sea consistente entre cabezote y cuerpo (TCPDF renderiza todas las
        //    tablas HTML con el mismo borderWidth basado en SetLineWidth).
        //
        //    El logo es una imagen (no se puede meter via HTML facil en TCPDF),
        //    se superpone con Image() encima de la primera celda — vacía a
        //    propósito y con rowspan igual al nº de filas del sello, para que
        //    tenga todo su alto.

        // Líneas finas. SetLineWidth se hereda al renderizar el cuerpo, por eso
        // tablas posteriores quedan con el MISMO grosor que el cabezote.
        $this->SetLineWidth(0.15);

        // Cabezote de la Nota.
        // Geometria del cabezote:
        //   x = 10 mm  (margen izquierdo)         width = ancho de pagina - 10*2
        //                                          (190 mm en A4 de pie, 277 en A4 acostada)
        //   y = 16 mm  (16mm de aire desde el borde sup.) height = 68 pt = 24 mm
        //   bottom = y + height = 40 mm           ← coincide con SetMargins top=40
        //                                          para que la tabla del body
        //                                          arranque PEGADA al cabezote.
        // Celda del logo: 20% del ancho — igual que la col PROYECTO: del body, que tambien
        //   es 20%, asi los dos bordes caen en la misma X sea cual sea la hoja.
        //   left = 10   top = 16   bottom = 40
        $headerHeight = 68;          // pt (= ~24 mm)
        $cabX = 10;
        $cabY = 16;
        // Se calcula de getPageWidth() en vez de estar fijo en 190 porque el MISMO cabezote
        // sirve para los dos formatos (VERTICAL = A4 de pie, HORIZONTAL = A4 acostada, ver
        // Almacen::FORMATOS_NOTA). Con el 190 fijo, la nota horizontal salia con el cabezote
        // corto y desalineado del cuerpo.
        $cabW = $this->getPageWidth() - ($cabX * 2);
        $cabH = 24;                  // mm (≈ 68 pt)
        $logoCellW = $cabW * 0.20;   // alinea con la col PROYECTO: (20%) del body

        $img = public_path('img/imagen_uno.jpg');
        if (file_exists($img)) {
            // Logo centrado HORIZONTAL + VERTICALMENTE dentro de la celda 20% × 24 mm.
            // Usamos $fitbox = 'CM' (Center-Middle) — TCPDF escala la imagen para que
            // entre dentro del bbox preservando aspect ratio y la centra en ambos ejes.
            // Padding interno de 1 mm para que el logo no toque el borde de la celda.
            $padding = 1;
            $bx = $cabX + $padding;                 // 11
            $by = $cabY + $padding;                 // 17
            $bw = $logoCellW - ($padding * 2);      // 36 mm en A4 de pie (= 38 - 2)
            $bh = $cabH - ($padding * 2);           // 22
            // Image(file, x, y, w, h, type, link, align, resize, dpi, palign, ismask, imgmask, border, fitbox, hidden, fitonpage, alt, altimgs)
            $this->Image($img, $bx, $by, $bw, $bh, 'JPG', '', '', false, 300, '', false, false, 0, 'CM', false, false);
        }

        // Sello + titulo + placeholder del logo, todo dentro de una tabla con border="1".
        // El rowspan (= nº de filas del sello, que cambia con el formato) hace que la celda
        // del logo y la del titulo ocupen todas esas filas sin dibujar lineas manuales.
        //
        // Fuente: TCPDF no trae Arial nativamente — solo helvetica (visualmente
        // identica: Arial fue creada como sustituto de Helvetica). Forzamos
        // face="helvetica" explicito en cada <font> para garantizar consistencia
        // y que ningun fragmento herede una fuente distinta.
        //
        // VERTICAL-CENTER del titulo: TCPDF NO centra verticalmente el contenido
        // de una celda con rowspan aunque pongas valign="middle". El truco que
        // SI funciona es envolver el titulo en un <div> con line-height igual a
        // la altura del rowspan en puntos — el texto queda centrado en el line-box.
        //
        // Layout del sello (columna derecha, 28%). La primera fila y la ultima son comunes;
        // en el medio cada formato pone lo suyo (ver mas abajo):
        //   Fila 1: N° de Nota: NE-YYYY-NNNN
        //   HORIZONTAL -> FECHA: dd/mm/aaaa  HORA: hh:mm     (3 filas en total)
        //   VERTICAL   -> nada: su fecha va en el cuerpo     (2 filas en total)
        //   Ultima : PAG. X DE Y  -> se deja VACIA aqui; la escribe sellarPaginacion()
        //                            cuando ya se conoce el total de paginas.
        // Cada fila del sello lleva valign="middle" para que su texto se vea
        // centrado vertical dentro de la celda (en especial "PAG. X DE Y", la
        // ultima fila que tendia a quedar pegada arriba).
        //
        // Por que PAG no se escribe aqui: ni los alias {:pnb:}/{:ptp:} ni los numeros reales
        // sirven dentro del Header:
        //   • los alias son strings largos que TCPDF sustituye DESPUES de calcular el
        //     centrado -> el texto quedaba corrido a la izquierda;
        //   • getNumPages() dentro del Header solo cuenta las paginas creadas HASTA ese
        //     momento, asi que una nota de 2 hojas imprimia "PAG. 1 DE 1" en la primera y
        //     "PAG. 2 DE 2" en la segunda. Con una sola hoja no se notaba, pero la nota
        //     HORIZONTAL cabe menos items y se parte mucho mas seguido.
        // La celda se deja VACIA y el texto lo estampa sellarPaginacion() con el documento
        // ya completo.
        $numNota = $this->numeroNota ?? '';
        $esc     = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        // Filas del sello (columna derecha, 28%). CADA FORMATO ARMA EL SUYO: no comparten
        // ninguna fila salvo el N° de Nota y la de PAG., y mezclarlos con ifs sueltos fue
        // justo lo que hizo que un cambio pedido para el horizontal le tocara el vertical.
        //
        //  VERTICAL   → como el formulario impreso: las fechas de emision y revision del
        //               FORMULARIO (no de esta nota). La fecha de la ENTREGA no va aqui: la
        //               lleva el cuerpo, en "FECHA DE ENTREGA".
        //  HORIZONTAL → NO lleva esas fechas: en el patio, la de 2019 pegada a la de hoy se
        //               leia como un error de la hoja. Ese hueco lo usa para la fecha y hora
        //               del despacho —que su cuerpo ya no imprime— y en letra mas grande,
        //               porque es el dato que se consulta.
        //
        // NINGUNO lleva ya el CODIGO del formulario (VID-FO-GEN-019): identifica la
        // plantilla, es identico en todas las notas y no le sirve a quien despacha ni a quien
        // firma. Decision del cliente. Si algun dia hace falta para una auditoria, va aqui —y
        // con el suyo propio por formato, porque el horizontal NO es el 019: es otra hoja,
        // apaisada, con cinco firmas y sin Contrato ni RQ.
        //
        // El numero de filas sale de aqui y de el dependen el alto de cada una y la posicion
        // de la celda de PAG. (ver mas abajo): 4 el vertical, 3 el horizontal.
        $horizontal = $this->horizontal;

        // El número de la nota en ROJO y en negrita, en los dos formatos: es el dato que se busca
        // en la hoja. La etiqueta sigue en negro.
        $numeroNota = '<span style="color:#dc2626;"><b>' . $esc($numNota) . '</b></span>';

        $filasSello = $horizontal
            ? [
                '<font face="helvetica" size="9"><b>N° de Nota:</b> ' . $numeroNota . '</font>',
                '<font face="helvetica" size="10"><b>' . $esc($this->fechaHora) . '</b></font>',
            ]
            : [
                '<font face="helvetica" size="8"><b>N° de Nota:</b> ' . $numeroNota . '</font>',
                '<font face="helvetica" size="7">FECHA EMIS: ' . self::FORM_FECHA_EMISION . '</font>',
                '<font face="helvetica" size="7">REV: ' . self::FORM_REVISION
                    . '. FECHA REV: ' . self::FORM_FECHA_REVISION . '</font>',
            ];

        // Cuerpo de letra de la fila PAG., que la estampa sellarPaginacion() cuando ya se
        // conoce el total de paginas. Se decide AQUI —con el resto del sello a la vista— y no
        // alla, donde habria que volver a deducir el formato.
        $this->pagPt = $horizontal ? 8 : 7;

        // Ultima fila: PAG. X DE Y. Se deja VACIA y la estampa sellarPaginacion() (ver abajo).
        $filasSello[] = '&nbsp;';

        // El alto del cabezote es FIJO (24 mm) y el cuerpo arranca pegado en y=40
        // (SetMargins), asi que las filas que haya se reparten ese alto EN PARTES IGUALES:
        // mas de 5 se leen apretadas y mas de 6 se desbordan sobre la tabla de datos. Hoy el
        // vertical usa 4 (n° de nota, emision, revision y PAG.) y el horizontal 3 (n° de
        // nota, fecha del despacho y PAG.). Se calcula en vez de estar escrito a mano para
        // que, al cambiar el numero de filas, sigan quedando parejas y la celda de PAG. caiga
        // en su sitio sola.
        $nFilas   = count($filasSello);
        $altoFila = $cabH / $nFilas;
        $this->celdaPag = [
            $cabX + ($cabW * 0.72),
            $cabY + ($altoFila * ($nFilas - 1)),
            $cabW * 0.28,
            $altoFila,
        ];

        // line-height aprox = altura del rowspan en pt (68pt). El font-size del
        // titulo es 13pt, asi que line-height:68pt deja ~27pt arriba y ~27pt abajo
        // del texto -> visualmente centrado en el rowspan.
        $tituloDiv = '<div style="text-align:center;line-height:' . ($headerHeight - 4) . 'pt;font-family:helvetica;font-size:13pt;font-weight:bold;">NOTA DE ENTREGA DE MATERIALES</div>';

        // ALTO EXPLICITO en cada celda del sello: sin el, TCPDF mide cada fila por su
        // contenido y la ultima —que va vacia, porque el "PAG. X DE Y" lo estampa despues
        // sellarPaginacion()— se quedaba con TODO el alto sobrante del cabezote. Se veia
        // como una franja alta y vacia debajo de filas apretadas.
        //
        // NO se les pone line-height para afinar el centrado vertical: probado y medido, esa
        // propiedad AGRANDA la fila en vez de mover el texto dentro de ella, el sello se sale
        // de los 24 mm del cabezote y el PAG. —que se dibuja en posicion fija— cae encima de
        // la fila de arriba. El centrado que da valign="middle" deja el texto ~1 mm alto
        // (TCPDF centra la caja de linea, no la mancha de las letras); se acepta asi.
        $altoFilaPt = $headerHeight / $nFilas;
        $celdasSello = array_map(
            fn ($c) => '<td width="28%" height="' . $altoFilaPt . '" align="center" valign="middle">' . $c . '</td>',
            $filasSello,
        );

        $html = '<table border="1" cellpadding="2" cellspacing="0" width="100%">'
              . '<tr>'
              .   '<td width="20%" rowspan="' . $nFilas . '" height="' . $headerHeight . '">&nbsp;</td>'
              .   '<td width="52%" rowspan="' . $nFilas . '" height="' . $headerHeight . '" align="center" valign="middle">' . $tituloDiv . '</td>'
              .   $celdasSello[0]
              . '</tr>'
              . implode('', array_map(fn ($c) => '<tr>' . $c . '</tr>', array_slice($celdasSello, 1)))
              . '</table>';

        // Fuente del documento = helvetica (Arial-equivalente). Tambien la setea
        // notaEntregaPdf() antes del writeHTML del cuerpo — la repetimos aqui
        // por si el Header() se invoca antes que el primer SetFont del body.
        $this->SetFont('helvetica', '', 7);
        // x=10 ($cabX), y=16 ($cabY) → margen izquierdo y top del cabezote.
        $this->writeHTMLCell($cabW, 0, $cabX, $cabY, $html, 0, 0, 0, true, 'L', true);
    }

    /**
     * Escribe "PAG. X DE Y" en la celda del sello de TODAS las paginas, con el total REAL —
     * que solo se conoce cuando el documento ya esta armado, que es justo lo que el Header()
     * no puede hacer (se ejecuta al abrir cada pagina, cuando las siguientes no existen).
     *
     * No se toca el salto automatico: TCPDF::setPage() lo restaura de pagedim en cada vuelta
     * del bucle, asi que apagarlo aqui no serviria de nada. Tampoco hace falta: se escribe a
     * y=35mm, en la banda del cabezote, muy por encima del punto donde el salto se dispara.
     *
     * Coste: un writeHTMLCell diminuto por pagina, sobre una nota que casi siempre tiene una
     * o dos. No re-renderiza nada ni vuelve a pasar por el Header.
     *
     * Lo llama renderNotaEntregaPdfBinary() justo antes de serializar.
     */
    public function sellarPaginacion(): void
    {
        if (empty($this->celdaPag)) {
            return;   // Header() nunca corrio (setPrintHeader(false)): nada que sellar.
        }
        [$x, $y, $w, $h] = $this->celdaPag;
        $paginas = max(1, $this->getNumPages());
        $actual  = $this->getPage();
        $inicios = $this->iniciosNota ?: [1];

        for ($p = 1; $p <= $paginas; $p++) {
            $this->setPage($p);
            // X DE Y dentro de SU nota: la que empieza en la última hoja de inicio <= p.
            $desde = max(array_filter($inicios, fn ($i) => $i <= $p) ?: [1]);
            $hasta = (current(array_filter($inicios, fn ($i) => $i > $p)) ?: $paginas + 1) - 1;
            [$pagina, $total] = [$p - $desde + 1, $hasta - $desde + 1];
            // MultiCell con valign='M', y NO writeHTMLCell: aquel escribe DESDE ARRIBA de la
            // celda, asi que el "PAG. X DE Y" quedaba pegado al borde superior mientras las
            // filas de encima —celdas de la tabla del cabezote, con valign="middle"— salian
            // centradas. Se veia como un renglon desalineado con los demas.
            //
            // Esta celda se dibuja aparte, en posicion absoluta, porque su texto solo se
            // conoce cuando ya esta el documento entero (ver el comentario de arriba).
            //
            // SetFont ANTES es imprescindible: TCPDF centra vertical usando la fuente ACTIVA
            // para calcular el alto del contenido, no la que diga el HTML. Con la fuente del
            // cuerpo todavia puesta calculaba un alto que no era el del texto y lo dejaba,
            // otra vez, un milimetro por encima del centro. Por eso tambien se escribe TEXTO
            // PLANO (ishtml = false) en vez de un <div> con font-size: asi la fuente con la
            // que mide es exactamente la misma con la que pinta.
            $this->SetFont('helvetica', '', $this->pagPt);
            $this->MultiCell(
                $w, $h, 'PAG. ' . $pagina . ' DE ' . $total,
                0, 'C', false, 0, $x, $y, true, 0, false, true, $h, 'M'
            );
        }

        $this->setPage($actual);
    }

    public function Footer()
    {
        $this->SetY(-10);
        $this->SetFont('helvetica', 'I', 7);
        // writeHTMLCell en vez de Cell(): Cell() con helvetica no procesa UTF-8
        // y rompe los acentos (la 'ó' de "Gestión" se mostraba como "Ã³").
        // writeHTMLCell respeta el encoding del documento (configurado como UTF-8).
        $this->writeHTMLCell(0, 6, '', $this->GetY(), '<div style="text-align:center;font-family:helvetica;font-weight:bold;font-size:7pt;">EMITIDO POR SISTEMA DE GESTI&Oacute;N DE FLOTA</div>', 0, 0, 0, true, 'C', true);
    }
}
