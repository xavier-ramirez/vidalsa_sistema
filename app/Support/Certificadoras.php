<?php

namespace App\Support;

use App\Support\EnlacesDocumentos;
use Illuminate\Support\Facades\DB;

/**
 * La empresa que emitio un certificado, sacada del TEXTO de su PDF (el OCR de Drive, ver
 * App\Services\LectorDocumentoPdf::texto). La usa de noche docs:leer-certificadoras.
 *
 * Reglas medidas el 13-12-2026 con los 134 certificados del servidor (todos salieron con una
 * de estas). Se comparan sin espacios ni acentos, porque el escaneo pega las palabras
 * ("QA/QCINTERNATIONALSERVICES") y no siempre trae los acentos. El ORDEN importa:
 *
 *  1. La autorizacion de circulacion del INTT (carga ancha y larga) NO es un certificado,
 *     pero hay chutos que la tienen cargada en su lugar: se dice asi, para que se vea.
 *  2. WESECA antes que Exactitud: comparten inspector y sus hojas pueden nombrarse entre si.
 *  3. QA/QC antes que Exactitud: los certificados de QA/QC traen anexos con el logo de
 *     Exactitud (calibracion de sus instrumentos). Sus numeros IEIZ-MAT / IEMT-MAT y el
 *     registro NFIS-2024 son solo suyos.
 */
class Certificadoras
{
    public const INTT      = 'INTT - AUTORIZACIÓN DE CIRCULACIÓN (NO ES CERTIFICADO)';
    public const WESECA    = 'WESECA DEL CARIBE, C.A.';
    public const QAQC      = 'QA/QC INTERNATIONAL SERVICES, C.A.';
    public const EXACTITUD = 'CALIBRACIÓN, PRECISIÓN Y EXACTITUD DM, C.A.';

    /** Se leyo bien, pero no es de ninguna certificadora conocida: hay que mirarlo a mano. */
    public const NO_IDENTIFICADA = 'NO IDENTIFICADA';

    /** Drive no saco texto despues de INTENTOS noches: escaneo ilegible. */
    public const ILEGIBLE = 'NO SE PUDO LEER';

    /** Noches que se reintenta un PDF del que Drive no saca texto. */
    public const INTENTOS = 3;

    /** Menos que esto (sin espacios) es que Drive no reconocio el escaneo. */
    public const TEXTO_MINIMO = 40;

    /** [empresa => patrones], en el orden en que se prueban. */
    private const REGLAS = [
        self::INTT      => ['AUTORIZACIONPARALACIRCULACION', 'ANCHI-?LARGA', 'CARGAANCHAYLARGA'],
        self::WESECA    => ['WESECA'],
        self::QAQC      => ['QA\/?QCINTERNATIONAL', 'INTERNATIONALSERVICES', 'QAQCINTERNATIONALSERVICES\.COM',
                            '31116210', 'IE[IM][ZT]-?MAT-?\d', 'NFIS-?2024'],
        // El logo sale "CALIBRACION·PRECISION·DM" con separadores que el escaneo lee como «, · o ,
        self::EXACTITUD => ['EXACTITUD', 'CALIBRACION[^A-Z0-9]{0,3}(Y[^A-Z0-9]{0,2})?PRECISION', '29575643', 'SENCAMERJ-?5305'],
    ];

    /** La empresa, o null si el texto no alcanza para decirlo (vacio o muy corto). */
    public static function detectar(?string $texto): ?string
    {
        $plano = self::plano((string) $texto);
        if (mb_strlen($plano) < self::TEXTO_MINIMO) return null;

        foreach (self::REGLAS as $empresa => $patrones) {
            foreach ($patrones as $p) {
                if (preg_match('/' . $p . '/u', $plano)) return $empresa;
            }
        }
        return self::NO_IDENTIFICADA;
    }

    /** Mayusculas, sin acentos ni espacios. */
    public static function plano(string $texto): string
    {
        $t = mb_strtoupper($texto, 'UTF-8');
        $t = strtr($t, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);
        return preg_replace('/\s+/u', '', $t);
    }

