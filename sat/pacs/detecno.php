<?php

use PhpCfdi\Credentials\Credential;

/**
 * Cliente del PAC Detecno (API REST "ClientGate" de timbrado y cancelación de CFDI).
 *
 * Especificación: https://mpn8.timbrame-factura-electronica.com/timbrado-api/docs
 * (OpenAPI en /timbrado-api/swagger/v1/swagger.json).
 *
 * - Autenticación por cabeceras en cada petición: X-Usuario y X-Password; el timbrado exige además X-Origen
 *   (identificador estable del sistema que timbra, p. ej. "ERP-MiEmpresa").
 * - El cuerpo es el XML crudo (application/xml; charset=utf-8), sin base64.
 * - El timbrado responde HTTP 200 aunque el PAC rechace el CFDI: lo que manda es `success` del JSON
 *   (`errCode` / `errDesc` traen el motivo). 400 = cabeceras o cuerpo inválidos; 500 = error interno.
 * - No reintente un timbrado que pudo haberse completado (tiempo agotado tras enviar): consulte primero con
 *   recuperarTfd() para no duplicar el CFDI.
 * - La API no documenta un ambiente de pruebas: pida a Detecno la URL y las credenciales de pruebas y
 *   páselas en `url`.
 *
 * El XML de cancelación no está descrito en la especificación; cancelacionXml() genera el formato estándar
 * del SAT (`Cancelacion` de http://cancelacfd.sat.gob.mx, firmado con el CSD del emisor). Confirme con
 * Detecno que es el que esperan antes de usarlo en producción.
 *
 * Ejemplo de uso:
 * ```php
 * require_once '/var/www/dev.nlared.local/sat/pacs/detecno.php';
 * $pac = new Detecno(['usuario' => 'USR', 'password' => 'PWD', 'origen' => 'ERP-MiEmpresa']);
 *
 * $r = $pac->timbrar($xmlSellado);
 * if ($r['success']) {
 *     file_put_contents($dir . '/' . $r['uuid'] . '.xml', $r['xml']);   // guarde también $r['docId']
 * } else {
 *     $error = $r['errCode'] . ': ' . $r['errDesc'];
 * }
 *
 * $csd = Efirma::credential($idCsd);   // o PhpCfdi\Credentials\Credential::openFiles($cer, $key, $pass)
 * $xml = Detecno::cancelacionXml($csd, [['uuid' => $uuid, 'motivo' => '02']]);
 * $r = $pac->cancelar($xml, $csd->rfc());
 * ```
 *
 * Sin opciones usa $config['detecno'] (`usuario`, `password`, `origen`, `url`, `timeout`) de includes/config.php.
 */
class Detecno
{
    public const URL = 'https://mpn8.timbrame-factura-electronica.com/timbrado-api';

    /** Tamaño máximo del CFDI en la API síncrona (100 MB); los mayores van a la API asíncrona. */
    public const MAX_BYTES = 104857600;

    /** Motivos de cancelación del SAT. '01' exige FolioSustitucion (UUID del CFDI que lo sustituye). */
    public const MOTIVOS = [
        '01' => 'Comprobante emitido con errores con relación',
        '02' => 'Comprobante emitido con errores sin relación',
        '03' => 'No se llevó a cabo la operación',
        '04' => 'Operación nominativa relacionada en una factura global',
    ];

    public const NS_CANCELACION = 'http://cancelacfd.sat.gob.mx';

    public const NS_DSIG = 'http://www.w3.org/2000/09/xmldsig#';

    /** @var string Usuario de timbrado asignado por Detecno (cabecera X-Usuario). */
    public $usuario = '';

    /** @var string Contraseña de timbrado (cabecera X-Password). */
    public $password = '';

    /** @var string Identificador del sistema origen (cabecera X-Origen, obligatoria al timbrar). */
    public $origen = 'nframework';

    /** @var string URL base, sin diagonal final. */
    public $url = self::URL;

    /** @var int Segundos de espera por petición; la guía pide al menos 120. */
    public $timeout = 120;

