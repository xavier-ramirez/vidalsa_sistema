<?php

namespace App\Models;

use App\Services\GoogleDriveService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EquipoAuxiliar extends Model
{
    use SoftDeletes, Concerns\ExcluyeFueraDeFlota;

    protected $table      = 'equipos_auxiliares';
    protected $primaryKey = 'ID_AUXILIAR';
    // deleted_at + deleted_by para papelera con auditoria de quien borro.

    protected $fillable = [
        'TIPO', 'MARCA', 'MODELO', 'SERIAL', 'CODIGO_INTERNO', 'CAPACIDAD',
        'ANIO', 'COMBUSTIBLE', 'CONSUMO_PROMEDIO',
        'ESTADO_OPERATIVO', 'ID_FRENTE_ACTUAL', 'CONFIRMADO_EN_SITIO', 'DETALLE_UBICACION_ACTUAL',
        'ID_EQUIPO_HOST',
        'FOTO', 'OBSERVACIONES', 'CREADO_POR',
        'LINK_DOC_PROPIEDAD', 'LINK_CERTIFICADO', 'FECHA_VENCIMIENTO_CERT',
        'deleted_by',
    ];

    protected $casts = [
        'ANIO' => 'integer',
        'CONFIRMADO_EN_SITIO' => 'integer',
        'FECHA_VENCIMIENTO_CERT' => 'date',
    ];

    public static function tiposLabel(): array
    {
        return [
            // MAQUINA_DE_SOLDAR (no MAQUINA_SOLDAR): es la clave que tienen los registros
            // reales y la que produce la normalización "uppercase + guiones bajos" de
            // EquipoAuxiliarController. Tenerla distinta aquí generaba DOS tipos para lo
            // mismo — el del datalist y el del texto normalizado.
            'MAQUINA_DE_SOLDAR' => 'Máquina de Soldar',
            'LUMINARIA'        => 'Luminaria / Torre',
            'COMPRESOR'        => 'Compresor',
            'PLANTA_ELECTRICA' => 'Planta Eléctrica',
            'CONTAINER'        => 'Contenedor',
            'OTRO'             => 'Otro',
        ];
    }

    /**
     * Rótulo de un TIPO en /admin/equipos (filas, distribución y filtro): el nombre bonito del
     * enum o, para un tipo creado a mano, el código sin guiones bajos; en MAYÚSCULAS como los
     * tipos de vehículo.
     */
    public static function etiquetaTipo(string $tipo): string
    {
        return mb_strtoupper(static::tiposLabel()[$tipo] ?? str_replace('_', ' ', $tipo));
    }

    public static function estadosLabel(): array
    {
        return [
            'OPERATIVO'      => 'Operativo',
            'INOPERATIVO'    => 'Inoperativo',
            'EN MANTENIMIENTO'=> 'En Mantenimiento',
            'EN_ALMACEN'     => 'En Almacén',
            'DESINCORPORADO' => 'Desincorporado',
        ];
    }

    public const ANCHOR_MAX_PER_HOST = 2;

    /**
     * Documentos PDF del auxiliar: tipo (el doc_type de la API) => columna de su link.
     * Fuente única para el botón del modal (uploadDoc/deleteDoc), el formulario de
     * crear/editar y la migración que sacó los viejos del disco 'public'.
     */
    public const DOCS = [
        'propiedad'   => 'LINK_DOC_PROPIEDAD',
        'certificado' => 'LINK_CERTIFICADO',
    ];

    /**
     * De esos dos, el que VENCE y en que columna. El titulo de propiedad no vence. Vive aqui,
     * al lado de DOCS, para que la columna del documento y la de su fecha no acaben en dos
     * sitios distintos (es el equivalente de DocumentacionDeEquipo::VENCIMIENTO).
     */
    public const DOCS_VENCE = [
        'certificado' => 'FECHA_VENCIMIENTO_CERT',
    ];

    /**
     * Sube un PDF del auxiliar y devuelve el link para su columna. Es el MISMO camino que
     * los documentos de equipos (GoogleDriveService::subirPdf): misma carpeta de Drive y
     * mismo proxy /storage/google/{id}, que exige sesión. Antes el formulario los guardaba
     * en el disco 'public', que nginx sirve SIN login.
     */
    public static function subirDocADrive(GoogleDriveService $drive, string $tipo, $archivo, bool $comprobar = true): string
    {
        return $drive->subirPdf($archivo, 'aux_' . $tipo . '_' . time() . '.pdf', $comprobar);
    }

    /**
     * Borra el archivo de un link de documento que ya no se usa: el reemplazado o eliminado
     * (llamar SOLO después de guardar la fila, para que si algo falla antes siga vivo) o uno
     * recién subido que no llegó a guardarse (para no dejarlo huérfano en Drive). Los de
     * Drive no se tocan si otra fila los sigue enlazando; acepta también los links viejos del
     * disco 'public' (/storage/equipos_auxiliares/…). Ver RastroDelActivo::olvidarArchivos.
     */
    public static function olvidarDoc(?string $link): void
    {
        \App\Support\RastroDelActivo::olvidarArchivos([$link]);
    }

    public function frente()
    {
        return $this->belongsTo(FrenteTrabajo::class, 'ID_FRENTE_ACTUAL', 'ID_FRENTE');
    }

    public function equipoHost()
    {
        return $this->belongsTo(Equipo::class, 'ID_EQUIPO_HOST', 'ID_EQUIPO');
    }

    public function creador()
    {
        return $this->belongsTo(Usuario::class, 'CREADO_POR', 'ID_USUARIO');
    }

    /** Reporte de falla ABIERTO del auxiliar (si existe): mientras siga abierto, su estado lo
     *  gobierna el reporte. Espejo de Equipo::fallaAbierta. */
    public function fallaAbierta()
    {
        return $this->hasOne(Falla::class, 'ACTIVO_ID', 'ID_AUXILIAR')
            ->where('ACTIVO_TIPO', 'equipo_auxiliar')
            ->where('ESTADO_REPORTE', 'abierto')
            ->latest('FECHA_EMISION');
    }

    /**
     * Datos del modal de detalles (window.auxDetailsMap): fuente única para la copia local
     * (DominioEquipos) y para el endpoint details(). Lo que depende de quién mira (permisos,
     * enlace de edición) no va aquí: lo pone la página. Necesita cargados frente, creador y
     * equipoHost con su documentación, tipo, foto y frente.
     */
    public function toDetailsPayload(): array
    {
        $host = $this->equipoHost;
        $doc  = $host?->documentacion;

        return [
            'id'             => $this->ID_AUXILIAR,
            'tipo'           => $this->TIPO,
            'tipo_label'     => $this->TIPO ? static::etiquetaTipo($this->TIPO) : $this->TIPO,
            'marca'          => $this->MARCA,
            'modelo'         => $this->MODELO,
            'serial'         => $this->SERIAL,
            'codigo_interno' => $this->CODIGO_INTERNO,
            'capacidad'      => $this->CAPACIDAD,
            'combustible'    => $this->COMBUSTIBLE,
            'consumo'        => Equipo::consumoFormateado($this->CONSUMO_PROMEDIO),
            'anio'           => $this->ANIO,
            'estado'         => $this->ESTADO_OPERATIVO,
            'estado_label'   => static::estadosLabel()[$this->ESTADO_OPERATIVO] ?? $this->ESTADO_OPERATIVO,
            'observaciones'  => $this->OBSERVACIONES,
            'foto'           => $this->FOTO,
            'foto_drive_id'  => $this->FOTO ? basename(str_replace('/storage/google/', '', $this->FOTO)) : null,
            'link_doc_propiedad'     => $this->LINK_DOC_PROPIEDAD ?? null,
            'link_certificado'       => $this->LINK_CERTIFICADO ?? null,
            'fecha_vencimiento_cert' => $this->FECHA_VENCIMIENTO_CERT?->format('Y-m-d'),
            'frente'             => $this->frente?->NOMBRE_FRENTE,
            'host_id'            => $this->ID_EQUIPO_HOST,
            // Anfitrión en un frente que el usuario no ve: el modal dice "equipo de otro frente",
            // sin su placa, serial ni foto (como la ficha del chuto: Equipo::anchorOtroFrente).
            'host_otro_frente'   => $this->ID_EQUIPO_HOST && $this->relationLoaded('equipoHost') && !$host
                                    && Equipo::whereKey($this->ID_EQUIPO_HOST)->exists(),   // borrado ≠ otro frente
            'host_codigo'        => $host?->CODIGO_PATIO,
            'host_placa'         => $doc?->PLACA,
            'host_serial_chasis' => $host?->SERIAL_CHASIS,
            'host_tipo'          => $host?->tipo?->nombre,
            'host_marca'         => $host?->MARCA,
            'host_modelo'        => $host?->MODELO,
            'host_foto'          => $host?->foto,   // Equipo::fotoParaMostrar
            'host_frente'        => $host?->frenteActual?->NOMBRE_FRENTE,
            // Documentos del equipo anfitrión: se ven (desplegables) en la sección "Vinculación"
            // del modal, sin ir a buscar el equipo aparte.
            'host_link_propiedad' => $doc?->LINK_DOC_PROPIEDAD ?: null,
            'host_link_seguro'    => $doc?->LINK_POLIZA_SEGURO ?: null,
            'host_link_rotc'      => $doc?->LINK_ROTC ?: null,
            'host_link_racda'     => $doc?->LINK_RACDA ?: null,
            'creado_por'          => $this->creador?->NOMBRE_COMPLETO,
            'created_at'          => $this->created_at?->format('d/m/Y H:i'),
            // Ubicación dentro del frente (pre-carga el modal de asignación).
            'detalle_ubicacion'   => $this->DETALLE_UBICACION_ACTUAL ?? '',
            'confirmado_en_sitio' => (int) $this->CONFIRMADO_EN_SITIO,
        ];
    }

    /**
     * Relaciones que necesita toDetailsPayload(). Con $usuario, el equipo anfitrión solo se
     * carga si está a su alcance (o sin frente): si no, el modal no lleva su placa ni su foto.
     */
    public static function conDetalles(?Usuario $usuario = null): array
    {
        return [
            'frente',
            ...($usuario ? ['equipoHost' => fn ($q) => $usuario->aplicarScopeFrentesEquiposOSinFrente($q)] : []),
            'equipoHost.documentacion',
            'equipoHost.tipo',
            ...Equipo::conFoto('equipoHost.', true),
            'equipoHost.frenteActual',
            'creador',
        ];
    }

    /**
     * "TIPO MARCA MODELO", la etiqueta que va en sus apuntes de auditoría (_aux_label): con ella
     * el historial sigue nombrando al auxiliar aunque luego se borre de la base.
     */
    public function etiquetaAuditoria(): string
    {
        return trim(implode(' ', array_filter([$this->TIPO, $this->MARCA, $this->MODELO])));
    }
}
