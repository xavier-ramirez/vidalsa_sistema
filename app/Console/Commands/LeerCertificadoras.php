<?php

namespace App\Console\Commands;

use App\Services\LectorDocumentoPdf;
use App\Support\Certificadoras;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pone en cada certificado la EMPRESA CERTIFICADORA, leyendola de su PDF.
 *
 * Equipos: documentacion.CERTIFICADORA (certificado = LINK_DOC_ADICIONAL).
 * Auxiliares: equipos_auxiliares.CERTIFICADORA (LINK_CERTIFICADO).
 *
 * Corre de noche en la MISMA franja que la lectura de titulos y polizas
 * (VerificarDocumentos::HORARIO, ver routes/console.php), con el mismo OCR de Drive
 * (LectorDocumentoPdf::texto: copia temporal como Documento de Google, exporta el texto y
 * borra la copia; el PDF no se toca). Cada certificado se lee UNA vez: CERTIFICADORA_DE guarda
 * de que archivo salio, y solo se vuelve a leer si se carga otro PDF.
 *
 * Si Drive no saca texto se reintenta otras noches; a las Certificadoras::INTENTOS queda
 * "NO SE PUDO LEER" para que lo mire una persona.
 *
 *   php artisan docs:leer-certificadoras               10 certificados que falten
 *   php artisan docs:leer-certificadoras --lote=50
 *   php artisan docs:leer-certificadoras --solo-ver    lee y muestra, sin escribir nada
 */
class LeerCertificadoras extends Command
{
    protected $signature = 'docs:leer-certificadoras
                            {--lote=10 : Cuantos certificados leer en esta pasada}
                            {--solo-ver : Leer y mostrar el resultado, sin escribir en la base}';

    protected $description = 'Lee de cada certificado cargado la empresa que lo emitio (empresa certificadora).';

    public function handle(LectorDocumentoPdf $lector): int
    {
        $soloVer = (bool) $this->option('solo-ver');

        if (!$soloVer && ($quitadas = Certificadoras::sinCertificado(true)) > 0) {
            $this->line("Sin certificado: se quito la certificadora de $quitadas ficha(s).");
        }

        // Lo que esta noche ya fallo no se repite cada minuto: espera a la noche siguiente.
        $lote = max(1, (int) $this->option('lote'));
        $pendientes = array_slice(array_values(array_filter(
            Certificadoras::pendientes($lote + 300),
            fn ($p) => !Cache::has('certificadora_fallo_' . $p['drive'])
        )), 0, $lote);
        if ($pendientes === []) {
            $this->info('No hay certificados por leer.');
            return self::SUCCESS;
        }

        foreach ($pendientes as $p) {
            $quien = ($p['tabla'] === 'documentacion' ? 'Equipo #' : 'Auxiliar #') . $p['id'];
            try {
                $empresa = Certificadoras::detectar($lector->texto($p['drive']));
            } catch (\Throwable $e) {
                // Drive caido, archivo borrado...: se reintenta otra noche, contando el intento.
                Log::warning("leer-certificadoras: $quien ({$p['drive']}): " . $e->getMessage());
                $empresa = null;
            }

            if ($empresa === null) {
                $clave = 'certificadora_intentos_' . $p['drive'];
                $intentos = (int) Cache::get($clave, 0) + 1;
                if ($intentos < Certificadoras::INTENTOS) {
                    if (!$soloVer) {
                        Cache::put($clave, $intentos, now()->addDays(30));
                        Cache::put('certificadora_fallo_' . $p['drive'], 1, now()->addHours(14));
                    }
                    $this->warn("$quien: no se pudo leer (intento $intentos de " . Certificadoras::INTENTOS . ').');
                    continue;
                }
                $empresa = Certificadoras::ILEGIBLE;
                if (!$soloVer) Cache::forget($clave);
            }

            $this->line("$quien: $empresa");
            if ($soloVer) continue;

            // Sin tocar updated_at: no es una edicion de la ficha (la verificacion de documentos
            // usa esa fecha para saber si alguien la cambio a mano despues de leerla).
            DB::table($p['tabla'])->where($p['clave'], $p['id'])->update([
                'CERTIFICADORA'    => $empresa,
                'CERTIFICADORA_DE' => $p['drive'],
            ]);
        }

        return self::SUCCESS;
    }
}
