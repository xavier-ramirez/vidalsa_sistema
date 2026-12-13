<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Equipo;
use App\Models\CaracteristicaModelo;
use App\Support\MensajeError;

class DashboardController extends Controller
{
    use \App\Traits\ExcelLogoCorporativo;

    /**
     * Versión de los datos cacheados del dashboard. La incrementan los observers
     * de Equipo/Documentacion, FrenteTrabajo::booted Y los mass-updates por query
     * builder (whereIn->update / saveQuietly, que NO disparan observers — esos
     * sitios llaman bumpDataVersion() explícitamente). Al ir la versión EN la
     * clave, el bump invalida la caché de TODOS los usuarios a la vez (el
     * Cache::forget per-user de antes solo limpiaba la del usuario que editaba,
     * por eso el TTL tenía que ser de 1 minuto).
     */
    public const DATA_VER_KEY = 'dashboard_data_ver';

    /**
     * Súbelo cuando cambie QUÉ se guarda en la caché de alertas por un cambio de PHP (las
     * vistas ya las cubre VersionVistas): así un despliegue no sirve 10 min lo de antes.
     * 2: la pareja anclada solo si el usuario la ve (10-12-2026).
     */
    private const FORMATO_ALERTAS = 2;

    public static function bumpDataVersion(): void
    {
        \App\Support\CacheVersion::bump(self::DATA_VER_KEY);
    }

    public function index()
    {
        [$frentesVisibles, $frentesBloqueados] = $this->frentesDelUsuario();
        $clave = $this->claveCache($frentesVisibles, $frentesBloqueados);

        // Lo que el menú pinta al abrirse. La lista de Alertas NO va aquí: la pide el menú en
        // segundo plano cuando ya se ve (getAlertsHtml, menu.js · cargarAlertasDashboard).
        // Pintada en la página pesaba 900 KB y 3.400 elementos que se montaban en cada visita
        // aunque el panel estuviera cerrado, y su caché (2,4 MB) se leía entera cada vez.
        $data = \Illuminate\Support\Facades\Cache::remember("dashboard_resumen_{$clave}", now()->addMinutes(10), function () {
            // Salud operacional — base query excluyendo DESINCORPORADO y frentes ESPECIAL.
            // Los 3 conteos (total / operativos / mantenimiento) se resuelven en UNA sola
            // consulta con agregación condicional, en vez de 3 count() separados (3 round-trips
            // → 1). Ayuda al rebuild frío del dashboard, sobre todo con BD remota en producción.
            $salud = Equipo::where('ESTADO_OPERATIVO', '!=', 'DESINCORPORADO')
                ->excludeFueraDeFlota()
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("SUM(CASE WHEN ESTADO_OPERATIVO = 'OPERATIVO' THEN 1 ELSE 0 END) as operativos")
                // "MANTENIMIENTO" agrupa "MANTENIMIENTO" y "EN MANTENIMIENTO" (inconsistencia en BD).
                ->selectRaw("SUM(CASE WHEN ESTADO_OPERATIVO LIKE '%MANTENIMIENTO%' THEN 1 ELSE 0 END) as mantenimiento")
                ->first();

            $totalFlotaActiva     = (int) $salud->total;
            $equiposOperativos    = (int) $salud->operativos;
            $equiposMantenimiento = (int) $salud->mantenimiento;
            // Inoperativos = resto (INOPERATIVO + DESCONOCIDO + otros) para que los 3 chips sumen exacto
            $equiposInoperativos  = max(0, $totalFlotaActiva - $equiposOperativos - $equiposMantenimiento);

            // Eager-load SOLO las columnas necesarias del equipo (PK + FK ID_ESPEC + MARCA):
            // antes with('equipos') traía TODAS las columnas de TODOS los equipos de los
            // modelos, solo para saber si hay equipos (isEmpty) y sacar la MARCA del primero.
            // Con el select el payload cargado es mínimo (la lógica de abajo es idéntica).
            // 24 modelos: el menú pinta 8 tarjetas en carrusel y recicla las que salen con el
            // resto (ver "Catálogo Destacado" en menu.blade.php). Va dentro de la caché del tablero.
            $catalogosDestacados = CaracteristicaModelo::with(['equipos' => fn ($q) => $q->select('ID_EQUIPO', 'ID_ESPEC', 'MARCA')])
                ->whereNotNull('FOTO_REFERENCIAL')
                ->orderBy('ID_ESPEC', 'desc')
                ->limit(24)
                ->get();

            // Garantizar que la MARCA se obtenga incluso si este ID_ESPEC no tiene equipos asignados directamente
            $marcasFallback = $this->marcasPorModelo($catalogosDestacados);
            foreach ($catalogosDestacados as $cat) {
                $cat->marca_calculada = $cat->equipos->isNotEmpty()
                    ? $cat->equipos->first()->MARCA
                    : ($marcasFallback[mb_strtoupper(trim((string) $cat->MODELO))] ?? null);
            }

            return compact(
                'totalFlotaActiva',
                'equiposOperativos', 'equiposInoperativos', 'equiposMantenimiento',
                'catalogosDestacados'
            );
        });

        // El número de la tarjeta de Alertas, si la lista de esta clave ya se armó (lo guarda
        // getAlertsHtml aparte, diminuto). Si no, la tarjeta sale con "…" y el número lo
        // pone la lista al llegar. La clave va a la página para que el menú reutilice la lista
        // de la visita anterior mientras no cambie (misma versión, mismos permisos y frentes).
        $data['totalAlerts']  = \Illuminate\Support\Facades\Cache::get("dashboard_alertas_total_{$clave}");
        $data['claveAlertas'] = $clave;

        return view('menu', $data);
    }

