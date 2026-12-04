<?php

namespace App\Http\Controllers;

use App\Models\FrenteTrabajo;
use Illuminate\Http\Request;

class FrenteTrabajoController extends Controller
{
    /** Lista de frentes: no hay pantalla propia, el módulo es el formulario (ver abajo). */
    public function index(Request $request)
    {
        // El usuario prefiere trabajar exclusivamente desde el formulario de creación/edición
        // con el buscador integrado. Redirigimos siempre a CREATE.
        return redirect()->route('frentes.create');
    }

    /** Formulario de registro (con el buscador para editar uno existente). */
    public function create()
    {
        return $this->vistaFormulario(new FrenteTrabajo());
    }

    /**
     * La pantalla del módulo (registro y edición son la misma vista). Lista del buscador
     * integrado: el formulario ES el módulo y el frente se elige aquí mismo; solo id y
     * nombre, el resto se pide al seleccionarlo. Categorías: el "Filtro Firma" de cada responsable.
     */
    private function vistaFormulario(FrenteTrabajo $frente)
    {
        $allFrentes = FrenteTrabajo::select('ID_FRENTE', 'NOMBRE_FRENTE')
            ->orderBy('NOMBRE_FRENTE')
            ->get();
        $categorias = ['FLOTA LIVIANA', 'FLOTA PESADA'];

        return view('admin.frentes.formulario', compact('frente', 'allFrentes', 'categorias'));
    }

    /**
     * Autocomplete de frentes para los formularios de OTROS módulos
     * (equipos/usuarios/almacén). Lo consume uicomponents.js → performFrentesFetch
     * vía GET /admin/frentes/buscar?query=. Devuelve un array
     * [{ID_FRENTE, NOMBRE_FRENTE, UBICACION}] (mismo set que el dropdown
     * precargado de create(), pero filtrado por nombre).
     *
     * ?activos=1 — variante para REFRESCAR los modales de movilización al abrirse
     * (equipos_index.js::refrescarFrentesMovilizacion): mismo universo que la
     * lista server-render de esos modales (solo ACTIVO + scope de frentes del
     * usuario) y sin recorte por query. Sin este refresh, un frente creado
     * después de cargar la página no aparecía en el modal hasta recargar.
     */
    public function search(Request $request)
    {
        $query   = trim((string) $request->input('query', ''));
        $activos = $request->boolean('activos');

        $q = FrenteTrabajo::select('ID_FRENTE', 'NOMBRE_FRENTE', 'UBICACION')
            // % _ \ escapados: un «_» escrito no es «cualquier letra».
            ->when($query !== '', fn ($qq) => $qq->where('NOMBRE_FRENTE', 'like', '%' . addcslashes($query, '%_\\') . '%'))
            ->orderBy('NOMBRE_FRENTE');

        if ($activos) {
            $q->where('ESTATUS_FRENTE', 'ACTIVO');
            if ($user = auth()->user()) {
                $user->aplicarScopeFrentesEquipos($q, 'ID_FRENTE');
            }
            $q->limit(300); // lista completa para el modal (no es autocomplete)
        } else {
            $q->limit(50);
        }

        return response()->json($q->get());
    }

