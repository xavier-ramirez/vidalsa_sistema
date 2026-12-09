<?php

namespace App\Services;

use App\Models\Documentacion;
use App\Models\DocumentoAnexo;
use App\Models\Embarque;
use App\Models\Equipo;
use App\Models\EquipoAuditLog;
use App\Models\EquipoAuxiliar;
use App\Models\TipoEquipo;
use App\Models\VerificacionDocumento;
use App\Support\BillOfLading;
use App\Support\DocumentacionDeEquipo;
use App\Support\ColaCargaMasiva;
use App\Support\EnlacesDocumentos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Carga masiva de documentos: sube VARIOS PDF y cada uno se enlaza solo a su equipo.
 *
 * El trabajo va en DOS pasos separados a proposito, y el usuario decide entre uno y otro:
 *
 *   1) analizar()  Sube el PDF a Drive, lo LEE y propone de que equipo es y que fechas trae.
 *                  El TIPO lo elige el usuario antes de soltar los archivos, y aqui solo se
 *                  COMPRUEBA que el PDF sea de verdad ese documento: si es otro, no se asocia a
 *                  nada y queda en la tabla como "Otro documento" (ver esOtroDocumento). NO toca
 *                  la ficha.
 *   2) aplicar()   Escribe el enlace y las fechas en `documentacion`. No hay boton de
 *                  Aplicar: lo llaman enlazarSolo() (lo que coincide, al leerlo y en el
 *                  reintento de cada hora) y, a mano, atarDocumento() y atarVin() (el BL).
 *
 * Por que hay que subirlo para leerlo: el texto lo saca el OCR de Google Drive
 * (LectorDocumentoPdf::texto recibe un id de Drive, no un archivo). Asi que el PDF viaja
 * primero y por eso el archivo de una propuesta DESCARTADA se borra de Drive (descartar()).
 *
 * Un archivo por peticion: leer cuesta ~8 s y treinta en una sola peticion se caerian por
 * timeout. La pantalla los manda de uno en uno y va pintando el resultado de cada uno.
 *
 * Lo que NUNCA hace solo:
 *   · Pisar un documento que la ficha ya tiene, salvo que el nuevo venza DESPUES
 *     (enlazarSolo / reemplazaElSuyo; el ROTC de flota tiene reglas propias): si no,
 *     se queda el suyo.
 *   · Poner un documento ANTERIOR al que ya esta (la regla de VerificacionDocumento::
 *     documentoAnterior, la misma de la revision nocturna): eso retrocederia un
 *     vencimiento bueno. Ahi se niega incluso con pisar=true.
 */
class CargaMasivaDocumentos
{
    /** El "Certificado asociado" y la "Compraventa" de la ficha (LINK_DOC_ADICIONAL y _2). */
    public const CERTIFICADO = 'adicional';
    public const COMPRAVENTA = 'adicional_2';

    /**
     * El documento de EMBARQUE (Bill of Lading). No es una casilla de la ficha: un BL ampara a
     * muchas unidades y vive en su propia tabla (Embarque), ver aplicarEmbarque.
     */
    public const EMBARQUE = 'embarque';

    /**
     * Los documentos que esta pantalla sabe repartir: los seis de la ficha del equipo y el de
     * embarque. El usuario elige SIEMPRE cual va a cargar. De los que tienen rotulo (ROTULOS)
     * se comprueba que el PDF lo sea; el certificado y la compraventa no traen un rotulo fijo y
     * se toman como el usuario dice.
     */
    public const TIPOS = [
        LectorDocumentoPdf::PROPIEDAD,
        LectorDocumentoPdf::POLIZA,
        LectorDocumentoPdf::ROTC,
        LectorDocumentoPdf::RACDA,
        self::CERTIFICADO,
        self::COMPRAVENTA,
        self::EMBARQUE,
    ];

    /** Como se llama cada tipo en pantalla (los mismos rotulos que la ficha). */
    public const NOMBRES = [
        LectorDocumentoPdf::PROPIEDAD => 'Titulo de propiedad',
        LectorDocumentoPdf::POLIZA    => 'Poliza de seguro',
        LectorDocumentoPdf::ROTC      => 'ROTC',
        LectorDocumentoPdf::RACDA     => 'RACDA',
        self::CERTIFICADO             => 'Certificado asociado',
        self::COMPRAVENTA             => 'Compraventa',
        self::EMBARQUE                => 'Documento de embarque (BL)',
    ];

    /**
     * Los documentos que un AUXILIAR puede tener, y como se llama cada uno en su ficha. Un
     * auxiliar no tiene placa, ni poliza, ni ROTC, ni RACDA: solo el titulo y el certificado
     * (EquipoAuxiliar::DOCS, la fuente de siempre). Lo que aqui se llama 'adicional'
     * —"Certificado asociado" del equipo— alli se llama 'certificado': este mapa es el UNICO
     * sitio donde se traducen los dos vocabularios.
     */
    private const TIPOS_AUXILIAR = [
        LectorDocumentoPdf::PROPIEDAD => 'propiedad',
        self::CERTIFICADO             => 'certificado',
    ];

    /** Prefijo del archivo en Drive, por tipo (mismo que usa uploadDoc). */
    private const PREFIJOS = [
        LectorDocumentoPdf::PROPIEDAD => 'doc_propiedad_',
        LectorDocumentoPdf::POLIZA    => 'poliza_seguro_',
        LectorDocumentoPdf::ROTC      => 'rotc_',
        LectorDocumentoPdf::RACDA     => 'racda_',
        self::CERTIFICADO             => 'doc_adicional_',
        self::COMPRAVENTA             => 'doc_adicional_2_',
        self::EMBARQUE                => 'embarque_',
    ];

    /**
     * Cuantas unidades se enlazan de un golpe con un PDF que nombra muchas: un RACDA (una
     * providencia real nombra 49) o un BL de SINOTRUK (el HCLKGT03, 84). Enlazar cada una es
     * solo escribir su ficha —no se sube ni se arma nada por equipo— y el tope de tiempo se
     * renueva por ficha. Si un PDF pasa de aqui, se avisa y el resto lo enlaza la revision
     * nocturna. Antes el RACDA tenia 40 y una providencia de 49 se quedaba a medias (19-10-2026).
     */
    private const TOPE_UNIDADES = 150;

    /** Lo que cabe en verificacion_documento_registro.MOTIVO (varchar 255). */
    private const MOTIVO_MAX = 255;

    /**
     * Lo que la busqueda de fichas tiene que contar en la propuesta: que el documento nombra
     * varias unidades y se propuso solo una, que el RACDA paso del tope... Lo llenan
     * equipoDelDocumento / auxiliarDelDocumento / equiposDelRacda y lo lee analizar(), que lo
     * vacia al empezar cada archivo.
     */
    private ?string $avisoFichas = null;

    /**
     * Las unidades que el PDF nombra y no estan en el sistema (las placas de un RACDA, los
     * seriales de un ROTC o de una poliza de flota): van a la propuesta ('faltan') y cada una se
     * ata a mano desde su fila, como los VIN de un BL (atarFalta). Lo llenan equiposDelRacda y
     * equiposDePolizaDeFlota; leer() lo vacia al empezar cada archivo.
     */
    private array $faltan = [];

    /**
     * Lo que dijo la IA del archivo que se esta analizando: false = todavia no se le pregunto.
     * Se guarda porque se le puede preguntar dos veces por el mismo PDF (para confirmar el tipo
     * y para rellenar lo que falto) y cada pregunta gasta cupo y ~6 s. Lo vacia analizar().
     */
    private array|false|null $vistoIa = false;

    /** "No se pudo confirmar que sea X": la propuesta no sale "listo" y no se enlaza sola. */
    private ?string $avisoTipo = null;

    /**
     * Estado de la propuesta que SE ENLAZA aunque le falte algo que tiene que completar una
     * persona (pedido 05-10-2026): la fecha de vencimiento que no se leyo, o el numero de un BL.
     * Queda "Aplicado" y ademas PARA REVISAR (A_MANO) hasta que se complete (ver
     * VerificacionDocumento::fechaPuesta) o alguien la de por revisada. Lo dudoso de verdad —lo
     * leido por la IA, un PDF que no se confirma que sea ese documento, varias unidades, el mismo
     * archivo otra vez— sigue en "revisar" y NO se enlaza.
     */
    public const ENLAZAR_Y_REVISAR = 'enlazar_y_revisar';

    /** Motivo de una unidad de un ROTC de flota cuyo ROTC actual no se pudo leer: queda por enlazar. */
    private const SIN_LEER_EL_SUYO = 'No se pudo leer el ROTC que ya tiene: se reintenta.';

    /** Lo que responden atar y enlazar cuando el PDF ya se enlazo o se descarto. */
    private const YA_NO_POR_ENLAZAR = 'Ese PDF ya no esta por enlazar. Recarga la tabla.';

    /** Un BL no se enlaza entero ni por unidades: cada VIN que falta, desde su fila (atarVin). */
    private const BL_VIN_POR_VIN = 'Un BL se enlaza VIN por VIN, desde su fila.';

    /** Un documento que vence y cuyo vencimiento no se leyo: se enlaza sin el y queda para revisar. */
    private const SIN_VENCIMIENTO = 'No se leyo el vencimiento: ponlo en el visor de su ficha.';

    /** Lo que responde aplicar cuando la ficha ya tiene ESE mismo PDF (ver yaEnlazado). */
    public const YA_ENLAZADO = 'Ya estaba enlazado.';

    public function __construct(private LectorDocumentoPdf $lector, private LectorGemini $ia, private ?RotcDeFlota $rotcFlota = null) {}

    private function rotcFlota(): RotcDeFlota
    {
        return $this->rotcFlota ??= app(RotcDeFlota::class);
    }

    // ── Paso 1: subir, leer y proponer ────────────────────────────────────────────

    /**
     * Sube $archivo a Drive, lo lee y devuelve la propuesta. $tipoPedido es el documento que el
     * usuario dice que va a cargar ("estos son titulos"): se busca ESE documento y, si el PDF
     * resulta ser otro, la propuesta queda como "otro_documento" y no se asocia a ninguna ficha.
     *
     * Devuelve SIEMPRE una propuesta, tambien cuando no se pudo leer: la pantalla la pinta
     * igual con su motivo, para que el usuario vea que paso con cada archivo.
     */
    public function analizar(UploadedFile $archivo, string $tipoPedido): array
    {
        $subido = $this->subir($archivo, $tipoPedido);
        return isset($subido['estado']) ? $subido : $this->leer($archivo, $tipoPedido, $subido);
    }