    /**
     * Clave de caché del tablero de ESTE usuario: sus datos van acotados a sus frentes.
     *
     * Versión global (DATA_VER_KEY), que bumpean los observers de Equipo/Documentacion/
     * FrenteTrabajo: TTL largo sin sacrificar frescura. Y una HUELLA de lo que el usuario
     * puede ver: editar un USUARIO no toca ninguna de esas tablas, y al marcarle "ver
     * Pólizas" su panel seguía sirviendo la lista de antes hasta 10 minutos —con los tipos
     * que ya no le tocan— y el número del badge tampoco se movía. Con los frentes visibles,
     * los bloqueados y sus claves de permiso en la clave, cambiar cualquiera de los tres da
     * una clave distinta y el tablero se rehace en la siguiente carga.
     */
    private function claveCache(?array $frentesVisibles, array $frentesBloqueados): string
    {
        $user   = auth()->user();
        $userId = $user ? $user->ID_USUARIO : 'guest';
        $ver    = \App\Support\CacheVersion::current(self::DATA_VER_KEY);

        $permisosUser = array_values(array_map(
            fn ($c) => strtolower(trim((string) $c)),
            array_filter((array) ($user->PERMISOS ?? []), 'is_string')
        ));
        sort($permisosUser);   // el orden en que se marcaron no cambia lo que ve

        // VersionVistas: un despliegue que cambia las vistas (p. ej. alert_item) no puede seguir
        // sirviendo hasta 10 min el HTML guardado con la vista anterior. El frente ASIGNADO
        // también: con él o sin él cambia el botón de gestión (y un super.admin ve todos los
        // frentes igual, así que $frentesVisibles no lo distingue).
        $frenteAsignado = $user ? $user->getFrentesIds() : [];
        $huella = substr(sha1(json_encode([$frentesVisibles, $frentesBloqueados, $permisosUser, $frenteAsignado, \App\Support\VersionVistas::actual(), self::FORMATO_ALERTAS])), 0, 10);

        return "{$userId}_v{$ver}_{$huella}";
    }

    /**
     * MARCA de fallback por MODELO para los catálogos SIN equipos ligados
     * directamente, en UNA sola consulta whereIn (antes: un Equipo::where()
     * ->value() POR catálogo dentro del loop = N+1). Devuelve [MODELO => MARCA].
     * Usado por index().
     */
    private function marcasPorModelo($catalogos): array
    {
        $modelos = $catalogos->filter(fn ($c) => $c->equipos->isEmpty())
            ->pluck('MODELO')->filter()->unique()->values();
        if ($modelos->isEmpty()) {
            return [];
        }
        // Claves normalizadas (MAYÚSCULAS + trim): el WHERE de SQL compara con
        // collation case-insensitive pero el lookup del array PHP es byte a byte —
        // sin normalizar, un catálogo 'Cat 320D' no encontraría equipos 'CAT 320D'.
        return Equipo::whereIn('MODELO', $modelos)
            ->whereNotNull('MARCA')
            ->where('MARCA', '!=', '')
            ->pluck('MARCA', 'MODELO')
            ->mapWithKeys(fn ($marca, $modelo) => [mb_strtoupper(trim((string) $modelo)) => $marca])
            ->toArray();
    }

    /**
     * Barrera por frente del usuario autenticado, en el orden que espera
     * generateAlertsList(): [visibles, bloqueados].
     *   visibles  → null = ve todos (GLOBAL) | [] = local sin frentes | [ids].
     *   bloqueados → lista negra, se resta a todos (también a GLOBAL).
     * Fuente única para index(), getAlertsHtml() y los reportes (alertasParaReporte): el
     * ternario estaba copiado en cada uno y bastaba con olvidarlo en uno —le pasó al PDF—
     * para que ese punto se saltara la barrera y mostrara frentes ajenos.
     */
    private function frentesDelUsuario(): array
    {
        $user = auth()->user();

        return [
            $user ? $user->frentesVisiblesEquiposIds() : [],
            $user ? $user->getFrentesBloqueadosIds() : [],
        ];
    }