    /**
     * Los certificados que toca leer: con PDF y sin certificadora de ESE PDF (nunca leidos,
     * o se cargo otro despues). [['tabla','clave','id','drive'], ...]. Los equipos y
     * auxiliares borrados no se leen.
     */
    public static function pendientes(int $limite): array
    {
        $idEq  = EnlacesDocumentos::idEn('d.LINK_DOC_ADICIONAL');
        $idAux = EnlacesDocumentos::idEn('a.LINK_CERTIFICADO');

        $equipos = DB::table('documentacion as d')
            ->join('equipos as e', 'e.ID_EQUIPO', '=', 'd.ID_EQUIPO')
            ->whereNull('e.deleted_at')
            ->where('d.LINK_DOC_ADICIONAL', 'like', '%/storage/google/%')
            ->where(fn ($q) => $q->whereNull('d.CERTIFICADORA_DE')->orWhereRaw("d.CERTIFICADORA_DE <> $idEq"))
            ->orderBy('d.ID_EQUIPO')
            ->limit($limite)
            ->get(['d.ID_EQUIPO as id', DB::raw("$idEq as drive")])
            ->map(fn ($r) => ['tabla' => 'documentacion', 'clave' => 'ID_EQUIPO', 'id' => $r->id, 'drive' => $r->drive])
            ->all();

        $quedan = $limite - count($equipos);
        if ($quedan <= 0) return $equipos;

        $auxiliares = DB::table('equipos_auxiliares as a')
            ->whereNull('a.deleted_at')
            ->where('a.LINK_CERTIFICADO', 'like', '%/storage/google/%')
            ->where(fn ($q) => $q->whereNull('a.CERTIFICADORA_DE')->orWhereRaw("a.CERTIFICADORA_DE <> $idAux"))
            ->orderBy('a.ID_AUXILIAR')
            ->limit($quedan)
            ->get(['a.ID_AUXILIAR as id', DB::raw("$idAux as drive")])
            ->map(fn ($r) => ['tabla' => 'equipos_auxiliares', 'clave' => 'ID_AUXILIAR', 'id' => $r->id, 'drive' => $r->drive])
            ->all();

        return array_merge($equipos, $auxiliares);
    }

    /**
     * La empresa que se puede mostrar o filtrar: solo si se leyó del PDF que el certificado tiene
     * AHORA (CERTIFICADORA_DE = id de Drive del enlace). Si cambiaron el PDF durante el día, null
     * hasta que la tarea de la noche lea el nuevo (no se muestra la empresa del PDF viejo).
     */
    public static function delEnlaceActual(?string $link, ?string $leidaDe, ?string $empresa): ?string
    {
        if ($empresa === null || $empresa === '' || $link === null || ! str_contains($link, '/storage/google/')) {
            return null;
        }
        $id = explode('?', substr($link, strrpos($link, '/storage/google/') + 16))[0];

        return $id !== '' && $id === $leidaDe ? $empresa : null;
    }

    /** ¿Queda algo que leer? Barato: lo pregunta el programador cada minuto de la franja. */
    public static function hayTrabajo(): bool
    {
        // Sin los que ya fallaron esta noche, como el comando (LeerCertificadoras): si no, un solo
        // certificado ilegible lanzaba el comando cada minuto de la franja para nada.
        foreach (self::pendientes(301) as $p) {
            if (! \Illuminate\Support\Facades\Cache::has('certificadora_fallo_' . $p['drive'])) return true;
        }
        return self::sinCertificado() > 0;
    }

    /**
     * Si se quito el certificado (enlace vacio), la certificadora ya no aplica: se borra.
     * Devuelve cuantas filas tenian una certificadora huerfana (con $limpiar = false solo cuenta).
     */
    public static function sinCertificado(bool $limpiar = false): int
    {
        $n = 0;
        foreach ([['documentacion', 'LINK_DOC_ADICIONAL'], ['equipos_auxiliares', 'LINK_CERTIFICADO']] as [$tabla, $link]) {
            $q = DB::table($tabla)->whereNotNull('CERTIFICADORA_DE')
                ->where(fn ($w) => $w->whereNull($link)->orWhere($link, ''));
            $n += $limpiar ? $q->update(['CERTIFICADORA' => null, 'CERTIFICADORA_DE' => null]) : $q->count();
        }
        return $n;
    }
}