    /** @var array{status: int, body: string, error: string}|null Última respuesta HTTP cruda (para bitácoras). */
    public $last = null;

    /**
     * @global class_config $config
     * @param array{usuario?: string, password?: string, origen?: string, url?: string, timeout?: int} $options
     *        Vacío = $config['detecno'].
     */
    public function __construct($options = [])
    {
        global $config;
        if (! $options && isset($config['detecno']) && is_array($config['detecno'])) {
            $options = $config['detecno'];
        }
        foreach (['usuario', 'password', 'origen', 'url'] as $key) {
            if (isset($options[$key])) {
                $this->{$key} = (string) $options[$key];
            }
        }
        if (isset($options['timeout'])) {
            $this->timeout = max(1, (int) $options['timeout']);
        }
        $this->url = rtrim($this->url, '/');
    }

    /**
     * Timbra un CFDI ya sellado (POST /api/v1/timbrado).
     *
     * @param string $xml CFDI 4.0 sellado.
     * @return array{success: bool, uuid: string, xml: string, qr: string, docId: string, errCode: string, errDesc: string, serverTime: string, correlationId: string, status: int, raw: mixed}
     *         `xml` es el CFDI con el TimbreFiscalDigital; `uuid` sale de él.
     * @throws InvalidArgumentException Si el XML está vacío o rebasa MAX_BYTES.
     * @throws RuntimeException Si falla la conexión.
     */
    public function timbrar($xml)
    {
        $xml = (string) $xml;
        if (trim($xml) === '') {
            throw new InvalidArgumentException('Detecno: el CFDI está vacío');
        }
        if (strlen($xml) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Detecno: el CFDI rebasa 100 MB; use la API asíncrona');
        }
        $response = $this->request('POST', '/api/v1/timbrado', [], ['X-Origen: '.$this->origen], $xml);

        return self::parseTimbrado($response['status'], $response['body']);
    }

    /**
     * Cancela uno o varios CFDI (POST /api/v1/cancelacion?rfcEmisor=...).
     *
     * @param string $xmlCancelacion XML de cancelación firmado (ver cancelacionXml()).
     * @param string $rfcEmisor RFC del emisor de los CFDI.
     * @return array{success: bool, errCode: string, errDesc: string, correlationId: string, status: int, raw: mixed}
     *         `raw` es el JSON decodificado (o el texto si no es JSON): la especificación no documenta la
     *         respuesta, así que revise ahí el acuse y el estatus de cada folio.
     * @throws InvalidArgumentException Si falta el XML o el RFC es inválido.
     * @throws RuntimeException Si falla la conexión.
     */
    public function cancelar($xmlCancelacion, $rfcEmisor)
    {
        $rfcEmisor = is_string($rfcEmisor) ? strtoupper(trim($rfcEmisor)) : '';
        if (! self::validRfc($rfcEmisor)) {
            throw new InvalidArgumentException('Detecno: RFC emisor inválido');
        }
        if (trim((string) $xmlCancelacion) === '') {
            throw new InvalidArgumentException('Detecno: el XML de cancelación está vacío');
        }
        $response = $this->request('POST', '/api/v1/cancelacion', ['rfcEmisor' => $rfcEmisor], [], (string) $xmlCancelacion);

        return self::parseGeneric($response['status'], $response['body']);
    }

    /**
     * Recupera el CFDI timbrado (GET /api/v1/timbrado/{uuid}/tfd?docId=...). Úselo antes de reintentar un
     * timbrado cuyo resultado se desconoce.
     *
     * @param string $uuid
     * @param string $docId Devuelto por timbrar().
     * @return array{success: bool, uuid: string, xml: string, qr: string, docId: string, errCode: string, errDesc: string, serverTime: string, correlationId: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el UUID es inválido.
     * @throws RuntimeException Si falla la conexión.
     */
    public function recuperarTfd($uuid, $docId)
    {
        $uuid = self::normalizeUuid($uuid);
        $response = $this->request('GET', '/api/v1/timbrado/'.rawurlencode($uuid).'/tfd', ['docId' => (string) $docId]);

        return self::parseTimbrado($response['status'], $response['body']);
    }

