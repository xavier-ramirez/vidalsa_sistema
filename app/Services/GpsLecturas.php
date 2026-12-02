<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Velocidad promedio de los equipos con GPS (pedido del cliente, 02-12-2026).
 *
 * GPS51 no la da por el enlace compartido (su historial pide la cuenta de la empresa), así que la
 * saca el sistema: el servidor lee el kilometraje de cada GPS a las HORAS de abajo (gps:lecturas,
 * routes/console.php) y el promedio del día es
 *
 *     km recorridos entre la primera y la última lectura del día ÷ horas entre esas dos lecturas.
 *
 * Es el promedio de la JORNADA, paradas incluidas: un equipo que estuvo parado da 0 km/h, también
 * si su GPS se durmió (con el motor apagado muchos dejan de reportar, y su kilometraje sigue siendo
 * el bueno). Si la última lectura del día trae una señal de más de SENAL_MAX_HORAS, se avisa
 * ("GPS sin señal desde…"): puede ser un equipo parado o un GPS que no está reportando.
 */
class GpsLecturas
{
    /** Horas (de Venezuela) a las que el servidor lee los GPS: 4 veces entre las 7 a.m. y las 4 p.m. */
    public const HORAS = [7, 10, 13, 16];

    /** Lecturas que se guardan, en días. */
    public const DIAS = 30;

    /** Señal más vieja que esto en la última lectura del día = se avisa "sin señal desde…". */
    public const SENAL_MAX_HORAS = 6;

    /** Lo mínimo entre la primera y la última lectura del día para dar un promedio. */
    public const MIN_HORAS = 2;

    /** Días hacia atrás en que se busca el último día con promedio. */
    private const DIAS_BUSQUEDA = 7;

    /** Versión del promedio guardado: sube con cada tanda de lecturas nuevas (ver claveCache()). */
    private const CLAVE_VERSION = 'gps_promedios_version';

    /** Guarda una lectura por equipo: [ID_EQUIPO => posición normalizada de Gps51Service]. */
    public static function guardar(array $posiciones, ?Carbon $ahora = null): int
    {
        $ahora = $ahora ?: now();
        $filas = [];
        foreach ($posiciones as $id => $p) {
            if (empty($p['ok']) || !isset($p['km_total']) || $p['km_total'] <= 0) {
                continue;
            }
            $filas[] = [
                'ID_EQUIPO' => (int) $id,
                'KM'        => $p['km_total'],
                'SENAL'     => !empty($p['ultima_senal']) ? Carbon::createFromTimestampMs($p['ultima_senal'])->setTimezone(config('app.timezone')) : null,
                'LEIDO_EN'  => $ahora,
            ];
        }
        if ($filas) {
            DB::table('gps_lecturas')->insert($filas);
            self::nuevaVersion();
        }

        return count($filas);
    }

    /** Borra las lecturas de más de DIAS días. */
    public static function limpiar(?Carbon $ahora = null): int
    {
        return DB::table('gps_lecturas')->where('LEIDO_EN', '<', ($ahora ?: now())->copy()->subDays(self::DIAS))->delete();
    }

    /**
     * El promedio del último día que lo tenga (hoy, si ya hay dos lecturas con MIN_HORAS entre
     * ellas), por equipo. Los equipos sin promedio no salen. Sin $ahora sale de la caché (ver
     * claveCache()): el mapa lo pide en cada refresco y solo cambia 4 veces al día. Sin la tabla
     * (el código llegó antes que la migración, o la base se cambió por una copia sin ella) no hay
     * promedio, pero tampoco un error: el mapa y la ficha siguen funcionando.
     *
     * @param  int[]  $ids
     * @return array<int, array{kmh: float, km: float, dia: string, desde: string, hasta: string, sin_senal_desde: ?string}>
     */
    public static function promedios(array $ids, ?Carbon $ahora = null): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
        if (!$ids) {
            return [];
        }
        try {
            $todos = $ahora
                ? self::calcular($ahora)
                : Cache::remember(self::claveCache(), 3 * 3600, fn () => self::calcular(now()));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '42S02' || ($e->errorInfo[1] ?? null) === 1146) {   // la tabla no existe
                return [];
            }
            throw $e;
        }

        return array_intersect_key($todos, array_flip($ids));
    }

    /**
     * Con la fecha ("hoy"/"ayer" cambian a medianoche) y la VERSIÓN, que sube con cada tanda de
     * lecturas. No se borra la clave: si el mapa estaba calculando mientras llegaban lecturas, su
     * resultado viejo se guardaría DESPUÉS del borrado y quedaría horas. Con la versión, ese
     * resultado cae en la clave de antes, que ya nadie lee.
     */
    private static function claveCache(): string
    {
        return 'gps_promedios_' . now()->toDateString() . '_v' . (int) Cache::get(self::CLAVE_VERSION, 0);
    }

    /** Lecturas nuevas: el promedio guardado deja de valer. Solo escribe gps:lecturas (una a la vez). */
    private static function nuevaVersion(): void
    {
        Cache::forever(self::CLAVE_VERSION, (int) Cache::get(self::CLAVE_VERSION, 0) + 1);
    }

    /** El promedio de TODOS los equipos con lecturas (ver promedios()). */
    private static function calcular(Carbon $ahora): array
    {
        $filas = DB::table('gps_lecturas')
            ->where('LEIDO_EN', '>=', $ahora->copy()->startOfDay()->subDays(self::DIAS_BUSQUEDA))
            ->where('LEIDO_EN', '<=', $ahora)
            ->orderBy('LEIDO_EN')
            ->get(['ID_EQUIPO', 'KM', 'SENAL', 'LEIDO_EN']);

        // equipo → día → lecturas, en orden. El día sale del texto de la fecha (sin Carbon por fila).
        $porDia = [];
        foreach ($filas as $f) {
            $porDia[(int) $f->ID_EQUIPO][substr($f->LEIDO_EN, 0, 10)][] = $f;
        }

        $hoy = $ahora->toDateString();
        $ayer = $ahora->copy()->subDay()->toDateString();
        $out = [];
        foreach ($porDia as $id => $dias) {
            krsort($dias);   // del más reciente al más viejo
            foreach ($dias as $dia => $lecturas) {
                $a = $lecturas[0];
                $b = $lecturas[count($lecturas) - 1];
                $t0 = Carbon::parse($a->LEIDO_EN);
                $t1 = Carbon::parse($b->LEIDO_EN);
                $horas = $t0->diffInSeconds($t1) / 3600;
                $km = (float) $b->KM - (float) $a->KM;
                // El kilometraje no baja: si baja, el GPS se reinició o se cambió y ese día no sirve.
                if ($horas < self::MIN_HORAS || $km < 0) {
                    continue;
                }
                $senal = $b->SENAL ? Carbon::parse($b->SENAL) : null;
                $out[$id] = [
                    'kmh'   => round($km / $horas, 1),
                    'km'    => round($km, 1),
                    'dia'   => $dia === $hoy ? 'hoy' : ($dia === $ayer ? 'ayer' : Carbon::parse($dia)->format('d/m')),
                    'desde' => $t0->format('G:i'),
                    'hasta' => $t1->format('G:i'),
                    'sin_senal_desde' => $senal && $senal->lt($t1->copy()->subHours(self::SENAL_MAX_HORAS))
                        ? $senal->format('d/m G:i') : null,
                ];
                break;
            }
        }

        return $out;
    }
}