    /** Registra un frente nuevo. */
    public function store(\App\Http\Requests\FrenteRequest $request)
    {
        $validated = $request->validated();
        // Un frente eliminado con el mismo nombre se revive con estos datos (y su historial).
        // Dos «Registrar» del mismo nombre a la vez (doble clic, dos personas) pasan los dos la
        // validación y el segundo choca con el índice UNIQUE: se contesta el aviso, no un 500.
        try {
            $frente = \Illuminate\Support\Facades\DB::transaction(function () use ($validated) {
                $frente = FrenteTrabajo::revivirPorNombre($validated['NOMBRE_FRENTE']);
                $frente ? $frente->update($validated) : $frente = FrenteTrabajo::create($validated);
                return $frente;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return $this->nombreOcupado($request);
        }

        if ($request->wantsJson() || $request->has('json')) {
            return response()->json([
                'success' => true,
                'message' => 'Frente de trabajo creado correctamente.',
                'frente' => $frente,
                'redirect' => route('frentes.create')
            ]);
        }

        return redirect()->route('frentes.create')->with('success', 'Frente de trabajo creado correctamente.');
    }

    /** Formulario de edición del frente (o sus datos en JSON, para el buscador). */
    public function edit(Request $request, string $id)
    {
        $frente = $this->buscar($request, $id);

        if ($request->wantsJson() || $request->has('json')) {
            return response()->json($frente);
        }

        return $this->vistaFormulario($frente);
    }

    /** Guarda los cambios del frente. */
    public function update(\App\Http\Requests\FrenteRequest $request, string $id)
    {
        $frente = $this->buscar($request, $id);
        $validated = $request->validated();

        // Guard: bloquea pasar a FINALIZADO si el frente tiene equipos o
        // auxiliares asignados. La transicion solo se permite cuando el
        // frente esta vacio (preserva integridad referencial sin FK fisicas).
        $vaAFinalizar = ($validated['ESTATUS_FRENTE'] ?? null) === 'FINALIZADO'
                     && $frente->ESTATUS_FRENTE !== 'FINALIZADO';
        if ($vaAFinalizar) {
            // La misma cuenta que bloquea eliminarlo (bloqueosParaEliminar), solo equipos y auxiliares.
            $bloqueos = self::bloqueosParaEliminar([(int) $frente->ID_FRENTE])[(int) $frente->ID_FRENTE] ?? [];
            $equiposAsignados    = (int) ($bloqueos['equipos_asignados'] ?? 0);
            $auxiliaresAsignados = (int) ($bloqueos['auxiliares_asignados'] ?? 0);
            if ($equiposAsignados > 0 || $auxiliaresAsignados > 0) {
                $msg = 'No se puede marcar el frente como FINALIZADO: tiene ' . self::textoBloqueos([
                    'equipos_asignados' => $equiposAsignados, 'auxiliares_asignados' => $auxiliaresAsignados,
                ]) . '. Reasígnelos primero a otro frente.';

                if ($request->wantsJson() || $request->has('json')) {
                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                        'errors'  => ['ESTATUS_FRENTE' => [$msg]],
                        'equipos_asignados'    => $equiposAsignados,
                        'auxiliares_asignados' => $auxiliaresAsignados,
                    ], 422);
                }
                return redirect()->back()->with('error', $msg)->withInput();
            }
        }

        try {
            $frente->update($validated);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return $this->nombreOcupado($request);
        }

        if ($request->wantsJson() || $request->has('json')) {
            return response()->json([
                'success' => true,
                'message' => 'Frente de trabajo actualizado correctamente.',
                'frente' => $frente
            ]);
        }

        return redirect()->route('frentes.create')->with('success', 'Frente de trabajo actualizado correctamente.');
    }


    /**
     * Elimina un frente con borrado LÓGICO (deleted_at): desaparece de listas y
     * selectores, pero la fila se queda para que el historial (movilizaciones,
     * movimientos de inventario, consumibles, traspasos) conserve el frente y su
     * nombre. Antes se borraba la fila y el historial lo perdía. Bloquea si tiene
     * algo de BLOQUEOS: equipos, auxiliares, stock de almacén, envíos sin recibir o usuarios.
     *
     * Para "archivar" un frente sin borrarlo el usuario tiene el campo
     * "Estatus del Proyecto" en el formulario, que permite marcarlo como
     * FINALIZADO manualmente.
     */
    public function destroy(Request $request, string $id)
    {
        $frente = $this->buscar($request, $id);

        $bloqueos = self::bloqueosParaEliminar([(int) $frente->ID_FRENTE])[(int) $frente->ID_FRENTE] ?? [];
        if ($bloqueos) {
            $msg = 'No se puede eliminar el frente: tiene ' . self::textoBloqueos($bloqueos) .
                   '. Reasígnelos o resuélvalos primero.';

            if ($request->wantsJson() || $request->has('json')) {
                return response()->json(array_merge(
                    ['success' => false, 'message' => $msg],
                    array_fill_keys(array_keys(self::BLOQUEOS), 0),
                    $bloqueos
                ), 422);
            }
            return redirect()->route('frentes.create')->with('error', $msg);
        }

        $nombre = $frente->NOMBRE_FRENTE;
        // Lo que hacía el ON DELETE CASCADE de almacen_frentes con el borrado físico: el
        // frente deja de estar asociado a sus almacenes (es configuración, no historial). Un
        // almacén que así deja de separar por proyecto (le queda un frente) junta su saldo,
        // como al quitarle el frente en «Editar almacén» (InventarioService::juntarSaldosEnComun).
        \Illuminate\Support\Facades\DB::transaction(function () use ($frente) {
            $almacenes = \Illuminate\Support\Facades\DB::table('almacen_frentes')->where('ID_FRENTE', $frente->ID_FRENTE)->pluck('ID_ALMACEN');
            \Illuminate\Support\Facades\DB::table('almacen_frentes')->where('ID_FRENTE', $frente->ID_FRENTE)->delete();
            // Sin el frente cambia a qué Recepción entran sus usuarios (enlace del menú).
            \App\Support\RecepcionDelUsuario::cambiaronAlmacenes();
            $frente->delete();
            foreach (\App\Models\Almacen::with('frentes')->whereIn('ID_ALMACEN', $almacenes)->get() as $almacen) {
                app(\App\Services\InventarioService::class)->juntarSaldosEnComun($almacen);
            }
        });

        if ($request->wantsJson() || $request->has('json')) {
            return response()->json([
                'success'  => true,
                'message'  => "Frente \"{$nombre}\" eliminado correctamente.",
                'redirect' => route('frentes.create'),
            ]);
        }
        return redirect()->route('frentes.create')->with('success', "Frente \"{$nombre}\" eliminado correctamente.");
    }