    /**
     * GET /dashboard/alerts-html — el panel de Alertas del menú: la lista, su total y los
     * datos del detalle de sus equipos. La pide el menú en segundo plano al abrirse y cada
     * vez que un documento cambia (menu.js · refreshDashboardAlerts).
     */
    public function getAlertsHtml()
    {
        // Cacheada con la misma clave que el resto del tablero (claveCache): LOCAL ve solo sus
        // frentes; los bloqueados se ocultan a todos.
        [$frentesVisibles, $frentesBloqueados] = $this->frentesDelUsuario();
        $clave = $this->claveCache($frentesVisibles, $frentesBloqueados);
        // Se cachea la RESPUESTA ya armada (HTML, total y datos del detalle), no la coleccion
        // Eloquent: guardar la coleccion (~1,3 MB con sus relaciones) obligaba a leerla y
        // deserializarla y a volver a pintar el HTML y los datos del detalle en CADA visita.
        // Nada de esto depende del usuario fuera de la clave: el único @can del partial
        // (equipos.edit, botón de gestión) y los frentes ya van en la huella de claveCache.
        // Prefijo propio
        // (_resp_) para no leer nunca una entrada vieja que guardaba la coleccion.
        $resp = \Illuminate\Support\Facades\Cache::remember("dashboard_alertas_resp_{$clave}", now()->addMinutes(10), function () use ($frentesVisibles, $frentesBloqueados) {
            $expiredList = $this->generateAlertsList($frentesVisibles, $frentesBloqueados);

            return [
                'html'        => view('partials.dashboard_alerts', compact('expiredList'))->render(),
                'totalAlerts' => $expiredList->count(),
                // window.equiposData de los equipos de las alertas: el modal de detalles abierto
                // desde el panel muestra TODOS los campos, igual que en /admin/equipos, y no solo
                // los data-* de la tarjeta. Fuente unica: Equipo::toDetailsPayload(). SOLO
                // equipos: la lista trae tambien certificados de auxiliares, que no tienen
                // toDetailsPayload() (ni ID_EQUIPO) ni abren ficha.
                'equiposData' => $expiredList->pluck('equipo')
                    ->filter(fn ($e) => $e instanceof \App\Models\Equipo)
                    ->unique('ID_EQUIPO')
                    ->mapWithKeys(fn ($e) => [$e->ID_EQUIPO => $e->toDetailsPayload()])
                    ->all(),
            ];
        });
        // Su total aparte, diminuto: el menú lo pinta al abrirse sin leer la lista entera.
        \Illuminate\Support\Facades\Cache::remember("dashboard_alertas_total_{$clave}", now()->addMinutes(10), fn () => $resp['totalAlerts']);

        return response()->json($resp + [
            'clave'       => $clave,
        ]);
    }

    /**
     * Frentes que NUNCA entran en Alertas de Documentos (panel, PDF y Excel), para nadie
     * (pedido del usuario, 08/09-10-2026): sus equipos no se renuevan desde aquí.
     * 2 POR DEFINIR · 17 BOQUERON DE AMANA · 25 PATIO EL LECHON · 39 FINCA MAPIRITO ·
     * 44 CVG PUERTO ORDAZ · 45 MINISTERIO DE OBRAS PÚBLICAS · 78 EQUIPOS DESINCORPORADOS.
     * Se suman a los frentes fuera de la flota (ESPECIAL, VENDIDO y TRÁMITE DE VENTA) en generateAlertsList().
     */
    public const FRENTES_FUERA_DE_ALERTAS = [2, 17, 25, 39, 44, 45, 78];

    /**
     * Estados que no entran en Alertas de Documentos (equipos y auxiliares). Solo lo
     * DESINCORPORADO: los INOPERATIVOS sí cuentan (pedido del usuario, 09-10-2026), porque
     * siguen siendo flota y algunos están en la lista de renovación de pólizas.
     */
    private const ESTADOS_FUERA_DE_ALERTAS = ['DESINCORPORADO'];

