<?php

namespace App\Support;

use App\Http\Controllers\HistorialDocumentosController;
use App\Models\DocumentoAnexo;
use App\Models\Falla;
use App\Models\VerificacionDocumento;
use App\Services\GoogleDriveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Lo que un equipo o un auxiliar deja en otras tablas sin llave foránea, y sus archivos.
 * Lo usan los dos borrados definitivos (EquipoController::forceDeleteEquipo y
 * EquipoAuxiliarController::forceDeleteAuxiliar), para que los dos se lleven lo mismo.
 * Lo que sí tiene llave foránea (documentación, anexos, responsable, consumibles…) lo
 * resuelve la base sola.
 */
final class RastroDelActivo
{
    /** Tablas con una columna para el equipo y otra para el auxiliar. */
    private const HISTORIAL = ['equipo_audit_log', 'movilizacion_historial', 'verificacion_documento_registro'];

    /**
     * ¿Otra fila de $tabla (también en la papelera) enlaza la misma foto? Se compara el ARCHIVO
     * (el id de Drive), no el enlace entero: dos fichas guardadas en momentos distintos llevan
     * otro ?v=. EnlacesDocumentos::sigueEnUso no mira las columnas de fotos.
     */
    public static function fotoCompartida(string $tabla, string $col, string $pk, int $id, ?string $link): bool
    {
        if (!$link) return false;
        $otras = DB::table($tabla)->where($pk, '!=', $id);
        $driveId = DocumentoAnexo::driveIdDeLink($link);
        return $driveId
            ? $otras->whereRaw(EnlacesDocumentos::idEn($col) . ' = ?', [$driveId])->exists()
            : $otras->where($col, $link)->exists();
    }

    /**
     * Borra los reportes de falla (también los archivados) con su auditoría, la bitácora, las
     * movilizaciones y las verificaciones de documentos del activo (las propuestas de la carga
     * masiva que esperan a una persona solo se sueltan de él). Va DENTRO de la
     * transacción del borrado. Una fila que también nombra al otro tipo de activo no se borra:
     * solo pierde la referencia a este.
     *
     * @param  'equipo'|'equipo_auxiliar'  $tipo  El ACTIVO_TIPO de fallas.
     */
    public static function borrar(string $tipo, int $id): void
    {
        [$col, $otra] = $tipo === 'equipo' ? ['ID_EQUIPO', 'ID_AUXILIAR'] : ['ID_AUXILIAR', 'ID_EQUIPO'];

        // Igual que FallaController::destroy: el reporte y su auditoría, sin rastro.
        $fallas = Falla::withTrashed()->where('ACTIVO_TIPO', $tipo)->where('ACTIVO_ID', $id);
        $ids = (clone $fallas)->pluck('ID_FALLA');
        if ($ids->isNotEmpty()) {
            DB::table('fallas_audit_log')->whereIn('ID_FALLA', $ids)->delete();
            $fallas->forceDelete();
        }

        // Una propuesta de la carga masiva que todavía espera a una persona no se borra: se queda
        // en Revisión de documentos sin esta ficha, para descartarla (y que su PDF salga de
        // Drive) o enlazarla a otra. Borrarla dejaba el PDF en Drive sin nada que lo nombre.
        DB::table('verificacion_documento_registro')->where($col, $id)
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->whereIn('ESTADO', VerificacionDocumento::DE_LA_CARGA)->update([$col => null]);

        $bitacora = 0;
        foreach (self::HISTORIAL as $tabla) {
            $n = DB::table($tabla)->where($col, $id)->whereNull($otra)->delete();
            $n += DB::table($tabla)->where($col, $id)->update([$col => null]);
            if ($tabla === 'equipo_audit_log') $bitacora = $n;
        }
        // La tabla llega con la migración 2026_12_02 (en el servidor la corre el despliegue; una
        // base local atrasada no debe impedir el borrado).
        if ($tipo === 'equipo' && Schema::hasTable('gps_lecturas')) {
            DB::table('gps_lecturas')->where('ID_EQUIPO', $id)->delete();
        }

        // Un borrado en masa no dispara EquipoAuditLog::deleted: el historial de documentos
        // se sirve de una caché versionada y seguiría mostrando esas filas. Tras el commit: si
        // no, alguien que abra el historial en medio la rearma con las filas aún vivas.
        if ($bitacora) DB::afterCommit(fn () => HistorialDocumentosController::bumpDataVersion());
    }

    /**
     * Retira los archivos de un activo ya borrado, DESPUÉS de responder. Los de Drive pasan
     * por DeleteGoogleDriveFile, que no toca un archivo que otra fila siga enlazando (un
     * RACDA o un título compartido por varias unidades) ni nada desde el PC de desarrollo,
     * que comparte el Drive del servidor. Va FUERA de la transacción: un fallo de Drive no
     * revierte el borrado.
     *
     * @param  array<int, ?string>  $links
     */
    public static function olvidarArchivos(array $links): void
    {
        foreach (array_unique(array_filter($links)) as $link) {
            if ($fileId = DocumentoAnexo::driveIdDeLink($link)) {
                GoogleDriveService::borrarTrasResponder($fileId);
            } elseif (str_starts_with($link, '/storage/')) {
                $ruta = (string) parse_url($link, PHP_URL_PATH);
                Storage::disk('public')->delete(ltrim(substr($ruta, strlen('/storage/')), '/'));
            }
        }
    }
}
