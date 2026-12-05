<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeleteGoogleDriveFile implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    protected $fileId;

    /**
     * Create a new job instance.
     *
     * @param string $fileId
     * @return void
     */
    public function __construct($fileId)
    {
        $this->fileId = $fileId;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        if (empty($this->fileId)) {
            return;
        }

        // Las dos reglas de EnlacesDocumentos, justo antes de retirar el archivo. Retirar
        // = mandarlo a la PAPELERA de Drive (enviarAPapelera), nunca borrarlo para siempre:
        // de la papelera se recupera con un clic si alguien reemplazo un documento por error.
        //   · El PC de desarrollo comparte Google Drive con el servidor pero NO la base: alli
        //     no se retira nada. Esa regla la aplica enviarAPapelera, para todos los que llaman.
        //   · Un mismo archivo puede estar enlazado en varias filas (13 auxiliares comparten
        //     el mismo documento de propiedad). Reemplazar el de uno borraba el de todos. Este
        //     job corre DESPUES de guardar la fila nueva (borrarTrasResponder), asi que si
        //     alguna fila lo sigue enlazando, es de otro.
        if (\App\Support\EnlacesDocumentos::sigueEnUso($this->fileId)) {
            \Illuminate\Support\Facades\Log::info("Background Job: NO se retira el archivo de Drive {$this->fileId}: otra fila lo sigue usando.");
            return;
        }
        if (\App\Support\EnlacesDocumentos::esFotoEnUso($this->fileId)) {
            \Illuminate\Support\Facades\Log::info("Background Job: NO se retira el archivo de Drive {$this->fileId}: es la foto de una ficha o del catalogo.");
            return;
        }
        if (\App\Support\EnlacesDocumentos::esPropuestaPendiente($this->fileId)) {
            \Illuminate\Support\Facades\Log::info("Background Job: NO se retira el archivo de Drive {$this->fileId}: espera en Revisión de documentos.");
            return;
        }

        // Ya no es de nadie: fuera su copia local y sus miniaturas (tambien en el PC de
        // desarrollo, donde el archivo de Drive no se toca).
        \App\Services\GoogleDriveService::olvidarCopiaLocal($this->fileId);

        try {
            $driveService = \App\Services\GoogleDriveService::getInstance();
            $driveService->enviarAPapelera($this->fileId);   // anota en el log si lo envió o por qué no
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Background Job Failed: no se pudo enviar a la papelera el archivo {$this->fileId}. Error: " . $e->getMessage());
        }
    }
}
