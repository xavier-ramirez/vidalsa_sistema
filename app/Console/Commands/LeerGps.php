<?php

namespace App\Console\Commands;

use App\Models\Equipo;
use App\Services\Gps51Service;
use App\Services\GpsLecturas;
use Illuminate\Console\Command;

/**
 * Lee el kilometraje de todos los GPS de GPS51 y lo guarda en gps_lecturas, de donde sale la
 * velocidad promedio de la ficha (ver GpsLecturas). Lo corre el programador a las
 * GpsLecturas::HORAS (routes/console.php); a mano: `php artisan gps:lecturas`.
 * Pide en tandas de Gps51Service::LOTE, como el mapa: GPS51 rechaza las ráfagas.
 */
class LeerGps extends Command
{
    protected $signature = 'gps:lecturas {--espera=20 : Segundos entre vueltas para los GPS que no respondieron}';

    protected $description = 'Guarda el kilometraje de cada GPS (para la velocidad promedio de la ficha)';

    /** Vueltas para los GPS que no respondieron (GPS51 ocupado o sin cupo libre: ver conCupo). */
    private const VUELTAS = 3;

    public function handle(): int
    {
        $faltan = Equipo::query()->where('LINK_GPS', 'like', '%gps51%')
            ->get(['ID_EQUIPO', 'LINK_GPS'])
            ->mapWithKeys(fn ($e) => [$e->ID_EQUIPO => Gps51Service::authcode($e->LINK_GPS)])
            ->filter()
            ->all();
        $total = count($faltan);

        $guardadas = 0;
        for ($vuelta = 1; $faltan && $vuelta <= self::VUELTAS; $vuelta++) {
            if ($vuelta > 1) {
                sleep(max(0, (int) $this->option('espera')));
            }
            $sinRespuesta = [];
            foreach (array_chunk($faltan, Gps51Service::LOTE, true) as $tanda) {
                $pos = Gps51Service::posiciones(array_values($tanda));
                $porEquipo = [];
                foreach ($tanda as $id => $ac) {
                    // Sin respuesta (null) se reintenta; con respuesta —aunque sea un enlace
                    // vencido o sin posición— ya está: no va a cambiar en unos segundos.
                    if (!isset($pos[$ac])) {
                        $sinRespuesta[$id] = $ac;
                        continue;
                    }
                    $porEquipo[$id] = $pos[$ac];
                }
                // Con la hora de ESTA tanda: las tandas van una tras otra y pueden tardar minutos.
                $guardadas += GpsLecturas::guardar($porEquipo, now());
            }
            $faltan = $sinRespuesta;
        }
        $borradas = GpsLecturas::limpiar();

        $this->info("GPS: $guardadas lecturas guardadas de $total equipos; $borradas viejas borradas.");
        if ($faltan) {
            $this->warn(count($faltan) . ' GPS no respondieron tras ' . self::VUELTAS . ' vueltas (ID: ' . implode(', ', array_keys($faltan)) . ').');
        }

        return self::SUCCESS;
    }
}
