<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Donde viven los enlaces a los PDF de documentos (/storage/google/{id}?v=...) y las dos
 * reglas que protegen esos archivos de Drive. Un solo sitio para las usar desde la
 * compresion nocturna (docs:comprimir) y desde el borrado de archivos de la app
 * (DeleteGoogleDriveFile).
 *
 *   · Un archivo puede estar enlazado en VARIAS filas (hay 13 auxiliares con el mismo
 *     documento de propiedad): no se borra ni se reemplaza pensando que es de una sola.
 *   · El PC de desarrollo usa el MISMO Google Drive que el servidor pero OTRA base: lo que
 *     haga alli con los archivos le cambia los documentos al servidor.
 */
class EnlacesDocumentos
{
    /**
     * [tabla, columna del enlace, prefijo del nombre en Drive, nombre para mostrar].
     * Los prefijos son los de EquipoController::uploadDoc, EquipoAuxiliarController::uploadDoc
     * y EquipoController::anexarDoc ("correccion_<tipo>_": ahi el prefijo lleva el tipo).
     */
    public const DOCUMENTOS = [
        ['documentacion', 'LINK_DOC_PROPIEDAD',   'doc_propiedad_',   'Titulo de propiedad'],
        ['documentacion', 'LINK_POLIZA_SEGURO',   'poliza_seguro_',   'Poliza'],
        ['documentacion', 'LINK_ROTC',            'rotc_',            'ROTC'],
        ['documentacion', 'LINK_RACDA',           'racda_',           'RACDA'],
        ['documentacion', 'LINK_DOC_ADICIONAL',   'doc_adicional_',   'Certificado'],
        ['documentacion', 'LINK_DOC_ADICIONAL_2', 'doc_adicional_2_', 'Compraventa'],
        ['equipos_auxiliares', 'LINK_DOC_PROPIEDAD', 'aux_propiedad_',   'Doc. propiedad (auxiliar)'],
        // El mismo nombre que el del equipo: en el filtro de Compresion es UN "Certificado"
        // (pedido del cliente, 19-10-2026; las filas viejas, en 2026_10_19_130000).
        ['equipos_auxiliares', 'LINK_CERTIFICADO',   'aux_certificado_', 'Certificado'],
        ['documento_anexos', 'LINK', 'correccion_', 'Correccion anexa'],
        // Un BL: UN archivo para todos los equipos de su embarque (ver Embarque).
        ['embarques', 'LINK', 'embarque_', 'Documento de embarque (BL)'],
    ];

    /**
     * ¿La base de datos de ESTA instalacion es la del servidor? Solo entonces se puede tocar
     * archivos de Drive (comprimirlos, borrarlos): el PC de desarrollo comparte el Drive
     * pero no la base, y alli cambiaria o borraria archivos que el servidor todavia usa.
     * Se mira la BASE, que es justo lo que no comparten:
     *   · base en este mismo equipo (127.0.0.1 / localhost) -> NO (PC de desarrollo);
     *   · base en otra maquina (el servicio MySQL del servidor) -> SI.
     * DRIVE_ES_SERVIDOR=true|false fuerza la respuesta si alguna vez hiciera falta.
     *
     * Devuelve [si/no, motivo legible].
     */
    public static function esBaseDelServidor(): array
    {
        $forzado = config('services.drive.es_servidor');
        if ($forzado !== null) {
            return [(bool) $forzado, $forzado ? 'fijado a mano como servidor (DRIVE_ES_SERVIDOR)' : 'apagada a mano (DRIVE_ES_SERVIDOR)'];
        }
        $conexion = config('database.default');
        $host = strtolower(trim((string) config("database.connections.$conexion.host")));
        if (in_array($host, ['127.0.0.1', 'localhost', '::1', ''], true)) {
            return [false, 'es el PC de desarrollo'];
        }
        return [true, 'la base de datos es la del servidor'];
    }