    /**
     * Generate alerts list for expired and expiring documents.
     * Shared by getAlertsHtml() (panel del menú) and alertasParaReporte() (PDF y Excel).
     *
     * @param array|null $frenteIds    When set, only returns alerts for equipment in those frentes (LOCAL users).
     * @param array      $bloqueados   Frentes a OCULTAR siempre (lista negra; aplica también a GLOBAL).
     */
    public function generateAlertsList(?array $frenteIds = null, array $bloqueados = [])
    {
        // Por DÍA, no por hora: las fechas de vencimiento no traen hora (medianoche), así que con
        // now() un documento salía «Vencido» desde las 00:00 de su propio último día. Vale hasta ese
        // día inclusive; vencido desde el siguiente. «Por vencer»: los 30 días que siguen a hoy.
        $now      = \Carbon\Carbon::today();
        $in30Days = $now->copy()->addDays(31);

        $query = Equipo::whereHas('documentacion', function ($q) use ($in30Days) {
            $q->where('FECHA_VENC_POLIZA', '<', $in30Days)
              ->orWhere('FECHA_ROTC', '<', $in30Days)
              ->orWhere('FECHA_RACDA', '<', $in30Days)
              ->orWhere('FECHA_ADICIONAL', '<', $in30Days); // Certificado (= documento adicional)
        })
        ->whereNotIn('ESTADO_OPERATIVO', self::ESTADOS_FUERA_DE_ALERTAS)
        // Relaciones del listado de alertas + las que necesita Equipo::toDetailsPayload()
        // (especificaciones, documentacion.seguro, cadena ancladoA) para sembrar
        // window.equiposData sin N+1, y withCount para el badge de auxiliares del modal.
        ->with([
            'documentacion.frenteGestionPoliza',
            'documentacion.frenteGestionRotc',
            'documentacion.frenteGestionRacda',
            'documentacion.frenteGestionAdicional',
            'documentacion.seguro',
            'tipo',
            'frenteActual',
            ...Equipo::conFoto(),
            // La pareja anclada solo si el usuario la ve (o no tiene frente), como en la copia local.
            'ancladoA' => fn ($q) => \App\Models\Usuario::aplicarScopeIdsOSinFrente($q, $frenteIds, $bloqueados),
            'ancladoA.documentacion',
            'ancladoA.tipo',
            ...Equipo::conFoto('ancladoA.'),
        ])
        ->withCount('equiposAuxiliares');

        // Fuera los frentes fuera de la flota (ESPECIAL, VENDIDO y TRÁMITE DE VENTA, FrenteTrabajo::TIPOS_FUERA_DE_FLOTA)
        // y los FRENTES_FUERA_DE_ALERTAS. Una sola lista para equipos y auxiliares. Los que no tienen
        // frente siguen saliendo (whereNotIn solo dejaría fuera también los NULL).
        $idsFuera = array_merge(\App\Models\FrenteTrabajo::idsFueraDeFlota(), self::FRENTES_FUERA_DE_ALERTAS);
        $query->where(function ($q) use ($idsFuera) {
            $q->whereNull('equipos.ID_FRENTE_ACTUAL')
              ->orWhereNotIn('equipos.ID_FRENTE_ACTUAL', $idsFuera);
        });

        // Barrera por frente: lista blanca (null = ve todo / [] = local sin frentes →
        // nada / [ids] = whereIn) + lista negra de bloqueados (whereNotIn, también GLOBAL).
        \App\Models\Usuario::aplicarScopeIds($query, $frenteIds, 'ID_FRENTE_ACTUAL');
        \App\Models\Usuario::aplicarBloqueoIds($query, $bloqueados, 'ID_FRENTE_ACTUAL');

        $equipos = $query->get();

        $alerts = collect();

        // Los cuatro documentos del equipo siguen el MISMO flujo; solo cambian sus columnas,
        // la relación del frente que lo gestiona y el rótulo. Certificado = Documento
        // Adicional en la BD ("Certificado Asociado" en la UI).
        $documentos = [
            ['poliza',    'FECHA_VENC_POLIZA', 'LINK_POLIZA_SEGURO', 'frenteGestionPoliza',    'Póliza Vencida',      'Póliza Por Vencer'],
            ['rotc',      'FECHA_ROTC',        'LINK_ROTC',          'frenteGestionRotc',      'ROTC Vencido',        'ROTC Por Vencer'],
            ['racda',     'FECHA_RACDA',       'LINK_RACDA',         'frenteGestionRacda',     'RACDA Vencido',       'RACDA Por Vencer'],
            ['adicional', 'FECHA_ADICIONAL',   'LINK_DOC_ADICIONAL', 'frenteGestionAdicional', 'Certificado Vencido', 'Certificado Por Vencer'],
        ];

        foreach ($equipos as $equipo) {
            $doc = $equipo->documentacion;

            foreach ($documentos as [$tipo, $colFecha, $colLink, $relFrente, $rotuloVencido, $rotuloPorVencer]) {
                if (!$doc->$colFecha) {
                    continue;   // sin fecha nunca alerta
                }
                // El certificado solo alerta en los tipos que lo llevan (CertificadoRequerido): lo
                // que hay cargado en un chuto es un permiso INTT, no un certificado.
                if ($tipo === 'adicional' && !\App\Support\CertificadoRequerido::tipoEquipo($equipo->tipo?->nombre)) {
                    continue;
                }
                $fecha  = \Carbon\Carbon::parse($doc->$colFecha);
                $status = $fecha->lt($now) ? 'expired' : ($fecha->lt($in30Days) ? 'warning' : 'valid');
                if ($status === 'valid') {
                    continue;
                }
                $alerts->push((object) [
                    'equipo'         => $equipo,
                    'type_key'       => $tipo,
                    'label'          => $status === 'expired' ? $rotuloVencido : $rotuloPorVencer,
                    'fecha'          => $doc->$colFecha,
                    'current_link'   => $doc->$colLink,
                    'status'         => $status,
                    'gestionado_por' => $doc->$relFrente?->NOMBRE_FRENTE,
                ]);
            }
        }

        // ── Certificados de EQUIPOS AUXILIARES ───────────────────────────────────────
        // El auxiliar guarda su certificado en columna propia (LINK_CERTIFICADO +
        // FECHA_VENCIMIENTO_CERT), no en la tabla documentacion de los equipos, asi que
        // esta consulta va aparte. Entra al panel con type_key 'adicional': para quien
        // mira, ese papel se llama Certificado igual que el del equipo (la etiqueta de
        // 'filter_adicional' es 'Certificado'), y asi la casilla alertas.ver.certificado
        // gobierna LOS DOS sin necesidad de inventar una clave nueva.
        // Mismas barreras que los equipos: frentes permitidos, frentes bloqueados, fuera los
        // frentes fuera de la flota y los FRENTES_FUERA_DE_ALERTAS ($idsFuera), y fuera lo desincorporado.
        $auxQuery = \App\Models\EquipoAuxiliar::query()
            ->whereNotNull('LINK_CERTIFICADO')
            ->whereNotNull('FECHA_VENCIMIENTO_CERT')
            ->where('FECHA_VENCIMIENTO_CERT', '<', $in30Days)
            ->whereNotIn('ESTADO_OPERATIVO', self::ESTADOS_FUERA_DE_ALERTAS)
            ->whereIn('TIPO', \App\Support\CertificadoRequerido::TIPOS_AUXILIAR)   // solo los tipos que lo llevan
            ->with('frente');   // en EquipoAuxiliar la relacion se llama 'frente', no 'frenteActual'

        $auxQuery->where(function ($q) use ($idsFuera) {
            $q->whereNull('equipos_auxiliares.ID_FRENTE_ACTUAL')
              ->orWhereNotIn('equipos_auxiliares.ID_FRENTE_ACTUAL', $idsFuera);
        });

        \App\Models\Usuario::aplicarScopeIds($auxQuery, $frenteIds, 'ID_FRENTE_ACTUAL');
        \App\Models\Usuario::aplicarBloqueoIds($auxQuery, $bloqueados, 'ID_FRENTE_ACTUAL');

        foreach ($auxQuery->get() as $aux) {
            $fechaCert = \Carbon\Carbon::parse($aux->FECHA_VENCIMIENTO_CERT);
            $status    = $fechaCert->lt($now) ? 'expired' : 'warning';

            $alerts->push((object) [
                'equipo'         => $aux,
                'origen'         => 'auxiliar',   // lo lee alert_item.blade.php para su variante
                'type_key'       => 'adicional',
                'label'          => $status === 'expired' ? 'Certificado Vencido' : 'Certificado Por Vencer',
                'fecha'          => $aux->FECHA_VENCIMIENTO_CERT,
                'current_link'   => $aux->LINK_CERTIFICADO,
                'status'         => $status,
                'gestionado_por' => null,   // la gestion de documentos es cosa de equipos
                // Textos ya resueltos: el auxiliar no tiene las relaciones del equipo
                // (tipo, frenteActual) ni sus columnas. Se calculan aqui, una sola vez,
                // y los leen igual la tarjeta del panel y el PDF de vencidos.
                'tipo_texto'     => $aux->TIPO ?: 'Auxiliar',
                'identificador'  => $aux->SERIAL ?: ($aux->CODIGO_INTERNO ?: '—'),
                'frente_texto'   => $aux->frente?->NOMBRE_FRENTE,
            ]);
        }

        // ── Filtro por PERMISOS (visibilidad POR USUARIO) ────────────────────────────
        // Qué tipos de documento ve cada usuario en el panel de alertas se controla con
        // claves alertas.ver.* en usuarios.PERMISOS (asignables desde el editor de usuarios,
        // SIN tocar código ni redeploy). Regla: si el usuario tiene AL MENOS una clave
        // alertas.ver.*, ve SOLO esos tipos; si no tiene ninguna, ve TODOS (default).
        // Se lee el LITERAL en PERMISOS (no vía can()) para que super.admin NO quede
        // auto-restringido por su grant — un super.admin sin claves alertas.ver.* ve todo.
        $mapaPermisos = [
            'alertas.ver.poliza'      => 'poliza',
            'alertas.ver.rotc'        => 'rotc',
            'alertas.ver.racda'       => 'racda',
            'alertas.ver.certificado' => 'adicional', // "certificado" = documento adicional
        ];
        $raw = optional(auth()->user())->PERMISOS;
        $permisosUser = is_array($raw) ? $raw : (is_string($raw) ? explode(',', $raw) : []);
        $permisosUser = array_map('strtolower', array_map('trim', array_filter($permisosUser, 'is_string')));
        $tiposPermitidos = [];
        foreach ($mapaPermisos as $clave => $tipo) {
            if (in_array($clave, $permisosUser, true)) { $tiposPermitidos[] = $tipo; }
        }
        if (!empty($tiposPermitidos)) {
            $alerts = $alerts->whereIn('type_key', $tiposPermitidos)->values();
        }

        // Separate expired from warnings
        $expired = $alerts->where('status', 'expired')->sortBy('fecha')->values();
        $warnings = $alerts->where('status', 'warning')->sortBy('fecha')->values();

        // Combine: expired first (los más vencidos arriba), then warnings (próximos a vencer)
        return $expired->concat($warnings)->values();
    }