    /**
     * Cuántos equipos y auxiliares del frente están confirmados en sitio (CONFIRMADO_EN_SITIO=1).
     * Lo pide el botón «Quitar confirmación» del formulario para decirlo en el aviso antes de quitarla.
     */
    public function confirmados(Request $request, string $id)
    {
        $frente = $this->buscar($request, $id);

        return response()->json(['success' => true] + self::contarConfirmados((int) $frente->ID_FRENTE));
    }

    /**
     * Quita la confirmación en sitio a TODOS los equipos y auxiliares del frente (los vuelve
     * «sin confirmar»), para volver a verificarlos uno por uno en /admin/equipos. También a los que
     * están en la papelera: si alguien los restaura no deben volver «confirmados» sin verificarlos.
     * save() uno por uno, como el check de Equipos (confirmarSitio): un UPDATE masivo no pasa por
     * los observers y el historial del equipo no anotaría quién se la quitó. Las otras PC se enteran
     * por los triggers del registro de cambios (RegistroCambios), que saltan en cada fila.
     */
    public function quitarConfirmacion(Request $request, string $id)
    {
        $frente = $this->buscar($request, $id);
        $idFrente = (int) $frente->ID_FRENTE;

        $quitar = function (string $modelo) use ($idFrente): int {
            $filas = $modelo::withTrashed()->where('ID_FRENTE_ACTUAL', $idFrente)->where('CONFIRMADO_EN_SITIO', 1)->lockForUpdate()->get();
            foreach ($filas as $fila) {
                $fila->CONFIRMADO_EN_SITIO = 0;
                $fila->save();
            }
            // Se cuentan los que se ven en Equipos (los de la papelera se quitan sin contarlos).
            return $filas->filter(fn ($f) => ! $f->trashed())->count();
        };
        [$equipos, $auxiliares] = \Illuminate\Support\Facades\DB::transaction(fn () => [
            $quitar(\App\Models\Equipo::class),
            $quitar(\App\Models\EquipoAuxiliar::class),
        ]);

        $partes = [];
        if ($equipos) {
            $partes[] = $equipos . ($equipos === 1 ? ' equipo' : ' equipos');
        }
        if ($auxiliares) {
            $partes[] = $auxiliares . ($auxiliares === 1 ? ' auxiliar' : ' auxiliares');
        }

        return response()->json([
            'success'    => true,
            'equipos'    => $equipos,
            'auxiliares' => $auxiliares,
            'message'    => $partes
                ? 'Se quitó la confirmación a ' . implode(' y ', $partes) . " de \"{$frente->NOMBRE_FRENTE}\"."
                : "\"{$frente->NOMBRE_FRENTE}\" no tenía equipos confirmados.",
        ]);
    }

    /** @return array{equipos:int, auxiliares:int} confirmados en sitio del frente (los que se ven, sin la papelera) */
    private static function contarConfirmados(int $idFrente): array
    {
        return [
            'equipos'    => \App\Models\Equipo::where('ID_FRENTE_ACTUAL', $idFrente)->where('CONFIRMADO_EN_SITIO', 1)->count(),
            'auxiliares' => \App\Models\EquipoAuxiliar::where('ID_FRENTE_ACTUAL', $idFrente)->where('CONFIRMADO_EN_SITIO', 1)->count(),
        ];
    }

