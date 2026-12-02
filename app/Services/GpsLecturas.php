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

    /** El promedio de todos los equipos, guardado (ver promedios()). */
    private const CLAVE_CACHE = 'gps_promedios';

    /** Cuánto vale lo guardado: las lecturas nuevas tardan esto como mucho en verse. */
    private const CACHE_SEG = 300;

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
     * ellas), por equipo. Los equipos sin promedio no salen. Sin $ahora sale de la caché (CACHE_SEG):
     * el mapa lo pide en cada refresco y solo cambia 4 veces al día. Sin la tabla no hay promedio,
     * pero tampoco un error (ver calcularSinTabla()): el mapa y la ficha siguen funcionando.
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
        if ($ahora) {
            $todos = self::calcularSinTabla($ahora);
        } else {
            // UNA sola entrada que se reescribe, con el día dentro ("hoy"/"ayer" cambian a
            // medianoche). Dura CACHE_SEG: una lectura nueva tarda eso como mucho en verse, sin
            // versiones ni borrados que puedan pisarse si el mapa calcula mientras llegan lecturas.
            $hoy = now()->toDateString();
            $guardado = Cache::get(self::CLAVE_CACHE);
            if (is_array($guardado) && ($guardado['dia'] ?? null) === $hoy) {
                $todos = $guardado['datos'];
            } else {
                $todos = self::calcularSinTabla(now());
                Cache::put(self::CLAVE_CACHE, ['dia' => $hoy, 'datos' => $todos], self::CACHE_SEG);
            }
        }

        return array_intersect_key($todos, array_flip($ids));
    }

    /**
     * calcular() que, si gps_lecturas no existe (el código llegó antes que la migración, o la base
     * se cambió por una copia sin ella), da "sin promedio" en vez de un error. Cualquier otro error
     * de la base sale como siempre.
     */
    private static function calcularSinTabla(Carbon $ahora): array
    {
        try {
            return self::calcular($ahora);
        } catch (QueryException $e) {
            if (self::faltaLaTabla($e)) {
                return [];
            }
            throw $e;
        }
    }

    /**
     * ¿El error es que gps_lecturas no existe? Mira el mensaje de la BASE (no el de Laravel, que
     * lleva la consulta y por eso siempre nombra la tabla): que diga que falta una tabla y que esa
     * tabla sea gps_lecturas. Así otra tabla que falte, o un "no existe" de otra cosa, no se esconde.
     */
    public static function faltaLaTabla(QueryException $e): bool
    {
        $motor = (string) ($e->errorInfo[2] ?? ($e->getPrevious() ? $e->getPrevious()->getMessage() : ''));
        $codigoDeTabla = ($e->errorInfo[0] ?? null) === '42S02' || (string) ($e->errorInfo[1] ?? '') === '1146'
            || stripos($motor, 'no such table') !== false;

        return $codigoDeTabla && str_contains($motor, 'gps_lecturas');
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
