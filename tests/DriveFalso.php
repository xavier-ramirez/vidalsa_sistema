<?php

namespace Tests;

use App\Services\GoogleDriveService;

/**
 * GoogleDriveService real con la API de Google cambiada por un doble en memoria: corre
 * todo el código propio (uploadFile, subirPdf con su copia local...) y nada sale a la red.
 * Se instala como el singleton que devuelve getInstance(). Usarlo junto a
 * Storage::fake('local'), o las copias locales caerían en el disco de verdad.
 */
class DriveFalso extends GoogleDriveService
{
    /** true = la API falla como si no hubiera red. */
    public bool $caido = false;

    /** Tipo que dice Drive de cualquier archivo que se le pregunte (files->get). */
    public string $mimeDeArchivos = 'application/pdf';

    /** Cuántas veces se pidió bajar un archivo (getStreamById). */
    public int $bajadas = 0;

    private object $api;

    public function __construct()
    {
        $this->api = new class {
            public object $files;

            public function __construct()
            {
                $this->files = new class {
                    public int $creados = 0;
                    public bool $caido = false;
                    public string $mime = 'application/pdf';

                    public function get($id, $opciones)
                    {
                        return new class($this->mime) {
                            public function __construct(private string $mime) {}
                            public function getMimeType() { return $this->mime; }
                            public function getSize() { return 0; }
                        };
                    }

                    /** Lo que se mandó a la papelera (enviarAPapelera usa files->update). */
                    public array $papelera = [];

                    public function update($id, $metadata, $opciones)
                    {
                        if ($this->caido) {
                            throw new \RuntimeException('Drive caído (simulado)');
                        }
                        $this->papelera[] = $id;
                        return (object) ['id' => $id];
                    }

                    public function create($metadata, $opciones)
                    {
                        if ($this->caido) {
                            throw new \RuntimeException('Drive caído (simulado)');
                        }
                        return (object) ['id' => 'falso-' . (++$this->creados)];
                    }
                };
            }
        };
    }

    public static function instalar(): self
    {
        $drive = new self();
        self::ponerSingleton($drive);

        return $drive;
    }

    /** Instala un DriveFalso ya creado (una subclase que anota algo de más, por ejemplo). */
    public static function usar(self $drive): self
    {
        self::ponerSingleton($drive);

        return $drive;
    }

    /** Llamarlo en tearDown: el singleton es estático y contaminaría el resto de tests. */
    public static function quitar(): void
    {
        self::ponerSingleton(null);
    }

    private static function ponerSingleton(?GoogleDriveService $drive): void
    {
        (new \ReflectionProperty(GoogleDriveService::class, 'instance'))->setValue(null, $drive);
    }

    /** Cuántos archivos se han "subido". */
    public function subidos(): int
    {
        return $this->api->files->creados;
    }

    /** Los archivos que se mandaron a la papelera de este Drive de mentira. */
    public function papelera(): array
    {
        return $this->api->files->papelera;
    }

    public function getStreamById($fileId)
    {
        $this->bajadas++;

        return \GuzzleHttp\Psr7\Utils::streamFor('%PDF-1.4 falso');
    }

    public function getDrive()
    {
        $this->api->files->caido = $this->caido;
        $this->api->files->mime = $this->mimeDeArchivos;

        return $this->api;
    }

    public function getRootFolderId()
    {
        return 'carpeta-falsa';
    }
}