    /**
     * Paso 1a, el rapido: sube $archivo a Drive. Devuelve lo que necesita leer() (nombre, link,
     * driveId, md5) o, si no se pudo subir, la propuesta fallida (con 'estado'), que no deja
     * fila en la tabla. La pantalla de carga masiva solo espera a esto; la lectura va despues
     * de responder (ver CargaMasivaDocumentosController::analizar).
     */
    public function subir(UploadedFile $archivo, string $tipoPedido): array
    {
        $nombre = $archivo->getClientOriginalName();
        $prefijo = self::PREFIJOS[$tipoPedido] ?? 'doc_masivo_';
        // La huella del archivo: con ella se sabe si ESTE MISMO PDF ya se habia soltado antes
        // (ver yaSeSolto). Se saca antes de subirlo.
        $md5 = @md5_file($archivo->getRealPath()) ?: null;
        // El MISMO PDF ya aplicado y que sigue puesto: subirlo otra vez solo deja una copia
        // repetida en Drive y una fila de mas (20-10-2026: volver a soltar las 19 renovaciones
        // duplico en Drive las 16 que ya estaban). Se corta ANTES de subir.
        if ($yaPuesto = $this->yaEstaPuesto($md5)) return ['ya_cargado' => true] + $this->fallo($nombre, null, $yaPuesto);

        try {
            $link = GoogleDriveService::getInstance()->subirPdf($archivo, $prefijo . time() . '_' . mt_rand(1000, 9999) . '.pdf');
        } catch (\App\Exceptions\PdfNoValido $e) {
            // Lo que rechaza el propio archivo (un PDF cortado a medias, uno vacio, algo que no
            // es un PDF): su mensaje dice QUE hacer —volver a escanearlo— y es justo lo que la
            // persona necesita leer, porque sigue delante de la pantalla. Un "no se pudo subir"
            // generico la haria reintentar el mismo archivo roto una y otra vez.
            Log::warning('Carga masiva: el archivo no se pudo aceptar', ['archivo' => $nombre, 'error' => $e->getMessage()]);
            return $this->fallo($nombre, null, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Carga masiva: no se pudo subir a Drive', ['archivo' => $nombre, 'error' => $e->getMessage()]);
            return $this->fallo($nombre, null, 'No se pudo subir el archivo a Drive.');
        }

        $driveId = DocumentoAnexo::driveIdDeLink($link);
        if (!$driveId) return $this->fallo($nombre, $link, 'El archivo se subio pero Drive no devolvio un enlace utilizable.');

        return ['nombre' => $nombre, 'link' => $link, 'driveId' => $driveId, 'md5' => $md5];
    }

    /**
     * Paso 1b, el lento (OCR de Drive, ~8 s): lee el PDF que subir() ya puso en Drive, arma su
     * propuesta y la anota en la tabla. $archivo es el MISMO PDF en el disco (la IA y el ROTC
     * de flota lo leen de ahi).
     */
    public function leer(UploadedFile $archivo, string $tipoPedido, array $subido): array
    {
        $this->avisoFichas = null;
        $this->faltan = [];
        $this->avisoTipo = null;
        $this->vistoIa = false;
        ['nombre' => $nombre, 'link' => $link, 'driveId' => $driveId, 'md5' => $md5] = $subido;

        // Lo que falle de aqui en adelante (una consulta, anotar la fila) dejaria el PDF en
        // Drive sin fila en la tabla: nadie podria aplicarlo ni descartarlo. Vuelve a la
        // papelera y queda en el log.
        try {
            $propuesta = $this->proponer($archivo, $tipoPedido, $nombre, $link, $driveId, $md5);
        } catch (\Throwable $e) {
            Log::error('Carga masiva: fallo al analizar un PDF ya subido', ['archivo' => $nombre, 'error' => $e->getMessage()]);
            GoogleDriveService::borrarTrasResponder($driveId);
            return $this->fallo($nombre, null, 'No se pudo analizar el archivo. Vuelve a subirlo.');
        }

        // Fuera del try de arriba: la propuesta ya esta anotada, asi que si enlazar falla el PDF
        // NO va a la papelera; la fila se queda "Sin enlazar" y lo reintenta enlazarLoPendiente().
        try {
            $this->enlazarSolo($propuesta);
        } catch (\Throwable $e) {
            Log::error('Carga masiva: no se pudo enlazar solo', ['archivo' => $nombre, 'error' => $e->getMessage()]);
        }
        return $propuesta;
    }

    /** Lee el PDF ya subido y arma su propuesta (ver analizar). */
    private function proponer(UploadedFile $archivo, string $tipoPedido, string $nombre, string $link, string $driveId, ?string $md5): array
    {
        // El motivo por el que la lectura de siempre no llego a nada: es el que se le enseña al
        // usuario si la IA tampoco lo resuelve (o no esta puesta). Primero "no se pudo leer" y
        // luego "esta en blanco".
        $motivo = null;
        try {
            $texto = trim($this->lector->texto($driveId));
        } catch (\Throwable $e) {
            Log::warning('Carga masiva: fallo la lectura', ['archivo' => $nombre, 'error' => $e->getMessage()]);
            [$texto, $motivo] = ['', 'No se pudo leer el PDF.'];
        }
        if ($texto === '' && !$motivo) {
            $motivo = 'El PDF no tiene texto legible (esta escaneado muy bajo o en blanco).';
        }

        // ¿Es de verdad el documento que se eligio? Si es otro no se busca su equipo: se anota
        // tal cual en la tabla y ahi se queda, sin asociarse a nada.
        if ($otro = $this->esOtroDocumento($archivo, $tipoPedido, $texto)) {
            return $this->anotar($this->propuestaDeOtroDocumento($nombre, $link, $md5, $tipoPedido, $otro), $driveId);
        }

        // El documento de embarque no es de UN equipo sino de todos los VIN de su anexo.
        if ($tipoPedido === self::EMBARQUE) {
            return $this->anotar($this->propuestaDeEmbarque($archivo, $nombre, $link, $md5, $driveId, $texto), $driveId);
        }

        // Sin texto el tipo queda en el aire: si la IA lee el PDF lo pone ella (apoyarConIa, con
        // el tipo pedido) y si no, sale "no tiene texto legible".
        $tipo = $texto !== '' ? $tipoPedido : null;

        // El ROTC ENTERO de la flota (portada, tabla de toda la flota y los certificados): no
        // es de UN equipo sino de todos los de su tabla, y a cada uno le va SU parte (ver
        // RotcDeFlota). Se reparte como un RACDA: una ficha por vehiculo registrado.
        if ($tipo === LectorDocumentoPdf::ROTC && ($flota = $this->leerFlota($archivo))) {
            return $this->anotar($this->propuestaDeFlota($nombre, $link, $md5, $driveId, $flota), $driveId);
        }

        $leido = $tipo ? $this->lector->extraer($tipo, $texto) : [];
        // Todos los codigos de la hoja: con ellos se reconoce un AUXILIAR aunque su serial sea
        // corto o no vaya detras de un rotulo de chasis (ver auxiliarDelDocumento).
        if ($leido) $leido['codigos'] = $this->codigosEnTexto($texto);
        if ($tipo === LectorDocumentoPdf::POLIZA) {
            $catalogo = $this->catalogoAseguradoras();
            $idSeguro = $this->lector->aseguradoraEnTexto($texto, $catalogo);
            $leido['aseguradora'] = $idSeguro ? $catalogo[$idSeguro] : null;
        }
        $equipos = $this->equiposDeLoLeido($tipo, $leido);

        // ── Apoyo de la IA ────────────────────────────────────────────────────────
        // Solo cuando la lectura de siempre (OCR de Drive + reglas) no alcanzo: sin texto,
        // sin saber que documento es, sin dar con el equipo o sin la fecha que hace falta.
        // Si esta lo resuelve todo, la IA ni se entera: no se gasta cupo ni tiempo.
        $conIa = false;
        $notaIa = null;
        // Un RACDA o una poliza de flota cuyas unidades no estan en el sistema SI se leyeron bien:
        // la IA no las va a registrar. Se atan a mano desde la fila (atarFalta).
        if (!$tipo || (!$equipos && !$this->faltan) || $this->faltaFechaQueAlguienPodriaLeer($tipo, $leido)) {
            [$tipo, $leido, $equipos, $conIa, $notaIa] = $this->apoyarConIa($archivo, $tipoPedido, $tipo, $leido, $equipos);
        }

        // Sin tipo (en blanco y la IA no lo leyo) no hay nada que proponer: se devuelve el motivo
        // de la lectura de siempre, porque es el que explica que paso con el archivo.
        if (!$tipo) {
            return $this->anotar($this->fallo($nombre, $link, $motivo ?: 'No se pudo leer el PDF.'), $driveId);
        }

        // ROTC de flota: el vencimiento de ESTE equipo es el de SU fila en la tabla, como lo lee
        // la revision de la noche (LectorDocumentoPdf::filaRotc). El certificado de debajo trae
        // sus propias fechas y pueden ser viejas: en un ROTC real (25-09-2026) el certificado
        // vencia el 30/05/2026 y la tabla, renovada, decia 03/07/2027.
        if ($tipo === LectorDocumentoPdf::ROTC && count($equipos) === 1 && empty($equipos[0]['auxiliar'])) {
            $fila = $this->lector->filaRotc($equipos[0]['placa'], $equipos[0]['serial'], $leido);
            if ($fila || (!empty($leido['vence_flota']) && $this->enLaHoja($equipos[0], $leido))) {
                // Sin la fila (la tabla no salio fila por fila) pero con el equipo en la hoja,
                // vale la fecha de la cabecera de la flota. Y la emision, la de ESA hoja: la del
                // certificado va con su propio vencimiento, no con este.
                $leido['vence'] = $fila['vence'] ?? $leido['vence_flota'];
                if (!empty($leido['emision_flota'])) $leido['emision'] = $leido['emision_flota'];
            }
        }

        $propuesta = [
            'archivo' => $nombre,
            'link'    => $link,
            'tipo'    => $tipo,
            'tipo_nombre' => self::NOMBRES[$tipo],
            'vence'   => $leido['vence'] ?? null,
            'emision' => $leido['emision'] ?? null,
            'titular' => $leido['titular'] ?? null,
            'nro'     => $leido['nro'] ?? null,
            'aseguradora' => $leido['aseguradora'] ?? null,
            'equipos' => $equipos,
            'estado'  => 'listo',
            'aviso'   => null,
            'ia'      => $conIa,
            'md5'     => $md5,
        ] + ($this->faltan ? ['faltan' => $this->faltan] : []);
        $noEstan = self::fraseNoEstan(array_column($this->faltan, 'codigo'), self::queFalta($propuesta));

        if (!$equipos) {
            $propuesta['estado'] = 'sin_equipo';
            $propuesta['aviso'] = match (true) {
                $tipo === LectorDocumentoPdf::RACDA
                    => 'Ninguna placa de la providencia esta registrada.',
                (bool) $this->faltan
                    => 'Ninguna de sus ' . count($this->faltan) . ' unidades esta registrada.',
                // El serial SI cuadro, pero con un auxiliar, y un auxiliar no guarda ese
                // documento: decir "no se sabe de quien es" haria buscar el fallo donde no esta.
                !isset(self::TIPOS_AUXILIAR[$tipo]) && $this->auxiliarDelDocumento($leido)
                    => 'Es de un auxiliar: solo guardan titulo y certificado.',
                default
                    => 'No se reconocio la placa ni el serial.',
            } . $noEstan;
            return $this->anotar($propuesta, $driveId);
        }

        // Lo leido por la IA no se enlaza solo: hay que comprobarlo. Un documento que vence y
        // cuya fecha no se leyo SI se enlaza a su ficha (salvo que la ficha ya tenga uno: ese no
        // se cambia por uno sin fecha) y queda para revisar: la fecha se pone en el visor.
        if ($conIa) {
            $propuesta['estado'] = 'revisar';
            $propuesta['aviso'] = trim('Leido con IA: no se enlaza solo; compruebalo y subelo desde su ficha. ' . $notaIa);
        } elseif ($this->faltaVencimiento($tipo, $leido)) {
            $propuesta['estado'] = self::ENLAZAR_Y_REVISAR;
            $propuesta['revisar_por'] = ['fecha'];
            $propuesta['aviso'] = self::SIN_VENCIMIENTO;
        }

        // Lo que la busqueda de fichas quiere que se mire (varias unidades, tope del RACDA) y
        // el mismo archivo soltado otra vez: no sale "listo" y no se enlaza solo (se ata a mano).
        $avisos = array_filter([$this->avisoTipo, $this->avisoFichas, $this->yaSeSolto($md5, $driveId)]);
        if ($avisos) {
            $propuesta['estado'] = 'revisar';
            $propuesta['aviso'] = trim(implode(' ', $avisos) . ' ' . ($propuesta['aviso'] ?? ''));
        }
        if ($noEstan) $propuesta['aviso'] = trim(($propuesta['aviso'] ?? '') . $noEstan);

        return $this->anotar($propuesta, $driveId);
    }

    /**
     * Deja la propuesta en la tabla de Revision de documentos, que es DONDE SE VE el estado de
     * lo que se sube (el modal solo sirve para soltar archivos). Una fila por PDF, con
     * ORIGEN='carga_masiva' para no confundirla con lo que lee la tarea de la noche.
     *
     * NO escribe en ninguna ficha: es la propuesta. La enlaza después enlazarSolo(), si
     * coincide; si no, la fila dice por qué no.
     * Si falla al anotarla, la excepcion sube a analizar(), que devuelve el PDF a la papelera:
     * sin su fila nadie podria aplicarlo ni descartarlo.
     */
    private function anotar(array $propuesta, ?string $driveId): array
    {
        if (!$driveId) return $propuesta;

        $ficha = $propuesta['equipos'][0] ?? null;
        try {
            VerificacionDocumento::updateOrCreate(
                ['DRIVE_ID' => $driveId, 'ORIGEN' => VerificacionDocumento::DE_CARGA_MASIVA],
                [
                    'ID_EQUIPO'   => ($ficha && !$ficha['auxiliar']) ? $ficha['id'] : null,
                    'ID_AUXILIAR' => ($ficha && $ficha['auxiliar']) ? $ficha['id'] : null,
                    'TIPO'        => $propuesta['tipo'],
                    'PLACA'       => $ficha['placa'] ?? null,
                    'SERIAL'      => $ficha['serial'] ?? null,
                    'ARCHIVO'     => $propuesta['archivo'],
                    // Quien lo solto: lo que enlace despues el reintento de cada hora va a su
                    // nombre, como lo enlazado al leerlo (ver enlazarLoPendiente).
                    'PROPUESTA'   => $propuesta + ['subido_por' => Auth::id()],
                    'ESTADO'      => match (true) {
                        ($propuesta['estado'] ?? null) === self::OTRO_DOCUMENTO => VerificacionDocumento::OTRO_DOCUMENTO,
                        (bool) $ficha => VerificacionDocumento::POR_ENGANCHAR,
                        default       => VerificacionDocumento::SIN_FICHA,
                    },
                    'MOTIVO'      => VerificacionDocumento::motivoQueCabe($this->motivoDeLaPropuesta($propuesta)),
                    'A_MANO'      => true,
                    'INTENTOS'    => 0,
                ]
            );
        } catch (\Throwable $e) {
            // Sin su fila el PDF no se podria aplicar ni descartar: que lo recoja analizar().
            Log::warning('Carga masiva: no se pudo anotar la propuesta', [
                'archivo' => $propuesta['archivo'], 'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        return $propuesta;
    }

    /**
     * El PDF ya esta en su ficha: su fila de la tabla pasa a "Aplicado". No se borra, para que
     * se vea que paso con cada archivo que se solto; cuando la tarea de la noche relea ese
     * documento —que ya es de la ficha— la convertira en una lectura suya. Con $paraRevisar
     * (ENLAZAR_Y_REVISAR) queda ademas para revisar: falta algo que pone una persona.
     */
    public function cerrarPropuesta(string $link, bool $paraRevisar = false): void
    {
        if (!$driveId = DocumentoAnexo::driveIdDeLink($link)) return;

        VerificacionDocumento::where('DRIVE_ID', $driveId)
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->update([
                'ESTADO'       => VerificacionDocumento::APLICADO,
                'A_MANO'       => $paraRevisar,
                'APLICADO_POR' => auth()->id(),
                'APLICADO_EN'  => now(),
                'updated_at'   => now(),
            ]);
    }

    // ── ROTC de flota ─────────────────────────────────────────────────────────────

    /**
     * Lo que dice RotcDeFlota del PDF, si es un ROTC de flota ENTERO: dos o mas hojas de la
     * tabla, o dos o mas certificados. Una PARTE ya separada (portada, una hoja y un
     * certificado, como las que se armaban a mano) es de un solo equipo y sigue el camino de
     * siempre. Sin Ghostscript, o si no se puede leer, tambien: null.
     */
    private function leerFlota(UploadedFile $archivo): ?array
    {
        try {
            if (!$this->rotcFlota()->disponible()) return null;
            $flota = $this->rotcFlota()->leer($archivo->getRealPath());
        } catch (\Throwable $e) {
            Log::warning('Carga masiva: no se pudo leer el ROTC como flota', ['archivo' => $archivo->getClientOriginalName(), 'error' => $e->getMessage()]);
            return null;
        }
        if (!$flota) return null;

        $hojas = count(array_unique(array_column($flota['filas'], 'pagina')));
        return ($hojas >= 2 || count($flota['certificados']) >= 2) ? $flota : null;
    }

    /**
     * La propuesta de un ROTC de flota: todos los equipos registrados de su tabla, cada uno con
     * DONDE esta lo suyo (la hoja de su fila y su certificado, si viene) y SUS fechas (las de su
     * fila; la emision, la de su certificado o la de la hoja). aplicar() arma su parte con eso.
     */
    private function propuestaDeFlota(string $nombre, string $link, ?string $md5, ?string $driveId, array $flota): array
    {
        $filas = collect($flota['filas']);
        // SOLO por el serial de chasis (N.I.V.): no se repite y no cambia de vehiculo. La
        // placa si: una que paso a otro camion le daria a esta ficha la fila, el certificado
        // y el vencimiento de ese otro. Un equipo sin serial en el sistema no se reparte.
        // Sin la clave VACIA: un serial que la tabla del ROTC trae en blanco o solo con rayas se
        // reduce a '' igual que los 5 equipos cuyo SERIAL_CHASIS es basura, y sin este filtro se
        // repartirian entre ellos el certificado y el vencimiento de ese vehiculo.
        $porSerial = $filas->keyBy(fn ($f) => $this->lector->codigo($f['serial']))->forget('');
        $certSerial = collect($flota['certificados'])->keyBy(fn ($c) => $this->lector->codigo($c['serial']))->forget('');

        $registrados = $porSerial->isEmpty() ? collect() : $this->consulta()
            ->whereIn(DB::raw(self::sqlCodigo('e.SERIAL_CHASIS')), $porSerial->keys()->all())
            ->orderBy('e.ID_EQUIPO')->get();

        // Lo que aplicar() necesita para armar la parte de UN vehiculo de la tabla.
        $parte = function (array $fila) use ($certSerial, $flota) {
            $cert = $certSerial->get($this->lector->codigo($fila['serial']));
            return [
                'tabla'   => $fila['pagina'],
                'cert'    => $cert,
                'vence'   => $fila['vence'],
                // La emision va con el vencimiento de la FILA, que es el de la renovacion: la de la
                // cabecera de la tabla. La del certificado solo si es de ese mismo periodo (vence
                // igual que la fila). El INTT renueva la lista pero no reemite el certificado de
                // los camiones que ya estaban: el de mayo 2025 sigue diciendo 30/05/2025 y, junto
                // al vencimiento de la renovacion (03/07/2027), dejaba la ficha con dos fechas de
                // documentos distintos (219 fichas, 07-10-2026).
                'emision' => ($cert && ($cert['vence'] ?? null) === $fila['vence']) ? $cert['emision'] : $flota['emision'],
            ];
        };

        $fichas = [];
        $conCertificado = 0;
        foreach ($registrados as $r) {
            $fila = $porSerial->get($this->lector->codigo((string) $r->SERIAL_CHASIS));
            if (!$fila) continue;
            $rotc = $parte($fila);
            if ($rotc['cert']) $conCertificado++;
            $fichas[] = ['coincide_por' => 'el serial ' . $r->SERIAL_CHASIS] + $this->ficha($r) + ['rotc' => $rotc];
        }
        // Los vehiculos de la tabla que no estan en el sistema: cada uno se ata a mano desde su
        // fila (atarFalta) y se lleva SU parte, como los registrados.
        $suyos = array_flip($this->codigos($registrados->pluck('SERIAL_CHASIS')->all()));
        $faltan = $porSerial->reject(fn ($f, $cod) => isset($suyos[$cod]))
            ->map(fn ($f) => ['codigo' => $f['serial'], 'rotc' => $parte($f)])->values()->all();

        $total = $porSerial->count();
        $propuesta = [
            'archivo' => $nombre, 'link' => $link, 'tipo' => LectorDocumentoPdf::ROTC,
            'tipo_nombre' => self::NOMBRES[LectorDocumentoPdf::ROTC],
            'vence' => $flota['vence'], 'emision' => $flota['emision'],
            'titular' => null, 'nro' => null, 'aseguradora' => null,
            'equipos' => $fichas, 'estado' => 'listo', 'aviso' => null, 'ia' => false, 'md5' => $md5,
            // Lo que aplicar() necesita para armar la parte de cada equipo (ver parteDeFlota).
            'flota_rotc' => ['portada' => $flota['portada']],
        ] + ($faltan ? ['faltan' => $faltan] : []);
        $noEstan = self::fraseNoEstan(array_column($faltan, 'codigo'), 'serial');

        if (!$fichas) {
            $propuesta['estado'] = 'sin_equipo';
            $propuesta['aviso'] = "ROTC de flota con $total vehiculos: ninguno esta registrado." . $noEstan;
            return $propuesta;
        }

        $sinCert = count($fichas) - $conCertificado;
        $propuesta['aviso'] = "ROTC de flota: $total vehiculos en la tabla, " . count($fichas) . ' registrados'
            . ($total > count($fichas) ? ' (los demas no estan en el sistema)' : '') . '. '
            . 'A cada uno se le enlaza SU parte: la portada, su hoja de la tabla'
            . ($conCertificado ? " y su certificado ($conCertificado lo traen" . ($sinCert ? "; $sinCert no, y van sin certificado)" : ')') : ' (el documento no trae certificados)')
            . '.' . $noEstan;
        if ($otra = $this->yaSeSolto($md5, $driveId)) {
            $propuesta['estado'] = 'revisar';
            $propuesta['aviso'] = $otra . ' ' . $propuesta['aviso'];
        }
        return $propuesta;
    }

    /** La propuesta que se anoto en la tabla para el PDF de $link (ver anotar), o null. */
    private function propuestaGuardada(string $link): ?array
    {
        if (!$driveId = DocumentoAnexo::driveIdDeLink($link)) return null;
        $p = VerificacionDocumento::where('DRIVE_ID', $driveId)
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)->value('PROPUESTA');
        $p = is_string($p) ? json_decode($p, true) : $p;
        return is_array($p) ? $p : null;
    }

    /** La parte de este equipo en una propuesta de ROTC de flota, o null si no es de esas. */
    private function parteDeFlota(string $link, int $idEquipo): ?array
    {
        $p = $this->propuestaGuardada($link);
        if (empty($p['flota_rotc'])) return null;

        foreach ($p['equipos'] ?? [] as $f) {
            if ((int) $f['id'] === $idEquipo && empty($f['auxiliar']) && isset($f['rotc'])) {
                return ['ficha' => $f, 'portada' => $p['flota_rotc']['portada'] ?? [],
                        'pieza' => $p['flota_rotc']['piezas'][$idEquipo] ?? null];
            }
        }
        return null;
    }

    /**
     * Aplicar la parte de UN equipo de un ROTC de flota. Las MISMAS puertas que cualquier
     * documento (no pisa sin permiso, no retrocede un vencimiento), probadas ANTES de armar
     * nada: solo si pasan se arma su PDF, se sube y se enlaza. Asi un reemplazo que no entra o un
     * documento anterior no dejan partes sueltas en Drive.
     */
    private function aplicarParteDeFlota(int $idEquipo, string $link, array $parte, bool $pisar, bool $ensayo, bool $cerrar): array
    {
        $rotc = $parte['ficha']['rotc'];

        // Ya tiene SU parte de esta misma propuesta (otra pestaña, o repetir tras un corte).
        $actual = Documentacion::where('ID_EQUIPO', $idEquipo)->value('LINK_ROTC');
        if ($parte['pieza'] && $this->mismoArchivo($actual, $parte['pieza'])) {
            if (!$ensayo && $cerrar) $this->cerrarPropuesta($link);
            return ['ok' => true, 'mensaje' => self::YA_ENLAZADO];
        }

        $prueba = $this->aplicarEnEquipo($idEquipo, LectorDocumentoPdf::ROTC, $link, $rotc['vence'], $rotc['emision'], $pisar, true, false);
        if (!$prueba['ok'] || $ensayo) return $prueba;

        try {
            $pieza = $this->subirParte($link, $parte);
        } catch (\Throwable $e) {
            Log::error('Carga masiva: no se pudo armar la parte del ROTC de flota', ['equipo' => $idEquipo, 'error' => $e->getMessage()]);
            return ['ok' => false, 'mensaje' => 'No se pudo preparar la parte de este equipo del ROTC. Vuelve a intentarlo.'];
        }

        $r = $this->aplicarEnEquipo($idEquipo, LectorDocumentoPdf::ROTC, $pieza, $rotc['vence'], $rotc['emision'], $pisar, false, false);
        if (!$r['ok']) {
            // Algo cambio entre la prueba y ahora: la parte recien subida no se queda suelta.
            if ($id = DocumentoAnexo::driveIdDeLink($pieza)) GoogleDriveService::borrarTrasResponder($id);
            return $r;
        }

        $this->anotarPieza($link, $idEquipo, $pieza);
        if ($cerrar) $this->cerrarPropuesta($link);
        return $r;
    }

    /** Arma la parte del equipo con el ROTC original (la copia local, o de Drive) y la sube. */
    private function subirParte(string $link, array $parte): string
    {
        $original = $this->copiaLocal(DocumentoAnexo::driveIdDeLink($link));

        $rotc = $parte['ficha']['rotc'];
        $destino = tempnam(sys_get_temp_dir(), 'rotc_parte_');
        try {
            $this->rotcFlota()->parte($original, ['portada' => $parte['portada']], (int) $rotc['tabla'], $rotc['cert'] ?? null, $destino);
            $placa = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($parte['ficha']['placa'] ?? ''))) ?: 'equipo';
            return GoogleDriveService::getInstance()->subirPdf(new \Illuminate\Http\File($destino), 'rotc_' . time() . '_' . $placa . '.pdf');
        } finally {
            @unlink($destino);
        }
    }

    /**
     * La ruta de la copia local de un PDF de Drive; si no esta, se baja una vez. Un corte de la
     * conexion a medias (pasa) se reintenta al momento, dos veces: si no, esa ficha esperaba al
     * reintento de la hora siguiente.
     */
    private function copiaLocal(string $driveId): string
    {
        $ruta = GoogleDriveService::rutaCopiaLocal($driveId);
        $disco = Storage::disk('local');
        for ($intento = 1; !$disco->exists($ruta); $intento++) {
            try {
                $disco->put($ruta, (string) GoogleDriveService::getInstance()->getStreamById($driveId)->getContents());
            } catch (\Throwable $e) {
                if ($intento >= 3) throw $e;
                usleep(500000 * $intento);
            }
        }
        return $disco->path($ruta);
    }

    /** Recuerda que parte se le enlazo a cada equipo (para "Ya estaba enlazado"). */
    private function anotarPieza(string $link, int $idEquipo, string $pieza): void
    {
        $fila = VerificacionDocumento::where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($link))
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)->first();
        if (!$fila) return;
        $p = $fila->PROPUESTA;
        $p['flota_rotc']['piezas'][$idEquipo] = $pieza;
        $fila->update(['PROPUESTA' => $p]);
    }

    /**
     * Lo que se lee en la columna "Que dice la ficha y que dice el documento" de la tabla. CORTO
     * (pedido del cliente, 21-10-2026): de un equipo, por que dato se reconocio y lo que haya que
     * hacer; de varias unidades, el resumen (resumenDeVarias).
     */
    private function motivoDeLaPropuesta(array $p): string
    {
        if ($this->esDeVarias($p)) {
            return $this->resumenDeVarias($p, count($p['equipos'] ?? []) + $this->faltanDeVarias($p));
        }
        $ficha = $p['equipos'][0] ?? null;
        // Sin ficha, lo unico que hay que contar es POR QUE no se supo de quien es.
        if (!$ficha) return (string) ($p['aviso'] ?: 'Falta saber de que ficha es.');

        return trim('Por ' . ($ficha['coincide_por'] ?? 'lo que dice el PDF') . '. ' . ($p['aviso'] ?? ''));
    }

    /** Un BL, o un PDF de varias unidades (RACDA, ROTC o poliza de flota): se enlaza unidad por unidad. */
    private function esDeVarias(array $p): bool
    {
        return ($p['tipo'] ?? null) === self::EMBARQUE || isset($p['faltan'])
            || count($p['equipos'] ?? []) > 1 || !empty($p['flota_rotc']);
    }

    /** Las unidades que el PDF nombra y no estan en el sistema y aun no se enlazaron a mano. */
    private function faltanDeVarias(array $p): int
    {
        return ($p['tipo'] ?? null) === self::EMBARQUE ? count($this->vinesSinAtar($p)) : count($p['faltan'] ?? []);
    }

    /**
     * El motivo de un PDF de varias unidades: cuantas tiene y cuantas faltan por enlazar ("Poliza
     * de seguro de 3 unidades: 1 enlazada, 2 por enlazar."). CUALES lo dice cada linea de su fila,
     * con su boton. Y lo que haya que mirar: leido con la IA, sin vencimiento, sin numero de BL.
     */
    /**
     * Cuantas unidades nombra un PDF de varias: las que dice el BL (o las que trae), o las del
     * sistema mas las que no estan. La misma cuenta en el resumen y en la columna de la tabla.
     */
    public static function totalDeUnidades(array $p): int
    {
        // Las quitadas a mano de la lista (quitarFalta) siguen siendo del PDF: cuentan en el total.
        $quitadas = count($p['quitados'] ?? []);
        return ($p['tipo'] ?? null) === self::EMBARQUE
            ? ((int) ($p['embarque']['unidades'] ?? 0) ?: count($p['equipos'] ?? []) + count($p['embarque']['no_registrados'] ?? []) + $quitadas)
            : count($p['equipos'] ?? []) + count($p['faltan'] ?? []) + $quitadas;
    }

    private function resumenDeVarias(array $p, int $porEnlazar, int $seQuedan = 0): string
    {
        $bl = ($p['tipo'] ?? null) === self::EMBARQUE;
        $total = self::totalDeUnidades($p);
        $quitadas = count($p['quitados'] ?? []);
        $enlazadas = max(0, $total - $porEnlazar - $seQuedan - $quitadas);
        $nombre = $bl ? trim('BL ' . ($p['embarque']['nro'] ?? '')) : self::NOMBRES[$p['tipo']];
        $texto = "$nombre de $total unidades: " . match (true) {
            !$porEnlazar && !$seQuedan && !$quitadas => 'todas enlazadas.',
            !$enlazadas  => 'ninguna enlazada' . ($porEnlazar ? '.' : ','),
            default      => $enlazadas . ($enlazadas === 1 ? ' enlazada' : ' enlazadas') . ($porEnlazar ? ", $porEnlazar por enlazar." : ','),
        };
        // Los de un ROTC de flota que ya tenian el suyo (ver reemplazaElSuyo).
        if ($seQuedan) $texto .= " $seQuedan ya tenia" . ($seQuedan === 1 ? '' : 'n') . ' el suyo.';
        // Las que la persona quito de la lista con la papelera (quitarFalta).
        if ($quitadas) $texto .= " $quitadas quitada" . ($quitadas === 1 ? '' : 's') . ' de la lista.';
        $mirar = match (true) {
            !empty($p['ia'])                     => 'Leido con IA: compruebalo.',
            ($p['estado'] ?? null) === 'revisar' => (string) ($p['aviso'] ?? ''),
            default                              => implode(' ', array_intersect_key(
                ['fecha' => 'Falta el vencimiento: ponlo en el visor.', 'numero' => 'Falta el numero de BL: ponlo en el visor.'],
                array_flip($p['revisar_por'] ?? []))),
        };
        return VerificacionDocumento::motivoQueCabe(trim("$texto $mirar"));
    }

    /** Propuesta que no llego a ninguna parte, con su motivo. El archivo ya esta en Drive. */
    private function fallo(string $archivo, ?string $link, string $motivo): array
    {
        return [
            'archivo' => $archivo, 'link' => $link, 'tipo' => null, 'tipo_nombre' => null,
            'vence' => null, 'emision' => null, 'titular' => null, 'nro' => null,
            'aseguradora' => null, 'equipos' => [], 'estado' => 'ilegible', 'aviso' => $motivo,
            'ia' => false,
        ];
    }

    /** Los equipos que nombra lo leido, segun sea una providencia (varios) o no (uno). */
    private function equiposDeLoLeido(?string $tipo, array $leido): array
    {
        if (!$tipo || !$leido) return [];
        if ($tipo === LectorDocumentoPdf::RACDA) return $this->equiposDelRacda($leido);
        if ($tipo === LectorDocumentoPdf::POLIZA && count($this->codigos($leido['seriales_flota'] ?? [])) > 1) {
            return $this->equiposDePolizaDeFlota($leido['seriales_flota']);
        }

        $fichas = $this->equipoDelDocumento($leido);
        // Si ningun equipo lo reconoce, puede ser de un AUXILIAR. Solo se mira para los dos
        // documentos que un auxiliar puede guardar (titulo y certificado): buscarle una poliza
        // o un ROTC no tiene sentido, no tiene donde ponerlos.
        if (!$fichas && isset(self::TIPOS_AUXILIAR[$tipo])) {
            $fichas = $this->auxiliarDelDocumento($leido);
        }

        return $fichas;
    }

    /** ¿Es de los que vencen y no se leyo su fecha? Entonces se enlaza sin ella y queda para revisar. */
    private function faltaVencimiento(?string $tipo, array $leido): bool
    {
        return $tipo && isset(DocumentacionDeEquipo::VENCIMIENTO[$tipo]) && empty($leido['vence']);
    }

    /**
     * Lo mismo, pero SOLO para los documentos cuya fecha alguien sabe leer. Un "Certificado
     * asociado" vence, pero ni las reglas ni la IA tienen forma de sacarle la fecha: no hay
     * dos formatos iguales y su rotulo no es fijo. Preguntarle a la IA por esa fecha seria
     * gastar cupo y ~6 s en CADA certificado para no obtener nada nunca: esa fecha se teclea.
     */
    private function faltaFechaQueAlguienPodriaLeer(?string $tipo, array $leido): bool
    {
        return isset(self::FECHA_LEGIBLE[$tipo]) && $this->faltaVencimiento($tipo, $leido);
    }

    /** Los documentos a los que el lector (y la IA) saben sacarles el vencimiento. */
    private const FECHA_LEGIBLE = [
        LectorDocumentoPdf::POLIZA => true,
        LectorDocumentoPdf::ROTC   => true,
        LectorDocumentoPdf::RACDA  => true,
    ];

    // ── Apoyo de la IA ────────────────────────────────────────────────────────────

    /**
     * APAGADO desde el 09-12-2026: LectorGemini no consulta nada y esto no cambia lo leido.
     * Le da el PDF entero a Gemini y rellena SOLO lo que falto. Lo que la lectura de siempre
     * ya saco no se toca: si el OCR dio una fecha, esa manda; la IA solo pone huecos.
     *
     * El resultado sigue siendo una PROPUESTA: sale como "revisar" y NO se enlaza sola (ver
     * enlazarSolo); si es correcta, el documento se sube desde la ficha del equipo.
     *
     * @return array{0:?string,1:array,2:array,3:bool,4:?string}  [tipo, leido, equipos, ayudo, nota]
     */
    private function apoyarConIa(UploadedFile $archivo, string $tipoPedido, ?string $tipo, array $leido, array $equipos): array
    {
        $comoEstaba = [$tipo, $leido, $equipos, false, null];
        // equiposDeLoLeido() de abajo pisa $this->faltan con lo leido por la IA: si al final
        // no se acepta, se repone lo del OCR (si no, quedaban «Falta la placa X» de una lectura
        // descartada).
        $faltanAntes = $this->faltan;
        $visto = $this->vistoPorIa($archivo, $tipoPedido);
        if (!$visto) return $comoEstaba;

        // El tipo es el que se eligio: esOtroDocumento ya comprobo que el PDF lo sea.
        $tipoIa = $tipoPedido;

        $nuevo = $this->mezclarLoDeIa($tipoIa, $leido, $visto);
        $equiposIa = $this->equiposDeLoLeido($tipoIa, $nuevo);

        // Solo se acepta si sirvio de algo: enganchar el equipo, saber que documento es o
        // poner la fecha que faltaba. Si no aporto nada, se deja tal cual estaba.
        $ayudo = ($equiposIa && !$equipos)
            || (!$tipo && $tipoIa)
            || ($this->faltaVencimiento($tipoIa, $leido) && !$this->faltaVencimiento($tipoIa, $nuevo));
        if (!$ayudo) {
            $this->faltan = $faltanAntes;
            return $comoEstaba;
        }

        // Lo que la IA dice que NO pudo leer bien, tal cual, para que se mire justo eso.
        $nota = !$visto['seguro']
            ? trim('El escaneo no deja leerlo con seguridad. ' . ($visto['nota'] ?? ''))
            : $visto['nota'];

        return [$tipoIa, $nuevo, $equiposIa, true, $nota ?: null];
    }

    /**
     * Lo que dice la IA del PDF, preguntado UNA sola vez por archivo (ver $vistoIa). Se le dice
     * que documento se esta buscando: si el archivo trae varios (un titulo y una poliza), lee
     * los datos de ESE. Null si no hay IA, no hay cupo o no contesto.
     */
    private function vistoPorIa(UploadedFile $archivo, string $tipoPedido): ?array
    {
        if ($this->vistoIa !== false) return $this->vistoIa;
        if (!$this->ia->disponible()) return $this->vistoIa = null;

        $pdf = (string) @file_get_contents($archivo->getRealPath());
        // Un solo intento: esto corre dentro de una peticion del navegador, que tiene su
        // propio tope de tiempo (ver CargaMasivaDocumentosController). Reintentar aqui
        // acabaria en un "error de red" con el archivo ya subido.
        return $this->vistoIa = ($pdf === '' ? null : $this->ia->leer($pdf, 1, $tipoPedido));
    }

    /** Lo de la IA debajo de lo del OCR: rellena huecos, nunca pisa lo ya leido. */
    private function mezclarLoDeIa(string $tipo, array $leido, array $visto): array
    {
        foreach (['placa', 'serial', 'titular', 'nro', 'emision', 'vence'] as $campo) {
            if (empty($leido[$campo]) && !empty($visto[$campo])) $leido[$campo] = $visto[$campo];
        }

        // Los que amparan varios (providencia RACDA, poliza o ROTC de flota) vienen en lista.
        // El serial de MOTOR no entra: 'seriales' son los de CARROCERIA y es contra esa columna
        // contra la que se busca el equipo (buscarPorSerial).
        $placas   = array_filter(array_column($visto['vehiculos'], 'placa'));
        $seriales = array_filter(array_column($visto['vehiculos'], 'serial'));

        $leido['placas']   = array_values(array_unique(array_merge($leido['placas'] ?? [], $placas)));
        $leido['seriales'] = array_values(array_unique(array_merge($leido['seriales'] ?? [], $seriales)));

        if ($tipo === LectorDocumentoPdf::POLIZA && empty($leido['aseguradora']) && !empty($visto['aseguradora'])) {
            $catalogo = $this->catalogoAseguradoras();
            $id = $this->lector->aseguradoraEnTexto($visto['aseguradora'], $catalogo);
            $leido['aseguradora'] = $id ? $catalogo[$id] : null;
        }

        return $leido;
    }

    // ── Documento de embarque (BL) ────────────────────────────────────────────────

    /**
     * La propuesta de un BL: todos los equipos de su anexo, reconocidos SOLO por el VIN (serial
     * de chasis: la placa no existia cuando se embarcaron). Los VIN que no estan en el sistema
     * se nombran, porque es justo lo que se busca al revisar un embarque. Si el PDF no trae
     * texto (escaneado), la IA lee la lista.
     */
    private function propuestaDeEmbarque(UploadedFile $archivo, string $nombre, string $link, ?string $md5, ?string $driveId, string $texto): array
    {
        $bl = BillOfLading::leer($texto);
        $conIa = false;
        if (!$bl['vins'] && !$bl['vins_partidos'] && ($visto = $this->vistoPorIa($archivo, self::EMBARQUE))) {
            $bl['vins'] = array_values(array_unique(array_filter(array_column($visto['vehiculos'], 'serial'))));
            $bl['nro'] ??= $visto['nro'];
            $bl['fecha'] ??= $visto['emision'];
            $conIa = (bool) $bl['vins'];
        }

        // Ademas de los VIN, cualquier codigo de la hoja que sea EXACTAMENTE el serial de un
        // equipo: las maquinas (LOVOL, SHANTUI) no siempre traen 17 caracteres. De cada uno se
        // guarda como lo IMPRIME el BL (comparado, "LZZWADG46STS01046" es "...5TS01046").
        $impreso = [];
        foreach (array_merge($bl['vins'], $bl['vins_partidos'], $texto !== '' ? $this->codigosEnTexto($texto) : []) as $v) {
            $impreso[$this->lector->codigo($v)] ??= $v;
        }
        $buscar = array_keys(array_filter($impreso, fn ($v, $c) => $c !== '', ARRAY_FILTER_USE_BOTH));
        // TODAS las registradas, sin tope: lo que esta en el sistema se decide con la lista
        // entera (si no, las que pasaban del tope salian como «no estan en el sistema»). El
        // tope solo recorta lo que se propone enlazar.
        $filas = $buscar
            ? $this->consulta()->whereIn(DB::raw(self::sqlCodigo('e.SERIAL_CHASIS')), $buscar)
                ->orderBy('e.ID_EQUIPO')->get()
            : collect();
        $enSistema = $filas->map(fn ($f) => $this->lector->codigo((string) $f->SERIAL_CHASIS))->flip();
        $noEstan = array_values(array_filter($bl['vins'], fn ($v) => !isset($enSistema[$this->lector->codigo($v)])));
        // Las que nombra el BL: las registradas (por VIN, VIN partido o serial de maquina) mas
        // los VIN enteros que no estan en el sistema.
        $unidades = $filas->count() + count($noEstan);
        if ($filas->count() > self::TOPE_UNIDADES) {
            $filas = $filas->take(self::TOPE_UNIDADES);
            $this->avisoFichas = 'El BL nombra mas de ' . self::TOPE_UNIDADES . ' unidades registradas: se proponen ' . self::TOPE_UNIDADES . '.';
        }
        // Los que ya se ataron a mano a una ficha (atarVin) no faltan: estan en el embarque.
        $noEstan = $this->vinesSinAtar(['tipo' => self::EMBARQUE, 'link' => $link,
            'embarque' => ['nro' => $bl['nro'], 'no_registrados' => $noEstan]]);
        // Ni los que ya se quitaron de la lista en otra fila de este BL (quitarFalta).
        $yaQuitados = $this->vinesQuitadosDelBl($bl['nro']);
        $quitados = array_values(array_filter($noEstan, fn ($v) => isset($yaQuitados[$this->lector->codigo($v)])));
        $noEstan = array_values(array_diff($noEstan, $quitados));

        $fichas = $filas->map(fn ($f) => ['coincide_por' => 'el VIN ' . $f->SERIAL_CHASIS] + $this->ficha($f)
            + ['vin_bl' => $impreso[$this->lector->codigo((string) $f->SERIAL_CHASIS)] ?? $f->SERIAL_CHASIS])->values()->all();
        $rotulo = 'BL ' . ($bl['nro'] ?? 'sin numero') . ($bl['buque'] ? ' (' . $bl['buque'] . ')' : '');

        $propuesta = [
            'archivo' => $nombre, 'link' => $link, 'tipo' => self::EMBARQUE,
            'tipo_nombre' => self::NOMBRES[self::EMBARQUE],
            'vence' => null, 'emision' => $bl['fecha'], 'titular' => null, 'nro' => $bl['nro'], 'aseguradora' => null,
            'equipos' => $fichas, 'estado' => 'listo', 'aviso' => null, 'ia' => $conIa, 'md5' => $md5,
            // Lo que aplicarEmbarque escribe en la tabla embarques (ver datosDeEmbarque).
            'embarque' => [
                'nro' => $bl['nro'], 'buque' => $bl['buque'],
                'puerto_carga' => $bl['puerto_carga'], 'puerto_descarga' => $bl['puerto_descarga'],
                'fecha' => $bl['fecha'], 'unidades' => $unidades, 'no_registrados' => $noEstan,
            ],
        ] + ($quitados ? ['quitados' => $quitados] : []);

        if (!$fichas) {
            $propuesta['estado'] = 'sin_equipo';
            $propuesta['aviso'] = $unidades
                ? "$rotulo: ninguna de sus $unidades unidades esta registrada."
                : "$rotulo: no se leyo ningun VIN.";
            return $propuesta;
        }

        $propuesta['aviso'] = "$rotulo: $unidades unidades, " . ($unidades - count($noEstan)) . ' registradas.' . self::fraseNoEstan($noEstan);

        // Lo que impide enlazarlo solo (la IA, no confirmarse que sea un BL) y lo que no lo
        // impide pero lo deja para revisar (sin numero, mas del tope): su VIN es el serial de
        // chasis exacto, asi que de que equipos es si se sabe. El MISMO PDF otra vez no impide
        // nada: es como se enlazan los equipos que faltaban (un serial corregido); solo se dice.
        $bloquean = array_filter([
            $conIa ? 'La lista de VIN la leyo la IA: no se enlaza sola; compruebala.' : null,
            $this->avisoTipo,
        ]);
        // Por que queda para revisar (revisar_por): cada motivo sale de la revision cuando se
        // completa lo suyo (ver quedaPorRevisar y VerificacionDocumento::numeroDeBlPuesto).
        $paraRevisar = array_filter([
            'numero' => !$bl['nro'] ? 'No se leyo el numero de BL: se enlaza igual; ponlo en el visor del equipo.' : null,
            'tope'   => $this->avisoFichas,
        ]);
        if ($bloquean || $paraRevisar) {
            $propuesta['estado'] = $bloquean ? 'revisar' : self::ENLAZAR_Y_REVISAR;
            if (!$bloquean) $propuesta['revisar_por'] = array_keys($paraRevisar);
        }
        $propuesta['aviso'] = trim(implode(' ', array_merge($bloquean, array_values($paraRevisar),
            array_filter([$this->yaSeSolto($md5, $driveId)]))) . ' ' . $propuesta['aviso']);
        return $propuesta;
    }

    /**
     * Lo que se reconoce y coincide se enlaza SOLO al leerlo, sin pulsar Aplicar (pedido
     * 01-10-2026): titulos, polizas, ROTC, RACDA, certificados, compraventas y BL. Se enlaza lo
     * "listo" (ficha reconocida, sin IA, con su fecha, sin avisos que mirar) y lo
     * ENLAZAR_Y_REVISAR (sin fecha, o un BL sin numero), que ademas queda para revisar. Las
     * unidades de un BL que no estan registradas no lo impiden: se atan a mano (atarVin). Lo
     * leido por la IA NUNCA: hay que comprobarlo.
     *
     * No hay boton de Aplicar (pedido 01-10-2026): esto es lo que enlaza solo; a mano, atarDocumento
     * y atarVin, y la unidad de un PDF de varias que no entro, atarFalta. Si la ficha ya tiene ese documento, se reemplaza solo cuando el nuevo vence DESPUES (el viejo va a la
     * papelera de Drive, se recupera con un clic); si no, se queda el suyo. Lo que no entra
     * —documento anterior, equipo en otro embarque— se queda sin enlazar y la fila dice por que.
     * Si todo entra, queda "Aplicado".
     */
    private function enlazarSolo(array $propuesta): void
    {
        $tipo = $propuesta['tipo'] ?? null;
        if (!empty($propuesta['ia']) || empty($propuesta['equipos']) || empty($propuesta['link'])) return;
        if (!in_array($propuesta['estado'] ?? null, ['listo', self::ENLAZAR_Y_REVISAR], true)) return;

        // Cuantos se quedan sin enlazar, por motivo; y de un ROTC de flota, cuantos ya tenian
        // uno igual o mejor (no quedan pendientes: no hay nada que enlazarles).
        $pendientes = [];
        $seQuedan = 0;
        foreach ($propuesta['equipos'] as $f) {
            // Un ROTC de flota arma y sube la parte de cada equipo (~2-3 s): el tope de tiempo
            // va por ficha, no por PDF. Si aun asi se corta, lo termina enlazarLoPendiente().
            ColaCargaMasiva::renovarTope();
            $aplicarlo = fn (bool $pisar) => $this->aplicar((int) $f['id'], $tipo, $propuesta['link'], $propuesta['vence'] ?? null,
                $propuesta['emision'] ?? null, $pisar, false, !empty($f['auxiliar']), false);
            $r = $aplicarlo(false);
            if (!empty($r['requiere_pisar'])) {
                $reemplaza = $this->reemplazaElSuyo($propuesta, $f);
                if ($reemplaza) {
                    $r = $aplicarlo(true);
                } elseif ($reemplaza === null) {
                    $r = ['ok' => false, 'mensaje' => self::SIN_LEER_EL_SUYO];
                } elseif (!empty($propuesta['flota_rotc'])) {
                    $r = ['ok' => true];
                    $seQuedan++;
                }
            }
            if (!$r['ok']) $pendientes[$r['mensaje']] = ($pendientes[$r['mensaje']] ?? 0) + 1;
        }
        // El motivo, corto: de varias unidades, cuantas faltan (cuales, en las lineas de la fila);
        // de un equipo, que se enlazo o por que no. La fila solo se reescribe si CAMBIA (el
        // reintento de cada hora la tocaba siempre: cambiaba su fecha y desordenaba la tabla).
        $fila = VerificacionDocumento::where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($propuesta['link']))
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)->first();
        if (!$fila) return;
        $motivo = $this->esDeVarias($propuesta)
            ? $this->resumenDeVarias($propuesta, array_sum($pendientes) + $this->faltanDeVarias($propuesta), $seQuedan)
            : VerificacionDocumento::motivoQueCabe($pendientes ? 'No se enlazo: ' . array_key_first($pendientes)
                : trim('Enlazado solo. ' . ($propuesta['aviso'] ?? '')));
        if ($fila->MOTIVO !== $motivo) $fila->update(['MOTIVO' => $motivo]);
        if (!$pendientes) $this->cerrarPropuesta($propuesta['link'], $this->quedaPorRevisar($propuesta));
    }

    /**
     * ¿Sigue habiendo algo por completar en lo que se enlazo como ENLAZAR_Y_REVISAR? Se mira AHORA:
     * el numero de un BL pudo ponerse en el visor despues de leerlo (y la fila se cerro mas tarde,
     * en el reintento). Sin revisar_por (anotadas antes), se toma que si.
     */
    private function quedaPorRevisar(array $p): bool
    {
        if (($p['estado'] ?? null) !== self::ENLAZAR_Y_REVISAR) return false;
        $por = $p['revisar_por'] ?? ['?'];
        if (in_array('numero', $por, true) && $this->embarqueDelBl(null, $p['link'] ?? null)?->NRO_BL) {
            $por = array_diff($por, ['numero']);
        }
        return (bool) $por;
    }

    /**
     * Si la ficha ya tiene ese documento: true = se reemplaza; false = se queda el suyo;
     * null = no se pudo leer el suyo y queda por enlazar (se reintenta cada hora).
     *
     * Un ROTC de flota tiene dos reglas propias. El INTT renueva la LISTA con toda
     * la flota, pero solo trae certificado nuevo para los vehiculos que entran en esa renovacion;
     * a los que ya estaban les anexa el certificado viejo:
     *   1. Un vehiculo con su ROTC VIGENTE y sin certificado nuevo en este documento se queda
     *      con el suyo, aunque la lista nueva venza despues (pedido del cliente: el de cada
     *      vehiculo es el de la renovacion en que recibio su certificado).
     *   2. Si ya se le enlazo una parte de ESTA renovacion SIN su certificado (otro PDF de la
     *      misma flota que no lo traia) y este si lo trae, se cambia por esta.
     */
    private function reemplazaElSuyo(array $propuesta, array $ficha): ?bool
    {
        if (empty($propuesta['flota_rotc']) || !empty($ficha['auxiliar']) || !isset($ficha['rotc'])) {
            return $this->venceDespues($propuesta, $ficha);
        }

        $rotc = $ficha['rotc'];
        $certNuevo = !empty($rotc['cert']) && ($rotc['cert']['vence'] ?? null) === ($rotc['vence'] ?? null);
        $doc = DB::table('documentacion')->where('ID_EQUIPO', $ficha['id'])->first(['FECHA_ROTC', 'LINK_ROTC']);
        $venceFicha = $this->soloFecha($doc?->FECHA_ROTC);

        if (!$certNuevo && $venceFicha && $venceFicha >= now()->toDateString()) return false;
        if ($this->venceDespues($propuesta, $ficha)) return true;
        if ($certNuevo && $venceFicha === ($rotc['vence'] ?? null)) {
            return $this->rotcSinSuCertificado((int) $ficha['id'], $doc?->LINK_ROTC);
        }
        return false;
    }

    /**
     * El ROTC que tiene la ficha NO trae el certificado de circulacion de este equipo: se lee el
     * PDF de verdad, no lo que dijo la carga que lo armo (una parte mal armada puede traer el
     * certificado de otro camion). null = no se pudo leer (Drive caido, PDF roto): no se decide
     * nada y la unidad queda por enlazar; ni se cambia ni se da por buena.
     */
    private function rotcSinSuCertificado(int $idEquipo, ?string $link): ?bool
    {
        $driveId = DocumentoAnexo::driveIdDeLink((string) $link);
        $serial = (string) DB::table('equipos')->where('ID_EQUIPO', $idEquipo)->value('SERIAL_CHASIS');
        if (!$driveId || trim($serial) === '') return false;
        try {
            $trae = $this->rotcFlota()->traeCertificadoDe($this->copiaLocal($driveId), $serial, fn ($s) => $this->lector->codigo($s));
        } catch (\Throwable $e) {
            Log::warning('Carga masiva: no se pudo leer el ROTC de la ficha', ['equipo' => $idEquipo, 'error' => $e->getMessage()]);
            return null;
        }
        return $trae === null ? null : !$trae;
    }

    /**
     * El documento nuevo vence DESPUES que el que tiene la ficha AHORA: solo entonces se
     * reemplaza solo. La de la ficha se lee en el momento y no la guardada al leer el PDF: el
     * reintento de cada hora llega cuando quizas ya se cargo otro. Sin las dos fechas (un titulo,
     * un certificado sin fecha en la ficha) no se sabe cual es el bueno, y se queda el que estaba.
     * El de un ROTC de flota es el de SU fila.
     */
    private function venceDespues(array $propuesta, array $ficha): bool
    {
        $tipo = $propuesta['tipo'] ?? null;
        $nuevo = $ficha['rotc']['vence'] ?? $propuesta['vence'] ?? null;
        $actual = !empty($ficha['auxiliar'])
            ? ($tipo === self::CERTIFICADO
                ? DB::table('equipos_auxiliares')->where('ID_AUXILIAR', $ficha['id'])->value('FECHA_VENCIMIENTO_CERT') : null)
            : (($col = DocumentacionDeEquipo::VENCIMIENTO[$tipo] ?? null)
                ? DB::table('documentacion')->where('ID_EQUIPO', $ficha['id'])->value($col) : null);
        return $nuevo && $actual && $nuevo > $this->soloFecha($actual);
    }

    /**
     * Lo que sigue sin enlazar se vuelve a intentar cada hora (routes/console.php): lo subido
     * antes de que se enlazara solo, un ROTC de flota cortado a medias, o una ficha a la que
     * ya se le corrigio el serial. Lo que no entra no escribe en la ficha: solo se vuelve a decir
     * por que (y la fila solo si eso cambio).
     *
     * Con el MISMO candado que la lectura (ColaCargaMasiva::CANDADO): si se esta leyendo un PDF,
     * esta pasada se salta y lo intenta la de la hora siguiente; si no, las dos podian enlazar la
     * misma fila a la vez (historial repetido, la parte de un ROTC de flota subida dos veces). Y
     * cada fila va a nombre de quien solto su PDF, como lo que se enlaza al leerlo. Devuelve
     * cuantas filas se intentaron.
     */
    public function enlazarLoPendiente(): int
    {
        // Un lector en marcha (un PDF largo puede pasar del candado) enlaza lo suyo: meterse a la
        // vez subiria partes y escribiria historial dos veces.
        if (ColaCargaMasiva::hayLectorVivo()) return 0;
        $candado = Cache::lock(ColaCargaMasiva::CANDADO, ColaCargaMasiva::ABANDONADO_SEG);
        if (!$candado->get()) return 0;

        $n = 0;
        $hasta = ColaCargaMasiva::hastaCuando();   // lo que quede, en la pasada de la hora siguiente
        try {
            VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
                ->where('ESTADO', VerificacionDocumento::POR_ENGANCHAR)
                ->orderBy('ID_REGISTRO')->get()
                ->each(function ($fila) use (&$n, $hasta) {
                    if (time() > $hasta) return false;
                    $propuesta = $fila->PROPUESTA ?? [];
                    ColaCargaMasiva::aNombreDe($propuesta['subido_por'] ?? null);
                    try {
                        $this->enlazarSolo($propuesta);
                        $n++;
                    } catch (\Throwable $e) {
                        Log::error('Carga masiva: no se pudo enlazar lo pendiente', ['fila' => $fila->ID_REGISTRO, 'error' => $e->getMessage()]);
                    }
                });
        } finally {
            Auth::forgetUser();
            $candado->release();
        }
        return $n;
    }

    /**
     * Ata a mano, a la ficha que la persona eligio, una unidad de un PDF de varias (un RACDA, un
     * ROTC o una poliza de flota) que no se enlazo sola, como un VIN del BL (atarVin): la placa o
     * el serial que el PDF nombra y no esta en el sistema ('faltan'), o uno de sus equipos
     * reconocidos que no entro (ya tenia ese documento...). Pasa por las mismas puertas que el
     * enlace solo (aplicar) y, si la ficha ya tiene ese documento, pide $reemplazar. La fila queda
     * Aplicado cuando no le falta ninguna.
     */
    public function atarFalta(string $link, string $codigo, int $idEquipo, bool $reemplazar = false): array
    {
        $p = $this->propuestaGuardada($link);
        $tipo = $p['tipo'] ?? null;
        if (!$p || !isset(self::NOMBRES[$tipo])) {
            return ['ok' => false, 'mensaje' => self::YA_NO_POR_ENLAZAR];
        }
        if ($tipo === self::EMBARQUE) {
            return ['ok' => false, 'mensaje' => self::BL_VIN_POR_VIN];
        }
        $cod = $this->lector->codigo($codigo);
        $k = collect($p['faltan'] ?? [])->search(fn ($f) => $this->lector->codigo((string) $f['codigo']) === $cod);
        // Si no es una que falta, uno de sus equipos reconocidos que aun no lo tiene.
        $i = $k === false && $this->esPropuestaSinAplicar($link)
            ? collect($p['equipos'] ?? [])->search(fn ($f) => empty($f['auxiliar'])
                && in_array($cod, $this->codigos([$f['placa'] ?? null, $f['serial'] ?? null]), true) && !$this->yaEnlazado($p, $f))
            : false;
        if ($k === false && $i === false) {
            return ['ok' => false, 'mensaje' => 'Esa unidad ya no falta en este PDF. Recarga la tabla.'];
        }
        $otroDelPdf = collect($p['equipos'] ?? [])->search(fn ($f) => (int) $f['id'] === $idEquipo && empty($f['auxiliar']));
        if ($otroDelPdf !== false && $otroDelPdf !== $i) {
            return ['ok' => false, 'mensaje' => 'Ese equipo ya esta en este PDF: elige otro.'];
        }
        $fila = $this->consulta()->where('e.ID_EQUIPO', $idEquipo)->first();
        if (!$fila) return ['ok' => false, 'mensaje' => 'Ese equipo ya no existe.'];

        // La propuesta con ESTE equipo en el lugar de la unidad (y su parte, en un ROTC de flota):
        // se guarda ANTES de aplicar, que la lee de la tabla (parteDeFlota); si no entra, vuelve.
        $nueva = $p;
        $rotc = $k !== false ? ($p['faltan'][$k]['rotc'] ?? null) : ($p['equipos'][$i]['rotc'] ?? null);
        $ficha = ['coincide_por' => 'lo elegido a mano'] + $this->ficha($fila) + ($rotc ? ['rotc' => $rotc] : []);
        if ($k !== false) {
            array_splice($nueva['faltan'], $k, 1);
            $nueva['equipos'][] = $ficha;
        } elseif ((int) $p['equipos'][$i]['id'] !== $idEquipo) {
            $nueva['equipos'][$i] = $ficha;
        }
        $filaDelPdf = VerificacionDocumento::where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($link))
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)->first();
        $filaDelPdf->update(['PROPUESTA' => $nueva]);

        $r = $this->aplicar($idEquipo, $tipo, $link, $p['vence'] ?? null, $p['emision'] ?? null, $reemplazar, false, false, false);
        if (!$r['ok']) {
            $filaDelPdf->update(['PROPUESTA' => $p]);
            return !empty($r['requiere_pisar'])
                ? ['ok' => false, 'requiere_pisar' => true, 'mensaje' => 'Esa ficha ya tiene ' . self::NOMBRES[$tipo] . '.']
                : $r;
        }

        $porEnlazar = count($nueva['faltan'] ?? []) + count($this->sinEnlazar($link, $nueva));
        $filaDelPdf->update(['MOTIVO' => $this->resumenDeVarias($nueva, $porEnlazar)]);

        // La fila que al leerlo no reconocio ninguna ("sin ficha") ya tiene una: se queda con este
        // equipo y pasa a "Sin enlazar" mientras falten (no "Sin ficha" con unidades enlazadas).
        // Sin unidades que falten ni equipos sin enlazar, el PDF quedo entero: Aplicado.
        if ($filaDelPdf->ESTADO === VerificacionDocumento::SIN_FICHA) {
            $filaDelPdf->update(['ESTADO' => VerificacionDocumento::POR_ENGANCHAR, 'ID_EQUIPO' => $idEquipo,
                'PLACA' => $fila->PLACA, 'SERIAL' => $fila->SERIAL_CHASIS]);
        }
        if (!$porEnlazar) $this->cerrarPropuesta($link, $this->quedaPorRevisar($nueva));

        return ['ok' => true, 'mensaje' => self::NOMBRES[$tipo] . ' enlazado al equipo de serial ' . ($fila->SERIAL_CHASIS ?: $idEquipo) . '.'];
    }

    /**
     * El detalle de cada PDF de varias unidades (un BL, un RACDA, un ROTC o una póliza de flota),
     * con las MISMAS claves que $filas: que tiene HOY la ficha de cada unidad, en cualquier estado
     * de la fila. 'este' = tiene este PDF (de un ROTC de flota, SU parte de 3 hojas); 'otro' =
     * tiene otro documento de ese tipo (el que ya tenia, o uno que se puso despues); 'sin' = no
     * tiene ninguno. Se mira la ficha y no lo que anoto la carga: una parte enlazada y luego
     * cambiada ya no es "este". Cada unidad lleva el PDF de su ficha, que abre su boton, y su
     * id, aux (es un auxiliar) y tipo (el nombre del documento en su ficha) para enseñar al lado
     * los datos de esa ficha, y clase: su tipo de equipo (CAMIONETA, PAYLOADER...).
     * Unas pocas consultas por pagina, no por fila.
     *
     * @return array<int, array{este: list<array>, otro: list<array>, sin: list<array>}>
     */
    public function unidadesDeVarias(iterable $filas): array
    {
        $varias = [];
        foreach ($filas as $k => $fila) {
            $p = $fila?->PROPUESTA;
            if ($p && !empty($p['link']) && $this->esDeVarias($p) && !empty($p['equipos'])) $varias[$k] = $p;
        }

        // Los VIN de un BL que no estaban en el sistema y se ataron DESPUES a mano (atarVin) no
        // estan en 'equipos': se suman, con su ficha, para que la lista tenga todas las unidades.
        $bls = array_filter($varias, fn ($p) => $p['tipo'] === self::EMBARQUE && !empty($p['embarque']['no_registrados']));
        $suEmbarque = $bls ? array_filter($this->embarquesDe($bls)) : [];
        if ($suEmbarque) {
            $atados = DB::table('embarque_equipo as ee')->join('equipos as e', 'e.ID_EQUIPO', '=', 'ee.ID_EQUIPO')
                ->leftJoin('documentacion as d', 'd.ID_EQUIPO', '=', 'ee.ID_EQUIPO')
                ->whereIn('ee.ID_EMBARQUE', array_unique($suEmbarque))->whereNotNull('ee.VIN')
                ->get(['ee.ID_EMBARQUE', 'ee.ID_EQUIPO', 'ee.VIN', 'e.SERIAL_CHASIS', 'd.PLACA']);
            foreach ($suEmbarque as $k => $idEmbarque) {
                $vins = array_flip(array_map(fn ($v) => $this->lector->codigo((string) $v), $varias[$k]['embarque']['no_registrados']));
                $ya = array_flip(array_column($varias[$k]['equipos'], 'id'));
                foreach ($atados as $r) {
                    if ((int) $r->ID_EMBARQUE !== (int) $idEmbarque || isset($ya[$r->ID_EQUIPO])
                        || !isset($vins[$this->lector->codigo((string) $r->VIN)])) continue;
                    $varias[$k]['equipos'][] = ['id' => (int) $r->ID_EQUIPO, 'auxiliar' => false,
                        'placa' => $r->PLACA, 'serial' => $r->SERIAL_CHASIS];
                }
            }
        }

        // Los enlaces de hoy, por tipo y por tabla: [tipo][aux|eq][id] => link.
        $ids = [];
        foreach ($varias as $p) {
            foreach ($p['equipos'] as $e) $ids[$p['tipo']][empty($e['auxiliar']) ? 'eq' : 'aux'][] = (int) $e['id'];
        }
        $hoy = [];
        foreach ($ids as $tipo => $porTabla) {
            foreach ($porTabla as $tabla => $lista) {
                $lista = array_values(array_unique($lista));
                $colAux = EquipoAuxiliar::DOCS[self::TIPOS_AUXILIAR[$tipo] ?? ''] ?? null;
                $colEq = DocumentacionDeEquipo::COLUMNAS[$tipo]['link'] ?? null;
                $hoy[$tipo][$tabla] = match (true) {
                    $tabla === 'aux'         => $colAux ? DB::table('equipos_auxiliares')->whereIn('ID_AUXILIAR', $lista)->pluck($colAux, 'ID_AUXILIAR')->all() : [],
                    $tipo === self::EMBARQUE => DB::table('embarque_equipo as ee')->join('embarques as e', 'e.ID_EMBARQUE', '=', 'ee.ID_EMBARQUE')
                                                    ->whereIn('ee.ID_EQUIPO', $lista)->pluck('e.LINK', 'ee.ID_EQUIPO')->all(),
                    default                  => $colEq ? DB::table('documentacion')->whereIn('ID_EQUIPO', $lista)->pluck($colEq, 'ID_EQUIPO')->all() : [],
                };
            }
        }

        // El tipo de cada equipo, para la tarjeta: [aux|eq][id] => nombre.
        $todos = ['eq' => [], 'aux' => []];
        foreach ($ids as $porTabla) foreach ($porTabla as $tabla => $lista) array_push($todos[$tabla], ...$lista);
        $clase = [
            'eq'  => $todos['eq'] ? DB::table('equipos as e')->join((new TipoEquipo)->getTable() . ' as t', 't.id', '=', 'e.id_tipo_equipo')
                         ->whereIn('e.ID_EQUIPO', array_unique($todos['eq']))->pluck('t.nombre', 'e.ID_EQUIPO')->all() : [],
            'aux' => array_map(fn ($t) => EquipoAuxiliar::etiquetaTipo((string) $t), $todos['aux']
                         ? DB::table('equipos_auxiliares')->whereIn('ID_AUXILIAR', array_unique($todos['aux']))->pluck('TIPO', 'ID_AUXILIAR')->all() : []),
        ];

        $porFila = [];
        foreach ($varias as $k => $p) {
            $piezas = $p['flota_rotc']['piezas'] ?? [];
            $grupos = ['este' => [], 'otro' => [], 'sin' => []];
            foreach ($p['equipos'] as $e) {
                $actual = $hoy[$p['tipo']][empty($e['auxiliar']) ? 'eq' : 'aux'][(int) $e['id']] ?? null;
                $grupo = match (true) {
                    $this->mismoArchivo($actual, $piezas[$e['id']] ?? $p['link']) => 'este',
                    (string) $actual !== ''                                        => 'otro',
                    default                                                        => 'sin',
                };
                $grupos[$grupo][] = [
                    'placa'  => (string) (($e['placa'] ?? null) ?: ($e['serial'] ?? '')),
                    'serial' => (string) ($e['serial'] ?? ''),
                    'link'   => $grupo === 'sin' ? null : $actual,
                    'id'     => (int) $e['id'],
                    'aux'    => !empty($e['auxiliar']),
                    'tipo'   => empty($e['auxiliar']) ? $p['tipo'] : (self::TIPOS_AUXILIAR[$p['tipo']] ?? $p['tipo']),
                    'clase'  => (string) ($clase[empty($e['auxiliar']) ? 'eq' : 'aux'][(int) $e['id']] ?? ''),
                ];
            }
            $porFila[$k] = $grupos;
        }
        return $porFila;
    }

    /**
     * Las unidades de cada PDF de varias que se atan a mano desde su fila (la vista pinta una
     * linea "Falta la placa X" con su boton de enlazar por cada una), con las MISMAS claves que $filas:
     * lo que el PDF nombra y no esta en el sistema y, mientras la fila siga sin enlazar, sus
     * equipos reconocidos que no entraron. Cada una: codigo (lo que se busca), que ('placa' o
     * 'serial') y suyo (es un equipo reconocido: ya esta en el sistema).
     */
    public function unidadesSinAtar(iterable $filas): array
    {
        $porFila = [];
        foreach ($filas as $k => $fila) {
            $p = $fila?->PROPUESTA;
            $tipo = $p['tipo'] ?? null;
            if (!$p || $tipo === self::EMBARQUE || !isset(self::NOMBRES[$tipo]) || empty($p['link'])) continue;
            $que = self::queFalta($p);
            $unidades = array_map(fn ($f) => ['codigo' => $f['codigo'], 'que' => $que, 'suyo' => false], $p['faltan'] ?? []);
            // El BL ya salio arriba: esDeVarias aqui es un RACDA, un ROTC o una poliza de flota.
            // El ESTADO de la fila ya dice que la propuesta sigue sin aplicar: sin volver a
            // preguntarlo a la base por cada fila (sinEnlazar con $comprobada).
            if ($this->esDeVarias($p) && in_array($fila->ESTADO, VerificacionDocumento::DE_LA_CARGA, true)) {
                foreach ($this->sinEnlazar($p['link'], $p, true) as $f) {
                    $unidades[] = ['codigo' => ($f[$que] ?? null) ?: ($f['serial'] ?? null) ?: ($f['placa'] ?? null), 'que' => $que, 'suyo' => true];
                }
            }
            if ($unidades) $porFila[$k] = $unidades;
        }
        return $porFila;
    }

    /** Los equipos reconocidos de la propuesta que aun no tienen el PDF (el enlace solo no los pudo poner). */
    private function sinEnlazar(string $link, array $p, bool $comprobada = false): array
    {
        if (!$comprobada && !$this->esPropuestaSinAplicar($link)) return [];
        return array_values(array_filter($p['equipos'] ?? [], fn ($f) => empty($f['auxiliar']) && !$this->yaEnlazado($p, $f)));
    }

    /** El PDF ya esta en la ficha de ese equipo de la propuesta (el ensayo de aplicar no escribe nada). */
    private function yaEnlazado(array $p, array $f): bool
    {
        return $this->aplicar((int) $f['id'], $p['tipo'], $p['link'], $p['vence'] ?? null, $p['emision'] ?? null,
            false, true, !empty($f['auxiliar']), false)['mensaje'] === self::YA_ENLAZADO;
    }

    /**
     * " No se consiguio en el sistema el VIN X." (o "se consiguieron ... los VIN", hasta 5), o '' si no falta ninguno.
     * $que: 'VIN' (un BL), 'placa' (un RACDA) o 'serial' (un ROTC o una poliza de flota).
     */
    private static function fraseNoEstan(array $codigos, string $que = 'VIN'): string
    {
        if (!$codigos) return '';
        $uno = count($codigos) === 1;
        return ' No se ' . ($uno ? 'consiguio' : 'consiguieron') . ' en el sistema ' . match ($que) {
                'placa'  => $uno ? 'la placa ' : 'las placas ',
                'serial' => $uno ? 'el serial ' : 'los seriales ',
                default  => $uno ? 'el VIN ' : 'los VIN ',
            }
            . implode(', ', array_slice($codigos, 0, 5)) . (count($codigos) > 5 ? ' y ' . (count($codigos) - 5) . ' mas' : '') . '.';
    }

    /** Lo que se dice de las unidades de un PDF que faltan: placas en un RACDA, seriales en lo demas. */
    private static function queFalta(array $p): string
    {
        return ($p['tipo'] ?? null) === LectorDocumentoPdf::RACDA ? 'placa' : 'serial';
    }

    /**
     * Los VIN de un BL que no casaron con ninguna ficha y todavia no se ataron a mano (ver
     * atarVin). Se mira en el EMBARQUE y no en la fila: el mismo BL soltado varias veces deja
     * varias filas, y atado desde una, ya no falta en ninguna.
     */
    public function vinesSinAtar(?array $propuesta): array
    {
        return $this->vinesSinAtarDeVarias([$propuesta])[0];
    }

    /**
     * vinesSinAtar() de muchas propuestas a la vez (una pagina del panel): unas pocas consultas
     * en total, no por fila. Devuelve los VIN que faltan con las MISMAS claves que $propuestas.
     */
    public function vinesSinAtarDeVarias(array $propuestas): array
    {
        $conFaltan = array_filter($propuestas, fn ($p) => ($p['tipo'] ?? null) === self::EMBARQUE
            && !empty($p['embarque']['no_registrados']));
        $suEmbarque = $this->embarquesDe($conFaltan);

        $atados = [];   // ID_EMBARQUE => [codigo del VIN => true]
        if ($ids = array_values(array_unique(array_filter($suEmbarque)))) {
            foreach (DB::table('embarque_equipo')->whereIn('ID_EMBARQUE', $ids)->whereNotNull('VIN')
                         ->get(['ID_EMBARQUE', 'VIN']) as $r) {
                $atados[$r->ID_EMBARQUE][$this->lector->codigo((string) $r->VIN)] = true;
            }
        }

        $faltan = [];
        foreach ($propuestas as $k => $p) {
            $suyos = $atados[$suEmbarque[$k] ?? 0] ?? [];
            $faltan[$k] = !isset($conFaltan[$k]) ? [] : array_values(array_filter($p['embarque']['no_registrados'],
                fn ($v) => !isset($suyos[$this->lector->codigo($v)])));
        }
        return $faltan;
    }

    /**
     * El ID_EMBARQUE de cada BL, con las MISMAS claves (null si no se encuentra). Como
     * embarqueDelBl: por numero, todos de una vez; el de un BL sin numero (o que no se encuentre
     * por el), por su PDF.
     */
    private function embarquesDe(array $conFaltan): array
    {
        $nros = array_values(array_unique(array_filter(array_map(fn ($p) => $p['embarque']['nro'] ?? null, $conFaltan))));
        $idDe = [];
        if ($nros) {
            foreach (Embarque::whereIn('NRO_BL', $nros)->get(['ID_EMBARQUE', 'NRO_BL']) as $e) {
                $idDe[self::claveBl($e->NRO_BL)] = $e->ID_EMBARQUE;
            }
        }
        $sinNumero = array_values(array_filter(array_map(fn ($p) => isset($idDe[self::claveBl($p['embarque']['nro'] ?? null)])
            ? null : DocumentoAnexo::driveIdDeLink($p['link'] ?? null), $conFaltan)));
        $idPorPdf = [];
        if ($sinNumero) {
            $porPdf = Embarque::where(function ($q) use ($sinNumero) {
                foreach ($sinNumero as $driveId) $q->orWhere('LINK', 'like', '/storage/google/' . $driveId . '%');
            })->get(['ID_EMBARQUE', 'LINK']);
            foreach ($porPdf as $e) $idPorPdf[DocumentoAnexo::driveIdDeLink($e->LINK)] = $e->ID_EMBARQUE;
        }
        return array_map(fn ($p) => $idDe[self::claveBl($p['embarque']['nro'] ?? null)]
            ?? $idPorPdf[DocumentoAnexo::driveIdDeLink($p['link'] ?? null) ?? ''] ?? null, $conFaltan);
    }

    /**
     * Fechas que la ficha guarda de cada documento (columnas de documentacion): emision, vence y
     * cuando se cargo. null donde ese documento no la tiene. Las usa la caja de enlazar
     * (equipoParaAtar) para enseñar las del documento que la ficha YA tiene.
     */
    private const FECHAS_DEL_DOC = [
        LectorDocumentoPdf::PROPIEDAD => ['emision' => 'd.FECHA_EMISION_PROPIEDAD', 'vence' => null, 'cargado' => 'd.PROPIEDAD_FECHA_SUBIDA'],
        LectorDocumentoPdf::POLIZA    => ['emision' => 'd.FECHA_EMISION_POLIZA', 'vence' => 'd.FECHA_VENC_POLIZA', 'cargado' => 'd.POLIZA_FECHA_SUBIDA'],
        LectorDocumentoPdf::ROTC      => ['emision' => 'd.FECHA_EMISION_ROTC', 'vence' => 'd.FECHA_ROTC', 'cargado' => 'd.ROTC_FECHA_SUBIDA'],
        LectorDocumentoPdf::RACDA     => ['emision' => 'd.FECHA_EMISION_RACDA', 'vence' => 'd.FECHA_RACDA', 'cargado' => 'd.RACDA_FECHA_SUBIDA'],
        self::CERTIFICADO             => ['emision' => null, 'vence' => 'd.FECHA_ADICIONAL', 'cargado' => 'd.ADICIONAL_FECHA_SUBIDA'],
        self::COMPRAVENTA             => ['emision' => null, 'vence' => null, 'cargado' => 'd.ADICIONAL_2_FECHA_SUBIDA'],
    ];

    /**
     * Fichas para enlazar a mano un VIN que falta, una unidad o un PDF sin enlazar (lo que se
     * escriba en la caja de enlazar, junto al PDF): las que contienen lo buscado en su serial, placa o codigo, y las de serial o placa
     * PARECIDOS —uno o dos caracteres distintos, como un digito de control mal copiado o una
     * letra mal leida—. Primero la IGUAL a lo buscado, luego lo mas parecido (distancia). Cada
     * una dice su tipo, si ya esta en un embarque (y desde cuando) y, con $tipo, si ya tiene ese
     * documento y sus fechas.
     */
    public function buscarEquipo(string $buscado, ?string $tipo = null): array
    {
        $cod = $this->lector->codigo($buscado);
        if (strlen($cod) < 3) return [];

        $serial = self::sqlCodigo('e.SERIAL_CHASIS');
        $placa = self::sqlCodigo('d.PLACA');
        $filas = $this->consultaParaAtar()
            ->where(function ($w) use ($cod, $serial, $placa) {
                $w->whereRaw("$serial LIKE ?", ['%' . $cod . '%'])
                  ->orWhereRaw("$placa LIKE ?", ['%' . $cod . '%'])
                  ->orWhereRaw(self::sqlCodigo('e.CODIGO_PATIO') . ' LIKE ?', ['%' . $cod . '%']);
                // Un VIN con un caracter cambiado comparte el principio o el final.
                if (strlen($cod) >= 10) {
                    $w->orWhereRaw("$serial LIKE ?", [substr($cod, 0, 8) . '%'])
                      ->orWhereRaw("$serial LIKE ?", ['%' . substr($cod, -6)]);
                }
                // Y una placa mal leida (6 o 7 caracteres), su principio o su final.
                if (strlen($cod) >= 5 && strlen($cod) <= 9) {
                    $w->orWhereRaw("$placa LIKE ?", [substr($cod, 0, 4) . '%'])
                      ->orWhereRaw("$placa LIKE ?", ['%' . substr($cod, -4)]);
                }
            })
            // Primero lo que contiene lo buscado, luego lo que comparte el FINAL (el numero de
            // serie del VIN, casi unico) y al ultimo el PRINCIPIO (fabricante y modelo: pueden ser
            // cientos de unidades). Sin orden, el tope se quedaba con filas cualquiera y el equipo
            // bueno podia no salir. Comparar unos miles de seriales aqui abajo es inmediato.
            ->orderByRaw("CASE WHEN $serial LIKE ? THEN 0 WHEN $serial LIKE ? THEN 1 ELSE 2 END",
                ['%' . $cod . '%', '%' . substr($cod, -6)])
            ->limit(2000)->get();

        $nros = Embarque::whereIn('ID_EMBARQUE', $filas->pluck('ID_EMBARQUE')->filter()->unique())->pluck('NRO_BL', 'ID_EMBARQUE');
        return $filas
            ->map(function ($f) use ($cod) {
                $suyo = $this->lector->codigo((string) $f->SERIAL_CHASIS);
                $suPlaca = $this->lector->codigo((string) $f->PLACA);
                $suCodigo = $this->lector->codigo((string) $f->CODIGO_PATIO);
                if (in_array($cod, [$suyo, $suPlaca, $suCodigo], true)) return [$f, -1];   // IGUAL
                if ($suyo !== '' && str_contains($suyo, $cod) || $suPlaca !== '' && str_contains($suPlaca, $cod)
                    || $suCodigo !== '' && str_contains($suCodigo, $cod)) {
                    return [$f, 0];
                }
                // Parecido: hasta 3 caracteres distintos en el serial (17) y hasta 2 en la placa (6-7).
                $porSerial = $suyo !== '' ? levenshtein($cod, $suyo) : PHP_INT_MAX;
                $porPlaca = $suPlaca !== '' ? levenshtein($cod, $suPlaca) : PHP_INT_MAX;
                return [$f, min($porSerial <= 3 ? $porSerial : PHP_INT_MAX, $porPlaca <= 2 ? $porPlaca : PHP_INT_MAX)];
            })
            ->filter(fn ($par) => $par[1] !== PHP_INT_MAX)
            ->sortBy(fn ($par) => $par[1])
            ->take(8)
            ->map(fn ($par) => $this->equipoParaAtar($par[0], $par[1], $tipo, $nros))
            ->values()->all();
    }

    /** La consulta de equipos de la caja de enlazar: la de siempre mas el tipo, el BL y las fechas de cada documento. */
    private function consultaParaAtar()
    {
        return $this->consulta()->addSelect('e.CODIGO_PATIO')
            // Para elegir bien en la lista: de que tipo es y, del documento que ya tiene, sus fechas.
            ->addSelect(DB::raw('(SELECT t.nombre FROM tipo_equipos t WHERE t.id = e.id_tipo_equipo) as TIPO_EQUIPO'))
            ->addSelect(DB::raw('(SELECT ee.created_at FROM embarque_equipo ee WHERE ee.ID_EQUIPO = e.ID_EQUIPO) as BL_DESDE'))
            ->addSelect(array_values(array_unique(array_filter(array_merge(...array_map('array_values', array_values(self::FECHAS_DEL_DOC)))))));
    }

    /** Un equipo de consultaParaAtar como lo pinta la caja de enlazar (ver cpdfAtarFila en panel.blade.php). */
    private function equipoParaAtar(object $f, int $distancia, ?string $tipo, $nros): array
    {
        return [
            'id' => (int) $f->ID_EQUIPO, 'serial' => $f->SERIAL_CHASIS, 'placa' => $f->PLACA,
            'codigo' => $f->CODIGO_PATIO,
            'nombre' => trim(($f->MARCA ?? '') . ' ' . ($f->MODELO ?? '')) ?: ('Equipo #' . $f->ID_EQUIPO),
            'tipo' => $f->TIPO_EQUIPO,
            // -1 igual a lo buscado, 0 lo contiene, 1-3 caracteres distintos. La pantalla
            // muestra solo los mas cercanos y deja el resto detras de un enlace.
            'distancia' => $distancia,
            'bl' => $f->ID_EMBARQUE ? ($nros[$f->ID_EMBARQUE] ?? 'sin numero') : null,
            'bl_desde' => $this->soloFecha($f->BL_DESDE),
            // Si ya tiene ESTE documento (al atarlo se pregunta antes de reemplazarlo) y sus
            // fechas, para ver si el PDF que se ata es el mismo que ya esta.
            'tiene' => $tiene = $tipo !== null && !empty($this->ficha($f)['links'][$tipo]),
            'actual' => $tiene ? array_map(fn ($col) => $col ? $this->soloFecha($f->{substr($col, 2)}) : null,
                self::FECHAS_DEL_DOC[$tipo] ?? []) : null,
        ];
    }

    /**
     * Ata a mano un VIN del BL que no caso con ninguna ficha (el serial de la ficha difiere en
     * algo) a la ficha que la persona eligio. Pasa por las mismas puertas que el enlace solo
     * (aplicarEmbarque: un equipo en otro embarque no se mueve), guarda el VIN COMO LO DICE EL
     * BL y no toca el serial de la ficha: cual de los dos esta bien lo decide una persona.
     */
    public function atarVin(string $link, string $vin, int $idEquipo): array
    {
        $p = $this->propuestaGuardada($link);
        $vin = collect($this->vinesSinAtar($p))->first(fn ($v) => $this->lector->codigo($v) === $this->lector->codigo($vin));
        if (!$vin) return ['ok' => false, 'mensaje' => 'Ese VIN ya no falta en este BL. Recarga la tabla.'];

        // Uno que ya esta en ESTE BL tiene su propio VIN: atarle otro se lo pisaria.
        $nro = $p['embarque']['nro'] ?? null;
        $idEmbarque = $this->embarqueDelBl($nro, $link)?->ID_EMBARQUE;
        $suVin = $idEmbarque ? DB::table('embarque_equipo')->where('ID_EMBARQUE', $idEmbarque)->where('ID_EQUIPO', $idEquipo)->first(['VIN']) : null;
        if ($suVin) {
            return ['ok' => false, 'mensaje' => 'Ese equipo ya esta en este BL' . ($suVin->VIN ? ' con el VIN ' . $suVin->VIN : '') . ': elige otro.'];
        }

        $r = $this->aplicarEmbarque($idEquipo, $link, false, false, false);
        if (!$r['ok']) return $r;

        // aplicarEmbarque lo enlazo sin VIN (no estaba entre los suyos): se guarda el del BL.
        DB::table('embarque_equipo')->where('ID_EQUIPO', $idEquipo)->update(['VIN' => $vin]);

        // Las filas de ESE BL (pudo soltarse varias veces) cuentan cuantas faltan ahora. Sin
        // numero de BL, solo la suya: el numero es lo unico que dice que dos filas son el mismo BL.
        $serial = Equipo::whereKey($idEquipo)->value('SERIAL_CHASIS');
        [$porEnlazar] = $this->porEnlazarDelBl($p, $link);
        $driveId = DocumentoAnexo::driveIdDeLink($link);
        $this->filasDelBl($nro, $driveId)
            ->each(fn ($fila) => $fila->update(['MOTIVO' => $this->resumenDeVarias($fila->PROPUESTA, $porEnlazar)]));

        // La fila que al leerlo no reconocio ninguna ("sin ficha") se queda con el equipo enlazado
        // y pasa a "Sin enlazar" mientras falten VIN. Sin VIN que falten y con todas sus unidades
        // reconocidas en el embarque, el BL quedo entero: Aplicado.
        $suFila = VerificacionDocumento::where('DRIVE_ID', $driveId)->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA);
        (clone $suFila)->whereNull('ID_EQUIPO')->update(['ID_EQUIPO' => $idEquipo]);
        (clone $suFila)->where('ESTADO', VerificacionDocumento::SIN_FICHA)->update(['ESTADO' => VerificacionDocumento::POR_ENGANCHAR]);
        if (!$porEnlazar) $this->cerrarPropuesta($link, $this->quedaPorRevisar($p));

        return ['ok' => true, 'mensaje' => "VIN $vin enlazado al equipo de serial $serial."];
    }

    /**
     * Quita de "Por enlazar" una unidad de un PDF de varias que NO se va a enlazar (la papelera de
     * su linea): un VIN del BL, una placa o serial que el PDF nombra y no esta en el sistema, o un
     * equipo reconocido que no entro. No toca ninguna ficha ni el PDF: solo la lista. Queda anotada
     * en 'quitados' (sigue contando en el total: "1 quitada de la lista"). Sin nada mas por
     * enlazar, la fila pasa a Aplicado, como al atar la ultima.
     */
    public function quitarFalta(string $link, string $codigo): array
    {
        $p = $this->propuestaGuardada($link);
        $tipo = $p['tipo'] ?? null;
        if (!$p || !isset(self::NOMBRES[$tipo])) return ['ok' => false, 'mensaje' => self::YA_NO_POR_ENLAZAR];
        $cod = $this->lector->codigo($codigo);
        $driveId = DocumentoAnexo::driveIdDeLink($link);
        $mismoCodigo = fn ($v) => $this->lector->codigo((string) $v) === $cod;
        $enEl = [];   // de un BL: los equipos que ya estan en su embarque

        if ($tipo === self::EMBARQUE) {
            $vin = collect($this->vinesSinAtar($p))->first($mismoCodigo);
            if (!$vin) return ['ok' => false, 'mensaje' => 'Ese VIN ya no falta en este BL. Recarga la tabla.'];
            $quitar = function (array $q) use ($vin, $mismoCodigo) {
                $q['embarque']['no_registrados'] = array_values(array_filter($q['embarque']['no_registrados'] ?? [], fn ($v) => !$mismoCodigo($v)));
                $q['quitados'] = array_values(array_unique([...($q['quitados'] ?? []), $vin]));
                return $q;
            };
            // Todas las filas de ESE BL (pudo soltarse varias veces), como atarVin: si no, el VIN
            // volveria a faltar desde la otra fila.
            $filas = $this->filasDelBl($p['embarque']['nro'] ?? null, $driveId);
            $nueva = $quitar($p);
            [$porEnlazar, $enEl] = $this->porEnlazarDelBl($nueva, $link);
            DB::transaction(function () use ($filas, $quitar, $porEnlazar) {
                foreach ($filas as $fila) {
                    $q = $quitar($fila->PROPUESTA);
                    $fila->update(['PROPUESTA' => $q, 'MOTIVO' => $this->resumenDeVarias($q, $porEnlazar)]);
                }
            });
            $quitado = "VIN $vin";
        } else {
            $nueva = $p;
            $k = collect($p['faltan'] ?? [])->search(fn ($f) => $mismoCodigo($f['codigo'] ?? ''));
            // Si no es una que falta, uno de sus equipos reconocidos que aun no lo tiene.
            $i = $k === false
                ? collect($this->sinEnlazar($link, $p))->first(fn ($f) => in_array($cod, $this->codigos([$f['placa'] ?? null, $f['serial'] ?? null]), true))
                : null;
            if ($k === false && !$i) return ['ok' => false, 'mensaje' => 'Esa unidad ya no falta en este PDF. Recarga la tabla.'];
            if ($k !== false) {
                $quitado = (string) $p['faltan'][$k]['codigo'];
                array_splice($nueva['faltan'], $k, 1);
            } else {
                $quitado = (string) (($i['serial'] ?? null) ?: ($i['placa'] ?? null) ?: $codigo);
                $nueva['equipos'] = array_values(array_filter($p['equipos'], fn ($f) => (int) $f['id'] !== (int) $i['id'] || !empty($f['auxiliar'])));
            }
            $nueva['quitados'] = array_values(array_unique([...($p['quitados'] ?? []), $quitado]));
            $porEnlazar = count($nueva['faltan'] ?? []) + count($this->sinEnlazar($link, $nueva));
            VerificacionDocumento::where('DRIVE_ID', $driveId)->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
                ->first()?->update(['PROPUESTA' => $nueva, 'MOTIVO' => $this->resumenDeVarias($nueva, $porEnlazar)]);
        }

        // Cerrada solo si quedo alguna enlazada: un PDF sin ninguna no es "Aplicado" (se descarta).
        $hayEnlazadas = $tipo === self::EMBARQUE ? (bool) $enEl : !empty($nueva['equipos']);
        if (!$porEnlazar && $hayEnlazadas) $this->cerrarPropuesta($link, $this->quedaPorRevisar($nueva));

        return ['ok' => true, 'mensaje' => "$quitado quitado de la lista."];
    }

    /**
     * Las filas de la carga de un BL: todas las de su numero (el mismo BL pudo soltarse varias
     * veces) o, sin numero, solo la de su PDF: el numero es lo unico que dice que dos filas son
     * el mismo BL.
     */
    private function filasDelBl(?string $nro, ?string $driveId): Collection
    {
        if (!$nro && !$driveId) return collect();
        return VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->where('TIPO', self::EMBARQUE)
            ->when($nro,
                fn ($q) => $q->whereRaw("UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(PROPUESTA, '$.embarque.nro')))) = ?", [self::claveBl($nro)]),
                fn ($q) => $q->where('DRIVE_ID', $driveId))
            ->get();
    }

    /**
     * Cuantas unidades de un BL quedan por enlazar: los VIN que faltan y sus equipos reconocidos
     * que aun no estan en el embarque. Tambien devuelve los ID_EQUIPO que ya estan en el.
     *
     * @return array{0: int, 1: list<int>}
     */
    private function porEnlazarDelBl(array $p, string $link): array
    {
        $embarque = $this->embarqueDelBl($p['embarque']['nro'] ?? null, $link);
        $enEl = $embarque ? DB::table('embarque_equipo')->where('ID_EMBARQUE', $embarque->ID_EMBARQUE)->pluck('ID_EQUIPO')->all() : [];
        return [count($this->vinesSinAtar($p)) + count(array_diff(array_column($p['equipos'] ?? [], 'id'), $enEl)), $enEl];
    }

    /**
     * Los VIN de un BL que la persona ya quito de la lista (quitarFalta) en otra fila de ese
     * mismo numero: al soltarlo otra vez no vuelven a faltar.
     */
    private function vinesQuitadosDelBl(?string $nro): array
    {
        $quitados = [];
        foreach ($this->filasDelBl($nro, null) as $fila) {
            foreach ($fila->PROPUESTA['quitados'] ?? [] as $v) $quitados[$this->lector->codigo((string) $v)] = (string) $v;
        }
        return $quitados;
    }

    /** El numero de un BL como lo compara MySQL: sin mayusculas ni espacios al final. */
    private static function claveBl(?string $nro): string
    {
        return mb_strtoupper(rtrim((string) $nro));
    }

    /**
     * El embarque de un BL: el de su numero o, sin numero (o si no se encuentra por el), el de
     * su PDF. Es la UNICA forma de buscarlo: la usan enlazar (aplicarEmbarque), atar un VIN
     * (atarVin) y saber que VIN faltan (vinesSinAtarDeVarias). Cada una lo buscaba a su manera
     * y un BL sin numero no se encontraba al atar: el mismo VIN acababa en dos equipos.
     */
    private function embarqueDelBl(?string $nro, ?string $link): ?Embarque
    {
        if ($nro && ($embarque = Embarque::where('NRO_BL', $nro)->first())) return $embarque;
        $driveId = DocumentoAnexo::driveIdDeLink($link);
        return $driveId ? Embarque::where('LINK', 'like', '/storage/google/' . $driveId . '%')->first() : null;
    }

    /**
     * Ata a mano, a la ficha que eligio la persona (buscandola por serial, placa o codigo), un PDF
     * de la carga que no se enlazo solo: no se supo de quien era, lo leyo la IA o venia con algo
     * que mirar (pedido 05-10-2026). Pasa por las MISMAS puertas que el enlace solo (aplicar): no
     * retrocede un vencimiento ni cambia uno con fecha por uno sin ella, y si la ficha ya tiene
     * ese documento pide $reemplazar. Sin fecha leida queda para revisar (como ENLAZAR_Y_REVISAR).
     * El BL no va por aqui: es de varios equipos y se ata VIN por VIN (atarVin).
     */
    public function atarDocumento(string $link, int $idEquipo, bool $reemplazar = false): array
    {
        $p = $this->propuestaGuardada($link);
        $tipo = $p['tipo'] ?? null;
        if (!$p || !$this->esPropuestaSinAplicar($link)) {
            return ['ok' => false, 'mensaje' => self::YA_NO_POR_ENLAZAR];
        }
        if ($tipo === self::EMBARQUE) {
            return ['ok' => false, 'mensaje' => self::BL_VIN_POR_VIN];
        }
        if (!isset(self::NOMBRES[$tipo]) || ($p['estado'] ?? null) === self::OTRO_DOCUMENTO) {
            return ['ok' => false, 'mensaje' => 'No se sabe que documento es: descartalo y vuelve a soltarlo eligiendo su tipo.'];
        }
        // Un PDF de VARIAS unidades (un RACDA, un ROTC de flota) se enlaza a cada una por su lado:
        // atarlo aqui a una lo daria por terminado y las demas se quedarian sin el.
        if (count($p['equipos'] ?? []) > 1 || !empty($p['flota_rotc']) || isset($p['faltan'])) {
            return ['ok' => false, 'mensaje' => 'Este PDF es de varias unidades: cada una se enlaza desde su fila.'];
        }

        $vence = $p['vence'] ?? null;
        $r = $this->aplicar($idEquipo, $tipo, $link, $vence, $p['emision'] ?? null, $reemplazar, false, false, false);
        if (!empty($r['requiere_pisar'])) {
            // El mensaje de aplicar habla de fechas comparadas, y aqui no se comparo nada.
            $r['mensaje'] = isset(DocumentacionDeEquipo::VENCIMIENTO[$tipo]) && !$vence
                ? 'Esa ficha ya tiene ' . self::NOMBRES[$tipo] . ' y este PDF no trae fecha: no se reemplaza.'
                : 'Esa ficha ya tiene ' . self::NOMBRES[$tipo] . '.';
            if (isset(DocumentacionDeEquipo::VENCIMIENTO[$tipo]) && !$vence) unset($r['requiere_pisar']);
        }
        if (!$r['ok']) return $r;

        $sinFecha = isset(DocumentacionDeEquipo::VENCIMIENTO[$tipo]) && !$vence;
        $this->cerrarPropuesta($link, $sinFecha);
        $equipo = Equipo::with('documentacion:ID_EQUIPO,PLACA')->find($idEquipo);
        VerificacionDocumento::where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($link))
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->update([
                'ID_EQUIPO' => $idEquipo, 'ID_AUXILIAR' => null,
                'PLACA' => $equipo?->documentacion?->PLACA, 'SERIAL' => $equipo?->SERIAL_CHASIS,
                'MOTIVO' => VerificacionDocumento::motivoQueCabe('Enlazado a mano al equipo de serial ' . ($equipo?->SERIAL_CHASIS ?: $idEquipo)
                    . '.' . ($sinFecha ? ' ' . self::SIN_VENCIMIENTO : '')),
            ]);

        return ['ok' => true, 'mensaje' => self::NOMBRES[$tipo] . ' enlazado al equipo de serial ' . ($equipo?->SERIAL_CHASIS ?: $idEquipo) . '.'];
    }

    /** Los datos del BL que se anotaron al analizar su PDF (propuesta['embarque']), o null. */
    private function datosDeEmbarque(string $link): ?array
    {
        $p = $this->propuestaGuardada($link);
        if (($p['tipo'] ?? null) !== self::EMBARQUE || empty($p['embarque'])) return null;

        return $p['embarque'] + ['archivo' => $p['archivo'] ?? null,
            'vins' => array_column($p['equipos'] ?? [], 'vin_bl', 'id')];
    }

    /**
     * Enlaza UN equipo a su embarque. Un BL es de todos sus equipos, asi que las puertas son
     * las del documento compartido (como el RACDA), en este orden:
     *
     *   · El embarque es el de ese numero de BL (o, sin numero, el de ese mismo PDF; ver
     *     embarqueDelBl). Si ya existe, el equipo se liga a EL. Si este PDF es OTRO (no la misma
     *     hoja otra vez) y se solto despues, pasa a ser el del embarque y el anterior va a la
     *     papelera de Drive (pedido 05-10-2026: el bueno reemplaza al malo).
     *   · Un equipo llega en UN embarque: si ya esta en otro, moverlo pide $pisar.
     *   · Ya enlazado a este mismo BL: no hay nada que hacer.
     *
     * Como aplicarEnEquipo: $ensayo dice que haria sin escribir, y $cerrar pasa la fila de la
     * tabla a "Aplicado" (con la ultima ficha del BL).
     */
    private function aplicarEmbarque(int $idEquipo, string $link, bool $pisar, bool $ensayo, bool $cerrar): array
    {
        $bl = $this->datosDeEmbarque($link);
        if (!$bl) return ['ok' => false, 'mensaje' => 'No estan los datos de ese BL. Vuelve a soltar el PDF.'];

        $equipo = Equipo::find($idEquipo);
        if (!$equipo) return ['ok' => false, 'mensaje' => 'El equipo ya no existe.'];

        // Por su numero o, si no, por su PDF: el numero se puede corregir a mano en el visor
        // (EquipoController::guardarDatosEmbarque) y la propuesta guarda el que se leyo.
        $embarque = $this->embarqueDelBl($bl['nro'], $link);
        $nombreBl = 'BL ' . ($bl['nro'] ?? 'sin numero');
        if ($embarque && !$ensayo && $this->reemplazaAlDelEmbarque($embarque, $link)) {
            $this->cambiarPdfDelEmbarque($embarque, $link, $bl);
        }

        $actual = DB::table('embarque_equipo')->where('ID_EQUIPO', $idEquipo)->first();
        $enEste = $actual && $embarque && (int) $actual->ID_EMBARQUE === (int) $embarque->ID_EMBARQUE;
        if ($enEste) {
            if (!$ensayo && $cerrar) $this->cerrarPropuesta($link);
            return ['ok' => true, 'mensaje' => self::YA_ENLAZADO];
        }
        if ($actual && !$enEste && !$pisar) {
            $otro = Embarque::find($actual->ID_EMBARQUE);
            return ['ok' => false, 'requiere_pisar' => true,
                    'mensaje' => 'Este equipo ya esta en el embarque BL ' . ($otro?->NRO_BL ?? 'sin numero') . '.'];
        }

        if ($ensayo) {
            return ['ok' => true, 'ensayo' => true, 'mensaje' => 'ENSAYO — '
                . ($actual && !$enEste ? 'lo sacaria de su embarque y ' : '')
                . 'lo enlazaria al ' . $nombreBl . '. No se escribio nada.'];
        }

        DB::transaction(function () use (&$embarque, $bl, $link, $idEquipo, $actual, $enEste) {
            // El BL se escribe al crearlo; las demas unidades (y las copias) solo se enlazan.
            $embarque ??= Embarque::create([
                'NRO_BL' => $bl['nro'], 'BUQUE' => $bl['buque'],
                'PUERTO_CARGA' => $bl['puerto_carga'], 'PUERTO_DESCARGA' => $bl['puerto_descarga'],
                'FECHA_EMBARQUE' => $bl['fecha'], 'LINK' => $link, 'ARCHIVO' => $bl['archivo'],
                'UNIDADES' => $bl['unidades'], 'SUBIDO_POR' => auth()->id(),
            ]);

            if (!$enEste) {
                if ($actual) DB::table('embarque_equipo')->where('ID_EQUIPO', $idEquipo)->delete();
                DB::table('embarque_equipo')->insert([
                    'ID_EMBARQUE' => $embarque->ID_EMBARQUE, 'ID_EQUIPO' => $idEquipo,
                    'VIN' => $bl['vins'][$idEquipo] ?? null, 'ASOCIADO_POR' => auth()->id(),
                    'created_at' => now(),
                ]);
            }
        });

        EquipoAuditLog::registrar($idEquipo, 'upload_' . self::EMBARQUE, [
            'archivo' => basename($link), 'bl' => $bl['nro'], 'origen' => 'carga masiva',
        ]);

        if ($cerrar) $this->cerrarPropuesta($link);
        return ['ok' => true, 'mensaje' => 'Aplicado.'];
    }

    /**
     * ¿El PDF de $link tiene que pasar a ser el del embarque? Solo si es OTRA hoja (no la misma
     * soltada otra vez: mismo contenido) y se solto DESPUES que la que tiene; asi el reintento
     * de cada hora de un PDF viejo nunca le devuelve el malo. Si el del embarque no vino de la
     * carga masiva (se puso a mano), manda el que se suelta ahora.
     */
    private function reemplazaAlDelEmbarque(Embarque $embarque, string $link): bool
    {
        if ($this->mismoArchivo($embarque->LINK, $link)) return false;
        $filaDe = fn (?string $l) => VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($l))->first(['ID_REGISTRO', 'PROPUESTA']);
        $nuevo = $filaDe($link);
        if (!$nuevo) return false;
        $actual = $filaDe($embarque->LINK);
        if (!$actual) return true;
        $md5 = $nuevo->PROPUESTA['md5'] ?? null;
        if ($md5 && $md5 === ($actual->PROPUESTA['md5'] ?? null)) return false;
        return $nuevo->ID_REGISTRO > $actual->ID_REGISTRO;
    }

    /**
     * El embarque pasa a usar el PDF de $link (con los datos que este si trae) y el anterior va a
     * la papelera de Drive (retirarReemplazado: en local no se toca). Las filas del anterior
     * dejan de esperar: dicen que se reemplazo y el reintento de cada hora ya no las toma.
     */
    private function cambiarPdfDelEmbarque(Embarque $embarque, string $link, array $bl): void
    {
        $viejo = $embarque->LINK;
        $embarque->update(['LINK' => $link, 'ARCHIVO' => $bl['archivo']] + array_filter([
            'BUQUE' => $bl['buque'], 'PUERTO_CARGA' => $bl['puerto_carga'], 'PUERTO_DESCARGA' => $bl['puerto_descarga'],
            'FECHA_EMBARQUE' => $bl['fecha'], 'UNIDADES' => $bl['unidades'],
        ], fn ($v) => $v !== null && $v !== ''));

        VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->where('DRIVE_ID', DocumentoAnexo::driveIdDeLink($viejo))
            ->update([
                'ESTADO' => VerificacionDocumento::APLICADO, 'A_MANO' => false, 'updated_at' => now(),
                'MOTIVO' => mb_substr('Reemplazado por otro PDF del mismo BL (' . ($bl['archivo'] ?: 'sin nombre')
                    . '): este va a la papelera de Drive.', 0, self::MOTIVO_MAX),
            ]);
        Log::info('Carga masiva: el BL cambia de PDF', ['embarque' => $embarque->ID_EMBARQUE, 'antes' => $viejo, 'ahora' => $link]);
        $this->retirarReemplazado($viejo, $link, ['embarque' => $embarque->ID_EMBARQUE]);
    }

    // ── ¿Es el documento que se eligio? ───────────────────────────────────────────

    /** Estado de la propuesta cuyo PDF no es el documento que se eligio. */
    public const OTRO_DOCUMENTO = 'otro_documento';

    /**
     * Si el PDF NO es el documento que se eligio, que es: ['es' => tipo o null (ninguno de los
     * cuatro), 'por_ia' => bool, 'nota' => ?string]. Null si lo es o si no hay forma de saberlo.
     *
     * Primero el rotulo del propio texto (detectarTipo, gratis). Si no cuadra con lo elegido, o
     * no hay rotulo (escaneado, formato raro), decide la IA, que mira el PDF entero: la regla
     * del rotulo se puede equivocar con un encabezado mal escaneado y no se rechaza un titulo
     * bueno solo por eso (pero esa propuesta sale para revisar). Sin IA, manda el rotulo; y sin
     * rotulo tampoco, se da por bueno lo que dijo el usuario, tambien para revisar ($avisoTipo).
     *
     * El certificado y la compraventa no tienen rotulo que buscar: se toman como se eligieron.
     */
    private function esOtroDocumento(UploadedFile $archivo, string $pedido, string $texto): ?array
    {
        if (!isset(self::ROTULOS[$pedido])) return null;

        $porTexto = $texto !== '' ? $this->detectarTipo($texto) : null;
        if ($porTexto === $pedido) return null;

        $visto = $this->vistoPorIa($archivo, $pedido);
        if ($visto && $visto['tipo'] === $pedido) {
            // El rotulo decia otra cosa y la IA dice que si: vale lo elegido, pero con la
            // contradiccion a la vista para que una persona lo mire antes de aplicar.
            if ($porTexto) {
                $this->avisoTipo = 'El encabezado parece ' . mb_strtolower(self::NOMBRES[$porTexto]) . ', pero la IA confirma que es '
                    . mb_strtolower(self::NOMBRES[$pedido]) . ': no se enlaza solo; compruebalo.';
            }
            return null;
        }
        // La IA dijo que es otro de los cuatro, o que no es ninguno ("otro").
        if ($visto && ($visto['tipo'] || !empty($visto['otro']))) {
            return ['es' => $visto['tipo'], 'por_ia' => true, 'nota' => $visto['nota'] ?? null];
        }
        if ($porTexto) {
            return ['es' => $porTexto, 'por_ia' => false, 'nota' => null];
        }

        // Ni rotulo ni IA que lo confirme: se sigue con lo que dijo el usuario, pero avisando.
        // Si ademas no hay texto, la propuesta ya sale "no se pudo leer" por su cuenta.
        if ($texto !== '') {
            $this->avisoTipo = 'No se pudo confirmar que el PDF sea ' . mb_strtolower(self::NOMBRES[$pedido]) . ': no se enlaza solo; compruebalo.';
        }
        return null;
    }

    /**
     * La propuesta de un PDF que no es lo que se eligio: sin equipos (no se puede aplicar) y con
     * el porque, que es lo que se lee en la tabla. El archivo se queda en Drive hasta que alguien
     * lo descarte, igual que un "Sin ficha reconocida".
     */
    private function propuestaDeOtroDocumento(string $nombre, string $link, ?string $md5, string $pedido, array $otro): array
    {
        $es = $otro['es']
            ? 'es ' . mb_strtolower(self::NOMBRES[$otro['es']])
            : 'no es titulo, poliza, ROTC, RACDA ni BL';
        $aviso = 'No se asocio: se cargo como ' . mb_strtolower(self::NOMBRES[$pedido]) . ' pero el PDF ' . $es
            . ($otro['por_ia'] ? ' (segun la IA)' : '') . '. Descartalo o subelo con el tipo correcto.'
            . (!empty($otro['nota']) ? ' ' . $otro['nota'] : '');

        return [
            'archivo' => $nombre, 'link' => $link,
            // El tipo que se ELIGIO: la fila sale al filtrar por el documento que se estaba cargando.
            'tipo' => $pedido, 'tipo_nombre' => self::NOMBRES[$pedido],
            'es_realmente' => $otro['es'],
            'vence' => null, 'emision' => null, 'titular' => null, 'nro' => null, 'aseguradora' => null,
            'equipos' => [], 'estado' => self::OTRO_DOCUMENTO, 'aviso' => $aviso,
            'ia' => $otro['por_ia'], 'md5' => $md5,
        ];
    }

    // ── Reconocer que documento es ────────────────────────────────────────────────

    /**
     * El rotulo con el que cada documento se presenta. El ORDEN importa solo para desempatar:
     * los rotulos se solapan (una providencia RACDA nombra polizas y vehiculos, y un ROTC trae
     * "Fecha de Vencimiento" igual que una poliza), y en un empate manda el mas especifico.
     */
    private const ROTULOS = [
        LectorDocumentoPdf::RACDA     => '/PROVIDENCIA ADMINISTRATIVA|RACDA|REGISTRO NACIONAL DE TRANSPORTE TERRESTRE/u',
        // "Certificado de circulacion" SOLO no basta: el titulo de propiedad del INTT lo lleva en
        // la colilla de abajo, y un titulo escaneado cuyo encabezado no se leyo bien salia como
        // ROTC (visto con un titulo real, 25-09-2026). El del ROTC dice "... DE VEHICULO DE CARGA".
        LectorDocumentoPdf::ROTC      => '/\bROTC\b|CERTIFICADO DE CIRCULACI[OÓ]N DE VEH[IÍ]CULO DE CARGA/u',
        LectorDocumentoPdf::POLIZA    => '/P[OÓ]LIZA|POLIZA|CUADRO RECIBO|ASEGURAD/u',
        // "CERTIFICADO DE REGISTRO" a secas: es lo que dice la colilla del titulo ("CERTIFICADO
        // DE REGISTRO DE VEHICULO" partido en dos lineas), y a veces lo unico legible de un
        // titulo escaneado.
        LectorDocumentoPdf::PROPIEDAD => '/CERTIFICADO DE REGISTRO|T[IÍ]TULO DE PROPIEDAD/u',
        // El formulario CONGENBILL se anuncia "BILL OF LADING B/L NO. HCLKGT03".
        self::EMBARQUE                => '/BILL OF LADING|\bB\/L NO\b|CONOCIMIENTO DE EMBARQUE/u',
        // El certificado asociado y la compraventa no tienen rotulo: todavia no hay ejemplos
        // reales de sus formatos. Se toman como el tipo que se elige en el modal.
    ];

    /**
     * Pistas FLOJAS: dicen quien emitio el papel, no que papel es. Solo valen cuando ningun
     * rotulo de arriba aparecio, porque no pueden competir por posicion: el ROTC y la
     * providencia RACDA los emite tambien el INTT y lo ponen en su membrete, o sea ANTES que
     * su propio rotulo. Si compitieran, un ROTC con "INTT" en la cabecera se repartiria como
     * titulo de propiedad — el mismo fallo que se arreglo, pero al reves.
     */
    private const PISTAS = [
        LectorDocumentoPdf::PROPIEDAD => '/\bINTT\b/u',
    ];

    /**
     * De que tipo es el PDF, por lo que dice de si mismo (con esto se comprueba que sea el que se
     * eligio, ver esOtroDocumento). Gana el rotulo que aparece ANTES en el texto, porque un
     * documento se anuncia en su encabezado y lo de despues son menciones.
     *
     * Por que no vale mirarlos en un orden fijo (visto en la prueba real del 23-09-2026): el
     * titulo de propiedad del INTT se presenta en el caracter 3 ("Certificado de Registro de
     * Vehiculo") pero en su letra pequeña, por el caracter 2.879, nombra el "certificado de
     * circulacion". Con el orden fijo ganaba esa mencion y DOS titulos de propiedad se
     * repartian como si fueran ROTC — y aplicarlos habria metido el titulo en la casilla del
     * ROTC y tapado el ROTC bueno.
     */
    public function detectarTipo(string $texto): ?string
    {
        $t = preg_replace('/\s+/u', ' ', mb_strtoupper($texto, 'UTF-8'));

        $mejor = null;
        $donde = PHP_INT_MAX;
        foreach (self::ROTULOS as $tipo => $re) {
            if (!preg_match($re, $t, $m, PREG_OFFSET_CAPTURE)) continue;
            // Estricto: en un empate se queda el primero de ROTULOS, que es el mas especifico.
            if ($m[0][1] < $donde) {
                $donde = $m[0][1];
                $mejor = $tipo;
            }
        }
        if ($mejor) return $mejor;

        // Ningun documento se anuncio: se mira quien lo emite (ver PISTAS).
        foreach (self::PISTAS as $tipo => $re) {
            if (preg_match($re, $t)) return $tipo;
        }

        return null;
    }

    // ── De que equipo es ──────────────────────────────────────────────────────────

    /**
     * El equipo al que pertenece un titulo / poliza / ROTC. Primero por SERIAL (17
     * caracteres, no se repite) y si no, por PLACA. Si el serial apunta a uno y la placa a
     * otro, manda el serial y se avisa: el serial es el que no se confunde.
     *
     * Devuelve una lista (de 0 o 1) para que quien lo use no distinga este caso del RACDA.
     */
    private function equipoDelDocumento(array $leido): array
    {
        $seriales = array_filter(array_merge(
            [$leido['serial'] ?? null],
            $leido['seriales'] ?? [],
            $leido['seriales_flota'] ?? []
        ));
        $placas = array_filter(array_merge([$leido['placa'] ?? null], $leido['placas'] ?? []));

        // PRIMERO lo que el documento dice que es SUYO: el serial y la placa que van detras de
        // su rotulo (el certificado de un ROTC de flota, "Placa: ..." en un titulo). Solo si
        // no dan con nadie se mira todo lo que aparece en la hoja. Con un ROTC real (25-09-2026)
        // la hoja nombra 17 unidades de la flota y el certificado es de UNA: mirando todo a la
        // vez, se proponia la que saliera primero y se avisaba de "varias unidades".
        $filas = collect();
        $porQue = null;
        foreach ([[$leido['serial'] ?? null], [$leido['placa'] ?? null], $seriales, $placas] as $i => $lista) {
            $lista = array_values(array_filter($lista));
            if (!$lista) continue;
            $filas = $i % 2 === 0 ? $this->buscarPorSerial($lista) : $this->filasPorPlaca($lista, 5);
            if ($filas->isNotEmpty()) {
                $porQue = $i % 2 === 0 ? 'el serial ' . $filas->first()->SERIAL_CHASIS : 'la placa ' . $filas->first()->PLACA;
                $propio = $i < 2;
                break;
            }
        }
        $fila = $filas->first();
        if (!$fila) return [];

        // Un ROTC de FLOTA (o una poliza de flota sin su tabla de unidades leida; con ella va
        // por equiposDePolizaDeFlota) nombra varias unidades: se propone una (la de ID mas
        // bajo, siempre la misma) y se avisa, en vez de elegir una al azar sin decirlo. En un
        // ROTC el vencimiento es el de SU fila de la tabla (filaRotc, en proponer); el ROTC
        // entero de la flota ni llega aqui (propuestaDeFlota).
        if (!$propio && ($filas->count() > 1 || !empty($leido['flota']))) {
            $this->avisoFichas = 'El documento nombra ' . ($filas->count() > 1 ? 'varias unidades registradas' : 'varias unidades')
                . ': se propone ' . trim(($fila->MARCA ?? '') . ' ' . ($fila->MODELO ?? '')) . ($fila->PLACA ? ' (' . $fila->PLACA . ')' : '')
                . '. Comprueba que sea la correcta.';
        }

        // POR QUE se eligio esa ficha. Es lo primero que necesita saber quien mira la tabla
        // ("¿y como se que es de ESE equipo?"): el dato impreso en el PDF que cuadro EXACTO
        // con la ficha. Sin el, la propuesta es un acto de fe.
        return [['coincide_por' => $porQue] + $this->ficha($fila)];
    }

    /**
     * El AUXILIAR al que pertenece el documento. Solo por SERIAL: un auxiliar no tiene placa,
     * asi que es lo unico con lo que se le puede reconocer. Devuelve una lista de 0 o 1 para
     * que quien lo use no tenga que distinguir este caso del de los equipos.
     */
    private function auxiliarDelDocumento(array $leido): array
    {
        // Ademas de los seriales "de chasis", CUALQUIER codigo de la hoja (codigosEnTexto): el
        // serial de una soldadora o una planta suele ser corto ("S/N U1180512345") y no va
        // detras de un rotulo de carroceria, asi que el lector de siempre no lo veia. Se exige
        // que el codigo sea EXACTAMENTE el serial de un auxiliar, no un parecido.
        $seriales = array_values(array_unique(array_map('strtoupper', array_filter(array_merge(
            [$leido['serial'] ?? null],
            $leido['seriales'] ?? [],
            $leido['codigos'] ?? []
        )))));
        if (!$seriales) return [];

        $filas = EquipoAuxiliar::whereNull('deleted_at')
            ->whereIn(DB::raw(self::sqlCodigo('SERIAL')), $this->codigos($seriales))
            ->orderBy('ID_AUXILIAR')->limit(5)
            ->get(['ID_AUXILIAR', 'SERIAL', 'MARCA', 'MODELO',
                   'LINK_DOC_PROPIEDAD', 'LINK_CERTIFICADO', 'FECHA_VENCIMIENTO_CERT']);
        $fila = $filas->first();
        if (!$fila) return [];
        if ($filas->count() > 1) {
            $this->avisoFichas = 'El documento nombra varios auxiliares registrados: se propone '
                . trim(($fila->MARCA ?? '') . ' ' . ($fila->MODELO ?? '')) . ' (' . $fila->SERIAL . '). Comprueba que sea el correcto.';
        }
        return [['coincide_por' => 'el serial ' . $fila->SERIAL] + $this->fichaAuxiliar($fila)];
    }

    /** Los equipos que nombra la lista de placas de una providencia RACDA. */
    private function equiposDelRacda(array $leido): array
    {
        $placas = $leido['placas'] ?? [];
        if (!$placas) return [];

        // Todas las registradas (sin tope): lo que falta se decide con la lista entera; el
        // tope solo recorta lo que se propone, y se DICE (antes se cortaba en silencio).
        $filas = $this->filasPorPlaca($placas);
        $this->faltan = $this->noEstan($placas, $filas->pluck('PLACA')->all());
        if ($filas->count() > self::TOPE_UNIDADES) {
            $filas = $filas->take(self::TOPE_UNIDADES);
            $this->avisoFichas = 'La providencia nombra mas de ' . self::TOPE_UNIDADES . ' unidades registradas: aqui se proponen '
                . self::TOPE_UNIDADES . '. Las demas las enlaza la revision de la noche.';
        }

        // Cada ficha lleva POR QUE se la eligio: su propia placa, la que la providencia nombra.
        return array_map(
            fn ($f) => ['coincide_por' => 'la placa ' . $f['placa']] + $f,
            $this->fichas($filas)
        );
    }

    /**
     * Las unidades de una POLIZA DE FLOTA (su tabla "SE AMPARAN LOS SIGUIENTES VEHICULOS"): todas,
     * por su serial de carroceria, como un RACDA por sus placas (pedido 21-10-2026). Se enlaza sola
     * a cada una; las que no estan en el sistema se atan a mano desde su fila, como en un BL.
     */
    private function equiposDePolizaDeFlota(array $seriales): array
    {
        // Igual que el RACDA: lo que falta, contra todas las registradas; el tope, solo a lo propuesto.
        $filas = $this->buscarPorSerial($seriales, null);
        $this->faltan = $this->noEstan($seriales, $filas->pluck('SERIAL_CHASIS')->all());
        if ($filas->count() > self::TOPE_UNIDADES) {
            $filas = $filas->take(self::TOPE_UNIDADES);
            $this->avisoFichas = 'La poliza nombra mas de ' . self::TOPE_UNIDADES . ' unidades registradas: se proponen ' . self::TOPE_UNIDADES . '.';
        }

        return array_map(fn ($f) => ['coincide_por' => 'el serial ' . $f['serial']] + $f, $this->fichas($filas));
    }

    /**
     * Lo leido que no casa con ninguno de $delSistema (comparados como codigo(): sin guiones, O/0...),
     * como lo guarda la propuesta en 'faltan': [['codigo' => lo leido], ...], sin repetir.
     */
    private function noEstan(array $leidos, array $delSistema): array
    {
        $estan = array_flip($this->codigos($delSistema));
        $faltan = [];
        foreach ($leidos as $leido) {
            $cod = $this->lector->codigo((string) $leido);
            if ($cod !== '' && !isset($estan[$cod]) && !isset($faltan[$cod])) $faltan[$cod] = ['codigo' => (string) $leido];
        }
        return array_values($faltan);
    }

    /** Hasta $tope equipos (5; null = todos) con alguno de esos seriales, siempre en el mismo orden. */
    private function buscarPorSerial(array $seriales, ?int $tope = 5)
    {
        return $this->consulta()
            ->whereIn(DB::raw(self::sqlCodigo('e.SERIAL_CHASIS')), $this->codigos($seriales))
            ->orderBy('e.ID_EQUIPO')
            ->when($tope, fn ($q) => $q->limit($tope))
            ->get();
    }

    private function filasPorPlaca(array $placas, ?int $tope = null)
    {
        // La placa se compara sin guiones ni espacios ("A50AB1D" en la ficha, "A50-AB1D" en el
        // PDF) y con O/I/S como 0/1/5, igual que el lector (codigo()).
        $limpias = $this->codigos($placas);
        if (!$limpias) return collect();

        return $this->consulta()
            ->whereIn(DB::raw(self::sqlCodigo('d.PLACA')), $limpias)
            // Siempre el mismo orden: sin el, el tope (y "la primera") salian al azar.
            ->orderBy('e.ID_EQUIPO')
            ->when($tope, fn ($q) => $q->limit($tope))
            ->get();
    }

    /**
     * Placas o seriales como los compara el lector (LectorDocumentoPdf::codigo): sin guiones
     * ni espacios y con O, I, S como 0, 1, 5. El escaneo confunde esas letras con las cifras
     * (una poliza real escaneada, 25-09-2026, traia "8XVC508SODDLD2694" por "...S0DDLD2694").
     */
    private function codigos(array $valores): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($v) => $this->lector->codigo((string) $v), $valores))));
    }

    /**
     * Lo mismo que LectorDocumentoPdf::codigo(), en SQL, sobre la columna de la ficha.
     *
     * Tiene que hacer EXACTAMENTE lo mismo o la carga masiva no encuentra equipos que el
     * verificador nocturno sí reconoce. Pasaba: no traducía las letras de otro alfabeto que se ven
     * iguales que las nuestras (HOMOGLIFOS) y solo quitaba guion, espacio y punto, mientras
     * codigo() borra todo lo que no sea letra o número. Una ficha con una «Н» cirílica en la placa
     * —las hay— se leía bien de noche y en la carga masiva salía "no dice de qué equipo es"; igual
     * con cualquier barra o paréntesis en la placa.
     *
     * Los homóglifos salen de la MISMA constante que usa el PHP, no de una lista copiada aquí.
     */
    private static function sqlCodigo(string $columna): string
    {
        $sql = "UPPER($columna)";
        // Primero las letras de otro alfabeto a las nuestras, igual que hace codigo() antes de nada.
        foreach (LectorDocumentoPdf::HOMOGLIFOS as $de => $a) {
            $sql = "REPLACE($sql, " . self::comillas($de) . ", " . self::comillas($a) . ")";
        }
        // Fuera todo lo que no sea letra o número. Se hace con REPLACE y no con REGEXP_REPLACE
        // para no atarse a la versión del motor (no existe antes de MySQL 8.0.4), así que la lista
        // se GENERA: todo el ASCII imprimible que no es letra ni número, más los invisibles
        // (tabulador, saltos de línea y espacio duro), que son justo lo que arrastra un dato
        // pegado desde Excel o desde una web —la ficha se veía igual pero no casaba con nada—.
        // Generada y no escrita a mano porque cualquier signo que faltara en la lista era un
        // equipo que la carga masiva no encontraba y el verificador nocturno sí.
        // Lo único que sigue sin coincidir con codigo(): una LETRA de otro alfabeto que no esté en
        // HOMOGLIFOS (una Ñ, una vocal con tilde). No las hay en placas ni en seriales.
        // Los invisibles y la puntuación de fuera del ASCII van listados aparte porque el bucle de
        // abajo solo barre ASCII: son los que mete Word o una web al copiar —guion largo, comillas
        // curvas, espacios raros, marcas de ancho cero—, y un serial con uno de ellos se veía
        // idéntico en pantalla y no casaba con nada.
        $fuera = [
            "\t", "\n", "\r",
            "\u{00A0}", "\u{2007}", "\u{2009}", "\u{202F}",             // espacios que no se parten
            "\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}",             // ancho cero y marca de orden
            "\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}",  // guiones
            "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}",             // comillas curvas
        ];
        for ($i = 32; $i < 127; $i++) {
            $ch = chr($i);
            if (! ctype_alnum($ch)) {
                $fuera[] = $ch;
            }
        }
        foreach ($fuera as $ch) {
            $sql = "REPLACE($sql, " . self::comillas($ch) . ", '')";
        }
        // Y las tres parejas que el escaneo confunde siempre.
        foreach (['O' => '0', 'I' => '1', 'S' => '5'] as $de => $a) {
            $sql = "REPLACE($sql, " . self::comillas($de) . ", " . self::comillas($a) . ")";
        }
        return $sql;
    }

    /**
     * Un literal de texto para SQL. Escapa la comilla simple y, sobre todo, la BARRA INVERTIDA:
     * en MySQL es carácter de escape, así que '\' deja la cadena abierta y rompe la consulta
     * entera (pasó al añadir la barra a los separadores que se quitan).
     *
     * SOLO para las constantes de sqlCodigo(), nunca para nada que venga del usuario: escapar a
     * mano depende de que el servidor NO tenga el modo NO_BACKSLASH_ESCAPES (con él, '\\' serían
     * dos barras de verdad). Para un dato de fuera van los parámetros ligados de siempre.
     */
    private static function comillas(string $v): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $v) . "'";
    }

    /**
     * Base comun: el equipo vivo con su documentacion y su embarque. Parte de EQUIPOS y no de
     * documentacion: 288 equipos no tienen fila de documentacion (30-09-2026) y, partiendo de
     * ella, ni su serial los encontraba. aplicarEnEquipo ya crea la fila si falta.
     */
    private function consulta()
    {
        return DB::table('equipos as e')
            ->leftJoin('documentacion as d', 'd.ID_EQUIPO', '=', 'e.ID_EQUIPO')
            ->whereNull('e.deleted_at')
            ->select([
                'e.ID_EQUIPO', 'd.PLACA', 'e.SERIAL_CHASIS', 'e.MODELO', 'e.MARCA',
                'd.LINK_DOC_PROPIEDAD', 'd.LINK_POLIZA_SEGURO', 'd.LINK_ROTC', 'd.LINK_RACDA',
                'd.LINK_DOC_ADICIONAL', 'd.LINK_DOC_ADICIONAL_2',
                'd.FECHA_VENC_POLIZA', 'd.FECHA_ROTC', 'd.FECHA_RACDA', 'd.FECHA_ADICIONAL',
                DB::raw('(SELECT ee.ID_EMBARQUE FROM embarque_equipo ee WHERE ee.ID_EQUIPO = e.ID_EQUIPO) as ID_EMBARQUE'),
            ]);
    }

    private function fichas($filas): array
    {
        return $filas->map(fn ($f) => $this->ficha($f))->values()->all();
    }

    /** Lo que la pantalla necesita saber de un equipo candidato. */
    private function ficha(object $f): array
    {
        return [
            'id'       => (int) $f->ID_EQUIPO,
            'auxiliar' => false,
            'placa'    => $f->PLACA,
            'serial'   => $f->SERIAL_CHASIS,
            'nombre'   => trim(($f->MARCA ?? '') . ' ' . ($f->MODELO ?? '')) ?: ('Equipo #' . $f->ID_EQUIPO),
            'links'  => [
                LectorDocumentoPdf::PROPIEDAD => (bool) $f->LINK_DOC_PROPIEDAD,
                LectorDocumentoPdf::POLIZA    => (bool) $f->LINK_POLIZA_SEGURO,
                LectorDocumentoPdf::ROTC      => (bool) $f->LINK_ROTC,
                LectorDocumentoPdf::RACDA     => (bool) $f->LINK_RACDA,
                self::CERTIFICADO             => (bool) $f->LINK_DOC_ADICIONAL,
                self::COMPRAVENTA             => (bool) $f->LINK_DOC_ADICIONAL_2,
                self::EMBARQUE                => (bool) $f->ID_EMBARQUE,
            ],
            'vence_ficha' => [
                LectorDocumentoPdf::POLIZA => $this->soloFecha($f->FECHA_VENC_POLIZA),
                LectorDocumentoPdf::ROTC   => $this->soloFecha($f->FECHA_ROTC),
                LectorDocumentoPdf::RACDA  => $this->soloFecha($f->FECHA_RACDA),
                self::CERTIFICADO          => $this->soloFecha($f->FECHA_ADICIONAL),
            ],
        ];
    }

    /**
     * Lo mismo para un AUXILIAR. Solo admite dos documentos (ver EquipoAuxiliar::DOCS) y no
     * tiene placa: se reconoce por su serial, que es lo unico que trae su ficha.
     */
    private function fichaAuxiliar(object $a): array
    {
        return [
            'id'       => (int) $a->ID_AUXILIAR,
            'auxiliar' => true,
            'placa'    => null,
            'serial'   => $a->SERIAL,
            'nombre'   => trim(($a->MARCA ?? '') . ' ' . ($a->MODELO ?? '')) ?: ('Auxiliar #' . $a->ID_AUXILIAR),
            'links' => [
                LectorDocumentoPdf::PROPIEDAD => (bool) $a->LINK_DOC_PROPIEDAD,
                self::CERTIFICADO             => (bool) $a->LINK_CERTIFICADO,
            ],
            'vence_ficha' => [
                self::CERTIFICADO => $this->soloFecha($a->FECHA_VENCIMIENTO_CERT),
            ],
        ];
    }

    private function soloFecha($v): ?string
    {
        return $v ? substr((string) $v, 0, 10) : null;
    }

    /** id => nombre de las aseguradoras, para reconocer la del membrete. */
    private function catalogoAseguradoras(): array
    {
        return \App\Models\CatalogoSeguro::pluck('NOMBRE_ASEGURADORA', 'ID_SEGURO')->all();
    }

    /**
     * El ID_SEGURO de la aseguradora leída en el PDF de esa póliza (la propuesta guarda su nombre
     * del catálogo), o null si no se leyó.
     */
    private function aseguradoraDelPdf(string $link): ?int
    {
        $nombre = $this->propuestaGuardada($link)['aseguradora'] ?? null;
        $id = $nombre ? array_search($nombre, $this->catalogoAseguradoras(), true) : false;
        return $id === false ? null : (int) $id;
    }

    // ── Paso 2: aplicar lo que coincide (lo llama enlazarSolo) ───────────────────────────────────────────────

    /**
     * Escribe el documento en la ficha del equipo. Devuelve ['ok'=>bool, 'mensaje'=>string].
     *
     * $pisar es la unica forma de reemplazar un documento que ya esta; sin el, se niega y
     * lo dice. Y un documento ANTERIOR al que ya tiene la ficha no entra ni con $pisar.
     *
     * $ensayo = MODO ENSAYO: pasa por TODAS las comprobaciones y dice que haria, pero no
     * escribe ni una fila ni borra nada de Drive. Es la forma de probar la pantalla contra
     * los datos de verdad sin tocarlos: lo que niega en ensayo lo negaria igual de verdad,
     * y lo que aceptaria lo cuenta campo por campo.
     */
    public function aplicar(int $idEquipo, string $tipo, string $link, ?string $vence, ?string $emision, bool $pisar = false, bool $ensayo = false, bool $auxiliar = false, bool $cerrar = true): array
    {
        if (!in_array($tipo, self::TIPOS, true)) {
            return ['ok' => false, 'mensaje' => 'Tipo de documento no valido.'];
        }
        if ($tipo === self::EMBARQUE) {
            return $auxiliar
                ? ['ok' => false, 'mensaje' => 'Un equipo auxiliar no lleva documento de embarque.']
                : $this->aplicarEmbarque($idEquipo, $link, $pisar, $ensayo, $cerrar);
        }
        if ($auxiliar) {
            return $this->aplicarEnAuxiliar($idEquipo, $tipo, $link, $vence, $pisar, $ensayo, $cerrar);
        }
        // Un ROTC de flota: a este equipo le va SU parte, con SUS fechas (no las que mande la
        // pantalla, que son las de la hoja entera).
        if ($tipo === LectorDocumentoPdf::ROTC && ($parte = $this->parteDeFlota($link, $idEquipo))) {
            return $this->aplicarParteDeFlota($idEquipo, $link, $parte, $pisar, $ensayo, $cerrar);
        }
        return $this->aplicarEnEquipo($idEquipo, $tipo, $link, $vence, $emision, $pisar, $ensayo, $cerrar);
    }

    /** aplicar() en la ficha de un EQUIPO. */
    private function aplicarEnEquipo(int $idEquipo, string $tipo, string $link, ?string $vence, ?string $emision, bool $pisar, bool $ensayo, bool $cerrar): array
    {
        $equipo = Equipo::with('documentacion')->find($idEquipo);
        if (!$equipo) return ['ok' => false, 'mensaje' => 'El equipo ya no existe.'];

        $doc = $equipo->documentacion;
        $colLink = DocumentacionDeEquipo::COLUMNAS[$tipo]['link'];
        $colVence = DocumentacionDeEquipo::VENCIMIENTO[$tipo] ?? null;

        // 0) Ya tiene ESTE MISMO archivo (el reintento de enlazarLoPendiente tras cortarse un
        //    RACDA a medias): no hay nada que hacer. Sin esto lo trataba como un reemplazo,
        //    reescribia lo mismo y duplicaba el historial.
        $anterior = $doc?->$colLink;
        if ($this->mismoArchivo($anterior, $link)) {
            if (!$ensayo && $cerrar) $this->cerrarPropuesta($link);
            return ['ok' => true, 'mensaje' => self::YA_ENLAZADO];
        }

        // 1) Ya tiene uno: no se pisa sin permiso explicito.
        if ($anterior && !$pisar) {
            return ['ok' => false, 'requiere_pisar' => true,
                    'mensaje' => 'Ya tenia uno' . ($colVence ? ' que no vence antes' : '') . ': se quedo el suyo.'];
        }

        // 2) Ni con permiso se retrocede un vencimiento: misma regla que la revision nocturna
        //    (tambien su excepcion: el que empieza cuando la ficha o despues es el vigente).
        if ($colVence && $vence) {
            $colEmision = DocumentacionDeEquipo::EMISION[$tipo] ?? null;
            $motivo = VerificacionDocumento::documentoAnterior($this->soloFecha($doc?->$colVence), $vence,
                $colEmision ? $this->soloFecha($doc?->$colEmision) : null, $emision);
            if ($motivo) return ['ok' => false, 'mensaje' => $motivo];
        }

        // 3) Uno que vence y no trae fecha solo entra si la ficha NO tiene ese documento: no se
        //    cambia uno con fecha por uno sin ella. Entra con el vencimiento VACIO (nunca con el
        //    de un papel anterior) y su fila queda para revisar (ENLAZAR_Y_REVISAR).
        if ($colVence && !$vence && $anterior) {
            return ['ok' => false, 'mensaje' => 'Falta la fecha de vencimiento: no se cambia el que tiene la ficha por uno sin fecha.'];
        }

        $datos = [$colLink => $link];
        if ($colVence) $datos += DocumentacionDeEquipo::datosVencimiento($tipo, $vence);
        // La emision va SIEMPRE con el documento nuevo: si este no la trae, se vacia. Quedarse
        // con la del PDF reemplazado seria la fecha de otro papel (mismo criterio que deleteDoc).
        if (isset(DocumentacionDeEquipo::EMISION[$tipo])) {
            $datos[DocumentacionDeEquipo::EMISION[$tipo]] = $emision ?: null;
        }
        // La aseguradora de la póliza, la del membrete del PDF: quedarse con la de la ficha era
        // dejar la de la póliza vieja. Si no se leyó, no se toca (la revisión de la noche la propone).
        if ($tipo === LectorDocumentoPdf::POLIZA && ($idSeguro = $this->aseguradoraDelPdf($link))) {
            $datos['ID_SEGURO'] = $idSeguro;
        }
        $datos[DocumentacionDeEquipo::COLUMNAS[$tipo]['autor']] = auth()->id();
        $datos[DocumentacionDeEquipo::COLUMNAS[$tipo]['fecha']] = now();

        // El diff se saca ANTES de guardar: es lo que ve el historial. La aseguradora, con su
        // nombre y no con su ID (como la registra la revisión de la noche).
        $diff = DocumentacionDeEquipo::diff($doc, $datos);
        if (isset($diff['ID_SEGURO'])) {
            $nombres = $this->catalogoAseguradoras();
            $diff['ID_SEGURO'] = array_map(fn ($id) => $nombres[$id] ?? $id, $diff['ID_SEGURO']);
        }

        // MODO ENSAYO: hasta aqui llegan solo los casos que de verdad se aplicarian. Se
        // devuelve lo que se escribiria y se sale sin tocar nada.
        if ($ensayo) {
            return ['ok' => true, 'ensayo' => true, 'cambios' => $diff,
                    'mensaje' => $this->resumenEnsayo($tipo, $anterior, $diff)];
        }

        if ($doc) {
            $doc->update($datos);
        } else {
            Documentacion::create($datos + ['ID_EQUIPO' => $equipo->ID_EQUIPO]);
        }

        // El PDF que estaba se borra DESPUES de guardar el nuevo, igual que en uploadDoc.
        $this->retirarReemplazado($anterior, $link, ['equipo' => $equipo->ID_EQUIPO, 'tipo' => $tipo]);

        EquipoAuditLog::registrar($equipo->ID_EQUIPO, 'upload_' . $tipo, [
            'archivo' => basename($link),
            'origen'  => 'carga masiva',
        ]);
        if ($diff) EquipoAuditLog::registrar($equipo->ID_EQUIPO, 'metadata_' . $tipo, $diff);

        if ($cerrar) $this->cerrarPropuesta($link);
        return ['ok' => true, 'mensaje' => 'Aplicado.'];
    }

    /**
     * El PDF que acaba de ser reemplazado sale de Drive (a la papelera, por el job, que ademas
     * comprueba que ninguna otra fila lo use). $borrar cambia COMO se retira; por defecto,
     * GoogleDriveService::borrarTrasResponder.
     *
     * EN LOCAL NO SE BORRA. El .env de desarrollo apunta al Drive REAL (las mismas credenciales
     * y carpetas que el servidor), mientras que la base de datos si es una copia. O sea:
     * reemplazar un documento desde el local no toca la ficha del servidor, pero SI borraria de
     * Drive el archivo al que apunta su enlace, y ese documento se perderia para todos. Se deja
     * el archivo huerfano, que no le hace daño a nadie, y queda en el log para poder limpiarlo a
     * mano si hiciera falta. (GoogleDriveService::enviarAPapelera tambien lo comprueba
     * —EnlacesDocumentos::esBaseDelServidor—; aqui ni se llega a pedir.)
     */
    private function retirarReemplazado(?string $anterior, string $link, array $contexto, ?callable $borrar = null): void
    {
        if (!$anterior || $anterior === $link) return;

        if (app()->environment('local')) {
            Log::info('Carga masiva en local: NO se borra de Drive el documento reemplazado', $contexto + ['enlace' => $anterior]);
            return;
        }
        if ($borrar) {
            $borrar($anterior);
        } elseif ($viejoId = DocumentoAnexo::driveIdDeLink($anterior)) {
            GoogleDriveService::borrarTrasResponder($viejoId);
        }
    }

    /**
     * Lo mismo, pero en la ficha de un AUXILIAR. Va aparte porque la ficha es otra tabla y
     * tiene mucho menos: solo dos documentos (EquipoAuxiliar::DOCS), el enlace y —en el
     * certificado— su vencimiento. No guarda quien lo subio ni cuando, ni fecha de emision.
     *
     * Las PUERTAS son exactamente las mismas que en un equipo, en el mismo orden: no se pisa
     * un documento que ya esta sin decirlo, no se retrocede un vencimiento ni con permiso, y
     * un certificado sin fecha solo entra si el auxiliar no tiene ninguno.
     */
    private function aplicarEnAuxiliar(int $idAuxiliar, string $tipo, string $link, ?string $vence, bool $pisar, bool $ensayo, bool $cerrar = true): array
    {
        $tipoAux = self::TIPOS_AUXILIAR[$tipo] ?? null;
        if (!$tipoAux) {
            return ['ok' => false, 'mensaje' => 'Un equipo auxiliar solo puede tener título de propiedad y certificado.'];
        }

        $aux = EquipoAuxiliar::whereNull('deleted_at')->find($idAuxiliar);
        if (!$aux) return ['ok' => false, 'mensaje' => 'El equipo auxiliar ya no existe.'];

        $colLink  = EquipoAuxiliar::DOCS[$tipoAux];
        $colVence = EquipoAuxiliar::DOCS_VENCE[$tipoAux] ?? null;

        $anterior = $aux->$colLink;
        if ($this->mismoArchivo($anterior, $link)) {
            if (!$ensayo && $cerrar) $this->cerrarPropuesta($link);
            return ['ok' => true, 'mensaje' => self::YA_ENLAZADO];
        }
        if ($anterior && !$pisar) {
            return ['ok' => false, 'requiere_pisar' => true,
                    'mensaje' => 'Ya tenia uno' . ($colVence ? ' que no vence antes' : '') . ': se quedo el suyo.'];
        }
        if ($colVence && $vence) {
            $motivo = VerificacionDocumento::documentoAnterior($this->soloFecha($aux->$colVence), $vence);
            if ($motivo) return ['ok' => false, 'mensaje' => $motivo];
        }
        if ($colVence && !$vence && $anterior) {
            return ['ok' => false, 'mensaje' => 'Falta la fecha de vencimiento: no se cambia el que tiene la ficha por uno sin fecha.'];
        }

        $datos = [$colLink => $link];
        if ($colVence) $datos[$colVence] = $vence;

        $diff = [];
        foreach ($datos as $campo => $valor) {
            $antes = $campo === $colVence ? $this->soloFecha($aux->$campo) : $aux->$campo;
            if ((string) $antes !== (string) $valor) $diff[$campo] = ['antes' => $antes, 'despues' => $valor];
        }

        if ($ensayo) {
            return ['ok' => true, 'ensayo' => true, 'cambios' => $diff,
                    'mensaje' => 'ENSAYO — ' . ($anterior ? 'reemplazaría el PDF que ya tiene' : 'enlazaría el PDF')
                        . ($colVence && $vence ? ' y pondría el vencimiento ' . $vence : '') . '. No se escribió nada.'];
        }

        $aux->update($datos);

        // Como el formulario (olvidarDoc): tambien los antiguos del disco public, servidos sin sesion.
        $this->retirarReemplazado($anterior, $link, ['auxiliar' => $aux->ID_AUXILIAR, 'tipo' => $tipo],
            fn (string $viejo) => EquipoAuxiliar::olvidarDoc($viejo));

        if ($cerrar) $this->cerrarPropuesta($link);

        // AQUI NO SE AUDITA. El update() de arriba dispara EquipoAuxiliarObserver::updated, que
        // ya escribe la subida (aux_upload_propiedad / aux_upload_certificado) y el cambio de
        // fecha, con los nombres que el Control de Auditoria sabe rotular y filtrar. Escribir
        // aqui otra fila dejaria TRES apuntes del mismo acto, uno de ellos con un nombre de
        // accion que esa pantalla no conoce. En los equipos si se audita a mano porque su
        // observer (DocumentacionObserver) se abstiene a proposito de estos campos.
        return ['ok' => true, 'mensaje' => 'Aplicado.'];
    }

    /** Lo que el ensayo HARIA, en una linea, para que se lea en la fila. */
    private function resumenEnsayo(string $tipo, ?string $anterior, array $diff): string
    {
        $campos = [];
        foreach ($diff as $campo => $valores) {
            if ($campo === DocumentacionDeEquipo::COLUMNAS[$tipo]['link']) continue;
            if (in_array($campo, [DocumentacionDeEquipo::COLUMNAS[$tipo]['autor'],
                                  DocumentacionDeEquipo::COLUMNAS[$tipo]['fecha']], true)) continue;
            $campos[] = $campo . ': ' . ($valores['antes'] ?? 'vacío') . ' → ' . ($valores['despues'] ?? 'vacío');
        }

        return 'ENSAYO — ' . ($anterior ? 'reemplazaría el PDF que ya tiene' : 'enlazaría el PDF')
            . ($campos ? ' y pondría ' . implode('; ', $campos) : '')
            . '. No se escribió nada.';
    }

    /**
     * Borra de Drive el PDF de una propuesta que el usuario descarto. Sin esto, soltar
     * treinta y que se enlacen cinco dejaria veinticinco archivos huerfanos en Drive.
     *
     * Devuelve false —y no borra NADA— si ese PDF no es una propuesta sin aplicar de esta
     * pantalla, o si ya lo usa alguna ficha. Antes se fiaba del enlace que llegaba: con el de
     * un documento MONTADO (una pestaña vieja donde la fila aun salia sin aplicar, o la
     * peticion escrita a mano) mandaba a la papelera el documento bueno de un equipo.
     */
    public function descartar(?string $link): bool
    {
        if (!$id = DocumentoAnexo::driveIdDeLink($link)) return false;
        if (!$this->esPropuestaSinAplicar($link) || EnlacesDocumentos::sigueEnUso($id)) return false;

        // Su fila sale de la tabla de Revision de documentos: la propuesta ya no existe.
        VerificacionDocumento::where('DRIVE_ID', $id)
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)->delete();

        GoogleDriveService::borrarTrasResponder($id);
        return true;
    }

    /**
     * El PDF de $link es una propuesta de esta pantalla que todavia no se enlazo a ninguna
     * ficha: es la puerta de descartar(). No se borra cualquier archivo de Drive cuyo enlace
     * alguien escriba (el documento montado de un equipo, por ejemplo).
     */
    private function esPropuestaSinAplicar(string $link): bool
    {
        if (!$id = DocumentoAnexo::driveIdDeLink($link)) return false;

        return VerificacionDocumento::where('DRIVE_ID', $id)
            ->where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->whereIn('ESTADO', VerificacionDocumento::DE_LA_CARGA)
            ->exists();
    }

    /** La placa o el serial del equipo aparecen en la hoja (ver LectorDocumentoPdf::codigo). */
    private function enLaHoja(array $ficha, array $leido): bool
    {
        $enHoja = $this->codigos(array_merge($leido['placas'] ?? [], $leido['seriales'] ?? []));
        return (bool) array_intersect($this->codigos(array_filter([$ficha['placa'] ?? null, $ficha['serial'] ?? null])), $enHoja);
    }

    /** Los dos enlaces son el mismo archivo de Drive (el enlace lleva a veces "?v=..."). */
    private function mismoArchivo(?string $a, ?string $b): bool
    {
        $idA = DocumentoAnexo::driveIdDeLink($a);
        return $idA !== null && $idA === DocumentoAnexo::driveIdDeLink($b);
    }

    /**
     * Si este mismo archivo (misma huella) ya se habia soltado antes y sigue en la tabla, lo
     * dice: dos filas del mismo PDF confunden. No lo impide:
     * puede ser a proposito (se descarto la otra, o era para otro equipo).
     */
    private function yaSeSolto(?string $md5, ?string $driveId): ?string
    {
        if (!$md5) return null;

        $otra = VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->where('PROPUESTA', 'like', '%"md5":"' . $md5 . '"%')
            ->when($driveId, fn ($q) => $q->where('DRIVE_ID', '<>', $driveId))
            ->orderByDesc('ID_REGISTRO')->first(['ARCHIVO', 'ESTADO', 'created_at']);
        if (!$otra) return null;

        return 'Este mismo archivo ya se habia soltado' . ($otra->created_at ? ' el ' . $otra->created_at->format('d/m/Y') : '')
            . ($otra->ESTADO === VerificacionDocumento::APLICADO ? ' y ya esta aplicado.' : ' y sigue en la tabla.');
    }

    /**
     * Si este mismo archivo (misma huella) ya se aplico con la carga masiva a UNA ficha y esa
     * ficha SIGUE enlazando ese PDF, lo dice: no hay nada que hacer con el. Si ya lo reemplazo
     * otro (o se quito), no: volver a soltarlo puede ser a proposito. Tampoco los de varias
     * unidades (BL, RACDA, flota): se vuelven a soltar para enlazar las que faltaban.
     */
    private function yaEstaPuesto(?string $md5): ?string
    {
        if (!$md5) return null;

        $filas = VerificacionDocumento::where('ORIGEN', VerificacionDocumento::DE_CARGA_MASIVA)
            ->where('ESTADO', VerificacionDocumento::APLICADO)->whereNotNull('DRIVE_ID')
            ->where('PROPUESTA', 'like', '%"md5":"' . $md5 . '"%')
            ->orderByDesc('ID_REGISTRO')->get(['DRIVE_ID', 'APLICADO_EN', 'PROPUESTA']);
        foreach ($filas as $f) {
            $p = $f->PROPUESTA ?? [];
            if (($p['tipo'] ?? null) === self::EMBARQUE || count($p['equipos'] ?? []) !== 1) continue;
            if (EnlacesDocumentos::sigueEnUso($f->DRIVE_ID)) {
                return 'Ya está cargado: este mismo PDF se aplicó' . ($f->APLICADO_EN ? ' el ' . $f->APLICADO_EN->format('d/m/Y') : '')
                    . ' y sigue puesto. No se volvió a subir.';
            }
        }
        return null;
    }

    /**
     * Los codigos que aparecen en la hoja: letras y numeros (con guiones), de 6 a 25
     * caracteres y con algun digito. Son los candidatos a serial de un auxiliar; solo cuentan
     * si coinciden EXACTO con uno registrado (ver auxiliarDelDocumento).
     */
    private function codigosEnTexto(string $texto): array
    {
        preg_match_all('/(?<![A-Z0-9])[A-Z0-9][A-Z0-9\-]{4,23}[A-Z0-9](?![A-Z0-9])/u', mb_strtoupper($texto, 'UTF-8'), $m);
        $codigos = array_filter(array_unique($m[0]), fn ($c) => preg_match('/\d/', $c));
        return array_slice(array_values($codigos), 0, 300);
    }
}
