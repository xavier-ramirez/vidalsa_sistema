<?php

namespace App\Http\Controllers;

use App\Models\CaracteristicaModelo;
use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\TipoEquipo;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Support\MensajeError;

class CaracteristicaModeloController extends Controller
{
    use \App\Traits\ConvertsImageToWebp;

    /** Campos string que se normalizan a MAYÚSCULAS antes de persistir. */
    private const UPPERCASE_FIELDS = [
        'MODELO', 'TIPO', 'MOTOR',
        'ACEITE_MOTOR', 'ACEITE_CAJA', 'LIGA_FRENO', 'REFRIGERANTE', 'TIPO_BATERIA',
    ];

    public function __construct()
    {
        $this->middleware('auth');
        // elegir y asegurarFicha: el modal "Vincular a una ficha" de /admin/equipos, que usa
        // cualquiera con sesión, sin permiso (decisión del usuario, 18-11-2026).
        // uploadFoto ("Cambiar foto" del Catálogo y la cámara de ese modal) y deleteFoto piden
        // catalogo.foto, exclusiva (24-11-2026); van en las rutas (routes/web.php).
        $this->middleware('can:equipos.create')->only(['store', 'update']);
        $this->middleware('can:super.admin')->only(['destroy']);
    }

    /** Reglas de validación compartidas por store y update. */
    private function validationRules(): array
    {
        return [
            'MODELO'             => 'required|max:50',
            'TIPO'               => 'nullable|max:35',
            'ANIO_ESPEC'         => 'required|integer|min:1900|max:2100',   // smallint en la BD
            'MOTOR'              => 'nullable|max:150',
            'ACEITE_MOTOR'       => 'nullable|max:100',
            'ACEITE_CAJA'        => 'nullable|max:100',
            'LIGA_FRENO'         => 'nullable|max:50',
            'REFRIGERANTE'       => 'nullable|max:100',
            'TIPO_BATERIA'       => 'nullable|max:100',
        ];
    }

    /** Normaliza a MAYÚSCULAS los campos definidos en UPPERCASE_FIELDS. */
    private function applyUppercaseFields(array &$validated): void
    {
        foreach (self::UPPERCASE_FIELDS as $field) {
            if (isset($validated[$field]) && is_string($validated[$field])) {
                $validated[$field] = strtoupper($validated[$field]);
            }
        }
    }

    /**
     * Catálogo UNIFICADO: muestra VEHÍCULOS (caracteristicas_modelo) y AUXILIARES
     * (equipos_auxiliares agrupados) en una sola grilla con el mismo estilo de tarjeta.
     * Los filtros Tipo y Modelo van agrupados VEHÍCULOS/AUXILIARES (igual que el
     * tipo_activo de /admin/fallas): valores tipo_eq:{id} / tipo_aux:{TIPO} y
     * modelo_eq:{modelo} / modelo_aux:{modelo}. Los filtros Marca y Año aplican a ambos.
     */
    public function index(Request $request)
    {
        $tipoFiltro   = (string) $request->input('tipo', '');     // '' | tipo_eq:{id} | tipo_aux:{TIPO}
        $modeloFiltro = (string) $request->input('modelo', '');   // '' | modelo_eq:{m} | modelo_aux:{m}
        $marcaFiltro  = mb_strtoupper(trim((string) $request->input('marca', '')));
        $anio         = (string) $request->input('anio', '');
        $capacidad    = self::claveCapacidad((string) $request->input('capacidad', ''));

        // Qué clases mostrar según el filtro Tipo/Modelo (si apunta a una clase, solo esa).
        $verVehiculos  = ($tipoFiltro === '' || str_starts_with($tipoFiltro, 'tipo_eq:'))
                       && !str_starts_with($modeloFiltro, 'modelo_aux:');
        $verAuxiliares = ($tipoFiltro === '' || str_starts_with($tipoFiltro, 'tipo_aux:'))
                       && !str_starts_with($modeloFiltro, 'modelo_eq:');

        $items = $this->buildCatalogoItems($verVehiculos, $verAuxiliares, $tipoFiltro, $modeloFiltro, $anio);
        $sinFiltros = $tipoFiltro === '' && $modeloFiltro === '' && ($anio === '' || $anio === 'all');
        $todos = $sinFiltros ? $items : null;   // el catálogo entero, para las listas de los filtros
        // Marca: la de la tarjeta (en un vehículo es la de sus unidades, la ficha no la guarda),
        // así el filtro encuentra exactamente lo que se ve.
        if ($marcaFiltro !== '') {
            $items = $items->filter(fn ($i) => mb_strtoupper(trim((string) $i['marca'])) === $marcaFiltro)->values();
        }
        // Capacidad: la tarjeta sale si ALGUNA de sus unidades tiene esa capacidad (una tarjeta
        // agrupa modelo + año, y sus unidades pueden tener capacidades distintas).
        if ($capacidad !== '') {
            $items = $items->filter(fn ($i) => isset($i['capacidades'][$capacidad]))->values();
        }

        $totalCount       = $items->count();
        $countVehiculos   = $items->where('clase', 'VEHICULO')->count();
        $countAuxiliares  = $items->where('clase', 'AUXILIAR')->count();

        // Paginación manual en lotes de 24 (el cliente los carga por scroll infinito).
        $page    = max(1, (int) $request->input('page', 1));
        $perPage = 24;
        $catalogos = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $totalCount, $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        if ($request->wantsJson() && $request->has('ajax_load')) {
            return response()->json([
                'html'    => view('admin.catalogo.partials.table_rows', compact('catalogos'))->render(),
                'hasMore' => $catalogos->hasMorePages(),
                'page'    => $catalogos->currentPage(),
                // La primera página es la de un filtro nuevo (loadCatalogo): lleva el contador
                // lateral con esos filtros. Las siguientes (scroll) no lo cambian.
                'stats'   => $page === 1
                    ? view('admin.catalogo.partials.stats_sidebar', compact('totalCount', 'countVehiculos', 'countAuxiliares'))->render()
                    : null,
            ]);
        }

        // ── Listas para los filtros agrupados ──
        // Solo al abrir la página: los filtros y el scroll (ajax_load, arriba) no las usan.
        // Los vehículos cuentan las fichas Y los equipos sin ficha, que también tienen su
        // tarjeta (modelosSinFicha): un filtro que no los ofreciera los dejaría inalcanzables.
        $tiposVehiculo = TipoEquipo::where(fn ($w) => $w
                ->whereIn('nombre', fn ($q) => $q->select('TIPO')->from('caracteristicas_modelo')->whereNotNull('TIPO'))
                ->orWhereIn('id', fn ($q) => $q->select('id_tipo_equipo')->from('equipos')->whereNull('deleted_at')))
            ->orderBy('nombre')->get(['id', 'nombre']);
        $tiposAux = $this->tiposAuxLabels();
        // Modelo, Marca y Año salen de las tarjetas del catálogo entero (sin filtros), cada
        // opción con los tipos en que aparece: al elegir un Tipo, la vista esconde las que no
        // son de ese tipo (catSyncTipo en index.blade.php).
        $opcionesFiltro = $this->opcionesFiltro($todos ?? $this->buildCatalogoItems(true, true, '', '', ''), $tiposVehiculo);

        return view('admin.catalogo.index', compact(
            'catalogos', 'totalCount', 'countVehiculos', 'countAuxiliares',
            'tiposVehiculo', 'tiposAux', 'opcionesFiltro'
        ));
    }

    /**
     * Opciones de los filtros Modelo (por clase), Marca y Año a partir de las tarjetas:
     * [valor => [tipos en que aparece]], con el tipo escrito como el valor del filtro Tipo
     * (tipo_eq:{id} / tipo_aux:{TIPO}). Así solo se ofrece lo que tiene tarjeta.
     */
    private function opcionesFiltro($items, $tiposVehiculo): array
    {
        $idTipo = $tiposVehiculo->mapWithKeys(fn ($t) => [mb_strtoupper(trim($t->nombre)) => 'tipo_eq:' . $t->id]);
        // El tipo de una tarjeta escrito como el valor del filtro Tipo (o null si no tiene).
        $tipoDe = fn (array $i): ?string => $i['clase'] === 'AUXILIAR'
            ? 'tipo_aux:' . $i['tipo_raw']
            : ($idTipo[mb_strtoupper(trim((string) $i['tipo']))] ?? null);
        $juntar = function ($items, callable $valor, int $orden) use ($tipoDe): array {
            $mapa = [];
            foreach ($items as $i) {
                $v = $valor($i);
                if ($v === null || $v === '') {
                    continue;
                }
                $tipo = $tipoDe($i);
                $mapa[$v] ??= [];
                if ($tipo !== null && !in_array($tipo, $mapa[$v], true)) {
                    $mapa[$v][] = $tipo;
                }
            }
            $orden === SORT_NUMERIC ? krsort($mapa, SORT_NUMERIC) : ksort($mapa, SORT_STRING);
            return $mapa;
        };
        $mayus = fn (?string $s) => ($s = mb_strtoupper(trim((string) $s))) !== '' && $s !== '—' ? $s : null;

        // Capacidad: una tarjeta puede tener varias. [clave => ['label' => ..., 'tipos' => [...]]].
        $capacidades = [];
        foreach ($items as $i) {
            $tipo = $tipoDe($i);
            foreach ($i['capacidades'] ?? [] as $clave => $label) {
                $capacidades[$clave]['label'] ??= $label;
                $capacidades[$clave]['tipos'] ??= [];
                if ($tipo !== null) {
                    $capacidades[$clave]['tipos'][$tipo] = $tipo;
                }
            }
        }
        uasort($capacidades, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));