    /**
     * Cambia SOLO el tipo de un frente (OPERACION, RESGUARDO, ESPECIAL, VENDIDO, TRÁMITE DE
     * VENTA) desde Equipos → Acciones → "Tipo de frente", sin pasar por el formulario completo.
     * Guardar el modelo invalida las cachés (FrenteTrabajo::booted), así que los totales de la
     * flota y el listado sin conexión ven el cambio. Devuelve la etiqueta VENDIDO / EN TRÁMITE
     * DE VENTA ya armada con la MISMA plantilla del filtro de frentes (vacía si el tipo no es de
     * venta), para que la pantalla la cambie sin recargar y sin repetir ese HTML en el JS.
     */
    public function cambiarTipo(Request $request, string $id)
    {
        $data = $request->validate([
            'TIPO_FRENTE' => ['required', \Illuminate\Validation\Rule::in(array_keys(FrenteTrabajo::TIPOS))],
        ], [
            'TIPO_FRENTE.in' => 'Ese tipo de frente no existe.',
        ]);

        // Solo frentes que el usuario ve (LOCAL: los suyos; nadie, los bloqueados): la ruta pide
        // user.edit y no super.admin, así que el permiso solo no basta.
        $frente = $request->user()->aplicarScopeFrentesEquipos(FrenteTrabajo::query(), 'ID_FRENTE')->findOrFail($id);
        $frente->update(['TIPO_FRENTE' => $data['TIPO_FRENTE']]);

        return response()->json([
            'success' => true,
            'message' => "El frente \"{$frente->NOMBRE_FRENTE}\" ahora es " . FrenteTrabajo::TIPOS[$frente->TIPO_FRENTE] . '.',
            'tipo'     => $frente->TIPO_FRENTE,
            'etiqueta' => trim(view('admin.frentes.partials.etiqueta_venta', ['frente' => $frente])->render()),
        ]);
    }

    /**
     * Lista TODOS los frentes que no tienen nada de bloqueosParaEliminar() (candidatos a
     * eliminar: lo mismo que exige destroy()), SIN importar su estatus: incluye ACTIVOS y
     * FINALIZADOS. Lo consume el modal "Frentes sin equipos" del formulario, que
     * muestra el ESTATUS_FRENTE junto al nombre y ofrece Eliminar en cada fila.
     */
    public function sinEquipos(Request $request)
    {
        $frentes = FrenteTrabajo::whereKeyNot(array_keys(self::bloqueosParaEliminar()))
            ->orderBy('NOMBRE_FRENTE')
            ->get(['ID_FRENTE', 'NOMBRE_FRENTE', 'UBICACION', 'TIPO_FRENTE', 'ESTATUS_FRENTE']);

        return response()->json([
            'success' => true,
            'count'   => $frentes->count(),
            'frentes' => $frentes->map(fn($f) => [
                'id'        => $f->ID_FRENTE,
                'nombre'    => $f->NOMBRE_FRENTE,
                'ubicacion' => $f->UBICACION,
                'tipo'      => $f->TIPO_FRENTE,
                'estatus'   => $f->ESTATUS_FRENTE,
            ]),
        ]);
    }

    /**
     * Lo que impide eliminar un frente (clave de la respuesta JSON => texto del aviso).
     * Una sola lista para destroy() y el modal «Frentes sin equipos»: antes cada uno tenía
     * sus propias consultas y podían dejar de coincidir.
     */
    private const BLOQUEOS = [
        'equipos_asignados'    => 'equipo(s) asignado(s)',
        'auxiliares_asignados' => 'auxiliar(es) asignado(s)',
        'productos_con_stock'  => 'producto(s) con stock en almacén',
        'envios_pendientes'    => 'envío(s) de almacén sin recibir',
        'usuarios_asignados'   => 'usuario(s) asignado(s)',
    ];

    /** «2 equipo(s) asignado(s) y 1 envío(s) de almacén sin recibir»: solo lo que no es cero. */
    private static function textoBloqueos(array $bloqueos): string
    {
        $partes = [];
        foreach (self::BLOQUEOS as $clave => $etiqueta) {
            if (!empty($bloqueos[$clave])) {
                $partes[] = $bloqueos[$clave] . ' ' . $etiqueta;
            }
        }
        return implode(' y ', $partes);
    }

