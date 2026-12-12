<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class GoogleDriveService
{
    /**
     * Lo mas que puede pesar un PDF que entre al sistema, en KB. Vale para TODAS las
     * puertas (ficha, visor, auxiliares y carga masiva), porque se mira en
     * comprobarPdfCompleto. Los formularios lo repiten en su validacion para avisar antes
     * de subir, pero quien manda es este.
     */
    public const MAX_PDF_KB = 3000;

    private static $instance = null;
    private $client;
    private $drive;
    private $accessToken;

    private function __construct()
    {
        // Private constructor for singleton
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            // Se cachea SOLO si initialize() termino bien. Antes se asignaba self::$instance
            // antes de inicializar, asi que si el token fallaba (red caida) la excepcion salia
            // pero el singleton quedaba a medias: la siguiente llamada del mismo request
            // devolvia ese objeto sin token, fallando despues con un error sin relacion.
            $instance = new self();
            $instance->initialize();
            self::$instance = $instance;
        }
        return self::$instance;
    }

    private function initialize()
    {
        $this->client = new Client();
        $this->client->setClientId(config('filesystems.disks.google.clientId'));
        $this->client->setClientSecret(config('filesystems.disks.google.clientSecret'));

        // GLOBAL FIX: Apply SSL bypass and timeout to ALL Google Client requests, not just token generation
        // Timeout increased to 120s for very slow internet connections
        $httpClient = new \GuzzleHttp\Client(['timeout' => 120, 'connect_timeout' => 15, 'verify' => false]);
        $this->client->setHttpClient($httpClient);

        // Cache the access token for 55 minutes
        $this->accessToken = Cache::remember('google_drive_access_token', 55 * 60, function () {
            return $this->generateAccessToken();
        });

        $this->client->setAccessToken($this->accessToken);
        $this->drive = new Drive($this->client);
    }

    private function generateAccessToken()
    {
        // Circuit Breaker: If we failed recently, don't try again immediately to prevent page hangs
        if (Cache::has('google_drive_connection_error')) {
            throw new \Exception('Google Drive Service is temporarily unavailable (Circuit Breaker executed).');
        }

        try {
            // Client is already configured in initialize() with the correct HTTP client settings
            $this->client->refreshToken(config('filesystems.disks.google.refreshToken'));
            $token = $this->client->getAccessToken();
            Log::info('Google Drive token generated successfully');
            return $token;
        } catch (\Exception $e) {
            // Activate Circuit Breaker for 5 minutes
            Cache::put('google_drive_connection_error', true, 5 * 60);
            Log::error('Error generating Google Drive token: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getClient()
    {
        // Check if token needs refresh
        if ($this->client->isAccessTokenExpired()) {
            Log::info('Google Drive token expired, refreshing...');
            Cache::forget('google_drive_access_token');
            $this->initialize();
        }
        
        return $this->client;
    }

    /**
     * Contenido de un archivo de Drive como flujo PSR-7 que se va leyendo MIENTRAS llega.
     *
     * Antes se pedia con files->get(alt=media) sin mas, y la libreria de Google baja la
     * respuesta ENTERA a un temporal (php://temp) antes de devolverla: quien leia "por
     * trozos" en realidad leia de un archivo que ya estaba completo. El proxy del visor,
     * que presume de ir mandando cada trozo al navegador segun llega de Drive, no mandaba
     * el primer byte hasta tener el PDF completo — medido: un ROTC de 3,3 MB tardaba 11,6 s
     * en empezar a salir. Con 'stream' => true el cuerpo es la conexion misma y el primer
     * trozo sale en cuanto Drive lo manda.
     *
     * Por eso se arma la peticion en modo diferido (setDefer: la libreria la devuelve sin
     * enviarla) y se envia aparte con el cliente autorizado. Los errores siguen saliendo
     * como excepcion igual que antes: el cliente HTTP de este servicio (initialize) lanza
     * en 4xx/5xx, asi que un archivo borrado da un 404 que el proxy convierte en su
     * pagina de "Documento no disponible".
     */
    public function getStreamById($fileId)
    {
        $drive = $this->getDrive();
        $this->client->setDefer(true);
        try {
            $peticion = $drive->files->get($fileId, [
                'alt' => 'media',
                'supportsAllDrives' => true
            ]);
        } finally {
            // Siempre de vuelta: el cliente es un singleton y en diferido NINGUNA llamada
            // posterior de la peticion llegaria a ejecutarse.
            $this->client->setDefer(false);
        }

        return $this->client->authorize()->send($peticion, ['stream' => true])->getBody();
    }

    /**
     * Get the drive instance
     */
    public function getDrive()
    {
        if ($this->client->isAccessTokenExpired()) {
            $this->getClient(); 
        }
        return $this->drive;
    }

    /**
     * Get the root folder ID from configuration
     */
    public function getRootFolderId()
    {
        return config('filesystems.disks.google.folder') ?: 'root';
    }

    /**
     * Uploads a file using multipart upload optimized for speed.
     */
    public function uploadFile($folderId, $file, $filename, $mimeType)
    {
        try {
            $drive = $this->getDrive();
            $fileMetadata = new \Google\Service\Drive\DriveFile([
                'name' => $filename,
                'parents' => [$folderId]
            ]);

            // Using multipart for speed and compatibility. 
            // We request ONLY the id back to minimize overhead.
            $content = file_get_contents($file->getRealPath());
            
            $driveFile = $drive->files->create($fileMetadata, [
                'data' => $content,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'fields' => 'id',
                'supportsAllDrives' => true
            ]);

            if (!$driveFile || !isset($driveFile->id)) {
                Log::error("Failed to upload to Google Drive: " . $filename);
                return null;
            }

            return $driveFile;
        } catch (\Exception $e) {
            Log::error("Google Drive Upload Error: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Sube un DOCUMENTO PDF (equipos, auxiliares, correcciones) a la carpeta raiz y devuelve
     * el enlace que se guarda en la BD: /storage/google/{id}?v=... (el ?v= rompe la cache
     * del navegador al reemplazar). Lanza si Drive no devuelve un id.
     *
     * Deja ademas la COPIA LOCAL: el documento recien subido se abre en el visor en el acto
     * y, sin ella, el proxy lo volvia a BAJAR ENTERO de Drive —el mismo archivo que se
     * acababa de subir; 6,6 s uno de 1,2 MB, medido— con la barra en "Abriendo vista
     * previa...". Va aqui y no en uploadFile para no llenar el disco con lo que nadie abre
     * al momento (fotos, pdf:subir-masivo). Si el disco falla, la subida vale igual.
     */
    public function subirPdf($archivo, string $nombre, bool $comprobar = true): string
    {
        // Se comprueba que el PDF este ENTERO, pero solo cuando lo sube una persona: ahi sigue
        // delante de la pantalla y puede volver a escanearlo. Una migracion que MUEVE archivos
        // que ya existen pasa $comprobar=false: rechazarlos alli no arregla nada y dejaria el
        // archivo tirado en el sitio viejo.
        //
        // Aqui llegan dos cosas: el UploadedFile de un formulario (sabe su nombre original, que
        // es el que el usuario reconoce) y el Illuminate\Http\File de una migracion, que no.
        if ($comprobar) {
            $rotulo = method_exists($archivo, 'getClientOriginalName')
                ? ($archivo->getClientOriginalName() ?: $nombre)
                : $nombre;
            self::comprobarPdfCompleto($archivo->getRealPath(), $rotulo);
        }
        $driveFile = $this->uploadFile($this->getRootFolderId(), $archivo, $nombre, 'application/pdf');
        if (!$driveFile || !isset($driveFile->id)) {
            throw new \RuntimeException('La subida a Google Drive no retornó un ID válido');
        }

        try {
            Storage::disk('local')->put(self::rutaCopiaLocal($driveFile->id), file_get_contents($archivo->getRealPath()));
        } catch (\Throwable $e) {
            Log::warning('No se guardo la copia local del PDF recien subido ' . $driveFile->id . ': ' . $e->getMessage());
        }

        return '/storage/google/' . $driveFile->id . '?v=' . time();
    }

    /**
     * Borra un archivo de Drive que ya no se usa (documento reemplazado o eliminado)
     * DESPUES de enviar la respuesta. Con QUEUE_CONNECTION=sync, DeleteGoogleDriveFile
     * ::dispatch() corria en linea: el usuario esperaba un viaje mas a Google por algo que
     * no ve. La copia local la olvida el job, y solo si ninguna otra fila enlaza el archivo:
     * olvidarla aqui dejaba sin copia (y sin poder guardarla 2 horas) un RACDA o un titulo
     * que otras fichas siguen usando.
     * Con un documento REEMPLAZADO, llamarlo solo con la fila nueva ya guardada: si algo
     * falla antes, el viejo sigue vivo.
     */
    public static function borrarTrasResponder(string $fileId): void
    {
        \App\Jobs\DeleteGoogleDriveFile::dispatchAfterResponse($fileId);
    }

    /**
     * Un PDF que llego A MEDIAS no entra. Se comprueba ANTES de subirlo, que es el unico
     * momento en que se puede hacer algo: quien lo esta subiendo sigue delante de la pantalla
     * y puede volver a escanearlo.
     *
     * Por que hace falta (visto el 24-09-2026): el ROTC del equipo 23 estaba truncado —3
     * paginas declaradas y el archivo cortado antes del final—. Nadie se entero al subirlo, y
     * despues NADA pudo leerlo: el OCR de Drive saco 68 caracteres de 2.957, y Gemini lo
     * rechaza con "invalid argument". Un documento asi se queda en la ficha aparentando estar
     * bien, y solo se descubre el dia que alguien lo necesita.
     *
     * La comprobacion es la minima que distingue un PDF entero de uno cortado: que empiece por
     * la firma %PDF- y que el marcador de fin %%EOF aparezca cerca del final. Se mira en los
     * ultimos 2 KB y no en el ultimo byte porque hay PDF validos con basura detras (firmas,
     * saltos de linea). Probado contra 13 documentos reales de la flota: pasan los 12 buenos y
     * solo cae el roto.
     */
    public static function comprobarPdfCompleto(?string $ruta, string $nombre): void
    {
        // SIN minimo de tamano: cualquier numero que se ponga ahi es inventado, y un PDF valido
        // puede ser legitimamente pequeno. De lo cortado se encarga la marca de fin, que es la
        // señal buena. Cada causa lleva SU mensaje: al que sube le sirve saber si el archivo
        // llego vacio (lo vuelve a soltar) o si no esta (algo raro paso en el camino).
        if (!$ruta || !is_file($ruta)) {
            throw new \App\Exceptions\PdfNoValido("No se encontro el archivo «{$nombre}». Vuelve a subirlo.");
        }
        $bytes = (int) filesize($ruta);
        if ($bytes === 0) {
            throw new \App\Exceptions\PdfNoValido("El archivo «{$nombre}» llego vacio. Vuelve a subirlo.");
        }
        // TECHO DE TAMANO, aqui y no solo en el formulario: esta es la unica puerta por la
        // que pasan todos los PDF, asi que el limite no se puede esquivar entrando por otra
        // pantalla. Un documento de flota (titulo, poliza, certificado escaneado) no llega
        // ni de lejos: de los 43 reales de la maquina la mediana son 303 KB y solo dos lo
        // pasan —un informe geotecnico de 22 MB y un plan de soldadura de 5,7 MB—, que no
        // son documentos de equipo. Ademas cada PDF que entra lo abre Ghostscript de noche
        // para comprimirlo: cuanto mas pequeno, menos superficie.
        if ($bytes > self::MAX_PDF_KB * 1024) {
            // En KB, que es como esta puesto el limite: decirlo en MB ("2,9 MB") no cuadra
            // con el numero configurado y despista a quien lo lee.
            $kb = (int) round($bytes / 1024);
            throw new \App\Exceptions\PdfNoValido(
                "El PDF «{$nombre}» pesa " . number_format($kb, 0, ',', '.') . ' KB y el maximo son '
                . number_format(self::MAX_PDF_KB, 0, ',', '.') . ' KB. '
                . 'Escanealo en blanco y negro o a menos resolucion, o subelo por partes.'
            );
        }

        $f = fopen($ruta, 'rb');
        if (!$f) throw new \App\Exceptions\PdfNoValido("No se pudo leer el archivo «{$nombre}».");
        try {
            $cabecera = fread($f, 5);
            fseek($f, max(0, $bytes - 2048));
            $cola = fread($f, 2048);
        } finally {
            fclose($f);
        }

        if ($cabecera !== '%PDF-') {
            throw new \App\Exceptions\PdfNoValido("El archivo «{$nombre}» no es un PDF valido.");
        }
        if (!str_contains((string) $cola, '%%EOF')) {
            throw new \App\Exceptions\PdfNoValido(
                "El PDF «{$nombre}» esta incompleto: la subida se corto a medias. "
                . 'Vuelve a escanearlo o a descargarlo y subelo otra vez — asi como esta, no hay forma de leerlo.'
            );
        }

        self::comprobarSinContenidoActivo($ruta, $nombre, $bytes);
    }

    /**
     * Rechaza los PDF que traen cosas que un DOCUMENTO no necesita: lanzar programas,
     * archivos escondidos dentro o multimedia incrustada. Aqui entran titulos, polizas y
     * certificados escaneados; nada de eso lleva un ejecutable adjunto.
     *
     * QUE se bloquea y por que SOLO eso. Se midieron los 43 PDF reales que hay en la maquina
     * (documentos de la flota, notas de entrega, planos, escaneos de CamScanner):
     *
     *   /Launch  /EmbeddedFile  /RichMedia  /Flash  ->  0 de 43   ← se bloquean
     *   /JavaScript  2 de 43      /JS  4 de 43
     *   /OpenAction  8 de 43      /AA 13 de 43
     *
     * El JavaScript NO se bloquea aunque suene peor: lo traen DOS documentos legitimos del
     * sistema —uno es un titulo de propiedad—, porque Word y algunos escaneres lo meten solo
     * para validar campos. Bloquearlo dejaria al usuario sin poder subir sus propios papeles,
     * que es peor que el riesgo: el PDF acaba en Drive, que ya neutraliza el script al verlo.
     * Si alguna vez hace falta apretar mas, primero hay que volver a medir contra los
     * documentos reales; un numero inventado aqui se traduce en documentos rechazados.
     *
     * ALCANCE HONESTO: es una comprobacion de marcadores, no un analisis del PDF. Un archivo
     * preparado a proposito puede esconder el nombre (los PDF admiten escapes tipo /L#61unch)
     * y pasar. Cubre el caso realista —alguien manda por WhatsApp un PDF con sorpresa— y se
     * suma a lo que ya hay: solo PDF, MAX_PDF_KB como mucho, la clave docs.carga.masiva para poder
     * usar la pantalla, y el nombre del archivo pintado con textContent (nunca como HTML).
     */
    private static function comprobarSinContenidoActivo(string $ruta, string $nombre, int $bytes): void
    {
        // Nombres PDF: distinguen mayusculas, asi que se comparan tal cual.
        // Los cinco de abajo son los que intentan SALIR del documento —mandar datos fuera,
        // leer otro archivo, traerse algo remoto— o los que han servido de puerta de entrada
        // conocida. Ninguno aparece en los 43 documentos reales de la maquina.
        $prohibido = [
            '/Launch'       => 'una accion para ejecutar programas',
            '/EmbeddedFile' => 'archivos escondidos dentro',
            '/RichMedia'    => 'contenido multimedia incrustado',
            '/Flash'        => 'contenido Flash incrustado',
            '/SubmitForm'   => 'una accion para mandar datos a otra direccion',
            '/ImportData'   => 'una accion para leer datos de otro archivo',
            '/GoToR'        => 'un salto a un documento de fuera',
            '/XFA'          => 'un formulario XML incrustado',
            '/JBIG2Decode'  => 'una compresion de imagen que no se acepta por seguridad',
        ];

        $f = fopen($ruta, 'rb');
        if (!$f) return;   // ya se comprobo que se puede leer; si falla aqui, no se bloquea
        try {
            // Por trozos, no de un bocado: el limite es MAX_PDF_KB y no hay por que tenerlos
            // enteros en memoria. El solape de 32 bytes evita perder un marcador que caiga
            // justo en la costura entre dos trozos.
            $cola = '';
            while (!feof($f)) {
                $trozo = fread($f, 1048576);
                if ($trozo === false || $trozo === '') break;
                $ventana = $cola . $trozo;
                foreach ($prohibido as $marca => $queEs) {
                    if (str_contains($ventana, $marca)) {
                        throw new \App\Exceptions\PdfNoValido(
                            "El PDF «{$nombre}» trae {$queEs} y por eso no se acepta. "
                            . 'Un documento (titulo, poliza, certificado) no necesita nada de eso: '
                            . 'vuelve a escanearlo o pide el original en PDF limpio.'
                        );
                    }
                }
                $cola = substr($trozo, -32);
            }
        } finally {
            fclose($f);
        }
    }

    /**
     * Manda un archivo a la PAPELERA de Google Drive. NO lo borra para siempre.
     *
     * Antes esto llamaba a files->delete, que en Drive es definitivo: salta la papelera y el
     * archivo no se puede recuperar por ningun medio. Con un documento reemplazado por error
     * —una carga masiva con "reemplazar" marcado de mas, una foto cambiada sin querer— eso
     * significaba perder el PDF bueno sin vuelta atras. En la papelera queda 30 dias y
     * cualquiera con acceso al Drive lo restaura con un clic.
     *
     * Quien de verdad quiera liberar el espacio, vacia la papelera de Drive a mano.
     */
    public function enviarAPapelera($fileId)
    {
        // El PC de desarrollo usa el MISMO Drive que el servidor pero OTRA base: un archivo que
        // aquí «ya no se usa» puede seguir enlazado en el servidor (cambiar una foto del catálogo
        // en local dejaba sin foto a la ficha del servidor). Aquí, para todos los que llaman.
        [$esServidor, $motivo] = \App\Support\EnlacesDocumentos::esBaseDelServidor();
        if (!$esServidor) {
            Log::info("Google Drive: NO se envía a la papelera {$fileId}: {$motivo}.");
            return false;
        }
        try {
            $drive = $this->getDrive();
            $drive->files->update($fileId, new \Google\Service\Drive\DriveFile(['trashed' => true]),
                                  ['supportsAllDrives' => true]);
            Log::info("Archivo enviado a la papelera de Google Drive: " . $fileId);
            return true;
        } catch (\Exception $e) {
            Log::error("Google Drive: no se pudo enviar a la papelera {$fileId}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Make a Drive file readable by anyone with the link. Required when the
     * thumbnail (https://drive.google.com/thumbnail?id=...) needs to render
     * in <img> tags without auth — we use this for catalog photos that the
     * public listing renders directly. Idempotent: if a public permission
     * already exists Drive returns 400 which we swallow.
     */
    public function makePublic($fileId)
    {
        try {
            $drive = $this->getDrive();
            $perm = new \Google\Service\Drive\Permission([
                'role' => 'reader',
                'type' => 'anyone',
            ]);
            $drive->permissions->create($fileId, $perm, ['supportsAllDrives' => true]);
            return true;
        } catch (\Exception $e) {
            Log::warning("Google Drive makePublic skipped/failed for {$fileId}: " . $e->getMessage());
            return false;
        }
    }

    /* ── COPIA LOCAL de los archivos de Drive ──────────────────────────────────────────
       El proxy (GoogleDriveController) guarda en el disco local cada archivo que sirve y
       cada miniatura que pide, para no volver a bajarlos. Aqui vive TODO lo que sabe de
       esas copias —donde estan, como se piden las miniaturas y como se olvidan— porque lo
       usan varios sitios: el proxy, el dashboard y cada pantalla que borra o reemplaza un
       documento. Antes estaba copiado a mano en cada uno. */

    /** Carpeta de las copias, dentro del disco 'local'. */
    private const CARPETA_COPIAS = 'google_cache/';

    /**
     * Version de las miniaturas guardadas: cambiarla hace que se vuelvan a pedir a Drive. La 2
     * es la de las fotos en WebP (con su transparencia, ver miniatura()): las guardadas antes
     * eran JPEG con el fondo NEGRO y se seguian sirviendo del disco.
     */
    private const VERSION_MINIATURAS = '2';

    /**
     * Deja en el disco del servidor la copia de una foto y sus miniaturas, para que el proxy
     * (GoogleDriveController::proxy) la sirva desde ahi y no tenga que ir a Drive cuando
     * alguien la abre (pedido del cliente, 25-11-2026: las fotos tardaban en abrir).
     *
     * Con $contenido (la foto recien subida) la copia se escribe tal cual, sin bajar nada.
     * Sin el, se baja de Drive solo si falta: a un temporal y se asciende al nombre bueno
     * solo si llego ENTERA (los bytes que Drive dice que tiene), como en el proxy, para no
     * dejar nunca una copia a medias que se serviria 21 dias. Un trozo vacio corta la
     * descarga (Drive colgado), y un archivo que Drive dice que no existe se recuerda un
     * dia para no preguntar cada noche. Las miniaturas las deja miniatura(), que ya las
     * guarda. No resucita lo olvidado.
     *
     * Devuelve true si la copia completa quedo en el disco.
     */
    public static function prepararCopiaLocal(string $fileId, ?string $contenido = null, array $miniaturas = []): bool
    {
        if (self::fueOlvidado($fileId)) {
            return false;
        }
        $disco = Storage::disk('local');
        $ruta  = self::rutaCopiaLocal($fileId);
        $lista = true;
        try {
            if ($contenido !== null) {
                $disco->put($ruta, $contenido);
            } elseif (!$disco->exists($ruta)) {
                $servicio = self::getInstance();
                // Mismos datos (y misma clave) que el proxy: el tamaño dice si llego entera.
                $meta = self::metadatos($fileId);
                $final = $disco->path($ruta);
                $tmp   = $final . '.' . bin2hex(random_bytes(4)) . '.parcial';
                @mkdir(dirname($final), 0775, true);
                $origen = $servicio->getStreamById($fileId);
                $copia  = fopen($tmp, 'wb');
                try {
                    while (!$origen->eof()) {
                        $trozo = $origen->read(262144);
                        if ($trozo === '' || $trozo === false) {
                            break;
                        }
                        fwrite($copia, $trozo);
                    }
                } finally {
                    fclose($copia);
                    $origen->close();
                }
                $bytes    = filesize($tmp);
                $esperado = (int) ($meta['size'] ?? 0);
                if ($bytes > 0 && ($esperado === 0 || $bytes === $esperado) && !self::fueOlvidado($fileId)) {
                    // En Windows rename() no pisa: si el proxy la guardo mientras tanto, ya esta.
                    if (is_file($final)) {
                        @unlink($tmp);
                    } else {
                        rename($tmp, $final);
                    }
                } else {
                    @unlink($tmp);
                    $lista = false;
                }
            }
        } catch (\Throwable $e) {
            if ($e->getCode() === 404) {
                Cache::put('gdrive_no_existe_' . $fileId, true, 86400);
            }
            Log::warning('No se preparo la copia local de ' . $fileId . ': ' . $e->getMessage());
            if (isset($tmp)) {
                @unlink($tmp);
            }
            $lista = false;
        }
        foreach ($miniaturas as $sz) {
            self::miniatura($fileId, $sz);
        }
        return $lista;
    }

    /**
     * Tipo y tamaño de un archivo de Drive (['mime' => ..., 'size' => bytes o 0]), recordados
     * un dia. Los usan el proxy (que tipos salen, cuanto mide) y prepararCopiaLocal (si la
     * copia llego entera). olvidarCopiaLocal los olvida.
     */
    public static function metadatos(string $fileId): array
    {
        // Lo que Drive ya dijo que no existe no se le vuelve a preguntar (misma marca que
        // miniatura()). Antes solo se recordaba el "si existe": una foto borrada de Drive
        // costaba una consulta a Google en CADA visita (11,7 s la primera en el catálogo,
        // 1,4 s las siguientes) y retrasaba la carga de toda la pantalla.
        if (Cache::has('gdrive_no_existe_' . $fileId)) {
            throw new \RuntimeException('File not found: ' . $fileId . ' (recordado)', 404);
        }

        try {
            return Cache::remember('gdrive_meta_' . $fileId, 86400, function () use ($fileId) {
                $f = self::getInstance()->getDrive()->files->get($fileId, [
                    'fields' => 'mimeType,size,modifiedTime',
                    'supportsAllDrives' => true,
                ]);
                return ['mime' => $f->getMimeType(), 'size' => $f->getSize() ?: 0];
            });
        } catch (\Throwable $e) {
            if ($e->getCode() === 404) {
                Cache::put('gdrive_no_existe_' . $fileId, true, 3600);
            }
            throw $e;
        }
    }

    /** Ruta (en el disco 'local') de la copia de un archivo, o de su miniatura si se da $sz. */
    public static function rutaCopiaLocal(string $fileId, ?string $sz = null): string
    {
        return self::CARPETA_COPIAS
            . ($sz === null ? '' : 'thumb_' . self::VERSION_MINIATURAS . preg_replace('/[^A-Za-z0-9_-]/', '', $sz) . '_')
            . $fileId;
    }

    /**
     * Olvida TODO lo guardado de un archivo de Drive: su copia, sus miniaturas y los datos
     * recordados. Se llama al borrar o reemplazar un documento.
     *
     * Las miniaturas cuentan: desde que el visor enseña la primera pagina de cada PDF, un
     * documento borrado dejaba su pagina 1 servible desde el disco a quien tuviera el
     * enlace. Antes solo se borraba la copia del PDF.
     *
     * Y queda una marca (ver fueOlvidado): una descarga del proxy que ya estaba en curso
     * —un PDF grande por una conexion lenta— terminaba DESPUES y volvia a guardar la copia
     * de un documento ya borrado, que nadie limpiaba despues.
     */
    public static function olvidarCopiaLocal(string $fileId): void
    {
        Cache::put('gdrive_olvidado_' . $fileId, true, now()->addHours(2));
        $disco = Storage::disk('local');
        $disco->delete(self::rutaCopiaLocal($fileId));
        foreach (glob($disco->path(self::CARPETA_COPIAS . 'thumb_*_' . $fileId)) ?: [] as $miniatura) {
            @unlink($miniatura);
        }
        Cache::forget('gdrive_meta_' . $fileId);
        Cache::forget('gdrive_miniatura_' . $fileId);
    }

    /**
     * ¿Se olvido hace poco (borrado o reemplazado)? Entonces no se vuelve a guardar su copia
     * ni sus miniaturas. Dos horas cubren de sobra la descarga mas lenta.
     */
    public static function fueOlvidado(string $fileId): bool
    {
        return (bool) Cache::get('gdrive_olvidado_' . $fileId);
    }

    /**
     * Miniatura de un archivo de Drive, del tamaño pedido ("w300", "w1024"...). De un PDF
     * es la imagen de su PRIMERA PAGINA. Guardada en el disco local: la segunda vez sale
     * de ahi.
     *
     * Devuelve [bytes o null, mimeType del archivo original o null]. El mime solo se sabe
     * cuando hubo que preguntar a Drive; lo usa el proxy para no mandar un PDF entero a
     * un <img> cuando no hay miniatura.
     *
     * POR LA API y no por la URL publica drive.google.com/thumbnail, que era la unica via:
     * esa solo funciona con archivos compartidos por enlace, y los PDF del sistema son
     * PRIVADOS. Con uno privado Google no da error, da su pagina de inicio de sesion, y esa
     * pagina (HTML de ~900 KB) acababa guardada y servida como si fuera la imagen durante
     * 21 dias: un icono roto. La API da un enlace a la miniatura que sirve con cualquier
     * permiso.
     *
     * Al enlace se le pide el tamaño y ademas `-rj-l75`: JPEG al 75 %. Sin eso Drive la da
     * en PNG, y la primera pagina de un escaneo a 1024 px pesaba 1,9 MB en PNG contra
     * 124-235 KB en JPEG (medido). La miniatura esta para ir RAPIDO. Eso SOLO a los PDF:
     * el JPEG no tiene transparencia y una foto PNG/WebP sin fondo salia con el fondo
     * NEGRO. Las fotos se piden en WebP (`-rw`): conserva la transparencia y a 300 px pesa
     * menos que el JPEG (9-11 KB contra 13-15 KB; en PNG serian 70-105 KB, medido).
     *
     * La URL publica queda de respaldo SOLO para cuando la API no contesta (sin token, sin
     * red hacia Google): con una foto compartida sigue sirviendo. Si la API contesto —aunque
     * sea "no existe" o "no tiene miniatura"— la URL publica no va a saber mas, y con un
     * archivo privado o borrado se pasaba hasta 27 s bajando la pagina de login (medido)
     * con el proceso de PHP ocupado. Nada se da por bueno sin comprobar que es una imagen.
     */
    public static function miniatura(string $fileId, string $sz): array
    {
        $disco = Storage::disk('local');
        $ruta  = self::rutaCopiaLocal($fileId, $sz);
        if ($disco->exists($ruta)) {
            $guardada = $disco->get($ruta);
            if (self::esImagen($guardada)) {
                return [$guardada, null];
            }
            // Envenenada por la version anterior (ver arriba): se tira y se pide de nuevo.
            $disco->delete($ruta);
        }
        // La de antes de VERSION_MINIATURAS ya no se lee: se borra al pedir la nueva.
        $disco->delete(self::CARPETA_COPIAS . 'thumb_' . preg_replace('/[^A-Za-z0-9_-]/', '', $sz) . '_' . $fileId);

        // Un archivo que Drive dijo que NO existe se recuerda una hora: una foto rota de una
        // tarjeta del catálogo se pedía en cada visita y cada vez era una consulta a Google
        // (0,3 s; 2,7 s la primera) que ocupaba una conexión del navegador. Si se cambia la
        // foto, la nueva tiene otro ID; un archivo recién subido Drive ya lo tiene.
        if (Cache::has('gdrive_no_existe_' . $fileId)) {
            return [null, null];
        }

        // "w300" o "w300-h200" van tal cual; un numero pelado ("300") es un lado maximo.
        $tamano = ctype_digit($sz[0]) ? 's' . $sz : $sz;
        $bytes = null;
        $mime  = null;
        $apiContesto = false;

        try {
            $servicio = self::getInstance();
            // El enlace caduca a las pocas horas: se recuerda media hora, y SOLO si existe.
            // Justo despues de subir un archivo Drive todavia no lo tiene, y recordar ese
            // "no hay" dejaria el documento sin miniatura media hora.
            $meta = Cache::get('gdrive_miniatura_' . $fileId);
            if (!$meta) {
                $archivo = $servicio->getDrive()->files->get($fileId, [
                    'fields' => 'mimeType,thumbnailLink',
                    'supportsAllDrives' => true,
                ]);
                $meta = ['mime' => $archivo->getMimeType(), 'link' => $archivo->getThumbnailLink()];
                if (!empty($meta['link'])) {
                    Cache::put('gdrive_miniatura_' . $fileId, $meta, 1800);
                }
            }
            $apiContesto = true;
            $mime = $meta['mime'];
            if (!empty($meta['link'])) {
                // El enlace trae su propio tamaño al final ("=s220"): se cambia por el pedido.
                $url = preg_replace('/=[^=\/]*$/', '', $meta['link']) . '=' . $tamano
                     . ($mime === 'application/pdf' ? '-rj-l75' : '-rw');
                $resp = $servicio->getClient()->authorize()->request('GET', $url, [
                    'http_errors' => false,
                    'timeout'     => 8,
                ]);
                if ($resp->getStatusCode() === 200) {
                    $bytes = (string) $resp->getBody();
                }
            }
        } catch (\Throwable $e) {
            // Un 404 tambien es una respuesta: el archivo no esta en Drive. Y si lo que fallo
            // fue la descarga de la miniatura (p. ej. se agoto el tiempo) la API YA habia
            // contestado: no se pierde eso, o se caeria a la URL publica, que con un archivo
            // privado es justo la espera de hasta 27 s que se quiere evitar.
            $apiContesto = $apiContesto || $e->getCode() === 404;
            if ($e->getCode() === 404) {
                Cache::put('gdrive_no_existe_' . $fileId, true, 3600);
            }
            Log::warning('Miniatura de Drive por API fallo para ' . $fileId . ': ' . $e->getMessage());
        }

        if (!$apiContesto && !self::esImagen($bytes)) {
            $ctx = stream_context_create([
                'http' => ['timeout' => 8, 'follow_location' => 1],
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $bytes = @file_get_contents('https://drive.google.com/thumbnail?id=' . urlencode($fileId) . '&sz=' . urlencode($sz), false, $ctx);
        }

        if (!self::esImagen($bytes)) {
            return [null, $mime];
        }
        if (!self::fueOlvidado($fileId)) {   // no resucitar la miniatura de un documento borrado
            $disco->put($ruta, $bytes);
        }
        return [$bytes, $mime];
    }

    /** ¿Son estos bytes una imagen de verdad? (y no, por ejemplo, una pagina de login) */
    private static function esImagen($bytes): bool
    {
        return is_string($bytes) && strlen($bytes) > 100 && @getimagesizefromstring($bytes) !== false;
    }
}