    /**
     * Start management of a document
     */
    public function iniciarGestion(Request $request)
    {
        $request->validate([
            'equipo_id' => 'required|exists:equipos,ID_EQUIPO',
            'doc_type'  => 'required|in:poliza,rotc,racda,adicional'
        ]);

        $user = auth()->user();

        // Permiso requerido: editar equipos o super.admin
        if (!$user->can('equipos.edit')) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permisos para realizar esta acción.'
            ], 403);
        }

        $frentes = $user->getFrentesIds();
        if (empty($frentes)) {
            return response()->json([
                'success' => false,
                'message' => 'Debes pertenecer a un frente de trabajo para iniciar gestión.'
            ], 403);
        }

        // Misma barrera por frente que la lista (frentes visibles + bloqueados): sin ella,
        // con el ID a mano se podía tomar la gestión de un equipo que no le aparece.
        $visible = $user->aplicarScopeFrentesEquipos(Equipo::whereKey($request->equipo_id))->exists();
        if (!$visible) {
            return response()->json(['success' => false, 'message' => 'Este equipo no está en tus frentes.'], 403);
        }

        $doc = \App\Models\Documentacion::where('ID_EQUIPO', $request->equipo_id)->first();
        if (!$doc) {
            return response()->json(['success' => false, 'message' => 'Documentación no encontrada.'], 404);
        }

        $frenteField = $request->doc_type . '_gestion_frente_id';
        $fechaField  = $request->doc_type . '_gestion_fecha';

        // Ya la tomó otro frente (la lista que la ofrecía estaba vieja, o dos a la vez):
        // en la lista el botón sale deshabilitado; aquí tampoco se pisa.
        if ($doc->$frenteField) {
            return response()->json(['success' => false, 'message' => 'Este documento ya está en gestión.'], 409);
        }

        $doc->$frenteField = $frentes[0];
        $doc->$fechaField  = now();
        // El save dispara DocumentacionObserver::updated → bumpDataVersion():
        // invalida el dashboard cacheado de TODOS los usuarios, no solo este.
        $doc->save();

        return response()->json(['success' => true, 'message' => 'Gestión iniciada correctamente.']);
    }
    
    /**
     * Filas del reporte de Alertas de Documentos, ya acotadas y ordenadas.
     *
     * Fuente ÚNICA de exportDocumentsPDF() y exportDocumentsExcel(): los dos reportes
     * tienen que traer exactamente las mismas filas en el mismo orden, o el Excel y el
     * PDF de la misma pantalla se contradicen.
     *
     * La lista va ACOTADA a los frentes visibles del usuario y restando su lista negra,
     * igual que index() y getAlertsHtml() (ver frentesDelUsuario()). Sin esos argumentos,
     * generateAlertsList() usa su default —ve TODOS los frentes— y un usuario LOCAL se
     * exportaría documentos que no le corresponden.
     *
     * Orden: AGRUPADO por frente —todas las filas de un mismo frente juntas— y dentro de
     * cada frente por tipo de equipo. Los equipos sin frente van al final ('ZZZ'). Es
     * pedido del cliente: el reporte se lee por proyecto/frente.
     * frente_texto/tipo_texto vienen ya resueltos en las filas de AUXILIARES (no tienen
     * las relaciones frenteActual/tipo del equipo); sin leerlos primero, todos los
     * auxiliares caían al 'ZZZ' del final en vez de junto a su frente.
     *
     * @return array{0:\Illuminate\Support\Collection,1:\Illuminate\Support\Collection,2:\Illuminate\Support\Collection}
     *         [todas, vencidas, próximas a vencer]
     */
    private function alertasParaReporte(): array
    {
        $alertsList = $this->generateAlertsList(...$this->frentesDelUsuario());

        // Frente, tipo e identificador se resuelven AQUÍ, una sola vez, y quedan escritos
        // en la propia fila. Las de AUXILIARES ya vienen con los tres campos (no tienen las
        // relaciones frenteActual/tipo ni SERIAL_CHASIS del equipo); a las de EQUIPOS se
        // los ponemos. Así el orden de abajo, la plantilla del PDF y la hoja de Excel leen
        // el MISMO campo en vez de repetir cada una su propia cadena de fallbacks —que era
        // justo lo que hacía caer a los auxiliares al final del reporte y salir con '---'.
        $alertsList->each(function ($a) {
            $a->frente_texto  = $a->frente_texto  ?? ($a->equipo->frenteActual?->NOMBRE_FRENTE ?? null);
            $a->tipo_texto    = $a->tipo_texto    ?? ($a->equipo->tipo->nombre ?? null);
            $a->identificador = $a->identificador ?? (($a->equipo->SERIAL_CHASIS ?: $a->equipo->documentacion?->PLACA) ?: null);
            // A nombre de quién está el título (pedido 08-10-2026). Igual que la exportación
            // de equipos: solo si el título está cargado. Los auxiliares no tienen título.
            $doc = $a->equipo instanceof Equipo ? $a->equipo->documentacion : null;
            $a->titular_texto = ($doc && trim((string) $doc->LINK_DOC_PROPIEDAD) !== '')
                ? (mb_strtoupper(trim((string) $doc->NOMBRE_DEL_TITULAR), 'UTF-8') ?: null)
                : null;
        });

        // Los que no tienen frente van al final ('ZZZ') y, dentro de cada frente, por tipo.
        $ordenFrenteTipo = fn ($a) => mb_strtoupper(($a->frente_texto ?: 'ZZZ') . '|' . ($a->tipo_texto ?: ''));

        return [
            $alertsList,
            $alertsList->filter(fn ($a) => $a->status === 'expired')->sortBy($ordenFrenteTipo)->values(),
            $alertsList->filter(fn ($a) => $a->status === 'warning')->sortBy($ordenFrenteTipo)->values(),
        ];
    }

    /**
     * Generate PDF Report of Expired & Expiring Documents
     */
    public function exportDocumentsPDF()
    {
        try {
            // Get current user info
            $user = auth()->user();
            $nombreUsuario = $user->NOMBRE_COMPLETO ?? 'Sistema';

            // Filas ya acotadas por frente y ordenadas — mismas que el Excel (ver el método).
            [$alertsList, $vencidos, $proximos] = $this->alertasParaReporte();

            // Calculate totals
            $totalVencidos = $vencidos->count();
            $totalProximos = $proximos->count();
            
            // Unidades distintas del reporte. Un EquipoAuxiliar no tiene ID_EQUIPO: con
            // pluck('equipo.ID_EQUIPO') todos daban null y unique() los colapsaba en UNO,
            // inflando el total con un equipo fantasma. Cada fila se identifica por la
            // clase del modelo + su PK.
            $totalEquipos = $alertsList->pluck('equipo')->filter()
                ->unique(fn ($e) => $e instanceof \App\Models\EquipoAuxiliar
                    ? 'aux:' . $e->ID_AUXILIAR
                    : 'eq:' . $e->ID_EQUIPO)
                ->count();

            // TCPDF por si el autoload de composer aún no lo registró.
            if (!class_exists('TCPDF')) {
                $tcpdfPath = base_path('vendor/tecnickcom/tcpdf/tcpdf.php');
                if (file_exists($tcpdfPath)) {
                    require_once($tcpdfPath);
                }
            }

            // Render View to HTML
            $html = view('reports.documentos_vencidos_pdf', compact(
                'vencidos',
                'proximos',
                'totalVencidos',
                'totalProximos',
                'totalEquipos'
            ))->render();

            if (class_exists('TCPDF')) {
                $pdf = new ReportePDF(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);
                
                // Set document information
                $pdf->SetCreator('Sistema de Gestión');
                $pdf->SetAuthor($nombreUsuario);
                $pdf->SetTitle('Reporte de Documentos Vencidos');

                // Márgenes
                $pdf->setPrintHeader(true); 
                $pdf->setPrintFooter(true); 
                $pdf->SetMargins(25, 40, 25); // Margen superior 4cm para bajar el contenido y no chocar con el header grande
                $pdf->SetHeaderMargin(10); // Header a 1cm del borde
                $pdf->SetAutoPageBreak(TRUE, 25);
                
                // Add a page
                $pdf->AddPage();
                
                // Write HTML
                $pdf->writeHTML($html, true, false, true, false, '');
                
                // Download
                $filename = 'Reporte_Documentos_' . \Carbon\Carbon::now()->format('Y-m-d_His') . '.pdf';
                
                return response($pdf->Output($filename, 'S')) // S = Return as string
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
            } else {
                 throw new \RuntimeException('La librería TCPDF no se encuentra instalada correctamente.');
            }

        } catch (\Exception $e) {
            return $this->errorDeReporte($e, 'Error al generar PDF: ');
        }
    }

    /**
     * Mismo reporte de Alertas de Documentos, en Excel.
     *
     * Las MISMAS filas y el MISMO orden que el PDF (ver alertasParaReporte()) — el usuario
     * elige el formato en el modal del botón de descarga, no un reporte distinto.
     *
     * Va todo en UNA hoja con una columna ESTADO, no en dos bloques como el PDF: en una
     * hoja de cálculo lo que sirve es poder filtrar y ordenar, y para eso los datos tienen
     * que ser una tabla plana. Por eso también lleva autofiltro y panel congelado.
     *
     * Lleva el MISMO membrete que la exportación de la lista de equipos
     * (EquipoController::export): logo, título, bloque EDICION/REVISION/FECHA y la línea
     * de "Exportado por" — es el formato que el cliente ya usa para firmar y archivar.
     */
    public function exportDocumentsExcel()
    {
        try {
            [, $vencidos, $proximos] = $this->alertasParaReporte();

            $user          = auth()->user();
            $nombreUsuario = $user->NOMBRE_COMPLETO ?? 'Sistema';
            $nombreFrente  = $user->frenteAsignado ? $user->frenteAsignado->NOMBRE_FRENTE : 'Sin Frente Asignado';

            $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $hoja  = $libro->getActiveSheet();
            $hoja->setTitle('ALERTAS');
            $libro->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);

            $libro->getProperties()
                ->setCreator('Sistema de Gestión de Equipos Operacionales')
                ->setTitle('Alertas de Documentos')
                ->setCompany('Constructora Vidalsa 27, C.A.');

            $ULTIMA    = 'I';   // 9 columnas
            $FIN_TITULO = 'G';   // título: C..G (la parte ancha del membrete)
            $EDICION    = 'H';   // EDICION / REVISION / FECHA: H..I (bloque angosto)

            // Anchos ANTES del logo: el trait centra la imagen midiendo el ancho de A y B,
            // y con los anchos por defecto la calcula sobre una celda más chica que el logo.
            $anchos = ['A' => 10, 'B' => 20, 'C' => 30, 'D' => 26,
                       'E' => 22, 'F' => 18, 'G' => 34, 'H' => 28, 'I' => 13];
            foreach ($anchos as $col => $ancho) {
                $hoja->getColumnDimension($col)->setWidth($ancho);
            }

            // ── Membrete: el MISMO de la exportación de la lista de equipos
            //    (ver EquipoController::export) — logo en A1:B3, título al centro,
            //    EDICION/REVISION/FECHA a la derecha y "Exportado por" en la fila 4.
            //
            //    A1:B3 se dimensiona al TAMAÑO EXACTO del logo —ancho de A+B y, con la
            //    proporción de la imagen, el alto de las tres filas—, así queda pegado a
            //    la esquina y el recuadro del membrete calca el borde de la foto en vez
            //    de dejarle un marco blanco alrededor. Con el merge a medida, el centrado
            //    del trait da offset 0 solo.
            [$logoAncho, $logoAlto] = @getimagesize(public_path('img/imagen_uno.jpg')) ?: [248, 194];
            $altoLogoPx = (int) round(($anchos['A'] + $anchos['B']) * 7 / ($logoAncho / $logoAlto)); // 7 px por unidad de ancho (Arial 10)
            // Fila 4: quién lo emitió, desde qué frente y cuántas filas trae. El archivo se
            // comparte por fuera del sistema y tiene que explicarse solo.
            $fila4 = implode('   ·   ', [
                'Exportado por: ' . $nombreUsuario,
                'Frente: ' . $nombreFrente,
                \Carbon\Carbon::now()->format('d/m/Y H:i'),
                $vencidos->count() . ' vencido(s)',
                $proximos->count() . ' próximo(s) a vencer',
            ]);
            // Filas 1-4: logo, título, EDICION/REVISION/FECHA y "Exportado por": el encabezado
            // de todos los listados (trait ExcelLogoCorporativo::encabezadoCorporativo).
            $this->encabezadoCorporativo($hoja, "ALERTAS DE DOCUMENTOS\nDOCUMENTOS VENCIDOS Y PRÓXIMOS A VENCER", $FIN_TITULO, $EDICION, $ULTIMA, $fila4, $altoLogoPx / 3 * 72 / 96, $altoLogoPx, \Carbon\Carbon::now()->format('d/m/Y'));
            $bordeFino = self::bordeFinoCorporativo();   // también enmarca la tabla, más abajo

            // Fila 5: encabezado de columnas, con el azul de la exportación de equipos.
            // Sin GESTIONADO POR (quitada el 08-10-2026, pedido del usuario): sigue en la
            // vista de alertas, pero no en el Excel.
            // ESTADO OPERATIVO (pedido 09-10-2026): los inoperativos entran en las alertas y
            // hay que poder distinguirlos. Lleva el apellido para no confundirse con ESTADO
            // (vencido / por vencer).
            $cols = ['N°', 'ESTADO', 'FRENTE', 'TIPO', 'SERIAL / PLACA', 'ESTADO OPERATIVO', 'TITULAR', 'DOCUMENTO', 'VENCE'];
            $this->cabeceraTablaCorporativa($hoja, $cols);

            // Vencidas primero y luego las próximas, el mismo orden de lectura del PDF.
            //
            // Las filas se arman en memoria y se vuelcan de UNA sola vez: un fromArray por
            // registro es una pasada de PhpSpreadsheet por fila, y este reporte se pide con
            // la flota entera encima.
            $filas = [];
            $n     = 0;

            foreach ([['VENCIDO', $vencidos], ['POR VENCER', $proximos]] as [$estado, $grupo]) {
                foreach ($grupo as $alerta) {
                    $filas[] = [
                        ++$n,
                        $estado,
                        $alerta->frente_texto ?: 'N/A',
                        $alerta->tipo_texto   ?: 'N/A',
                        $alerta->identificador ?: '---',
                        // Equipos y auxiliares tienen la misma columna ESTADO_OPERATIVO.
                        $alerta->equipo->ESTADO_OPERATIVO ?: '—',
                        $alerta->titular_texto ?: '—',
                        mb_strtoupper($alerta->label, 'UTF-8'),
                        \Carbon\Carbon::parse($alerta->fecha)->format('d/m/Y'),
                    ];
                }
            }
            $hoja->fromArray($filas, null, 'A6');

            // Sin filas no hay tabla que filtrar: se deja constancia y se devuelve el
            // archivo igual (bajar un Excel vacío confunde más que un aviso).
            $ultimaFila = max($n + 5, 6);
            if ($n === 0) {
                $hoja->setCellValue('A6', 'No hay documentos vencidos ni próximos a vencer.');
                $hoja->mergeCells("A6:{$ULTIMA}6");
                $hoja->getStyle('A6')->getFont()->setItalic(true)->getColor()->setARGB('FF64748B');
            } else {
                // ESTADO en rojo solo en las vencidas: es la columna por la que se filtra.
                // Van todas juntas al principio (es el orden de arriba), así que se pintan
                // como UN rango en vez de celda por celda.
                if ($vencidos->isNotEmpty()) {
                    $hoja->getStyle('B6:B' . (5 + $vencidos->count()))
                         ->getFont()->setBold(true)->getColor()->setARGB('FFDC2626');
                }
                $hoja->setAutoFilter("A5:{$ULTIMA}{$ultimaFila}");
            }

            // Cuadrícula sobre encabezado y datos: enmarcada, la hoja se lee como una
            // tabla y no como texto suelto. Mismo borde fino del membrete.
            $hoja->getStyle("A5:{$ULTIMA}{$ultimaFila}")->applyFromArray($bordeFino);

            $hoja->freezePane('A6');

            $nombre = 'Reporte_Documentos_' . \Carbon\Carbon::now()->format('Y-m-d_His') . '.xlsx';
            return response()->streamDownload(function () use ($libro) {
                (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');
            }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);

        } catch (\Exception $e) {
            return $this->errorDeReporte($e, 'Error al generar el Excel: ');
        }
    }

    /**
     * Respuesta de error de los dos reportes. El menú los pide por fetch (menu.blade.php ·
     * descargarReporteAlertas): un back() redirigía al /menu, el fetch lo seguía, llegaba
     * un 200 con HTML y se guardaba como «Reporte_Documentos.pdf» roto, sin aviso. A una
     * petición del menú se le contesta con un 500; abierto a mano, sigue el back() de siempre.
     */
    private function errorDeReporte(\Exception $e, string $prefijo)
    {
        \Illuminate\Support\Facades\Log::error($prefijo . $e->getMessage());
        $mensaje = $prefijo . MensajeError::texto($e, MensajeError::REINTENTAR);

        return request()->ajax() || request()->expectsJson()
            ? response()->json(['message' => $mensaje], 500)
            : back()->withErrors(['error' => $mensaje]);
    }
}

