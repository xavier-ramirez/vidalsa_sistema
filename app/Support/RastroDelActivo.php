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
            : $otras->whereRaw("SUBSTRING_INDEX($col, '?', 1) = ?", [strtok($link, '?')])->exists();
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

        self::soltarDePropuestas($tipo === 'equipo_auxiliar', $id, $col);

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
     * Una propuesta de la carga masiva que todavía espera a una persona no se borra con el
     * activo: se queda en Revisión de documentos SIN él, para descartarla (y que su PDF salga de
     * Drive) o enlazarla a otra ficha. Borrarla dejaba el PDF en Drive sin nada que lo nombre;
     * dejarle el activo en su lista, un reintento cada hora contra una ficha que no existe.
     *   · De una sola unidad: queda «Sin ficha».
     *   · De varias (RACDA, póliza o ROTC de flota): esa unidad pasa a las que «faltan», con su
     *     código y, de un ROTC, su parte: se ata a otra ficha como cualquier falta (atarFalta).
     *     Sin ninguna otra ficha en su lista, también «Sin ficha».
     *   · De un BL solo se suelta la columna: sus unidades son las del embarque.
     * La columna de la fila se vacía (no pasa a la siguiente ficha: chocaría con la llave única
     * de una lectura de la noche del mismo PDF).
     */
    private static function soltarDePropuestas(bool $esAuxiliar, int $id, string $col): void
    {
        $esEste = fn ($f) => (int) ($f['id'] ?? 0) === $id && !empty($f['auxiliar']) === $esAuxiliar;
        VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->whereIn('ESTADO', VerificacionDocumento::DE_LA_CARGA)->get()
            ->each(function (VerificacionDocumento $fila) use ($esEste, $id, $col) {
                $p = $fila->PROPUESTA ?? [];
                $suyas = array_values(array_filter($p['equipos'] ?? [], $esEste));
                if (!$suyas && (int) $fila->$col !== $id) return;

                $cambios = (int) $fila->$col === $id ? [$col => null] : [];
                if ($suyas && ($p['tipo'] ?? null) !== \App\Services\CargaMasivaDocumentos::EMBARQUE) {
                    $deVarias = isset($p['faltan']) || count($p['equipos']) > 1 || !empty($p['flota_rotc']);
                    $p['equipos'] = array_values(array_filter($p['equipos'], fn ($f) => !$esEste($f)));
                    if ($deVarias) {
                        foreach ($suyas as $f) {
                            $porPlaca = str_starts_with((string) ($f['coincide_por'] ?? ''), 'la placa');
                            $codigo = $porPlaca ? ($f['placa'] ?? null) : (($f['serial'] ?? null) ?: ($f['placa'] ?? null));
                            if ($codigo) $p['faltan'][] = ['codigo' => (string) $codigo] + (isset($f['rotc']) ? ['rotc' => $f['rotc']] : []);
                        }
                    }
                    $cambios['PROPUESTA'] = $p;
                    if (!$p['equipos']) {
                        $cambios['ESTADO'] = VerificacionDocumento::SIN_FICHA;
                        $cambios += ['ID_EQUIPO' => null, 'ID_AUXILIAR' => null];
                    }
                    $cambios['MOTIVO'] = VerificacionDocumento::motivoQueCabe(
                        'Su ' . ($col === 'ID_AUXILIAR' ? 'auxiliar' : 'equipo') . ' se eliminó del sistema: enlázalo a otra ficha o descártalo.');
                }
                $fila->update($cambios);
            });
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
