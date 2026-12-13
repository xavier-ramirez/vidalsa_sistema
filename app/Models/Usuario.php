<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Hash;

class Usuario extends Authenticatable
{
    use HasFactory, Notifiable;

    /** Valores de NIVEL_ACCESO_EQUIPOS / NIVEL_ACCESO_ALMACEN y su etiqueta. */
    public const NIVELES_ACCESO = [1 => 'GLOBAL', 2 => 'LOCAL'];


    protected $table = 'usuarios';
    protected $primaryKey = 'ID_USUARIO';
    // Timestamps ACTIVOS: al crear un usuario se guarda created_at (fecha de
    // registro) y updated_at automáticamente. La tabla ya tiene ambas columnas
    // (migración con timestamps()). Eloquent además los castea a Carbon, por lo
    // que created_at->format(...) funciona en la lista/tooltip.
    public $timestamps = true;

    /**
     * Claves que NO se conceden por la regla maestra super.admin — el usuario
     * debe tener la clave LITERAL en PERMISOS. Es la UNICA fuente de verdad
     * de las exclusiones; Usuario::can() y AppServiceProvider::Gate::before
     * la consultan para mantenerse coherentes.
     *
     * Claves del modulo Almacen — EXCLUSIVAS (decision del cliente):
     * el acceso al almacen NO se hereda por ser super.admin ni depende del ROL
     * — se concede SOLO con la clave literal en PERMISOS.
     *  - almacen.productos : editar el catalogo (CODIGO/NOMBRE/UM/categoria/
     *    ubicacion) impacta historial, kardex y reportes.
     *  - almacen.movimiento: registrar entradas/salidas/ajustes/traspasos y
     *    confirmar recepciones mueve el stock real.
     *  - almacen.nota.eliminar: eliminar Notas de Entrega (reversa el stock) y
     *    eliminar productos del catalogo — borrados destructivos.
     *  - almacen.nota.corregir: corregir la cantidad de un producto en una Nota de
     *    Entrega ya emitida (cambia la salida y el stock; queda el rastro).
     *
     * user.delete (agregada 2026-05-26): elimina equipos (vehiculos + auxiliares)
     * y da acceso a las papeleras del historial. EXCLUSIVA por decision del
     * cliente: ni super.admin ni el ROL la heredan — exige la clave LITERAL
     * en PERMISOS. La accion es destructiva (soft-delete masivo) y se queja
     * registrada en equipo_audit_log con deleted_by.
     *
     * almacen.foto / catalogo.foto (24-11-2026): subir, cambiar o eliminar fotos de
     * productos del Inventario / de las fichas del Catálogo (y de los equipos, que toman la
     * foto de su ficha). EXCLUSIVAS a pedido del cliente: quien no tenga la casilla marcada
     * no sube fotos, aunque tenga Acceso Total.
     *
     * Consecuencia: un super.admin que deba eliminar equipos o tocar el almacen
     * necesita la clave literal correspondiente agregada en su columna PERMISOS.
     */
    public const PERMISOS_EXPLICITOS = [
        'almacen.productos'     => true,
        'almacen.movimiento'    => true,
        'almacen.nota.eliminar' => true,
        'almacen.nota.corregir' => true,
        'user.delete'           => true,
        'docs.carga.masiva'     => true,
        'almacen.foto'          => true,
        'catalogo.foto'         => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    /**
     * Campos seguros para mass-assignment (perfil / autoservicio).
     * Los campos sensibles (ID_ROL, NIVEL_ACCESO_EQUIPOS, NIVEL_ACCESO_ALMACEN,
     * PERMISOS, ESTATUS, SESSION_TOKEN,
     * ID_FRENTE_ASIGNADO, REQUIERE_CAMBIO_CLAVE) NO van aqui — se asignan
     * explicitamente desde UserController bajo `can:manage.users` para evitar
     * escalacion de privilegios via $user->fill($request->all()).
     */
    protected $fillable = [
        'NOMBRE_COMPLETO',
        'CORREO_ELECTRONICO',
        'PASSWORD_HASH',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'PASSWORD_HASH',
        'SESSION_TOKEN',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        // 'PERMISOS' => 'array', // Comentado para usar accessor/mutator para columna SET
    ];

    /**
     * Get the permissions as an array.
     */
    public function getPermisosAttribute($value)
    {
        return $value ? explode(',', $value) : [];
    }

    /**
     * Set the permissions from an array to a comma-separated string.
     */
    public function setPermisosAttribute($value)
    {
        $this->attributes['PERMISOS'] = is_array($value) ? implode(',', $value) : $value;
    }

    /**
     * Get the frentes IDs as an array.
     */
    public function getIdFrenteAsignadoAttribute($value)
    {
        if (!$value) return null;
        // Devolver el raw string para que ->ID_FRENTE_ASIGNADO siga funcionando en código legado
        return $value;
    }

    /**
     * Nombre de la columna de la clave. Laravel la usa al RE-CIFRAR la clave en el login
     * (EloquentUserProvider::rehashPasswordIfRequired: cuando el hash guardado tiene otro
     * coste que BCRYPT_ROUNDS, lo actualiza). Con el valor por defecto, 'password', ese
     * UPDATE fallaba —la columna no existe— y el usuario veia "Error del sistema al
     * iniciar sesion" con la clave correcta. Pasaba con cualquier hash de coste distinto de
     * 12: un usuario importado, uno creado a mano o si algun dia se cambia BCRYPT_ROUNDS.
     */
    protected $authPasswordName = 'PASSWORD_HASH';

    /**
     * Get the password for the user.
     *
     * @return string
     */
    public function getAuthPassword()
    {
        return $this->PASSWORD_HASH;
    }

    /**
     * Asigna una clave nueva y REVOCA la sesión abierta. NO guarda: el llamador ya hace
     * su save() (y decide aparte qué hacer con REQUIERE_CAMBIO_CLAVE, que no significa lo
     * mismo cuando la clave la pone el propio usuario que cuando la pone un admin).
     *
     * Punto ÚNICO porque hay TRES caminos que cambian claves —el cambio obligatorio
     * (ChangePasswordController), el perfil (UserController::actualizarMiClave) y la
     * edición del admin (UserController::update)— y ninguno revocaba nada: quien tenía la
     * sesión abierta seguía dentro con una clave que ya no existe. En el teléfono era
     * peor: el candado de acceso SIN INTERNET guarda un hash de la clave con la que se
     * entró por última vez, así que se quedaba pidiendo la ANTERIOR hasta el siguiente
     * inicio de sesión con internet. Al dejar SESSION_TOKEN en NULL, ValidarSesionUnica
     * corta en el request siguiente y obliga a entrar con la clave nueva, que es lo que
     * vuelve a armar el candado local.
     */
    public function establecerClave(string $claveNueva): void
    {
        $this->PASSWORD_HASH = Hash::make($claveNueva);
        $this->SESSION_TOKEN = null;
        // Las huellas también: una que dejó quien tuvo la cuenta no puede sobrevivir al
        // cambio de clave. El teléfono se entera en loginOptions (sin_credenciales) y la
        // ofrece de nuevo al entrar con la clave nueva.
        if ($this->ID_USUARIO) {
            WebAuthnCredential::where('ID_USUARIO', $this->ID_USUARIO)->delete();
        }
    }

    /**
     * El token que comparten TODAS las sesiones abiertas del usuario. Se puede entrar en
     * varios equipos a la vez (la PC y el teléfono que hace de lector): entrar NO cambia el
     * token, solo lo crea si no hay (cuenta nueva, o la clave cambió y establecerClave lo
     * dejó en NULL). Lo copian a su sesión LoginController y WebAuthnController, y
     * ValidarSesionUnica saca a toda sesión que traiga uno distinto: las abiertas antes del
     * último cambio de clave.
     */
    public function tokenDeSesion(): string
    {
        if (!$this->SESSION_TOKEN) {
            $this->SESSION_TOKEN = bin2hex(random_bytes(32));
            $this->save();
        }
        return $this->SESSION_TOKEN;
    }

    /**
     * Huella corta de la clave ACTUAL. Cambia si y solo si la clave cambia.
     *
     * El teléfono guarda un candado local para entrar sin internet, hecho con la clave que
     * se escribió la última vez. Si la clave cambia —y sobre todo si la cambia un ADMIN
     * desde otro equipo— ese candado se queda viejo, y entrar con HUELLA no lo arregla
     * (la huella no prueba que sepas la clave nueva). Mandando esta huella corta en la
     * respuesta del login, el teléfono compara y tira el candado si ya no corresponde.
     *
     * Es un hash de un hash bcrypt (que ya lleva sal propia), truncado, y solo se le
     * entrega al propio dueño de la cuenta: no permite deducir nada de la clave.
     */
    public function claveVersion(): string
    {
        return substr(hash('sha256', (string) $this->PASSWORD_HASH), 0, 16);
    }

    /**
     * Lo que decide qué ve y hace un usuario. Lo usan huellaAcceso() y el vigía del tiempo
     * real (AvisarCambios), que avisa en cuanto un administrador cambia alguno.
     */
    public const CAMPOS_ACCESO = ['ID_ROL', 'PERMISOS', 'NIVEL_ACCESO_EQUIPOS', 'NIVEL_ACCESO_ALMACEN', 'ID_FRENTE_ASIGNADO', 'ID_FRENTE_BLOQUEADO'];

    /**
     * Huella corta de lo que el usuario puede ver y hacer (rol, permisos, niveles y frentes).
     * Va en <meta name="usuario-acceso">: navegacion.js la mete en la clave de las pantallas
     * guardadas, así que si un administrador le cambia algo, la guardada deja de valer.
     */
    public function huellaAcceso(): string
    {
        return substr(md5(implode('|', array_map(fn ($c) => (string) $this->getRawOriginal($c), self::CAMPOS_ACCESO))), 0, 12);
    }

    public function rol()
    {
        return $this->belongsTo(Role::class, 'ID_ROL', 'ID_ROL');
    }

    /**
     * El PRIMER frente asignado, por compatibilidad hacia atras.
     *
     * NO SE PUEDE USAR EN UN EAGER LOAD (`->with('frenteAsignado')`). En un eager load
     * Laravel construye la relacion sobre una instancia VACIA del modelo, asi que
     * getFrentesIds() devuelve [] y el whereKey() de abajo queda en NULL: no empareja
     * nada y la relacion sale null para TODOS los usuarios. Ya paso una vez y dejo la
     * columna "Frente" de /admin/usuarios diciendo "Global" en todas las filas.
     *
     * Para listados usa getNombresFrentesAsignados(), que ademas soporta el CSV
     * multi-frente y cachea el mapa id->nombre una vez por proceso.
     */
    public function frenteAsignado()
    {
        $ids = $this->getFrentesIds();
        $firstId = $ids[0] ?? null;
        return $this->belongsTo(FrenteTrabajo::class, 'ID_FRENTE_ASIGNADO', 'ID_FRENTE')
                    ->whereKey($firstId);
    }

    /**
     * Devuelve el array de IDs de frentes asignados.
     */
    public function getFrentesIds(): array
    {
        $raw = $this->attributes['ID_FRENTE_ASIGNADO'] ?? null;
        if (!$raw) return [];
        return array_filter(array_map('trim', explode(',', $raw)));
    }

    /**
     * Nombres de TODOS los frentes asignados. `frenteAsignado` solo devuelve el
     * primero del CSV; esto lista los demás (p. ej. para el tooltip de la lista).
     * [] = sin frente asignado (GLOBAL). El mapa id→nombre se cachea una sola vez
     * por request para no disparar N+1 en la lista paginada.
     */
    public function getNombresFrentesAsignados(): array
    {
        $ids = $this->getFrentesIds();
        if (empty($ids)) return [];

        static $mapa = null;
        if ($mapa === null) {
            $mapa = FrenteTrabajo::pluck('NOMBRE_FRENTE', 'ID_FRENTE')->all();
        }
        return array_values(array_filter(array_map(fn ($id) => $mapa[$id] ?? null, $ids)));
    }

    /**
     * Huella corta de los frentes bloqueados: la firma de las copias locales que solo
     * cambian con ellos (Movilizaciones, Fallas). Cambiarlos recarga esas copias.
     */
    public function huellaFrentesBloqueados(): string
    {
        return substr(md5((string) ($this->getAttributes()['ID_FRENTE_BLOQUEADO'] ?? '')), 0, 10);
    }

    /**
     * IDs de frentes BLOQUEADOS para el usuario (lista negra, CSV en ID_FRENTE_BLOQUEADO).
     * Se RESTAN de la visibilidad SIN importar GLOBAL/LOCAL: un GLOBAL ve todos los frentes
     * MENOS estos. Es el camino cómodo para "ve casi todo salvo unos pocos" (tildas lo
     * prohibido en vez de tildar muchísimos asignados como LOCAL). [] = no bloquea nada.
     */
    public function getFrentesBloqueadosIds(): array
    {
        $raw = $this->attributes['ID_FRENTE_BLOQUEADO'] ?? null;
        if (!$raw) return [];
        return array_filter(array_map('trim', explode(',', $raw)));
    }

    /**
     * ¿El usuario ve los EQUIPOS de todos los frentes (sin barrera)?
     * GLOBAL = NIVEL_ACCESO_EQUIPOS 1; cualquier otro valor (2/LOCAL, null o inválido)
     * → restringido. Gobierna Equipos, Auxiliares, Movilizaciones, Historial y Dashboard.
     *
     * Decisión de producto (ver también App\Models\Almacen::usuarioEsGlobal): la
     * visibilidad depende SOLO del nivel, NO del rol ni de super.admin — un
     * super.admin LOCAL se restringe igual que cualquier LOCAL. Por eso acá NO hay
     * override de super.admin.
     *
     * Este método y veTodosLosAlmacenes() son los DOS criterios canónicos. Antes había
     * uno solo (veTodosLosFrentes, sobre la columna NIVEL_ACCESO), que forzaba a mover
     * ambos módulos a la vez; se separó en dos columnas. No compares el entero a mano
     * en un controller o una vista: usa estos métodos, o vuelve la incoherencia que la
     * unificación original vino a arreglar (Almacén comparaba "==1" y Equipos "==2").
     */
    public function veTodosLosFrentesEquipos(): bool
    {
        return (int) ($this->NIVEL_ACCESO_EQUIPOS ?? 0) === 1;
    }

    /**
     * ¿El usuario ve TODOS los almacenes? Espejo exacto de veTodosLosFrentesEquipos()
     * sobre NIVEL_ACCESO_ALMACEN. Gobierna Almacén, Traspasos/Recepción y el snapshot
     * offline de almacén. LOCAL → solo los almacenes ligados a sus frentes asignados
     * (ver Almacen::visiblesPara).
     */
    public function veTodosLosAlmacenes(): bool
    {
        return (int) ($this->NIVEL_ACCESO_ALMACEN ?? 0) === 1;
    }

    /**
     * IDs de frentes cuyos EQUIPOS puede ver el usuario. Convención:
     *   - null  → SIN restricción (ve todos): usuario GLOBAL en equipos.
     *   - []    → no ve ninguno (LOCAL sin frentes asignados).
     *   - [ids] → restringido a esos frentes (LOCAL con asignados).
     *
     * OJO: esto es SOLO la lista blanca (nivel GLOBAL/LOCAL). La lista negra de
     * bloqueados es independiente y se aplica aparte (getFrentesBloqueadosIds /
     * aplicarBloqueoIds). El punto que combina ambas es aplicarScopeFrentesEquipos().
     */
    public function frentesVisiblesEquiposIds(): ?array
    {
        if ($this->veTodosLosFrentesEquipos()) {
            return null;
        }
        return $this->getFrentesIds();
    }

    /**
     * Barrera COMPLETA de visibilidad por frente para EQUIPOS sobre $query/$columna:
     *   1) lista blanca por nivel (whereIn asignados si LOCAL; nada si GLOBAL), y
     *   2) lista negra de bloqueados (whereNotIn), que aplica TAMBIÉN a GLOBAL.
     * Es el punto ÚNICO recomendado — centraliza el patrón que estaba duplicado en
     * los controladores. Devuelve el $query para encadenar.
     */
    public function aplicarScopeFrentesEquipos($query, string $columna = 'ID_FRENTE_ACTUAL')
    {
        static::aplicarScopeIds($query, $this->frentesVisiblesEquiposIds(), $columna);
        return static::aplicarBloqueoIds($query, $this->getFrentesBloqueadosIds(), $columna);
    }

    /**
     * Aplica la convención de visibilidad (null = ve todo, [] = nada, [ids] = whereIn)
     * a $query sobre $columna, dado el set YA resuelto de frentes visibles. Útil cuando
     * el set se calculó una vez (con frentesVisiblesEquiposIds()) y se reusa. Punto ÚNICO del
     * idiom whereIn/whereRaw('1=0') que estaba duplicado por todos lados.
     */
    public static function aplicarScopeIds($query, ?array $ids, string $columna = 'ID_FRENTE_ACTUAL')
    {
        if ($ids === null) {
            return $query;                    // ve todo
        }
        if (count($ids) === 0) {
            return $query->whereRaw('1 = 0'); // local sin frentes → nada
        }
        return $query->whereIn($columna, $ids);
    }

    /**
     * RESTA la lista negra de frentes bloqueados a $query/$columna (whereNotIn). Es
     * el simétrico de aplicarScopeIds (lista blanca) y aplica SIN importar GLOBAL/LOCAL:
     * por eso se llama aparte y siempre. [] → no toca el query. Punto ÚNICO del idiom.
     */
    public static function aplicarBloqueoIds($query, array $bloqueados, string $columna = 'ID_FRENTE_ACTUAL')
    {
        // Los que no tienen frente (S/A, NULL) no están en ningún frente bloqueado: pasan. Con un
        // whereNotIn suelto, `NULL NOT IN (...)` no es verdadero en SQL y bloquear cualquier frente
        // escondía TODOS los S/A (lista, copia local, mapa, alertas, exportes).
        if (count($bloqueados) > 0) {
            $query->where(fn ($w) => $w->whereNull($columna)->orWhereNotIn($columna, $bloqueados));
        }
        return $query;
    }

    /**
     * Como aplicarScopeFrentesEquipos(), pero los que NO tienen frente (S/A) pasan siempre. Es
     * para el equipo ENGANCHADO a uno que el usuario sí ve (ancladoA / equiposAnclados): si
     * está en un frente que no ve, no se carga (ni placa, ni serial, ni foto); sin frente, va
     * con el de su pareja. whereIn/whereNotIn solos dejarían fuera también los NULL.
     */
    public function aplicarScopeFrentesEquiposOSinFrente($query, string $columna = 'ID_FRENTE_ACTUAL')
    {
        return static::aplicarScopeIdsOSinFrente($query, $this->frentesVisiblesEquiposIds(), $this->getFrentesBloqueadosIds(), $columna);
    }

    /**
     * ¿$texto sirve para buscar un equipo de un frente que el usuario NO tiene asignado por su
     * placa o serial COMPLETOS? (lo puede tener delante). Con un pedazo, o con un comodín como
     * "S/P", "N/A" o "NO APLICA", saldría media flota ajena: hace falta un valor real, de 5+
     * caracteres y con algún número (las placas y los seriales los llevan; los comodines no).
     */
    public static function sirveParaBuscarEnOtrosFrentes(string $texto): bool
    {
        $t = trim($texto);
        return mb_strlen($t) >= 5 && preg_match('/\d/', $t) === 1;
    }

    /** aplicarScopeFrentesEquiposOSinFrente() con el alcance ya resuelto (convención de aplicarScopeIds). */
    public static function aplicarScopeIdsOSinFrente($query, ?array $ids, array $bloqueados, string $columna = 'ID_FRENTE_ACTUAL')
    {
        if ($ids === null && count($bloqueados) === 0) {
            return $query; // ve todo: sin condición
        }
        return $query->where(fn ($w) => $w->whereNull($columna)->orWhere(function ($x) use ($ids, $bloqueados, $columna) {
            static::aplicarScopeIds($x, $ids, $columna);
            static::aplicarBloqueoIds($x, $bloqueados, $columna);
        }));
    }

    /**
     * Resuelve el almacén "natural" del usuario para los módulos de Almacén.
     *
     * Convención (en orden de preferencia, primer match gana):
     *   1) Almacén PROYECTO ligado a alguno de los frentes asignados al usuario.
     *      Es el caso típico: cada frente tiene SU almacén PROYECTO donde llega
     *      la mercadería de los traspasos.
     *   2) Fallback: cualquier almacén ACTIVO (PROYECTO o GENERAL) ligado a alguno
     *      de los frentes del usuario. Cubre el caso donde el frente solo tiene
     *      asignado un almacén GENERAL.
     *
     * Si el usuario no tiene frentes O sus frentes no tienen NINGÚN almacén,
     * retorna `null` y los controllers caen al comportamiento por defecto.
     *
     * Lo usan AlmacenController::index/movimientos y TraspasoController::index/nuevaEntrada
     * para preseleccionar el filtro de almacén al abrir cada módulo (la bandeja de
     * Recepción, solo al LOCAL: el GLOBAL la abre en «Todos los almacenes»).
     */
    public function almacenPorDefecto(): ?int
    {
        // Restamos los frentes BLOQUEADOS: el almacén por defecto NO puede caer en un
        // frente que el usuario no ve (si no, el módulo abriría preseleccionado en un
        // almacén que visiblesPara() oculta → incoherencia). Si todos sus frentes están
        // bloqueados, no hay default (coherente: tampoco ve almacenes).
        $frentes = array_values(array_diff($this->getFrentesIds(), $this->getFrentesBloqueadosIds()));
        if (empty($frentes)) return null;

        $almacenModel = \App\Models\Almacen::class;

        // 1) Preferir PROYECTO (es el destino natural de los traspasos).
        $proyecto = $almacenModel::query()
            ->where('TIPO', 'PROYECTO')
            ->where('ESTATUS', 'ACTIVO')
            ->whereHas('frentes', fn ($q) => $q->whereIn('frentes_trabajo.ID_FRENTE', $frentes))
            ->orderBy('NOMBRE')
            ->value('ID_ALMACEN');

        if ($proyecto !== null) return (int) $proyecto;

        // 2) Fallback: cualquier almacén ACTIVO ligado al frente (cubre frentes
        //    que solo tienen GENERAL asociado).
        $cualquiera = $almacenModel::query()
            ->where('ESTATUS', 'ACTIVO')
            ->whereHas('frentes', fn ($q) => $q->whereIn('frentes_trabajo.ID_FRENTE', $frentes))
            ->orderBy('NOMBRE')
            ->value('ID_ALMACEN');

        return $cualquiera !== null ? (int) $cualquiera : null;
    }

    /** Texto del nivel (1 GLOBAL / 2 LOCAL). */
    private function nivelTexto($valor): string
    {
        return self::NIVELES_ACCESO[(int) $valor] ?? 'Desconocido';
    }

    /** Nivel de acceso a EQUIPOS como texto (para vistas/listados). */
    public function getNivelAccesoEquiposTextoAttribute(): string
    {
        return $this->nivelTexto($this->NIVEL_ACCESO_EQUIPOS);
    }

    /** Nivel de acceso a ALMACÉN como texto (para vistas/listados). */
    public function getNivelAccesoAlmacenTextoAttribute(): string
    {
        return $this->nivelTexto($this->NIVEL_ACCESO_ALMACEN);
    }
    /**
     * Quién entra a Auditoría de Documentos (/admin/historial-documentos): con 'super.admin' o
     * con 'docs.carga.masiva', y los dos ven las tres pestañas (historial, revisión de documentos
     * con todas las lecturas, y compresión). Lo que se HACE va con su permiso: dar por revisado
     * y cargar en lote, con 'docs.carga.masiva'; eliminar (descartar un PDF, borrar del
     * historial, la Papelera) y la lectura automática con "Revisar ahora", solo con super.admin. Con solo la carga masiva, el
     * historial y la compresión son de mirar (pedido del cliente, 19-10-2026). Punto único para
     * la ruta, el menú y la pantalla. No es una clave de permisos: se deriva de las dos.
     */
    public function veAuditoriaDocumentos(): bool
    {
        return $this->can('super.admin') || $this->can('docs.carga.masiva');
    }

    /**
     * Determine if the entity has the given abilities.
     *
     * @param  iterable|string  $abilities
     * @param  array|mixed  $arguments
     * @return bool
     */
    public function can($abilities, $arguments = []): bool
    {
        // manage.users se delega SIEMPRE al Gate; Gate::before lo resuelve
        // ÚNICAMENTE con la clave 'super.admin' en PERMISOS — sin rol.
        if (is_string($abilities) && $abilities === 'manage.users') {
            return parent::can($abilities, $arguments);
        }

        // Sistema basado ÚNICAMENTE en claves (columna PERMISOS).
        // El ROL no otorga acceso automático. Solo la clave 'super.admin' da acceso total,
        // CON EXCEPCIONES (ver $OPERACIONES_EXPLICITAS abajo).
        if (is_string($abilities)) {
            $permisosRaw = $this->PERMISOS ?? [];
            $permisos = array_map('strtolower', $permisosRaw);
            $ability = strtolower($abilities);

            // REGLA MAESTRA: clave super.admin explicita = acceso total, EXCEPTO las
            // claves en self::PERMISOS_EXPLICITOS (que requieren la clave literal).
            if (! isset(self::PERMISOS_EXPLICITOS[$ability]) && in_array('super.admin', $permisos)) {
                return true;
            }

            // Verificación del permiso específico solicitado.
            // No hay alias ni atajos: la clave debe estar LITERAL en PERMISOS.
            // El picker (UserController::availablePermissions) es la unica
            // fuente de verdad.
            if (in_array($ability, $permisos)) {
                return true;
            }
        }

        // Delegar el resto al framework (para Gates/Policies estándar si se usan)
        return parent::can($abilities, $arguments);
    }

    /**
     * Usuarios con sesión activa en los últimos $mins minutos (driver de sesión = database).
     * Lee la tabla `sessions` y toma la sesión MÁS RECIENTE por usuario (evita duplicados por
     * varios navegadores/dispositivos). FUENTE ÚNICA reutilizada por el módulo de Auditoría
     * (HistorialDocumentos) y por /admin/usuarios — para no duplicar la consulta.
     *
     * Devuelve una colección de stdClass con: ID_USUARIO, NOMBRE_COMPLETO, CORREO_ELECTRONICO,
     * ip_address, last_activity. Colección vacía si la tabla/driver no aplica (no rompe la vista).
     */
    public static function sesionesActivas(int $mins = 30)
    {
        try {
            $cutoff = now()->subMinutes($mins)->timestamp;

            $latestPerUser = \Illuminate\Support\Facades\DB::table('sessions')
                ->selectRaw('user_id, MAX(last_activity) as last_activity')
                ->whereNotNull('user_id')
                ->where('last_activity', '>=', $cutoff)
                ->groupBy('user_id');

            return \Illuminate\Support\Facades\DB::table('sessions')
                ->joinSub($latestPerUser, 'latest', function ($j) {
                    $j->on('sessions.user_id', '=', 'latest.user_id')
                      ->on('sessions.last_activity', '=', 'latest.last_activity');
                })
                ->join('usuarios', 'usuarios.ID_USUARIO', '=', 'sessions.user_id')
                ->select(
                    'usuarios.ID_USUARIO',
                    'usuarios.NOMBRE_COMPLETO',
                    'usuarios.CORREO_ELECTRONICO',
                    'sessions.ip_address',
                    'sessions.last_activity'
                )
                ->orderByDesc('sessions.last_activity')
                ->get()
                ->unique('ID_USUARIO')
                ->values();
        } catch (\Illuminate\Database\QueryException $e) {
            \Illuminate\Support\Facades\Log::error('active users read failed', [
                'error'    => $e->getMessage(),
                'sql'      => method_exists($e, 'getRawSql') ? $e->getRawSql() : null,
                'bindings' => $e->getBindings(),
                'code'     => $e->getCode(),
            ]);
            return collect();
        }
    }
}