    /**
     * Solicita el acuse de envío de un CFDI timbrado (POST /api/v1/acuse-envio?uuid=...).
     *
     * @param string $uuid
     * @return array{success: bool, errCode: string, errDesc: string, correlationId: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el UUID es inválido.
     * @throws RuntimeException Si falla la conexión.
     */
    public function acuseEnvio($uuid)
    {
        $response = $this->request('POST', '/api/v1/acuse-envio', ['uuid' => self::normalizeUuid($uuid)], [], '');

        return self::parseGeneric($response['status'], $response['body']);
    }

    /**
     * Hora del servidor del PAC (GET /api/v1/hora-servidor, sin credenciales). Sirve para revisar el reloj
     * antes de sellar: el SAT rechaza CFDI con Fecha adelantada.
     *
     * @return mixed JSON decodificado, o el texto si no es JSON.
     * @throws RuntimeException Si falla la conexión o el servidor no responde 200.
     */
    public function horaServidor()
    {
        $response = $this->request('GET', '/api/v1/hora-servidor', [], [], null, false);
        if ($response['status'] !== 200) {
            throw new RuntimeException('Detecno: hora-servidor respondió HTTP '.$response['status']);
        }
        $json = json_decode($response['body'], true);

        return $json ?? trim($response['body']);
    }

    /* ------------------------------------------------------------------------------------------
     * Utilidades puras (sin red): se prueban en tests/Unit/DetecnoTest.php
     * ---------------------------------------------------------------------------------------- */