// Clase para personalizar el pie de página del PDF
if (class_exists('TCPDF') && !class_exists('ReportePDF')) {
    class ReportePDF extends \TCPDF {
        public function Header() {
            // Imagen a 1cm (10mm) del borde superior y 2.5cm (25mm) del izquierdo
            $image_file = public_path('img/imagen_uno.jpg');
            // Image(file, x, y, w, h) -> h=25mm (Más grande)
            if (file_exists($image_file)) {
                $this->Image($image_file, 25, 10, 0, 25, 'JPG', '', 'T', false, 300, '', false, false, 0, false, false, false);
            }

            // Texto a la derecha, alineado con la base de la foto (Y=27 aprox para base en 35)
            $this->SetFont('helvetica', '', 8.5);
            $html = '<div style="text-align: right;"><strong>FECHA DE EMISIÓN:</strong> ' . \Carbon\Carbon::now()->format('d/m/Y') . '<br>EMITIDO POR SISTEMA DE GESTIÓN DE FLOTA</div>';
            
            // Renderizar HTML Cell
            $this->writeHTMLCell(0, 0, 25, 27, $html, 0, 1, 0, true, 'R', true);
        }

        public function Footer() {
            $this->SetY(-15);
            $this->SetFont('helvetica', '', 8.5); // Sin cursiva y tamaño 8.5
            $this->Cell(0, 10, 'Página '.$this->getAliasNumPage().'/'.$this->getAliasNbPages(), 0, false, 'R', 0, '', 0, false, 'T', 'M');
        }
    }
}
