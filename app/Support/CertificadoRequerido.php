<?php

namespace App\Support;

/**
 * Qué tipos LLEVAN certificado de una certificadora (Exactitud, QA/QC…) y cuáles no.
 * Decidido con el usuario el 13-12-2026 según SIHO (PDVSA SI-S-04) e izamiento de cargas
 * (PDVSA PI-15-02-01): los de izaje, la maquinaria pesada que se certifica por contrato y los
 * que él agregó (máquina de soldar, mini shower). Lo demás (camionetas, volteos, chutos —sus
 * «certificados» son permisos INTT—, bateas, containers, luminarias…) NO lleva: no cuenta en
 * «sin certificado» ni da alertas de certificado.
 *
 * Pendientes de decidir y dudosos (consultar a SIHO) van fuera hasta que se decida: mototraílla,
 * compactadora, hidrojet, planta eléctrica, tanque de combustible, compresor, camión cisterna…
 *
 * Una sola lista para todo el sistema: el filtro «Certificado» de Equipos (copia local, por el
 * catálogo de tipos), las alertas de certificados y el Excel de equipos.
 */
final class CertificadoRequerido
{
    /** Nombres de tipo_equipos (se comparan sin mayúsculas, acentos ni espacios dobles). */
    public const TIPOS_EQUIPO = [
        // Izaje
        'CAMION GRUA', 'GRUA REMOLQUE', 'GRUA DE TERCEROS',
        'CAMION CON BRAZO 4 TON', 'CAMION CON BRAZO 6 TON', 'CHUTO CON BRAZO 16 TON',
        'BRAZO HIDRAULICO', 'PLATAFORMA / BRAZO HIDRAULICO', 'CAMION PLATAF/B HIDRAULICO',
        'CAMION ELEVADOR 8 TON', 'CAMION ELEVADOR 12 TON',
        // Maquinaria pesada
        'SIDEBOOM', 'EXCAVADORA', 'MINI EXCAVADORAS', 'RETROEXCAVADORA', 'PAYLOADER',
        'MOTONIVELADORA', 'TRACTOR DE ORUGA', 'VIBROCOMPACTADORA', 'CAMION ARTICULADO',
        'MOTOTRAILLA', 'COMPACTADORA', 'TRACTOR AGRICOLA',   // decidido por el usuario el 13-12-2026
        // Otros
        'VACUUM', 'MINI SHOWER', 'DRAGA',   // draga: decidido por el usuario el 13-12-2026
    ];

    /** Códigos de equipos_auxiliares.TIPO. */
    public const TIPOS_AUXILIAR = ['MAQUINA_DE_SOLDAR', 'MONTACARGA', 'MANLIFT', 'COMPRESOR', 'COMPRESOR_DEL_FLUSHING'];

    public static function tipoEquipo(?string $nombre): bool
    {
        return $nombre !== null && in_array(self::clave($nombre), array_map([self::class, 'clave'], self::TIPOS_EQUIPO), true);
    }

    public static function auxiliar(?string $tipo): bool
    {
        return $tipo !== null && in_array(self::clave(str_replace('_', ' ', $tipo)), array_map(
            fn ($t) => self::clave(str_replace('_', ' ', $t)), self::TIPOS_AUXILIAR), true);
    }

    private static function clave(string $s): string
    {
        $s = mb_strtoupper(trim($s));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);

        return preg_replace('/\s+/', ' ', $s);
    }
}