    /**
     * Genera el XML de cancelación del SAT firmado con el CSD del emisor (XMLDSig enveloped, RSA-SHA1,
     * C14N inclusiva), el mismo formato que phpcfdi/xml-cancelacion.
     *
     * @param Credential $csd CSD (o e.firma) del emisor; su RFC va en RfcEmisor.
     * @param array<int, array{uuid: string, motivo: string, folioSustitucion?: string}> $folios
     * @param DateTimeInterface|null $fecha Por omisión, ahora en America/Mexico_City.
     * @return string XML firmado.
     * @throws InvalidArgumentException Si no hay folios, un UUID o motivo es inválido, o el motivo 01 no trae
     *         folioSustitucion.
     */
    public static function cancelacionXml(Credential $csd, $folios, $fecha = null)
    {
        if (! is_array($folios) || ! $folios) {
            throw new InvalidArgumentException('Detecno: indique al menos un folio a cancelar');
        }
        $fecha = $fecha ?? new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));

        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElementNS(self::NS_CANCELACION, 'Cancelacion');
        $doc->appendChild($root);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsd', 'http://www.w3.org/2001/XMLSchema');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttribute('RfcEmisor', strtoupper($csd->rfc()));
        $root->setAttribute('Fecha', $fecha->format('Y-m-d\TH:i:s'));

        $nodoFolios = $root->appendChild($doc->createElementNS(self::NS_CANCELACION, 'Folios'));
        foreach ($folios as $folio) {
            $uuid = self::normalizeUuid($folio['uuid'] ?? '');
            $motivo = (string) ($folio['motivo'] ?? '');
            if (! isset(self::MOTIVOS[$motivo])) {
                throw new InvalidArgumentException('Detecno: motivo de cancelación inválido: '.$motivo);
            }
            $nodo = $doc->createElementNS(self::NS_CANCELACION, 'Folio');
            $nodo->setAttribute('UUID', $uuid);
            $nodo->setAttribute('Motivo', $motivo);
            $sustituto = trim((string) ($folio['folioSustitucion'] ?? ''));
            if ($motivo === '01') {
                if ($sustituto === '') {
                    throw new InvalidArgumentException('Detecno: el motivo 01 requiere folioSustitucion');
                }
                $nodo->setAttribute('FolioSustitucion', self::normalizeUuid($sustituto));
            }
            $nodoFolios->appendChild($nodo);
        }

        self::signEnveloped($doc, $csd);

        return $doc->saveXML();
    }

    /**
     * Agrega al elemento raíz una firma XMLDSig enveloped (RSA-SHA1, digest SHA1, C14N inclusiva) con
     * KeyInfo/X509Data como la pide el SAT.
     *
     * @param DOMDocument $doc
     * @param Credential $credential
     * @return void
     */
    public static function signEnveloped(DOMDocument $doc, Credential $credential)
    {
        $root = $doc->documentElement;
        $digest = base64_encode(sha1($root->C14N(), true));

        $signature = $doc->createElementNS(self::NS_DSIG, 'Signature');
        $root->appendChild($signature);
        $signedInfo = $signature->appendChild($doc->createElementNS(self::NS_DSIG, 'SignedInfo'));
        $signedInfo->appendChild($doc->createElementNS(self::NS_DSIG, 'CanonicalizationMethod'))
            ->setAttribute('Algorithm', 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315');
        $signedInfo->appendChild($doc->createElementNS(self::NS_DSIG, 'SignatureMethod'))
            ->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#rsa-sha1');
        $reference = $signedInfo->appendChild($doc->createElementNS(self::NS_DSIG, 'Reference'));
        $reference->setAttribute('URI', '');
        $reference->appendChild($doc->createElementNS(self::NS_DSIG, 'Transforms'))
            ->appendChild($doc->createElementNS(self::NS_DSIG, 'Transform'))
            ->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature');
        $reference->appendChild($doc->createElementNS(self::NS_DSIG, 'DigestMethod'))
            ->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#sha1');
        $reference->appendChild($doc->createElementNS(self::NS_DSIG, 'DigestValue', $digest));

        // SignedInfo se canoniza ya insertado, con los espacios de nombres que hereda, igual que el verificador.
        $value = base64_encode($credential->sign($signedInfo->C14N(), OPENSSL_ALGO_SHA1));
        $signature->appendChild($doc->createElementNS(self::NS_DSIG, 'SignatureValue', $value));

        $certificate = $credential->certificate();
        $x509 = $signature->appendChild($doc->createElementNS(self::NS_DSIG, 'KeyInfo'))
            ->appendChild($doc->createElementNS(self::NS_DSIG, 'X509Data'));
        $issuerSerial = $x509->appendChild($doc->createElementNS(self::NS_DSIG, 'X509IssuerSerial'));
        $issuerSerial->appendChild($doc->createElementNS(self::NS_DSIG, 'X509IssuerName'))
            ->appendChild($doc->createTextNode($certificate->issuerAsRfc4514()));
        $issuerSerial->appendChild($doc->createElementNS(self::NS_DSIG, 'X509SerialNumber', $certificate->serialNumber()->decimal()));
        $x509->appendChild($doc->createElementNS(self::NS_DSIG, 'X509Certificate', $certificate->pemAsOneLine()));
    }

    /**
     * Convierte la respuesta del timbrado (o de recuperarTfd) a un arreglo uniforme.
     *
     * @param int $status Código HTTP.
     * @param string $body Cuerpo de la respuesta.
     * @return array{success: bool, uuid: string, xml: string, qr: string, docId: string, errCode: string, errDesc: string, serverTime: string, correlationId: string, status: int, raw: mixed}
     */
    public static function parseTimbrado($status, $body)
    {
        $result = self::parseGeneric($status, $body);
        $json = is_array($result['raw']) ? $result['raw'] : [];
        $xml = is_string($json['xmlTfd'] ?? null) ? $json['xmlTfd'] : '';
        $result += [
            'xml' => $xml,
            'uuid' => self::uuidFromXml($xml),
            'qr' => (string) ($json['strQr'] ?? ''),
            'docId' => (string) ($json['docId'] ?? ''),
            'serverTime' => (string) ($json['serverTime'] ?? ''),
        ];
        if ($result['success'] && $result['uuid'] === '') {
            $result['success'] = false;
            $result['errCode'] = $result['errCode'] ?: 'NF-SIN-UUID';
            $result['errDesc'] = $result['errDesc'] ?: 'La respuesta no trae un CFDI con TimbreFiscalDigital';
        }

        return $result;
    }

    /**
     * Interpreta una respuesta JSON de la API: `success`, `errCode`, `errDesc`, `correlationId`; con 400 la
     * guía usa `error`.
     *
     * @param int $status Código HTTP.
     * @param string $body Cuerpo de la respuesta.
     * @return array{success: bool, errCode: string, errDesc: string, correlationId: string, status: int, raw: mixed}
     */
    public static function parseGeneric($status, $body)
    {
        $status = (int) $status;
        $json = json_decode((string) $body, true);
        $raw = is_array($json) ? $json : (string) $body;
        $json = is_array($json) ? $json : [];

        $errDesc = (string) ($json['errDesc'] ?? $json['error'] ?? $json['message'] ?? $json['title'] ?? '');
        if ($status !== 200 && $errDesc === '') {
            $errDesc = $raw !== '' && is_string($raw) ? mb_substr($raw, 0, 500) : 'HTTP '.$status;
        }

        return [
            'success' => $status === 200 && ($json['success'] ?? false) === true,
            'errCode' => (string) ($json['errCode'] ?? ($status !== 200 ? 'HTTP-'.$status : '')),
            'errDesc' => $errDesc,
            'correlationId' => (string) ($json['correlationId'] ?? ''),
            'status' => $status,
            'raw' => $raw,
        ];
    }

    /**
     * UUID del TimbreFiscalDigital de un CFDI timbrado, en mayúsculas; '' si no lo tiene.
     *
     * @param string $xml
     * @return string
     */
    public static function uuidFromXml($xml)
    {
        if (! is_string($xml) || $xml === '') {
            return '';
        }
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET)) {
            return '';
        }
        $nodes = $doc->getElementsByTagNameNS('http://www.sat.gob.mx/TimbreFiscalDigital', 'TimbreFiscalDigital');
        if (! $nodes->length) {
            return '';
        }

        return strtoupper((string) $nodes->item(0)->getAttribute('UUID'));
    }

    /**
     * Valida un UUID y lo devuelve en mayúsculas (como lo espera el SAT).
     *
     * @param mixed $uuid
     * @return string
     * @throws InvalidArgumentException Si no es un UUID.
     */
    public static function normalizeUuid($uuid)
    {
        $uuid = is_string($uuid) ? strtoupper(trim($uuid)) : '';
        if (! preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $uuid)) {
            throw new InvalidArgumentException('Detecno: UUID inválido');
        }

        return $uuid;
    }

    /**
     * RFC de persona moral (12) o física (13).
     *
     * @param string $rfc
     * @return bool
     */
    public static function validRfc($rfc)
    {
        return is_string($rfc) && (bool) preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $rfc);
    }

    /* ------------------------------------------------------------------------------------------
     * Transporte
     * ---------------------------------------------------------------------------------------- */

    /**
     * Ejecuta la petición HTTP. Las pruebas la sobrescriben para no salir a la red.
     *
     * @param string $method GET|POST
     * @param string $path Ruta debajo de $url, p. ej. '/api/v1/timbrado'.
     * @param array<string, string> $query
     * @param array<int, string> $headers Cabeceras extra ('Nombre: valor').
     * @param string|null $body XML crudo; null = sin cuerpo.
     * @param bool $auth false = sin X-Usuario/X-Password.
     * @return array{status: int, body: string, error: string}
     * @throws RuntimeException Si cURL no logra la conexión.
     */
    protected function request($method, $path, $query = [], $headers = [], $body = null, $auth = true)
    {
        $url = $this->url.$path.($query ? '?'.http_build_query($query) : '');
        if ($auth) {
            $headers[] = 'X-Usuario: '.$this->usuario;
            $headers[] = 'X-Password: '.$this->password;
        }
        $headers[] = 'Accept: application/json';
        if ($body !== null) {
            $headers[] = 'Content-Type: application/xml; charset=utf-8';
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        $this->last = ['status' => $status, 'body' => is_string($responseBody) ? $responseBody : '', 'error' => $error];
        if ($responseBody === false) {
            throw new RuntimeException('Detecno: no se pudo conectar con el PAC: '.$error);
        }

        return $this->last;
    }
}