    /**
     * [ID_FRENTE => [clave de BLOQUEOS => cuántos]] de los frentes que NO se pueden eliminar
     * (todos, o solo $ids). Un frente sin nada no aparece.
     *  - equipos / auxiliares cuyo frente actual es este;
     *  - stock de almacén repartido a su bolsa: eliminado, nada lo podría elegir;
     *  - envíos de almacén hacia él que aún admiten recepción (borrador, enviado o recibido
     *    a medias): al recibirlos el material entraría a la bolsa de un frente eliminado;
     *  - usuarios activos con el frente asignado: un LOCAL se quedaría sin nada que ver.
     */
    private static function bloqueosParaEliminar(?array $ids = null): array
    {
        $consultas = [
            'equipos_asignados'    => [\App\Models\Equipo::query(), 'ID_FRENTE_ACTUAL'],
            'auxiliares_asignados' => [\App\Models\EquipoAuxiliar::query(), 'ID_FRENTE_ACTUAL'],
            'productos_con_stock'  => [\App\Models\AlmacenStock::where('CANTIDAD', '>', 0), 'ID_FRENTE'],
            'envios_pendientes'    => [\App\Models\Traspaso::whereIn('ESTADO', array_merge(
                [\App\Models\Traspaso::ESTADO_BORRADOR], \App\Models\Traspaso::ESTADOS_RECIBIBLES)), 'ID_FRENTE_DESTINO'],
        ];
        $bloqueos = [];
        foreach ($consultas as $clave => [$q, $col]) {
            $conteo = $q->whereNotNull($col)
                ->when($ids !== null, fn ($qq) => $qq->whereIn($col, $ids))
                ->groupBy($col)
                ->selectRaw("{$col} AS frente, COUNT(*) AS n")
                ->toBase()->pluck('n', 'frente');
            foreach ($conteo as $frente => $n) {
                $bloqueos[(int) $frente][$clave] = (int) $n;
            }
        }

        // Usuarios: ID_FRENTE_ASIGNADO guarda VARIOS frentes separados por coma ("3,5"), así
        // que no se puede agrupar ni comparar en SQL (MySQL leería "3,5" como 3 y el frente 5
        // quedaría libre para eliminar). Se cuentan con Usuario::getFrentesIds().
        $filtro = $ids !== null ? array_flip(array_map('intval', $ids)) : null;
        \App\Models\Usuario::where('ESTATUS', 'ACTIVO')->whereNotNull('ID_FRENTE_ASIGNADO')
            ->where('ID_FRENTE_ASIGNADO', '<>', '')
            ->get(['ID_USUARIO', 'ID_FRENTE_ASIGNADO'])
            ->each(function ($u) use (&$bloqueos, $filtro) {
                foreach (array_unique(array_map('intval', $u->getFrentesIds())) as $frente) {
                    if ($frente <= 0 || ($filtro !== null && !isset($filtro[$frente]))) continue;
                    $bloqueos[$frente]['usuarios_asignados'] = ($bloqueos[$frente]['usuarios_asignados'] ?? 0) + 1;
                }
            });

        return $bloqueos;
    }

    /**
     * El frente pedido, o un aviso claro si ya no existe: otra persona lo eliminó mientras
     * esta pantalla lo tenía abierto. Antes salía el texto técnico en inglés
     * «No query results for model [App\Models\FrenteTrabajo] 123».
     */
    private function buscar(Request $request, string $id): FrenteTrabajo
    {
        $frente = FrenteTrabajo::find($id);
        if ($frente) {
            return $frente;
        }
        $msg = 'Ese frente ya no existe: lo eliminaron. Recarga la página.';
        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            ($request->wantsJson() || $request->has('json'))
                ? response()->json(['success' => false, 'message' => $msg], 404)
                : redirect()->route('frentes.create')->with('error', $msg)
        );
    }

    /** El nombre lo acaba de ocupar otro registro (doble clic o dos personas a la vez). */
    private function nombreOcupado(Request $request)
    {
        $msg = (new \App\Http\Requests\FrenteRequest())->messages()['NOMBRE_FRENTE.unique'];
        if ($request->wantsJson() || $request->has('json')) {
            return response()->json(['success' => false, 'message' => $msg, 'errors' => ['NOMBRE_FRENTE' => [$msg]]], 422);
        }
        return redirect()->back()->withErrors(['NOMBRE_FRENTE' => $msg])->withInput();
    }
}