    /**
     * De estos archivos, cuáles sigue enlazando alguna fila (lo mismo que sigueEnUso, para
     * muchos a la vez: una consulta por columna). Devuelve [id => true].
     *
     * @param  string[]  $ids
     */
    public static function enUso(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return [];
        }
        $hay = [];
        foreach (self::DOCUMENTOS as [$tabla, $col]) {
            $donde = self::idEn($col) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            foreach (DB::table($tabla)->selectRaw(self::idEn($col) . ' AS id')->whereRaw($donde, $ids)->pluck('id') as $id) {
                $hay[$id] = true;
            }
        }
        foreach (DB::table('documento_anexos')->whereIn('DRIVE_FILE_ID', $ids)->pluck('DRIVE_FILE_ID') as $id) {
            $hay[$id] = true;
        }
        return $hay;
    }

    /** ¿Alguna fila (de cualquier documento, borrada o no) sigue enlazando este archivo? */
    public static function sigueEnUso(string $id): bool
    {
        foreach (self::DOCUMENTOS as [$tabla, $col]) {
            if (DB::table($tabla)->whereRaw(self::idEn($col) . ' = ?', [$id])->exists()) return true;
        }
        return DB::table('documento_anexos')->where('DRIVE_FILE_ID', $id)->exists();
    }

    /**
     * ¿Alguna ficha o el catalogo muestra esta foto? La de una unidad, la de un auxiliar
     * (tambien en la papelera del sistema) o la de un modelo o color del catalogo: el mismo
     * archivo puede ser la de varias. Aparte de sigueEnUso, que cuenta documentos.
     */
    public static function esFotoEnUso(string $id): bool
    {
        return DB::table('equipos')->whereRaw(self::idEn('FOTO_EQUIPO') . ' = ?', [$id])->exists()
            || DB::table('equipos_auxiliares')->whereRaw(self::idEn('FOTO') . ' = ?', [$id])->exists()
            || \App\Models\CaracteristicaModelo::fotoSigueEnUso($id);
    }

    /**
     * ¿Es el PDF de una propuesta de la carga masiva que todavía espera a una persona (por
     * enlazar, sin ficha, otro documento)? Su fila lo nombra solo por DRIVE_ID: si se retira,
     * enlazarlo después pondría en una ficha un archivo de la papelera. Aparte de sigueEnUso
     * porque descartar() pregunta sigueEnUso por ese mismo PDF (y borra su fila antes de
     * retirarlo).
     */
    public static function esPropuestaPendiente(string $id): bool
    {
        return DB::table('verificacion_documento_registro')->where('DRIVE_ID', $id)
            ->where('ORIGEN', \App\Models\VerificacionDocumento::DE_CARGA_MASIVA)
            ->whereIn('ESTADO', \App\Models\VerificacionDocumento::DE_LA_CARGA)->exists();
    }

    /**
     * Cambia el archivo viejo por el nuevo en TODAS las filas que SIGUEN apuntandole —las de
     * equipos o auxiliares borrados incluidas: si se restauran, que abran— y devuelve cuantas
     * cambio. Una fila que se reemplazo entretanto ya no apunta al viejo y no se toca. Las
     * correcciones anexas que corrigen ese archivo (PRINCIPAL_DRIVE_ID) pasan a apuntar al
     * nuevo: la app compara ese ID con el del principal para saber si son del documento
     * vigente. Y la REVISION de ese documento pasa al nuevo (pasarRevisiones). Llamarlo dentro
     * de una transaccion.
     */
    public static function cambiar(string $idViejo, string $idNuevo): int
    {
        $enlace = '/storage/google/' . $idNuevo . '?v=' . time();
        $total = 0;
        foreach (self::DOCUMENTOS as [$tabla, $col]) {
            $valores = [$col => $enlace] + ($tabla === 'documento_anexos'
                ? ['DRIVE_FILE_ID' => $idNuevo]      // la correccion guarda el ID tambien aparte
                : ['updated_at' => now()]);          // documento_anexos no tiene updated_at
            $total += DB::table($tabla)->whereRaw(self::idEn($col) . ' = ?', [$idViejo])->update($valores);
        }
        if ($total > 0) {
            DB::table('documento_anexos')->where('PRINCIPAL_DRIVE_ID', $idViejo)->update(['PRINCIPAL_DRIVE_ID' => $idNuevo]);
            self::pasarRevisiones($idViejo, $idNuevo);
        }
        return $total;
    }

    /**
     * La revision de documentos (verificacion_documento_registro) va atada al ARCHIVO, por su
     * DRIVE_ID. Cuando la compresion cambia un PDF por su version comprimida —el MISMO
     * documento—, la revision tiene que irse con el: si no, la lectura de la noche lo toma por
     * un documento nuevo, lo vuelve a leer y, como lo "revisado a mano" tambien se busca por
     * DRIVE_ID, no encuentra esa revision y aplica lo que diga el PDF encima de lo que una
     * persona ya habia decidido (un nombre estandarizado, por ejemplo). Visto el 01-10-2026 con
     * el titulo del equipo 293, comprimido a las 06:00 y revisado a mano a las 08:06.
     *
     * Si el nuevo ya tiene su propia revision para ese mismo equipo/auxiliar y tipo, manda esa
     * (es mas reciente) y la vieja se queda donde esta: la tabla no admite dos del mismo archivo.
     * No toca updated_at: es "cuando se leyo", y lo usa la cola de lectura. Las de la carga
     * masiva guardan el enlace del PDF en su PROPUESTA (y la buscan por el): tambien se cambia.
     */
    public static function pasarRevisiones(string $idViejo, string $idNuevo): int
    {
        $clave = fn ($r) => $r->ID_EQUIPO . '|' . $r->ID_AUXILIAR . '|' . $r->TIPO;
        $tabla = 'verificacion_documento_registro';
        $yaTienen = DB::table($tabla)->where('DRIVE_ID', $idNuevo)
            ->get(['ID_EQUIPO', 'ID_AUXILIAR', 'TIPO'])->map($clave)->flip();

        $pasadas = 0;
        foreach (DB::table($tabla)->where('DRIVE_ID', $idViejo)->get(['ID_REGISTRO', 'ID_EQUIPO', 'ID_AUXILIAR', 'TIPO', 'PROPUESTA']) as $r) {
            if (isset($yaTienen[$clave($r)])) continue;
            $valores = ['DRIVE_ID' => $idNuevo];
            if (($propuesta = self::propuestaConEnlace($r->PROPUESTA, $idViejo, $idNuevo)) !== null) {
                $valores['PROPUESTA'] = $propuesta;
            }
            $pasadas += DB::table($tabla)->where('ID_REGISTRO', $r->ID_REGISTRO)->update($valores);
        }
        return $pasadas;
    }

    /**
     * La PROPUESTA (JSON) de una revision de la carga masiva con su enlace cambiado del archivo
     * viejo al nuevo, o null si no tiene enlace a ese archivo (no hay nada que escribir).
     */
    public static function propuestaConEnlace(?string $json, string $idViejo, string $idNuevo): ?string
    {
        $propuesta = $json ? json_decode($json, true) : null;
        $link = $propuesta['link'] ?? null;
        if (!is_string($link) || !str_contains($link, '/storage/google/' . $idViejo)) return null;

        $propuesta['link'] = str_replace('/storage/google/' . $idViejo, '/storage/google/' . $idNuevo, $link);
        return json_encode($propuesta);
    }

    /** SQL del ID de Drive dentro de un enlace "/storage/google/{id}?v=...". */
    public static function idEn(string $col): string
    {
        return "SUBSTRING_INDEX(SUBSTRING_INDEX($col, '/storage/google/', -1), '?', 1)";
    }
}