        return [
            'modelosVehiculo' => $juntar($items->where('clase', 'VEHICULO'), fn ($i) => $mayus($i['modelo']), SORT_STRING),
            'modelosAux'      => $juntar($items->where('clase', 'AUXILIAR'), fn ($i) => $mayus($i['modelo']), SORT_STRING),
            'marcas'          => $juntar($items, fn ($i) => $mayus($i['marca']), SORT_STRING),
            'anios'           => $juntar($items, fn ($i) => $i['anio'] ?: null, SORT_NUMERIC),
            'capacidades'     => array_map(fn ($c) => ['label' => $c['label'], 'tipos' => array_values($c['tipos'])], $capacidades),
        ];
    }

    /**
     * Clave de una capacidad para compararla: mayúsculas, sin espacios y con un solo guion.
     * Así "60KVA" y "60 KVA", o "30-500" y "30--500", son la misma opción del filtro.
     */
    private static function claveCapacidad(?string $capacidad): string
    {
        return preg_replace(['/\s+/', '/-+/'], ['', '-'], mb_strtoupper(trim((string) $capacidad)));
    }

    /**
     * Capacidades de unas unidades: [clave => texto a mostrar]. El texto es el más escrito
     * (las filas vienen de más a menos usadas), en mayúsculas y con un solo espacio.
     */
    private static function capacidadesDe(iterable $valores): array
    {
        $out = [];
        foreach ($valores as $v) {
            $clave = self::claveCapacidad($v);
            if ($clave !== '') {
                $out[$clave] ??= preg_replace('/\s+/', ' ', mb_strtoupper(trim((string) $v)));
            }
        }
        return $out;
    }

    /**
     * Las capacidades de una tarjeta como se leen en ella ("50 KVA · 60 KVA"), o null si no
     * tiene. La misma fuente que el filtro Capacidad: lo que dice la tarjeta es lo que filtra.
     */
    private static function textoCapacidades(array $capacidades): ?string
    {
        return $capacidades ? implode(' · ', $capacidades) : null;
    }

    /**
     * Capacidades por grupo de una consulta de unidades: [clave del grupo => [clave => texto]].
     * $grupo es la expresión SQL de la clave (la misma con que se arman las tarjetas).
     */
    private static function capacidadesPorGrupo($base, string $grupo, string $col): array
    {
        // Sin GROUP BY en SQL (el modo estricto no acepta agrupar por la expresión): son pocas
        // filas; se cuentan aquí y cada grupo queda con sus capacidades de más a menos usadas.
        return (clone $base)
            ->whereNotNull($col)->where($col, '!=', '')
            ->selectRaw("{$grupo} AS GRUPO, {$col} AS CAP")
            ->toBase()->get()
            ->groupBy('GRUPO')
            ->map(fn ($filas) => self::capacidadesDe($filas->countBy('CAP')->sortDesc()->keys()))
            ->all();
    }

    /**
     * Construye la colección unificada de items (arrays normalizados) del catálogo.
     * Cada item: clase, id, tipo, modelo, marca, anio, foto_url, placeholder, total, specs.
     */
    private function buildCatalogoItems(bool $verVehiculos, bool $verAuxiliares, string $tipoFiltro, string $modeloFiltro, string $anio)
    {
        $items = collect();

        // ── VEHÍCULOS (caracteristicas_modelo) ──
        if ($verVehiculos) {
            $q = $this->consultaFichas();
            if (str_starts_with($tipoFiltro, 'tipo_eq:')) {
                $nombre = TipoEquipo::where('id', (int) substr($tipoFiltro, 8))->value('nombre');
                $q->where('TIPO', $nombre ? strtoupper(trim($nombre)) : '__none__');
            }
            if (str_starts_with($modeloFiltro, 'modelo_eq:')) {
                $q->where('MODELO', substr($modeloFiltro, 10));
            }
            if ($anio !== '' && $anio !== 'all') {
                $q->where('ANIO_ESPEC', $anio);
            }
            $items = $this->tarjetasDeFichas($q->orderBy('MODELO')->get());

            // Los modelos que tienen equipos pero todavía NO tienen ficha también salen, como
            // en los auxiliares: el catálogo se arma solo con lo registrado. Ver modelosSinFicha().
            $items = $items->merge($this->modelosSinFicha($tipoFiltro, $modeloFiltro, $anio));
        }

        // ── AUXILIARES (equipos_auxiliares agrupados por TIPO+MARCA+MODELO+AÑO) ──
        if ($verAuxiliares) {
            $base = EquipoAuxiliar::query();
            if ($user = auth()->user()) {
                $user->aplicarScopeFrentesEquipos($base, 'ID_FRENTE_ACTUAL');
            }
            if (str_starts_with($tipoFiltro, 'tipo_aux:')) {
                $base->where('TIPO', substr($tipoFiltro, 9));
            }
            if (str_starts_with($modeloFiltro, 'modelo_aux:')) {
                $base->where('MODELO', substr($modeloFiltro, 11));
            }
            if ($anio !== '' && $anio !== 'all') {
                $base->where('ANIO', $anio);
            }

            $grupos = (clone $base)
                ->selectRaw("
                    TIPO,
                    COALESCE(NULLIF(TRIM(MARCA), ''), '—') as MARCA_KEY,
                    COALESCE(NULLIF(TRIM(MODELO), ''), '—') as MODELO_KEY,
                    COALESCE(ANIO, 0) as ANIO_KEY,
                    COUNT(*) as total
                ")
                ->groupBy('TIPO', 'MARCA_KEY', 'MODELO_KEY', 'ANIO_KEY')
                ->orderBy('TIPO')->orderBy('MARCA_KEY')->orderBy('MODELO_KEY')->orderBy('ANIO_KEY', 'desc')
                ->toBase()->get();

            $fotos = (clone $base)
                ->whereNotNull('FOTO')->where('FOTO', '!=', '')
                // Mismas claves que $grupos (COALESCE(NULLIF(TRIM(x), ''), '—')): con la marca o el
                // modelo vacío o con espacios, la foto antes no encontraba su tarjeta.
                ->selectRaw("TIPO, COALESCE(NULLIF(TRIM(MARCA), ''), '—') AS MARCA_KEY, COALESCE(NULLIF(TRIM(MODELO), ''), '—') AS MODELO_KEY,"
                    . ' COALESCE(ANIO, 0) AS ANIO_KEY, FOTO, ID_AUXILIAR')
                ->orderByDesc('ID_AUXILIAR')->toBase()->get()
                ->reduce(function ($carry, $a) {
                    $key = mb_strtoupper(trim(($a->TIPO ?? '') . '|' . $a->MARCA_KEY . '|' . $a->MODELO_KEY . '|' . $a->ANIO_KEY));
                    $carry[$key] ??= $a->FOTO;   // la foto de la unidad más reciente
                    return $carry;
                }, []);

            $tiposMap = $this->tiposAuxLabels();
            $capsAux  = self::capacidadesPorGrupo($base,
                "UPPER(CONCAT(COALESCE(TIPO, ''), '|', COALESCE(NULLIF(TRIM(MARCA), ''), '—'), '|', COALESCE(NULLIF(TRIM(MODELO), ''), '—'), '|', COALESCE(ANIO, 0)))",
                'CAPACIDAD');

            foreach ($grupos as $g) {
                $key  = mb_strtoupper(trim(($g->TIPO ?? '') . '|' . ($g->MARCA_KEY ?? '—') . '|' . ($g->MODELO_KEY ?? '—') . '|' . ($g->ANIO_KEY ?? 0)));
                $foto = $fotos[$key] ?? null;
                if ($foto && !str_starts_with($foto, 'http') && !str_starts_with($foto, '/')) {
                    $foto = '/storage/' . ltrim($foto, '/');
                }
                $items->push([
                    'clase'       => 'AUXILIAR',
                    'id'          => null,
                    'tipo'        => $tiposMap[$g->TIPO] ?? $g->TIPO,
                    'tipo_raw'    => $g->TIPO,
                    'modelo'      => $g->MODELO_KEY,
                    'marca'       => $g->MARCA_KEY !== '—' ? $g->MARCA_KEY : null,
                    'anio'        => $g->ANIO_KEY ? (int) $g->ANIO_KEY : null,
                    'foto_url'    => $foto,
                    'placeholder' => 'construction',
                    'total'       => (int) $g->total,
                    'capacidades' => $capsAux[$key] ?? [],
                    'specs'       => array_filter([
                        'Marca'     => $g->MARCA_KEY !== '—' ? $g->MARCA_KEY : null,
                        'Capacidad' => self::textoCapacidades($capsAux[$key] ?? []),
                    ], fn ($v) => $v !== null && $v !== ''),
                    'sort'        => '1_' . $g->TIPO . '_' . $g->MODELO_KEY,
                ]);
            }
        }

        // Primero los que tienen foto (del modelo o de alguno de sus colores), después el resto;
        // dentro de cada grupo, VEHÍCULOS antes que AUXILIARES y por modelo. Los empates se
        // deshacen del todo (año, tipo, marca, ficha): cada lote del scroll infinito se corta
        // de este orden, y si dependiera de cómo la base devuelve los empates un lote podría
        // repetir o saltarse tarjetas.
        $conFoto = fn (array $i): bool => !empty($i['foto_url'])
            || collect($i['colores'] ?? [])->contains(fn ($c) => !empty($c['foto_url']));
        return $items->sortBy([
            fn ($a, $b) => $conFoto($b) <=> $conFoto($a),
            fn ($a, $b) => strcmp($a['sort'], $b['sort']),
            fn ($a, $b) => ($b['anio'] ?? 0) <=> ($a['anio'] ?? 0),
            fn ($a, $b) => [(string) $a['tipo'], (string) $a['marca'], $a['id'] ?? PHP_INT_MAX]
                       <=> [(string) $b['tipo'], (string) $b['marca'], $b['id'] ?? PHP_INT_MAX],
        ])->values();
    }

    /**
     * Fichas con lo que necesitan sus tarjetas. withCount('equipos'): nº de equipos ligados
     * a cada modelo (por ID_ESPEC), en UNA subconsulta (sin N+1) — la cantidad de la
     * tarjeta, como las unidades de los auxiliares. with('colores'): la foto de cada color.
     */
    private function consultaFichas()
    {
        // El CONTEO va con el mismo alcance que el resto del catalogo: el usuario cuenta
        // los equipos de SUS frentes, nunca los de un frente bloqueado. Antes este
        // withCount no llevaba scope y la rama AUXILIAR si (y modelosSinFicha tambien),
        // asi que un usuario LOCAL veia en la misma grilla una tarjeta "con ficha"
        // diciendo 40 unidades -toda la empresa, incluida la lista negra- al lado de una
        // "sin ficha" diciendo 3. Ademas filtraba unidades que el resto del sistema le
        // oculta sin excepcion.
        return CaracteristicaModelo::withCount(['equipos' => function ($q) {
            if ($user = auth()->user()) {
                $user->aplicarScopeFrentesEquipos($q, 'equipos.ID_FRENTE_ACTUAL');
            }
        }])->with('colores:ID_COLOR,ID_ESPEC,COLOR,FOTO');
    }

    /**
     * Tarjetas VEHÍCULO de unas fichas (de consultaFichas). Las usan el catálogo y el modal
     * "Vincular a una ficha" de /admin/equipos (elegir): así las dos muestran lo mismo.
     */
    private function tarjetasDeFichas($fichas)
    {
        // Unidades de estas fichas por color y marca, en UNA consulta: [ID_ESPEC => filas].
        // De ahí salen los colores de la tarjeta (cuántas hay de cada uno) y su marca.
        // Mismo alcance que el conteo de consultaFichas: los colores y la marca de la
        // tarjeta salen de las unidades que ESTE usuario puede ver.
        $consultaUnidades = Equipo::whereIn('ID_ESPEC', $fichas->pluck('ID_ESPEC'));
        if ($user = auth()->user()) {
            $user->aplicarScopeFrentesEquipos($consultaUnidades, 'equipos.ID_FRENTE_ACTUAL');
        }
        $capsFicha = self::capacidadesPorGrupo($consultaUnidades, 'ID_ESPEC', 'CAPACIDAD');
        $unidades = $consultaUnidades
            ->selectRaw('ID_ESPEC, COLOR, MARCA, COUNT(*) AS n')
            ->groupBy('ID_ESPEC', 'COLOR', 'MARCA')
            ->get()->groupBy('ID_ESPEC');

        // toBase(): sin fichas, el map de Eloquent devuelve una colección Eloquent vacía y el
        // merge con las tarjetas SIN FICHA (arrays) fallaría buscando getKey().
        return $fichas->toBase()->map(function ($cm) use ($unidades, $capsFicha) {
            $suyas = $unidades->get($cm->ID_ESPEC, collect());
            $marca = $this->marcaDeUnidades($suyas);
            return [
                'clase'       => 'VEHICULO',
                'id'          => $cm->ID_ESPEC,
                'tipo'        => $cm->TIPO,
                'modelo'      => $cm->MODELO,
                'marca'       => $marca,
                'anio'        => $cm->ANIO_ESPEC,
                'foto_url'    => CaracteristicaModelo::miniatura($cm->FOTO_REFERENCIAL),
                'placeholder' => 'precision_manufacturing',
                'total'       => $cm->equipos_count, // nº de equipos ligados a este modelo
                'capacidades' => $capsFicha[$cm->ID_ESPEC] ?? [],
                'colores'     => $this->coloresDeTarjeta($suyas, $cm->colores),
                // Marca: la tarjeta la saca de aquí y la pone bajo el nombre (table_rows),
                // igual que en las de auxiliares y las SIN FICHA.
                'specs'       => array_filter([
                    'Marca'        => $marca,
                    'Capacidad'    => self::textoCapacidades($capsFicha[$cm->ID_ESPEC] ?? []),
                    'Motor'        => $cm->MOTOR,
                    'Batería'      => $cm->TIPO_BATERIA,
                    'Aceite Motor' => $cm->ACEITE_MOTOR,
                    'Aceite Caja'  => $cm->ACEITE_CAJA,
                    'Liga Freno'   => $cm->LIGA_FRENO,
                    'Refrigerante' => $cm->REFRIGERANTE,
                ], fn ($v) => $v !== null && $v !== ''),
                'sort'        => '0_' . $cm->MODELO,
            ];
        })->values();
    }

    /**
     * HTML de la tarjeta de UNA ficha, como sale en la grilla. ?tarjeta=1 en uploadFoto y
     * asegurarFicha (tarjetas SIN FICHA del Catálogo): la página cambia solo esa tarjeta en su
     * sitio en vez de recargar la grilla, que saltaba arriba y movía las demás.
     */
    private function tarjetaDeFicha(int $id): string
    {
        return view('admin.catalogo.partials.table_rows', [
            'catalogos' => $this->tarjetasDeFichas($this->consultaFichas()->whereKey($id)->get()),
        ])->render();
    }

    /**
     * La marca de una ficha: la ficha no la guarda (vive en cada equipo), así que es la que
     * más se repite entre sus unidades (filas {MARCA, n}). Null si ninguna la tiene.
     */
    private function marcaDeUnidades($unidades): ?string
    {
        return collect($unidades)
            ->groupBy(fn ($u) => mb_strtoupper(trim((string) $u->MARCA)))
            ->forget('')
            ->map(fn ($filas) => $filas->sum('n'))
            ->sortDesc()->keys()->first();
    }

    /** Máximo de fichas por búsqueda del modal "Vincular a una ficha". */
    private const MAX_ELEGIR = 60;

    /** Máximo de fichas sugeridas para un equipo en el modal "Vincular a una ficha". */
    private const MAX_SUGERIDAS = 8;

    /**
     * Fichas para el modal "Vincular a una ficha" de /admin/equipos (doble clic en la foto
     * de un equipo, solo super.admin), con las mismas tarjetas del catálogo:
     *   · Sin nada escrito y con `equipo`: las SUGERIDAS para ese equipo (fichasSugeridas).
     *   · Con texto: la búsqueda por modelo o tipo (contiene) en todo el catálogo.
     * `crear` va SIEMPRE que el equipo no tenga todavía ficha de su MODELO + año + TIPO, se esté
     * buscando o no: es la ficha que le falta a ESE equipo y el modal la ofrece arriba
     * (asegurarFicha) para crearla y vincularlo. Antes solo salía con el buscador vacío, así
     * que buscar la escondía justo cuando se comprobaba que no existía.
     * El vínculo lo guarda EquipoController::vincularFicha.
     */
    public function elegir(Request $request)
    {
        $texto  = mb_strtoupper(trim((string) $request->input('q', '')));
        $equipo = $request->filled('equipo')
            ? Equipo::with('tipo:id,nombre')->find((int) $request->input('equipo'), ['ID_EQUIPO', 'MARCA', 'MODELO', 'ANIO', 'id_tipo_equipo', 'ID_ESPEC', 'FOTO_EQUIPO'])
            : null;
        $sugeridas = $equipo && $texto === '';

        if ($sugeridas) {
            $ids    = $this->fichasSugeridas($equipo);
            $orden  = array_flip($ids);
            $fichas = $this->consultaFichas()->whereIn('ID_ESPEC', $ids)->get()
                ->sortBy(fn ($f) => $orden[$f->ID_ESPEC])->values();
            $hayMas = false;
        } else {
            // El año también busca: escribir "2018" trae las fichas de ese año (así el filtro
            // de años sobra y el modal se queda con una sola caja).
            $q = $this->consultaFichas()->where(fn ($w) => $w
                ->where('MODELO', 'like', '%' . $texto . '%')
                ->orWhere('TIPO', 'like', '%' . $texto . '%')
                ->when(ctype_digit($texto), fn ($x) => $x->orWhere('ANIO_ESPEC', (int) $texto)));
            $fichas = $q->orderBy('MODELO')->orderByDesc('ANIO_ESPEC')->limit(self::MAX_ELEGIR + 1)->get();
            $hayMas = $fichas->count() > self::MAX_ELEGIR;
            $fichas = $fichas->take(self::MAX_ELEGIR);
        }

        return response()->json(array_filter([
            'items'     => $this->tarjetasDeFichas($fichas),
            'hay_mas'   => $hayMas,
            'sugeridas' => $sugeridas,
            'crear'     => $equipo ? $this->fichaPorCrear($equipo) : null,
            'actual'    => $equipo?->ID_ESPEC,   // la ficha que tiene hoy (la de la fila puede estar vieja)
            // Su foto propia: es la que seguiría viéndose con una ficha SIN foto
            // (Equipo::fotoParaMostrar cae en FOTO_EQUIPO), y así la previa del modal dice
            // lo mismo que la tabla en vez de un "sin foto" que no va a pasar.
            'foto_propia' => CaracteristicaModelo::miniatura($equipo?->FOTO_EQUIPO),
        ], fn ($v) => $v !== null));
    }

    /**
     * IDs de las fichas que más se parecen a un equipo, de más a menos. Por el MODELO (sin
     * espacios, guiones ni puntos: "ZZ-1037" y "ZZ1037" son el mismo): igual, uno contiene
     * al otro, o difieren en pocas letras (un error de tipeo); a igualdad, primero las de su
     * tipo y su año. Si ninguna se parece por el modelo, las de su mismo tipo y año, para
     * que el modal no abra vacío. La ficha que YA tiene va siempre primera (el modal la marca
     * ACTUAL), aunque no se parezca: puede estar vinculada a una ficha con otro nombre.
     */
    private function fichasSugeridas(Equipo $equipo): array
    {
        $clave = fn (?string $m) => self::claveModelo($m);
        $suyo  = $clave($equipo->MODELO);
        $tipo  = mb_strtoupper(trim((string) $equipo->tipo?->nombre));
        $porModelo = $respaldo = [];

        foreach (CaracteristicaModelo::get(['ID_ESPEC', 'MODELO', 'TIPO', 'ANIO_ESPEC']) as $f) {
            $suya   = $clave($f->MODELO);
            $puntos = 0;
            if ($suyo !== '' && $suya !== '') {
                if ($suya === $suyo) {
                    $puntos = 100;
                } elseif (min(strlen($suya), strlen($suyo)) >= 3 && (str_contains($suya, $suyo) || str_contains($suyo, $suya))) {
                    $puntos = 70;
                } else {
                    $distancia = levenshtein($suya, $suyo);
                    if ($distancia <= max(2, intdiv(max(strlen($suya), strlen($suyo)), 4))) {
                        $puntos = 60 - 5 * $distancia;
                    }
                }
            }
            $mismoTipo = $tipo !== '' && mb_strtoupper(trim((string) $f->TIPO)) === $tipo;
            $mismoAnio = $equipo->ANIO && (int) $f->ANIO_ESPEC === (int) $equipo->ANIO;
            if ($puntos > 0) {
                $porModelo[$f->ID_ESPEC] = $puntos + ($mismoTipo ? 10 : 0) + ($mismoAnio ? 8 : 0);
            } elseif ($mismoTipo && $mismoAnio) {
                $respaldo[$f->ID_ESPEC] = 0;
            }
        }

        $elegidas = $porModelo ?: $respaldo;
        arsort($elegidas);
        $ids = array_keys($elegidas);
        if ($equipo->ID_ESPEC) {
            $ids = array_values(array_unique(array_merge([(int) $equipo->ID_ESPEC], $ids)));
        }
        return array_slice($ids, 0, self::MAX_SUGERIDAS);
    }

    /** Modelo sin espacios, guiones ni puntos, en mayúsculas: "ZZ-1037" y "zz 1037" son el mismo. */
    private static function claveModelo(?string $modelo): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $modelo));
    }

    /**
     * El TIPO como se compara: sin acentos, mayúsculas y un solo espacio ("VOLTEO  HIDROJET",
     * "CAMIÓN" = "CAMION"). Lo usan la ficha y el tipo de la unidad (tipo_equipos.nombre).
     */
    private static function tipoNormal(?string $tipo): string
    {
        return preg_replace('/\s+/', ' ', mb_strtoupper(trim(\Illuminate\Support\Str::ascii((string) $tipo))));
    }

    /**
     * Las fichas de un modelo y año, con la MISMA clave de las sugerencias (claveModelo:
     * "ZZ-1037" y "ZZ 1037" son el mismo modelo). Punto único de "ya existe la ficha": lo usan
     * las tarjetas SIN FICHA, asegurarFicha, el modal de vincular y el rechazo de repetidas.
     */
    private function fichasDelModelo(?string $modelo, $anio)
    {
        $clave = self::claveModelo($modelo);
        if ($clave === '' || !$anio) {
            return collect();
        }
        return CaracteristicaModelo::where('ANIO_ESPEC', $anio)->orderBy('ID_ESPEC')->get()
            ->filter(fn ($f) => self::claveModelo($f->MODELO) === $clave)->values();
    }

    /**
     * La ficha de un MODELO + año + TIPO (o null). Un mismo modelo y año puede ser varios
     * vehículos (F-350 2011 de soldadura, cuadrillera, plataforma) y cada uno lleva su ficha
     * y su foto. Punto único de "ya existe la ficha de su tipo": lo usan el modal de
     * vincular, asegurarFicha y las tarjetas SIN FICHA. Sin tipo (no se sabe cuál es), la
     * primera del modelo + año, como antes.
     */
    private function fichaDeSuTipo(?string $modelo, $anio, ?string $tipo): ?CaracteristicaModelo
    {
        return self::deSuTipo($this->fichasDelModelo($modelo, $anio), $tipo);
    }

    /**
     * La REGLA de cuál de las fichas de un modelo + año le toca a una unidad de $tipo (todas
     * las demás la usan, también el enganche automático):
     *   · La de su mismo tipo.
     *   · Si no la hay, y la única ficha del modelo + año no tiene tipo, o la unidad no
     *     tiene tipo: esa única ficha (no hay nada que confundir, como antes).
     *   · Si no, ninguna: la de otro tipo no le sirve (otra carrocería, otra foto).
     */
    private static function deSuTipo($fichas, ?string $tipo): ?CaracteristicaModelo
    {
        $tipo   = self::tipoNormal($tipo);
        $exacta = $fichas->first(fn ($f) => self::tipoNormal($f->TIPO) === $tipo);
        if ($exacta) {
            return $exacta;
        }
        $unica = $fichas->count() === 1 ? $fichas->first() : null;
        return $unica && ($tipo === '' || self::tipoNormal($unica->TIPO) === '') ? $unica : null;
    }

    /**
     * Si todavía no hay ficha del MODELO + año + TIPO del equipo: lo que necesita
     * asegurarFicha para crearla desde el modal. "Ya existe" con la MISMA clave de las
     * sugerencias (claveModelo): si hay una "ZZ-1037" 2026 de su tipo, a un equipo "ZZ 1037"
     * 2026 no se le ofrece crear otra. La de OTRO tipo no cuenta: una cuadrillera no toma la
     * ficha (ni la foto) del camión de soldadura del mismo modelo.
     * Null si ya existe o si al equipo le falta el modelo o el año.
     */
    private function fichaPorCrear(Equipo $equipo): ?array
    {
        $modelo = mb_strtoupper(trim((string) $equipo->MODELO));
        if (self::claveModelo($modelo) === '' || !$equipo->ANIO || $this->fichaDeSuTipo($modelo, $equipo->ANIO, $equipo->tipo?->nombre)) {
            return null;
        }
        $marca = mb_strtoupper(trim((string) $equipo->MARCA));
        return ['modelo' => $modelo, 'anio' => (int) $equipo->ANIO, 'tipo' => $equipo->tipo?->nombre, 'marca' => $marca !== '' ? $marca : null];
    }

    /**
     * Colores de una tarjeta: los que tienen sus unidades (con cuántas) y los que tienen
     * foto en el catálogo aunque hoy no haya unidades de ese color. Nombres normalizados
     * (CatalogoColor::normalizar: ROJA y ROJO son el mismo). De más a menos unidades.
     *
     * @param  \Illuminate\Support\Collection  $unidades  filas {COLOR, n}
     * @param  \Illuminate\Support\Collection  $fotos     CatalogoColor de la ficha (vacío sin ficha)
     */
    private function coloresDeTarjeta($unidades, $fotos): array
    {
        $colores = [];
        foreach ($unidades as $u) {
            $c = \App\Models\CatalogoColor::normalizar($u->COLOR);
            if ($c !== null) {
                $colores[$c]['total'] = ($colores[$c]['total'] ?? 0) + (int) $u->n;
            }
        }
        foreach ($fotos as $f) {
            $colores[$f->COLOR]['foto'] = $f->FOTO;
        }

        return collect($colores)->map(fn ($v, $c) => [
            'color'    => $c,
            'total'    => $v['total'] ?? 0,
            'foto_url' => CaracteristicaModelo::miniatura($v['foto'] ?? null),
            'muestra'  => \App\Models\CatalogoColor::muestra($c),
        ])->sortBy([['total', 'desc'], ['color', 'asc']])->values()->all();
    }

    /**
     * Modelos de equipo que tienen unidades registradas pero ninguna ficha: una tarjeta por
     * TIPO + MARCA + MODELO + AÑO, igual que el catálogo de auxiliares, que se arma solo con
     * lo registrado. Al subirle una foto o pulsar "Crear ficha" se crea la ficha y se le
     * enlazan sus unidades (asegurarFicha).
     *
     * Si ya hay una ficha con ese MODELO + año + TIPO (unidades registradas después de
     * crearla, que el enganche no alcanzó) la tarjeta lo dice y el botón las enlaza a ella en
     * vez de crear otra: no se vuelven a duplicar fichas.
     */
    private function modelosSinFicha(string $tipoFiltro, string $modeloFiltro, string $anio)
    {
        $base = Equipo::query()
            ->leftJoin('tipo_equipos as t', 't.id', '=', 'equipos.id_tipo_equipo')
            ->where(fn ($q) => $q->whereNull('equipos.ID_ESPEC')
                ->orWhereNotIn('equipos.ID_ESPEC', CaracteristicaModelo::select('ID_ESPEC')))
            ->whereNotNull('equipos.MODELO')->where('equipos.MODELO', '!=', '');
        // Mismo alcance que los auxiliares: el usuario ve los modelos de sus frentes.
        if ($user = auth()->user()) {
            $user->aplicarScopeFrentesEquipos($base, 'equipos.ID_FRENTE_ACTUAL');
        }
        if (str_starts_with($tipoFiltro, 'tipo_eq:')) {
            $base->where('t.id', (int) substr($tipoFiltro, 8));
        }
        if (str_starts_with($modeloFiltro, 'modelo_eq:')) {
            $base->whereRaw('UPPER(TRIM(equipos.MODELO)) = ?', [mb_strtoupper(trim(substr($modeloFiltro, 10)))]);
        }
        if ($anio !== '' && $anio !== 'all') {
            $base->where('equipos.ANIO', $anio);
        }

        $clave = "UPPER(TRIM(COALESCE(t.nombre, ''))), UPPER(TRIM(COALESCE(equipos.MARCA, ''))), UPPER(TRIM(equipos.MODELO)), COALESCE(equipos.ANIO, 0)";
        $grupos = (clone $base)
            ->selectRaw("UPPER(TRIM(COALESCE(t.nombre, ''))) AS TIPO_KEY, UPPER(TRIM(COALESCE(equipos.MARCA, ''))) AS MARCA_KEY,"
                . " UPPER(TRIM(equipos.MODELO)) AS MODELO_KEY, COALESCE(equipos.ANIO, 0) AS ANIO_KEY,"
                . " COUNT(*) AS total, MAX(equipos.FOTO_EQUIPO) AS FOTO")
            ->groupByRaw($clave)
            // Filas simples (toBase), no modelos Equipo: son conteos. Como Equipo, $g->FOTO caía
            // en getFotoAttribute (PHP no distingue mayúsculas en los métodos) y la foto de la
            // unidad nunca salía; y armar un modelo por fila costaba más que la propia consulta.
            ->toBase()->get();
        if ($grupos->isEmpty()) {
            return collect();
        }

        $colores = (clone $base)->whereNotNull('equipos.COLOR')->where('equipos.COLOR', '!=', '')
            ->selectRaw("UPPER(TRIM(COALESCE(t.nombre, ''))) AS TIPO_KEY, UPPER(TRIM(COALESCE(equipos.MARCA, ''))) AS MARCA_KEY,"
                . " UPPER(TRIM(equipos.MODELO)) AS MODELO_KEY, COALESCE(equipos.ANIO, 0) AS ANIO_KEY, equipos.COLOR AS COLOR, COUNT(*) AS n")
            ->groupByRaw($clave . ', equipos.COLOR')
            ->toBase()->get()
            ->groupBy(fn ($r) => "{$r->TIPO_KEY}|{$r->MARCA_KEY}|{$r->MODELO_KEY}|{$r->ANIO_KEY}");

        // Fichas que ya existen para esos modelos + año (una consulta), con la clave de
        // claveModelo como fichasDelModelo: "ZZ 1037" encuentra la ficha "ZZ-1037".
        $caps = self::capacidadesPorGrupo($base,
            "CONCAT(UPPER(TRIM(COALESCE(t.nombre, ''))), '|', UPPER(TRIM(COALESCE(equipos.MARCA, ''))), '|', UPPER(TRIM(equipos.MODELO)), '|', COALESCE(equipos.ANIO, 0))",
            'equipos.CAPACIDAD');

        // Y de esas, la de SU TIPO con la misma regla de todo el catálogo (deSuTipo): la ficha
        // de soldadura no es la de la cuadrillera.
        $fichas = CaracteristicaModelo::whereIn('ANIO_ESPEC', $grupos->pluck('ANIO_KEY')->unique())
            ->orderBy('ID_ESPEC')->get(['ID_ESPEC', 'MODELO', 'ANIO_ESPEC', 'TIPO'])
            ->groupBy(fn ($f) => self::claveModelo($f->MODELO) . '|' . (int) $f->ANIO_ESPEC);

        return $grupos->map(function ($g) use ($colores, $fichas, $caps) {
            $anio = (int) $g->ANIO_KEY ?: null;
            return [
                'clase'          => 'VEHICULO',
                'id'             => null,
                'sin_ficha'      => true,
                'ficha_existente'=> self::deSuTipo($fichas->get(self::claveModelo($g->MODELO_KEY) . '|' . (int) $g->ANIO_KEY, collect()), $g->TIPO_KEY)?->ID_ESPEC,
                'tipo'           => $g->TIPO_KEY !== '' ? $g->TIPO_KEY : null,
                'modelo'         => $g->MODELO_KEY,
                'marca'          => $g->MARCA_KEY !== '' ? $g->MARCA_KEY : null,
                'anio'           => $anio,
                'foto_url'       => CaracteristicaModelo::miniatura($g->FOTO),
                'placeholder'    => 'precision_manufacturing',
                'total'          => (int) $g->total,
                'capacidades'    => $caps["{$g->TIPO_KEY}|{$g->MARCA_KEY}|{$g->MODELO_KEY}|{$g->ANIO_KEY}"] ?? [],
                'colores'        => $this->coloresDeTarjeta(
                    $colores->get("{$g->TIPO_KEY}|{$g->MARCA_KEY}|{$g->MODELO_KEY}|{$g->ANIO_KEY}", collect()), collect()),
                'specs'          => array_filter([
                    'Marca'     => $g->MARCA_KEY !== '' ? $g->MARCA_KEY : null,
                    'Capacidad' => self::textoCapacidades($caps["{$g->TIPO_KEY}|{$g->MARCA_KEY}|{$g->MODELO_KEY}|{$g->ANIO_KEY}"] ?? []),
                ]),
                // Con las fichas, por modelo: una tarjeta sin ficha se lee junto a las demás.
                'sort'           => '0_' . $g->MODELO_KEY,
            ];
        })->values();
    }

    /**
     * POST catalogo/asegurar-ficha — la ficha de un MODELO + año + TIPO: la que ya existe o
     * una nueva con solo tipo, modelo y año (lo técnico se completa después con "Editar"). En
     * los dos casos se le enlazan sus unidades sueltas de ese tipo. Lo usa el catálogo al
     * subir una foto o pulsar "Crear ficha" en una tarjeta de un modelo que todavía no tenía
     * ficha, y el modal "Vincular a una ficha".
     */
    public function asegurarFicha(Request $request)
    {
        $data = $request->validate([
            'modelo' => 'required|string|max:50',
            'anio'   => 'required|integer|min:1900|max:2100',
            'tipo'   => 'nullable|string|max:35',
        ]);
        $modelo = mb_strtoupper(trim($data['modelo']));
        $anio   = (int) $data['anio'];

        // La de su tipo, si ya existe. La de otro tipo no sirve: antes, sin la de su tipo, se
        // usaba la primera del modelo y la cuadrillera quedaba con la ficha de soldadura.
        $catalogo = $this->fichaDeSuTipo($modelo, $anio, $data['tipo'] ?? '');
        $creada   = false;
        if (!$catalogo) {
            $catalogo = CaracteristicaModelo::create([
                'MODELO'     => $modelo,
                'ANIO_ESPEC' => $anio,
                'TIPO'       => !empty($data['tipo']) ? mb_strtoupper(trim($data['tipo'])) : null,
            ]);
            $creada = true;
            \App\Models\CatalogoAuditLog::registrar($catalogo->ID_ESPEC, 'create', $modelo, $anio, ['MODELO' => $modelo, 'ANIO_ESPEC' => $anio]);
        }
        $enlazados = $this->autoLinkEquiposToCatalogo($catalogo, $modelo, $anio, $creada ? 'create' : 'update');

        return response()->json([
            'success'   => true,
            'id'        => $catalogo->ID_ESPEC,
            'creada'    => $creada,
            'enlazados' => $enlazados,
            'tarjeta'   => $request->boolean('tarjeta') ? $this->tarjetaDeFicha($catalogo->ID_ESPEC) : null,
            'message' => $creada ? "Ficha de {$modelo} {$anio} creada."
                : ($enlazados ? count($enlazados) . " unidad(es) enlazadas a la ficha de {$modelo} {$anio}."
                    : "La ficha de {$modelo} {$anio} ya existe; no quedaban unidades sueltas por enlazar."),
        ]);
    }

    /**
     * Mapa TIPO => etiqueta de auxiliares para el catálogo, EN MAYÚSCULAS y solo con los
     * tipos que EXISTEN de verdad — mismo criterio que $tiposVehiculo, que también se acota
     * a los tipos presentes en el catálogo (y con el mismo scope de frentes que la lista, así
     * el filtro no ofrece opciones que a ese usuario le darían cero resultados).
     *
     * Antes se partía del mapa fijo EquipoAuxiliar::tiposLabel() y se le añadían los tipos
     * sueltos, lo que dejaba dos defectos en el filtro "Tipo":
     *   · Opciones muertas: 'OTRO' no lo usa ningún auxiliar.
     *   · Los auxiliares se veían en minúscula ("Planta Eléctrica") junto a los vehículos,
     *     que van en mayúscula porque TipoEquipo.nombre se guarda así.
     * El mapa fijo se sigue usando como fuente de la etiqueta bonita (CONTAINER → CONTENEDOR);
     * para los tipos que no están en él, el propio TIPO sin guiones bajos.
     */
    private function tiposAuxLabels(): array
    {
        $fijos = EquipoAuxiliar::tiposLabel();

        $q = EquipoAuxiliar::query();
        if ($user = auth()->user()) {
            $user->aplicarScopeFrentesEquipos($q, 'ID_FRENTE_ACTUAL');
        }
        $presentes = $q->whereNotNull('TIPO')->where('TIPO', '!=', '')
            ->distinct()->orderBy('TIPO')->pluck('TIPO');

        $tipos = [];
        foreach ($presentes as $t) {
            $tipos[$t] = mb_strtoupper($fijos[$t] ?? str_replace('_', ' ', $t));
        }
        return $tipos;
    }

    public function create()
    {
        $catalogo = new CaracteristicaModelo(); // Empty object for create mode
        $modelosList = $this->modelosDeEquipos();

        // NOTA: La lista de años ($aniosList) ya no se carga aquí.
        // Se cargará dinámicamente vía AJAX según el modelo seleccionado para mayor velocidad y precisión.
        $aniosList = [];

        // Tipos de equipo para el autocompletado del campo TIPO del catálogo.
        $tipos = \App\Models\TipoEquipo::orderBy('nombre')->pluck('nombre');

        return view('admin.catalogo.create', compact('catalogo', 'modelosList', 'aniosList', 'tipos'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate(
            $this->validationRules(),
            $this->validationMessages(),
            $this->validationAttributes()
        );
        if ($r = $this->rechazarFichaRepetida($request, $validated)) {
            return $r;
        }

        try {
            $catalogo = null;

            // La foto NO se sube desde este formulario (se gestiona con click en la tarjeta →
            // uploadFoto). Aquí solo se crean los datos del modelo.
            DB::transaction(function () use (&$validated, &$catalogo) {
                $this->applyUppercaseFields($validated);
                $catalogo = CaracteristicaModelo::create($validated);
            });

            // AUTO-LINK INTELIGENTE: vincular equipos sin catálogo, huérfanos, o con catálogo viejo sin foto
            if ($catalogo) {
                $this->autoLinkEquiposToCatalogo($catalogo, $validated['MODELO'], $validated['ANIO_ESPEC'], 'create');

                // Auditoria: registro de creacion (snapshot de campos relevantes)
                \App\Models\CatalogoAuditLog::registrar(
                    $catalogo->ID_ESPEC,
                    'create',
                    $catalogo->MODELO,
                    $catalogo->ANIO_ESPEC !== null ? (int) $catalogo->ANIO_ESPEC : null,
                    $validated
                );
            }

            if ($request->wantsJson()) {
                // El JS usa sessionStorage + navigateTo SPA para mostrar el toast
                // en la pagina destino sin parpadeo. Ver public/js/maquinaria/catalogo_create.js
                // y el hook global en resources/views/layouts/estructura_base.blade.php.
                return response()->json([
                    'success'  => true,
                    'message'  => 'Modelo registrado correctamente en el catálogo.',
                    'redirect' => route('catalogo.index'),
                ], 200);
            }

            return redirect()->route('catalogo.index')->with('success', 'Modelo registrado correctamente.');
        } catch (\Exception $e) {
            Log::error('Error registrando modelo en catálogo: ' . $e->getMessage());
            $msg = 'Error al registrar el modelo: ' . MensajeError::texto($e, MensajeError::REINTENTAR);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $msg
                ], 500);
            }

            return back()->withInput()->with('error', $msg);
        }
    }

    /**
     * Modelos registrados en equipos para el autocompletado de MODELO (crear y editar).
     * Caché de 10 min: es una lista pesada y solo sugiere (el campo es de escritura libre).
     */
    private function modelosDeEquipos()
    {
        return \Illuminate\Support\Facades\Cache::remember('equipos_modelos_list', 600, fn () => Equipo::select('MODELO')
            ->distinct()
            ->whereNotNull('MODELO')
            ->where('MODELO', '!=', '')
            ->orderBy('MODELO')
            ->pluck('MODELO'));
    }

    public function edit($id)
    {
        $catalogo = CaracteristicaModelo::findOrFail($id);

        // Listas para los autocompletados del formulario (TIPO/MODELO/AÑO).
        $tipos = \App\Models\TipoEquipo::orderBy('nombre')->pluck('nombre');
        $modelosList = $this->modelosDeEquipos();   // antes Cache::get: sin caché salía vacía
        $aniosList = [];

        return view('admin.catalogo.edit', compact('catalogo', 'tipos', 'modelosList', 'aniosList'));
    }

    public function update(Request $request, $id)
    {
        $catalogo = CaracteristicaModelo::findOrFail($id);

        $validated = $request->validate(
            $this->validationRules(),
            $this->validationMessages(),
            $this->validationAttributes()
        );
        if ($r = $this->rechazarFichaRepetida($request, $validated, (int) $catalogo->ID_ESPEC)) {
            return $r;
        }

        try {
            $oldModelo = $catalogo->MODELO;
            $oldAnio = $catalogo->ANIO_ESPEC;
            // Snapshot original para diff de auditoria (solo campos auditables)
            $auditFields = ['MODELO','ANIO_ESPEC','TIPO','MOTOR',
                            'ACEITE_MOTOR','ACEITE_CAJA','LIGA_FRENO','REFRIGERANTE','TIPO_BATERIA'];
            $originalSnapshot = collect($auditFields)->mapWithKeys(fn($f) => [$f => $catalogo->{$f} ?? null])->toArray();

            // La foto NO se actualiza desde este formulario (se gestiona con click en la
            // tarjeta → uploadFoto). Aquí solo se actualizan los datos del modelo.
            DB::transaction(function () use (&$validated, $catalogo) {
                $this->applyUppercaseFields($validated);
                $catalogo->update($validated);
            });

            // AUTO-UNLINK: Si el modelo o el año cambió, desvincular los equipos que ya no coinciden
            // para evitar que un equipo se quede con la foto/especificaciones de un modelo diferente.
            // Cambiar el TIPO no desengancha a nadie a propósito: suele ser corregir cómo está
            // escrito ("CUADRILLERA" → "CAMION CUADRILLERA") y soltar a sus unidades les quitaría
            // la foto; los vínculos hechos a mano se respetan. Lo suelto sí sigue la regla nueva
            // (autoLink solo engancha las de su tipo).
            // Comparado como en todo el catálogo (claveModelo, año como número). Antes era
            // literal y el año del formulario (texto) nunca era === al de la BD (número): se
            // "cambiaba" en CADA edición y soltaba los equipos enlazados a mano con otro
            // nombre de modelo (TH904 → ficha 904-H) aunque solo se tocara un aceite.
            $modeloChanged = self::claveModelo($oldModelo) !== self::claveModelo($validated['MODELO']);
            $anioChanged   = (int) $oldAnio !== (int) $validated['ANIO_ESPEC'];

            if ($modeloChanged || $anioChanged) {
                // Solo los que eran de ese modelo + año (los que puso el enganche); los
                // enlazados a mano con otro modelo se quedan: fue una decisión de alguien.
                $equiposToUnlink = \App\Models\Equipo::where('ID_ESPEC', $catalogo->ID_ESPEC)->get()
                    ->filter(fn ($eq) => self::claveModelo($eq->MODELO) === self::claveModelo($oldModelo)
                        && (int) $eq->ANIO === (int) $oldAnio);

                foreach ($equiposToUnlink as $eq) {
                    $eq->ID_ESPEC = null;
                    $eq->save(); // Dispara Observer (Auditoría + Caché)
                }
            }

            // AUTO-LINK INTELIGENTE: Evaluar siempre (por si se subió una foto nueva o cambió modelo/año)
            $this->autoLinkEquiposToCatalogo($catalogo, $validated['MODELO'], $validated['ANIO_ESPEC'], 'update');

            // Auditoria: diff de campos editados (solo los que realmente cambiaron)
            $diff = [];
            foreach ($auditFields as $f) {
                $before = $originalSnapshot[$f] ?? null;
                $after  = $validated[$f] ?? null;
                if ((string)$before !== (string)$after) {
                    $diff[$f] = ['antes' => $before, 'despues' => $after];
                }
            }
            if (!empty($diff)) {
                \App\Models\CatalogoAuditLog::registrar(
                    $catalogo->ID_ESPEC,
                    'edit',
                    $catalogo->MODELO,
                    $catalogo->ANIO_ESPEC !== null ? (int) $catalogo->ANIO_ESPEC : null,
                    $diff
                );
            }

            if ($request->wantsJson()) {
                // El toast sale en destino via sessionStorage (ver catalogo_create.js).
                return response()->json(['message' => 'Modelo actualizado exitosamente', 'redirect' => route('catalogo.index')]);
            }

            return redirect()->route('catalogo.index')->with('success', 'Modelo actualizado exitosamente');
        } catch (\Exception $e) {
            Log::error('Error actualizando modelo en catálogo: ' . $e->getMessage());
            $msg = 'Error al actualizar el modelo: ' . MensajeError::texto($e, MensajeError::REINTENTAR);

            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 500);
            }

            return back()->withInput()->with('error', $msg);
        }
    }

    /**
     * Una ficha por MODELO + año. Otra igual solo servía para tener otra foto (así nacieron
     * las 5 copias de la pick-up SINOTRUK); ahora la foto de cada color va dentro de la ficha
     * (catalogo_colores), y una copia volvería a dejar las unidades sin saber cuál es la suya
     * (el enganche automático se bloquea con dos fichas). Devuelve la respuesta de rechazo o
     * null si se puede guardar.
     */
    private function rechazarFichaRepetida(Request $request, array $validated, ?int $exceptoId = null)
    {
        // Misma ficha = mismo modelo (con la clave de fichasDelModelo), año y TIPO. Un
        // modelo+año puede ser dos vehículos (el chasis HFC3252KR1K3 2017 es VOLTEO y VOLTEO
        // HIDROJET): esos sí llevan fichas aparte.
        $tipo   = self::tipoNormal($validated['TIPO'] ?? '');
        $existe = $this->fichasDelModelo($validated['MODELO'], $validated['ANIO_ESPEC'])
            ->contains(fn ($f) => (int) $f->ID_ESPEC !== (int) $exceptoId && self::tipoNormal($f->TIPO) === $tipo);
        if (!$existe) {
            return null;
        }

        $msg = 'Ya existe la ficha de ese modelo, año y tipo. Para otro color no hace falta otra ficha: '
             . 'su foto se agrega en la tarjeta del catálogo, eligiendo el color.';
        return $request->wantsJson()
            ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['MODELO' => [$msg]]], 422)
            : back()->withInput()->withErrors(['MODELO' => $msg]);
    }

    /**
     * Punto ÚNICO de la lógica de foto del catálogo: sube el WebP a Drive, apunta la foto
     * del modelo —o la del $color, si se indica— a la nueva (CaracteristicaModelo::
     * guardarFoto) y SOLO entonces borra la anterior de Drive + caché (best-effort).
     * Devuelve la ruta nueva, o null si Drive falla, para que el caller aborte en vez de
     * dejar el catálogo apuntando a una foto que no existe.
     * Debe llamarse DENTRO de la transacción que persiste el catálogo.
     * Lo llama uploadFoto(); store()/update() no tocan la foto (ver sus comentarios).
     *
     * @return array{nueva:string, anterior:?string}|null
     */
    private function reemplazarFotoCatalogo(CaracteristicaModelo $catalogo, $webpFile, ?string $color = null): ?array
    {
        $driveService = GoogleDriveService::getInstance();
        $folderId = config('filesystems.disks.google.catalog_folder');
        $filename = 'catalog_' . (int)(microtime(true) * 1000) . '_' . $catalogo->ID_ESPEC . '.webp';

        $driveFile = $driveService->uploadFile($folderId, $webpFile, $filename, 'image/webp');
        if (!$driveFile || !isset($driveFile->id)) {
            return null;
        }

        // Apuntar a la foto nueva ANTES de borrar la vieja.
        $nueva    = '/storage/google/' . $driveFile->id;
        $anterior = $catalogo->guardarFoto($nueva, $color);

        // Borrar la anterior solo tras subir + persistir la nueva, y solo si ninguna otra foto
        // del catálogo la usa (la del modelo y la de un color pueden ser el mismo archivo).
        $idAnterior = CaracteristicaModelo::idDrive($anterior);
        if ($idAnterior && $idAnterior !== $driveFile->id && !\App\Support\EnlacesDocumentos::esFotoEnUso($idAnterior)) {
            try {
                $driveService->enviarAPapelera($idAnterior);
                \App\Services\GoogleDriveService::olvidarCopiaLocal($idAnterior);
            } catch (\Exception $e) {
                Log::warning('No se pudo borrar la foto anterior de Drive: ' . $idAnterior . ' - ' . $e->getMessage());
            }
        }

        return ['nueva' => $nueva, 'anterior' => $anterior];
    }

    /**
     * Subida de foto SOLO (sin abrir el formulario de edición). Se dispara al hacer
     * click en la foto de cada tarjeta en /admin/catalogo — misma UX que el catálogo
     * de auxiliares. Con `color` la foto es la de ESE color del modelo (catalogo_colores);
     * sin él, la del modelo. Reusa reemplazarFotoCatalogo() y re-evalúa el auto-link para
     * que los equipos del modelo hereden la nueva imagen.
     */
    public function uploadFoto(Request $request, $id)
    {
        @set_time_limit(120);

        $request->validate(
            [
                'foto'  => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
                'color' => 'nullable|string|max:50',
            ],
            [
                'foto.required' => 'Selecciona una imagen.',
                'foto.image'    => 'El archivo debe ser una imagen.',
                'foto.mimes'    => 'Formatos permitidos: JPG, PNG o WEBP.',
                'foto.max'      => 'La imagen no debe superar los 5 MB.',
            ]
        );

        $catalogo = CaracteristicaModelo::findOrFail($id);
        $color    = \App\Models\CatalogoColor::normalizar($request->input('color'));
        $tempWebpPath = null;

        try {
            // Convertir a WebP ANTES de la transacción (evita problemas de $this en closures).
            $webpResult   = $this->convertToWebp($request->file('foto'));
            $webpFile     = $webpResult['file'];
            $tempWebpPath = $webpResult['tempPath'];

            $fotos = DB::transaction(function () use ($catalogo, $webpFile, $color) {
                $fotos = $this->reemplazarFotoCatalogo($catalogo, $webpFile, $color);
                if (!$fotos) {
                    throw new \RuntimeException('La subida a Google Drive falló.');
                }
                return $fotos;
            });
            $nuevaUrl = $fotos['nueva'];

            // Re-evaluar auto-link: equipos del modelo sin foto heredan la nueva imagen.
            $this->autoLinkEquiposToCatalogo($catalogo, $catalogo->MODELO, $catalogo->ANIO_ESPEC, 'update');

            \App\Models\CatalogoAuditLog::registrar(
                $catalogo->ID_ESPEC,
                'upload_foto',
                $catalogo->MODELO,
                $catalogo->ANIO_ESPEC !== null ? (int) $catalogo->ANIO_ESPEC : null,
                [($color ? 'foto ' . $color : 'foto') => ['antes' => $fotos['anterior'], 'despues' => $nuevaUrl]]
            );

            return response()->json([
                'success' => true,
                'message' => $color ? "Foto del color {$color} actualizada." : 'Foto del modelo actualizada correctamente.',
                'foto'    => $nuevaUrl,
                'color'   => $color,
                'tarjeta' => $request->boolean('tarjeta') ? $this->tarjetaDeFicha($catalogo->ID_ESPEC) : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error subiendo foto de catálogo ID ' . $id . ': ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'No se pudo actualizar la foto: ' . MensajeError::texto($e, MensajeError::REINTENTAR),
            ], 500);
        } finally {
            // El WebP temporal se borra siempre, también si Drive falló (antes se acumulaba).
            if ($tempWebpPath && file_exists($tempWebpPath)) {
                @unlink($tempWebpPath);
            }
        }
    }

    /**
     * Borra la foto del modelo o, con ?color=X, la de ese color (la fila del color se va:
     * sin foto no aporta nada). El archivo de Drive solo se borra si ninguna otra foto
     * del catálogo lo sigue usando.
     */
    public function deleteFoto(Request $request, $id)
    {
        $catalogo = CaracteristicaModelo::findOrFail($id);
        $color    = \App\Models\CatalogoColor::normalizar($request->input('color'));
        $filaColor = $color ? $catalogo->colores()->where('COLOR', $color)->first() : null;
        $ruta     = $color ? $filaColor?->FOTO : $catalogo->FOTO_REFERENCIAL;

        if (!$ruta) {
            return response()->json(['success' => false, 'message' => $color ? "El color {$color} no tiene foto." : 'Este modelo no tiene foto.'], 422);
        }

        $fileId = CaracteristicaModelo::idDrive($ruta);

        try {
            DB::transaction(function () use ($catalogo, $filaColor) {
                if ($filaColor) {
                    $filaColor->delete();
                } else {
                    $catalogo->update(['FOTO_REFERENCIAL' => null]);
                }
            });

            \App\Models\CatalogoAuditLog::registrar(
                $catalogo->ID_ESPEC,
                'delete_foto',
                $catalogo->MODELO,
                $catalogo->ANIO_ESPEC !== null ? (int) $catalogo->ANIO_ESPEC : null,
                [($color ? 'foto ' . $color : 'foto') => ['antes' => $ruta, 'despues' => null]]
            );

            // Drive + caché: diferido para que la respuesta sea inmediata. No si otra foto
            // del catálogo, una unidad o un auxiliar muestra el mismo archivo.
            if ($fileId && !\App\Support\EnlacesDocumentos::esFotoEnUso($fileId)) {
                defer(function () use ($fileId) {
                    try {
                        GoogleDriveService::getInstance()->enviarAPapelera($fileId);
                        \App\Services\GoogleDriveService::olvidarCopiaLocal($fileId);
                    } catch (\Exception $e) {
                        Log::warning("Drive delete failed for catalog photo: {$fileId} - " . $e->getMessage());
                    }
                });
            }

            return response()->json(['success' => true, 'message' => 'Foto eliminada correctamente.']);
        } catch (\Throwable $e) {
            Log::error('Error eliminando foto de catálogo ID ' . $id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'No se pudo eliminar la foto.'], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        $catalogo = CaracteristicaModelo::findOrFail($id);

        // Snapshot antes de tocar BD (auditoría + Drive)
        $snapshotModelo = $catalogo->MODELO;
        $snapshotAnio   = (int) $catalogo->ANIO_ESPEC;
        $snapshotId     = $catalogo->ID_ESPEC;
        // La foto del modelo y las de sus colores (las filas de color se van en cascada con
        // la ficha; sus archivos de Drive hay que borrarlos aparte).
        $fileIds = collect([$catalogo->FOTO_REFERENCIAL])
            ->merge($catalogo->colores()->pluck('FOTO'))
            ->map(fn ($ruta) => CaracteristicaModelo::idDrive($ruta))
            ->filter()->unique()->values();

        try {
            // 1) Transacción atómica en BD: desvincular equipos + borrar catálogo
            DB::transaction(function () use ($snapshotId, $catalogo) {
                $equiposAsociados = \App\Models\Equipo::where('ID_ESPEC', $snapshotId)->get();
                foreach ($equiposAsociados as $eq) {
                    $eq->ID_ESPEC = null;
                    $eq->save(); // dispara EquipoObserver (auditoría + caché)
                }
                // Su compatibilidad con productos se borra A MANO: el borrado en cascada de la
                // llave foránea no dispara el trigger de `modelo_filtro`, y la copia local de
                // Almacén seguía mostrando este modelo como compatible (RegistroCambios).
                DB::table('modelo_filtro')->where('ID_ESPEC', $snapshotId)->delete();
                $catalogo->delete();
            });

            // 2) Solo si la transacción BD fue exitosa: borrar Drive (operación irreversible),
            //    y solo los archivos que ninguna otra ficha use.
            foreach ($fileIds as $fileId) {
                if (\App\Support\EnlacesDocumentos::esFotoEnUso($fileId)) {
                    continue;
                }
                try {
                    GoogleDriveService::getInstance()->enviarAPapelera($fileId);
                    \App\Services\GoogleDriveService::olvidarCopiaLocal($fileId);
                } catch (\Exception $e) {
                    Log::warning("Drive delete failed after DB commit (file orphaned in Drive): {$fileId} - " . $e->getMessage());
                }
            }

            // 3) Auditoría tras commit
            \App\Models\CatalogoAuditLog::registrar(
                $snapshotId,
                'delete',
                $snapshotModelo,
                $snapshotAnio,
                []
            );

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Modelo eliminado del catálogo', 'redirect' => route('catalogo.index')]);
            }
            return redirect()->route('catalogo.index')->with('success', 'Modelo eliminado del catálogo');
        } catch (\Exception $e) {
            Log::error('Error eliminando modelo del catálogo: ' . $e->getMessage());
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Error al eliminar el modelo. Intente nuevamente.'], 500);
            }
            return back()->with('error', 'Error al eliminar el modelo. Intente nuevamente.');
        }
    }

    /**
     * Vincula automáticamente equipos al catálogo dado, en 2 casos:
     *  - Equipos sin catálogo (ID_ESPEC = NULL).
     *  - Equipos HUÉRFANOS (ID_ESPEC apunta a un catálogo que ya no existe).
     * Un equipo enlazado a OTRA ficha no se toca: puede ser el vínculo elegido a mano en
     * "Vincular a una ficha" (EquipoController::vincularFicha). Antes también se llevaba los
     * de una ficha "sin foto" mirando solo FOTO_REFERENCIAL, que ignora las fotos por color.
     *
     * Cada save() dispara EquipoObserver (auditoría + caché).
     * @param  CaracteristicaModelo $catalogo
     * @param  string  $modelo
     * @param  int     $anio
     * @param  string  $context  'create' | 'update' (solo para el log)
     * @return int[]   ID_EQUIPO de los que quedaron enlazados ahora
     */
    private function autoLinkEquiposToCatalogo(CaracteristicaModelo $catalogo, string $modelo, $anio, string $context = 'create'): array
    {
        // Solo las unidades a las que les TOCA esta ficha (deSuTipo, la regla de todo el
        // catálogo): un mismo modelo y año puede ser varios vehículos (F-350 2011 de
        // soldadura, cuadrillera, plataforma; el chasis HFC3252KR1K3 2017 es VOLTEO y VOLTEO
        // HIDROJET) y cada uno lleva su ficha y su foto. Antes enganchaba todo el modelo+año
        // y la cuadrillera salía con la foto del camión de soldadura.
        //
        // CANDADO: si hay MÁS DE UNA ficha de ese modelo+año+tipo (copias viejas), no se
        // engancha nada: cuál le toca a cada unidad no se puede adivinar, y es preferible
        // que una unidad se quede sin ficha (y muestre su propia foto) a que salga con la
        // foto de otra. store()/update() ya no dejan crear copias (rechazarFichaRepetida).
        $fichas  = $this->fichasDelModelo($modelo, $anio);
        $tipo    = self::tipoNormal($catalogo->TIPO);
        $cuantas = $fichas->filter(fn ($f) => self::tipoNormal($f->TIPO) === $tipo)->count();

        if ($cuantas > 1) {
            Log::info("Auto-link OMITIDO para {$modelo} {$anio} {$tipo}: hay {$cuantas} fichas "
                . 'y no se puede saber cuál corresponde a cada unidad. Se asignan a mano.');
            return [];
        }

        // Un equipo ya enlazado (a esta u otra ficha) no se toca: solo los sueltos o huérfanos.
        // Con la misma clave de modelo que "ya existe la ficha" (claveModelo): la ficha
        // "ZZ-1037" engancha a las unidades escritas "ZZ 1037". Antes era literal y esas
        // seguían saliendo como SIN FICHA.
        $clave   = self::claveModelo($modelo);
        $sueltos = Equipo::with('tipo:id,nombre')->where('ANIO', $anio)
            ->where(fn ($q) => $q->whereNull('ID_ESPEC')->orWhereDoesntHave('especificaciones'))
            ->get()->filter(fn ($eq) => self::claveModelo($eq->MODELO) === $clave);

        $enlazados = [];
        foreach ($sueltos as $eq) {
            if (self::deSuTipo($fichas, $eq->tipo?->nombre)?->ID_ESPEC !== $catalogo->ID_ESPEC) {
                continue;   // le toca otra ficha (la de su tipo) o ninguna
            }
            if ($eq->ID_ESPEC !== $catalogo->ID_ESPEC) {
                $eq->ID_ESPEC = $catalogo->ID_ESPEC;
                $eq->save();
                $enlazados[] = $eq->ID_EQUIPO;
            }
        }

        if ($enlazados) {
            $linkedCount = count($enlazados);
            $contextLabel = $context === 'update' ? 'after catalog update' : '';
            Log::info(trim("Auto-linked {$linkedCount} equipos {$contextLabel} to catalog ID {$catalogo->ID_ESPEC} ({$modelo} {$anio})"));
        }
        return $enlazados;
    }

    private function validationMessages()
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'max' => 'El campo :attribute no debe exceder los :max caracteres o kilobytes.',
            'image' => 'El campo :attribute debe ser una imagen.',
            'mimes' => 'El campo :attribute debe ser de tipo: :values.',
        ];
    }

    private function validationAttributes()
    {
        return [
            'MODELO' => 'Modelo',
            'TIPO' => 'Tipo de Equipo',
            'ANIO_ESPEC' => 'Año de Ficha',
            'MOTOR' => 'Motor',
            'ACEITE_MOTOR' => 'Aceite de Motor',
            'ACEITE_CAJA' => 'Aceite de Caja',
            'LIGA_FRENO' => 'Liga de Freno',
            'REFRIGERANTE' => 'Refrigerante',
            'TIPO_BATERIA' => 'Tipo de Batería',
        ];
    }

    /**
     * Get distinct brands from equipos table for catalog autocomplete
     */
    public function getBrandsFromEquipos(Request $request)
    {
        $query = $request->input('query', '');
        $tipo  = trim($request->input('tipo', ''));

        $brands = \App\Models\Equipo::select('MARCA')
            ->distinct()
            ->whereNotNull('MARCA')
            ->where('MARCA', 'LIKE', "%{$query}%")
            // Si se indica TIPO, recomendar solo marcas de equipos de ese tipo.
            ->when($tipo !== '', function ($q) use ($tipo) {
                $q->whereHas('tipo', fn ($t) => $t->whereRaw('UPPER(nombre) = ?', [strtoupper($tipo)]));
            })
            ->orderBy('MARCA', 'asc')
            ->limit(20)
            ->pluck('MARCA');

        return response()->json($brands);
    }

    /**
     * Get distinct models from equipos table for catalog autocomplete
     */
    public function getModelsFromEquipos(Request $request)
    {
        $query = $request->input('query', '');
        $tipo  = trim($request->input('tipo', ''));

        $models = \App\Models\Equipo::select('MODELO')
            ->distinct()
            ->whereNotNull('MODELO')
            ->where('MODELO', 'LIKE', "%{$query}%")
            // Si se indica TIPO, recomendar solo modelos de equipos de ese tipo.
            ->when($tipo !== '', function ($q) use ($tipo) {
                $q->whereHas('tipo', fn ($t) => $t->whereRaw('UPPER(nombre) = ?', [strtoupper($tipo)]));
            })
            ->orderBy('MODELO', 'asc')
            ->limit(20)
            ->pluck('MODELO');

        return response()->json($models);
    }

    /**
     * Get distinct years from equipos for a specific model
     */
    public function getYearsFromEquipos(Request $request)
    {
        $model = $request->input('model');
        
        if (!$model) {
            return response()->json([]);
        }

        $years = \App\Models\Equipo::select('ANIO')
            ->distinct()
            ->whereNotNull('ANIO')
            ->where('MODELO', $model)
            ->orderBy('ANIO', 'desc')
            ->pluck('ANIO');

        return response()->json($years);
    }
}
