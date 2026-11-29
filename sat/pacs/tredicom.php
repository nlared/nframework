<?php

/**
 * Cliente de T Manager de Tredicom (API REST de timbrado, cancelación y consulta de CFDI).
 *
 * Guías: https://wiki.tredicom.com/en/integraciones-tredicom/Manager/guias-esenciales
 * Contratos OpenAPI: https://gateway.manager.tredicom.com/swagger.json y https://api.manager.tredicom.com/swagger.json
 *
 * T Manager tiene dos servicios, cada uno en Desarrollo y Producción:
 * - Gateway: recibe los documentos a timbrar (síncrono en /sync, asíncrono en /files) y cancela con el CSD
 *   enviado en la petición (/cancel).
 * - API: consulta transacciones, descarga XML/PDF/acuse, cancela con el CSD ya cargado, retimbra y administra
 *   los CSD de cada empresa.
 *
 * Autenticación: POST /login con Basic Auth (email:contraseña) en cada servicio; el JWT llega en la cabecera
 * `Authorization` de la respuesta ("Bearer <token>", vigencia de 30 minutos) y se envía igual en las demás
 * peticiones. La clase inicia sesión sola, guarda el token por servicio y lo renueva ante un 401.
 * Si la cuenta tiene varios emisores, use las credenciales de la empresa emisora: el token queda ligado a ella.
 *
 * Estados de una transacción (`stamp_status`): PROCESSING, APPROVED, ERROR_TIMBRE, CANCELATING, CANCELED,
 * ERROR_CANCEL, APPROVED-BY-SUPPORT.
 *
 * Ejemplo de uso:
 * ```php
 * require_once '/var/www/dev.nlared.local/sat/pacs/tredicom.php';
 * $pac = new Tredicom(['usuario' => 'facturas@empresa.com', 'password' => '...', 'ambiente' => 'desarrollo']);
 *
 * $r = $pac->timbrar($xmlSellado);               // XML ya sellado: T Manager solo lo timbra
 * if ($r['success']) {
 *     file_put_contents($dir . '/' . $r['uuid'] . '.xml', $r['xml']);
 * } else {
 *     $error = $r['errDesc'];
 * }
 *
 * $c = $pac->cancelar('EKU9003173C9', [['uuid' => $uuid, 'motivo' => '02']]);   // asíncrona
 * $t = $pac->transaccion($c['transactions'][0]['id']);                          // CANCELATING → CANCELED
 * ```
 *
 * Sin opciones usa $config['tredicom'] (`usuario`, `password`, `ambiente`, `gateway`, `api`, `timeout`,
 * `version`, `origin`, `sender`) de includes/config.php.
 */
class Tredicom
{
    /** URL base de cada servicio por ambiente. */
    public const URLS = [
        'produccion' => ['gateway' => 'https://gateway.manager.tredicom.com', 'api' => 'https://api.manager.tredicom.com'],
        'desarrollo' => ['gateway' => 'https://desa-gateway.manager.tredicom.com', 'api' => 'https://desa-api.manager.tredicom.com'],
    ];

    /** Motivos de cancelación del SAT. '01' exige folio_sustitucion. */
    public const MOTIVOS = [
        '01' => 'Comprobante emitido con errores con relación',
        '02' => 'Comprobante emitido con errores sin relación',
        '03' => 'No se llevó a cabo la operación',
        '04' => 'Operación nominativa relacionada en una factura global',
    ];

    /** Versiones de documento que acepta el Gateway. */
    public const VERSIONES = ['cfdi40', 'ret11', 'ret20'];

    /** Vigencia que se da al token (el servidor lo emite por 30 minutos). */
    public const TOKEN_TTL = 1500;

    /** @var string Correo del usuario del portal (Basic Auth del login). */
    public $usuario = '';

    /** @var string */
    public $password = '';

    /** @var 'produccion'|'desarrollo' */
    public $ambiente = 'produccion';

    /** @var string URL del Gateway; vacío = la del ambiente. */
    public $gateway = '';

    /** @var string URL de la API; vacío = la del ambiente. */
    public $api = '';

    /** @var int Segundos de espera por petición. */
    public $timeout = 120;

    /** @var string Versión del documento para el Gateway: cfdi40, ret11 o ret20. */
    public $version = 'cfdi40';

    /** @var string Campo `origin` del Gateway (lugar donde se recibe la transacción); vacío = no se envía. */
    public $origin = '';

    /** @var string Campo `sender` del Gateway (empresa emisora); vacío = no se envía. */
    public $sender = '';

    /** @var string RFC para credenciales globales (campo `identificador`); vacío = no se envía. */
    public $identificador = '';

    /** @var array{status: int, headers: array<string, string>, body: string, error: string}|null Última respuesta HTTP. */
    public $last = null;

    /** @var array<string, array{token: string, expires: int}> Token por servicio ('gateway'|'api'). */
    protected $tokens = [];

    /**
     * @global class_config $config
     * @param array{usuario?: string, password?: string, ambiente?: 'produccion'|'desarrollo', gateway?: string, api?: string, timeout?: int, version?: string, origin?: string, sender?: string, identificador?: string} $options
     *        Vacío = $config['tredicom'].
     * @throws InvalidArgumentException Si el ambiente o la versión no son válidos.
     */
    public function __construct($options = [])
    {
        global $config;
        if (! $options && isset($config['tredicom']) && is_array($config['tredicom'])) {
            $options = $config['tredicom'];
        }
        foreach (['usuario', 'password', 'ambiente', 'gateway', 'api', 'version', 'origin', 'sender', 'identificador'] as $key) {
            if (isset($options[$key])) {
                $this->{$key} = (string) $options[$key];
            }
        }
        if (isset($options['timeout'])) {
            $this->timeout = max(1, (int) $options['timeout']);
        }
        if (! isset(self::URLS[$this->ambiente])) {
            throw new InvalidArgumentException('Tredicom: ambiente debe ser produccion o desarrollo');
        }
        if (! in_array($this->version, self::VERSIONES, true)) {
            throw new InvalidArgumentException('Tredicom: versión debe ser cfdi40, ret11 o ret20');
        }
        $this->gateway = rtrim($this->gateway ?: self::URLS[$this->ambiente]['gateway'], '/');
        $this->api = rtrim($this->api ?: self::URLS[$this->ambiente]['api'], '/');
    }

    /* ------------------------------------------------------------------------------------------
     * Timbrado (Gateway)
     * ---------------------------------------------------------------------------------------- */

    /**
     * Timbra en línea un CFDI que ya viene sellado (POST /sync/pure-tfd, respuesta en XML).
     *
     * @param string $xml CFDI sellado.
     * @param array{numCert?: string, filename?: string} $options
     * @return array{success: bool, uuid: string, xml: string, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el XML está vacío.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function timbrar($xml, $options = [])
    {
        return $this->sync('/sync/pure-tfd', $xml, $options);
    }

    /**
     * Timbra en línea un spool (.xml, .txt o .csv sin sellar): T Manager lo sella con el CSD cargado de la
     * empresa (o con `numCert`) y lo timbra (POST /sync, respuesta en XML).
     *
     * @param string $contenido Contenido del spool.
     * @param array{numCert?: string, filename?: string} $options `filename` define la extensión que interpreta T Manager.
     * @return array{success: bool, uuid: string, xml: string, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el contenido está vacío.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function timbrarSpool($contenido, $options = [])
    {
        return $this->sync('/sync', $contenido, $options);
    }

    /**
     * Envía un documento a timbrar de forma asíncrona (POST /files o /files/pure-tfd). Consulte el resultado
     * con transaccion($r['id']).
     *
     * @param string $contenido Spool o XML sellado.
     * @param bool $sellado true = XML ya sellado (pure-tfd).
     * @param array{numCert?: string, filename?: string} $options
     * @return array{success: bool, id: string, href: string, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el contenido está vacío.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function enviar($contenido, $sellado = true, $options = [])
    {
        $fields = $this->uploadFields($contenido, $options, ! $sellado);
        $response = $this->request('gateway', 'POST', $sellado ? '/files/pure-tfd' : '/files', ['multipart' => $fields]);
        $result = self::parseJson($response['status'], $response['body']);
        $json = is_array($result['raw']) ? $result['raw'] : [];
        $result['href'] = (string) ($json['href'] ?? '');
        $result['id'] = (string) ($json['id'] ?? $json['ID'] ?? self::idFromHref($result['href']));
        $result['success'] = $result['success'] && $result['href'] !== '';

        return $result;
    }

    /* ------------------------------------------------------------------------------------------
     * Cancelación
     * ---------------------------------------------------------------------------------------- */

    /**
     * Cancela uno o varios CFDI con el CSD ya cargado en T Manager (API: POST /transactions/multi-cancel).
     * Es asíncrona: siga cada transacción con transaccion($id) hasta CANCELED o ERROR_CANCEL.
     *
     * @param string $rfc RFC del emisor.
     * @param array<int, array{uuid: string, motivo: string, folioSustitucion?: string, folio_sustitucion?: string}> $folios
     * @param bool $retenciones true = CFDI de retenciones (/multi-cancel-retenciones).
     * @return array{success: bool, transactions: array<int, array{id: string, href: string, status: string}>, not_found_uuids: array<int, string>, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el RFC, un UUID o un motivo son inválidos.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function cancelar($rfc, $folios, $retenciones = false)
    {
        $payload = ['rfc' => self::checkRfc($rfc), 'folios' => self::folios($folios)];
        $path = $retenciones ? '/transactions/multi-cancel-retenciones' : '/transactions/multi-cancel';
        $response = $this->request('api', 'POST', $path, ['json' => $payload]);

        return self::parseCancel($response['status'], $response['body']);
    }

    /**
     * Cancela enviando el CSD en la petición (Gateway: POST /cancel), sin tenerlo cargado en T Manager.
     *
     * @param string $rfc RFC del emisor.
     * @param array<int, array{uuid: string, motivo: string, folioSustitucion?: string, folio_sustitucion?: string}> $folios
     * @param string $cer Contenido binario (DER) del .cer.
     * @param string $key Contenido binario (DER) del .key.
     * @param string $password Contraseña de la llave privada.
     * @return array{success: bool, transactions: array<int, array{id: string, href: string, uuid: string}>, not_found_uuids: array<int, string>, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si faltan datos o son inválidos.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function cancelarConCsd($rfc, $folios, $cer, $key, $password)
    {
        if (! is_string($cer) || $cer === '' || ! is_string($key) || $key === '' || ! is_string($password)) {
            throw new InvalidArgumentException('Tredicom: indique el .cer, el .key y la contraseña del CSD');
        }
        $payload = [
            'rfc' => self::checkRfc($rfc),
            'folios' => self::folios($folios),
            'cer_file' => base64_encode($cer),
            'key_file' => base64_encode($key),
            'password' => $password,
        ];
        if ($this->identificador !== '') {
            $payload['identificador'] = $this->identificador;
        }
        $response = $this->request('gateway', 'POST', '/cancel', ['json' => $payload]);

        return self::parseCancel($response['status'], $response['body']);
    }

    /* ------------------------------------------------------------------------------------------
     * Consultas y archivos (API)
     * ---------------------------------------------------------------------------------------- */

    /**
     * Transacción por id (GET /transactions/{id}).
     *
     * @param string $id Id de 27 caracteres (o el href devuelto por enviar()/cancelar()).
     * @return array{success: bool, id: string, uuid: string, stamp_status: string, last_err: string, errCode: string, errDesc: string, status: int, raw: mixed}
     *         `raw` trae la transacción completa (cfdi, history...).
     * @throws InvalidArgumentException Si el id es inválido.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function transaccion($id)
    {
        $id = self::checkId($id);
        $response = $this->request('api', 'GET', '/transactions/'.rawurlencode($id));

        return self::parseTransaction($response['status'], $response['body']);
    }

    /**
     * Transacción por UUID del CFDI (GET /transactions/uuid/{uuid}).
     *
     * @param string $uuid
     * @return array{success: bool, id: string, uuid: string, stamp_status: string, last_err: string, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el UUID es inválido.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function transaccionPorUuid($uuid)
    {
        $response = $this->request('api', 'GET', '/transactions/uuid/'.self::normalizeUuid($uuid));

        return self::parseTransaction($response['status'], $response['body']);
    }

    /**
     * XML timbrado de una transacción APPROVED o ERROR_CANCEL (GET /transactions/{id}/xml).
     *
     * @param string $id
     * @return string
     * @throws InvalidArgumentException Si el id es inválido.
     * @throws RuntimeException Si no se puede descargar.
     */
    public function xml($id)
    {
        return $this->download('/transactions/'.rawurlencode(self::checkId($id)).'/xml');
    }

    /**
     * PDF de una transacción (GET /transactions/{id}/pdf).
     *
     * @param string $id
     * @return string Contenido binario.
     * @throws InvalidArgumentException Si el id es inválido.
     * @throws RuntimeException Si no se puede descargar.
     */
    public function pdf($id)
    {
        return $this->download('/transactions/'.rawurlencode(self::checkId($id)).'/pdf');
    }

    /**
     * Acuse de cancelación en XML (GET /transactions/{id}/acuse-cancellation); '' si aún no hay acuse.
     *
     * @param string $id
     * @return string
     * @throws InvalidArgumentException Si el id es inválido.
     * @throws RuntimeException Si no se puede descargar.
     */
    public function acuseCancelacion($id)
    {
        return $this->download('/transactions/'.rawurlencode(self::checkId($id)).'/acuse-cancellation');
    }

    /**
     * Estado del CFDI consultado en el SAT (GET /transactions/sat-status/{uuid}).
     *
     * @param string $uuid
     * @return array{success: bool, estado: string, es_cancelable: string, estatus_cancelacion: string, codigo_estatus: string, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el UUID es inválido.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function estadoSat($uuid)
    {
        $response = $this->request('api', 'GET', '/transactions/sat-status/'.self::normalizeUuid($uuid));
        $result = self::parseJson($response['status'], $response['body']);
        $json = is_array($result['raw']) ? $result['raw'] : [];
        foreach (['estado', 'es_cancelable', 'estatus_cancelacion', 'codigo_estatus'] as $key) {
            $result[$key] = (string) ($json[$key] ?? '');
        }

        return $result;
    }

    /**
     * Vuelve a procesar una transacción fallida o pendiente (POST /transactions/{id}/send-request → 202).
     *
     * @param string $id
     * @return array{success: bool, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si el id es inválido.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function retimbrar($id)
    {
        $response = $this->request('api', 'POST', '/transactions/'.rawurlencode(self::checkId($id)).'/send-request');

        return self::parseJson($response['status'], $response['body']);
    }

    /**
     * Agrega un CSD a la empresa (POST /companies/{rfc}/certificates, multipart cer/key/pass → 202).
     *
     * @param string $rfc RFC de la empresa titular.
     * @param string $cer Contenido binario del .cer.
     * @param string $key Contenido binario del .key.
     * @param string $password Contraseña de la llave privada.
     * @return array{success: bool, errCode: string, errDesc: string, status: int, raw: mixed}
     * @throws InvalidArgumentException Si faltan datos.
     * @throws RuntimeException Si falla la conexión o el login.
     */
    public function subirCsd($rfc, $cer, $key, $password)
    {
        if (! is_string($cer) || $cer === '' || ! is_string($key) || $key === '' || ! is_string($password)) {
            throw new InvalidArgumentException('Tredicom: indique el .cer, el .key y la contraseña del CSD');
        }
        $rfc = self::checkRfc($rfc);
        $response = $this->request('api', 'POST', '/companies/'.rawurlencode($rfc).'/certificates', ['multipart' => [
            'cer' => new CURLStringFile($cer, $rfc.'.cer', 'application/octet-stream'),
            'key' => new CURLStringFile($key, $rfc.'.key', 'application/octet-stream'),
            'pass' => $password,
        ]]);

        return self::parseJson($response['status'], $response['body']);
    }

    /**
     * CSD cargados de la empresa (GET /companies/{rfc}/certificates).
     *
     * @param string $rfc
     * @return array<int, array{noCertificado: string, status_cer: string, not_before: string, not_after: string, is_default: bool}>
     * @throws InvalidArgumentException Si el RFC es inválido.
     * @throws RuntimeException Si falla la conexión, el login o la API responde con error.
     */
    public function certificados($rfc)
    {
        $response = $this->request('api', 'GET', '/companies/'.rawurlencode(self::checkRfc($rfc)).'/certificates');
        $result = self::parseJson($response['status'], $response['body']);
        if (! $result['success']) {
            throw new RuntimeException('Tredicom: '.$result['errDesc']);
        }

        return is_array($result['raw']) ? ($result['raw']['certificates'] ?? []) : [];
    }

    /* ------------------------------------------------------------------------------------------
     * Utilidades puras (sin red): se prueban en tests/Unit/TredicomTest.php
     * ---------------------------------------------------------------------------------------- */

    /**
     * Valida y normaliza los folios a cancelar al formato de T Manager (`uuid`, `motivo`, `folio_sustitucion`).
     *
     * @param mixed $folios
     * @return array<int, array{uuid: string, motivo: string, folio_sustitucion?: string}>
     * @throws InvalidArgumentException Si no hay folios, un UUID o motivo es inválido o el motivo 01 no trae sustituto.
     */
    public static function folios($folios)
    {
        if (! is_array($folios) || ! $folios) {
            throw new InvalidArgumentException('Tredicom: indique al menos un folio a cancelar');
        }
        $out = [];
        foreach ($folios as $folio) {
            if (! is_array($folio)) {
                throw new InvalidArgumentException('Tredicom: cada folio debe ser un arreglo con uuid y motivo');
            }
            $motivo = is_string($folio['motivo'] ?? null) ? $folio['motivo'] : '';
            if (! isset(self::MOTIVOS[$motivo])) {
                throw new InvalidArgumentException('Tredicom: motivo de cancelación inválido: '.$motivo);
            }
            $item = ['uuid' => self::normalizeUuid($folio['uuid'] ?? ''), 'motivo' => $motivo];
            $sustituto = $folio['folio_sustitucion'] ?? $folio['folioSustitucion'] ?? '';
            if ($motivo === '01') {
                if (! is_string($sustituto) || trim($sustituto) === '') {
                    throw new InvalidArgumentException('Tredicom: el motivo 01 requiere folio_sustitucion');
                }
                $item['folio_sustitucion'] = self::normalizeUuid($sustituto);
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Respuesta de /sync: 200 con el XML timbrado, o un error JSON {error_code, message}.
     *
     * @param int $status
     * @param string $body
     * @return array{success: bool, uuid: string, xml: string, errCode: string, errDesc: string, status: int, raw: mixed}
     */
    public static function parseSync($status, $body)
    {
        $status = (int) $status;
        $body = (string) $body;
        $uuid = $status === 200 ? self::uuidFromXml($body) : '';
        if ($uuid !== '') {
            return ['success' => true, 'uuid' => $uuid, 'xml' => $body, 'errCode' => '', 'errDesc' => '', 'status' => $status, 'raw' => $body];
        }
        $result = self::parseJson($status, $body);
        $result['success'] = false;
        if ($status === 200 && $result['errDesc'] === '') {
            $result['errCode'] = 'NF-SIN-UUID';
            $result['errDesc'] = 'La respuesta no trae un CFDI con TimbreFiscalDigital';
        }

        return ['uuid' => '', 'xml' => ''] + $result;
    }

    /**
     * Respuesta de una cancelación (multi-cancel o /cancel): `transactions`, `not_found_uuids`.
     * Si ningún UUID se encontró, `success` es false.
     *
     * @param int $status
     * @param string $body
     * @return array{success: bool, transactions: array<int, array<string, string>>, not_found_uuids: array<int, string>, errCode: string, errDesc: string, status: int, raw: mixed}
     */
    public static function parseCancel($status, $body)
    {
        $result = self::parseJson($status, $body);
        $json = is_array($result['raw']) ? $result['raw'] : [];
        $transactions = [];
        foreach ((array) ($json['transactions'] ?? []) as $t) {
            if (! is_array($t)) {
                continue;
            }
            $t = array_map('strval', array_filter($t, 'is_scalar'));
            $t['id'] = $t['id'] ?? self::idFromHref($t['href'] ?? '');
            $transactions[] = $t;
        }
        $result['transactions'] = $transactions;
        $result['not_found_uuids'] = array_values(array_map('strval', (array) ($json['not_found_uuids'] ?? [])));
        if ($result['success'] && ! $transactions) {
            $result['success'] = false;
            $result['errCode'] = 'NOT_FOUND';
            $result['errDesc'] = 'Ningún UUID se encontró en T Manager: '.implode(', ', $result['not_found_uuids']);
        }

        return $result;
    }

    /**
     * Respuesta de GET /transactions/{id}: `success` es true solo si la transacción existe (no si está timbrada:
     * revise `stamp_status`).
     *
     * @param int $status
     * @param string $body
     * @return array{success: bool, id: string, uuid: string, stamp_status: string, last_err: string, errCode: string, errDesc: string, status: int, raw: mixed}
     */
    public static function parseTransaction($status, $body)
    {
        $result = self::parseJson($status, $body);
        $json = is_array($result['raw']) ? $result['raw'] : [];
        $result['id'] = (string) ($json['id'] ?? '');
        $result['uuid'] = strtoupper((string) ($json['cfdi']['uuid'] ?? ''));
        $result['stamp_status'] = (string) ($json['stamp_status'] ?? '');
        $result['last_err'] = (string) ($json['last_err'] ?? '');

        return $result;
    }

    /**
     * Interpreta una respuesta JSON. Éxito = 2xx; los errores traen {error_code, message} y, con permisos,
     * {codeName, developerMessage}.
     *
     * @param int $status
     * @param string $body
     * @return array{success: bool, errCode: string, errDesc: string, status: int, raw: mixed}
     */
    public static function parseJson($status, $body)
    {
        $status = (int) $status;
        $body = (string) $body;
        $json = json_decode($body, true);
        $raw = is_array($json) ? $json : $body;
        $json = is_array($json) ? $json : [];
        $ok = $status >= 200 && $status < 300;
        $errCode = '';
        $errDesc = '';
        if (! $ok) {
            $errCode = (string) ($json['codeName'] ?? $json['error_code'] ?? 'HTTP-'.$status);
            $errDesc = (string) ($json['message'] ?? '');
            if (! empty($json['developerMessage'])) {
                $errDesc .= ($errDesc !== '' ? ': ' : '').$json['developerMessage'];
            }
            if ($errDesc === '') {
                $errDesc = trim($body) !== '' ? mb_substr(trim($body), 0, 500) : 'HTTP '.$status;
            }
        }

        return ['success' => $ok, 'errCode' => $errCode, 'errDesc' => $errDesc, 'status' => $status, 'raw' => $raw];
    }

    /**
     * Id de la transacción a partir de su href (`api.manager.tredicom.com/transactions/<id>`).
     *
     * @param string $href
     * @return string '' si el href no apunta a una transacción por id.
     */
    public static function idFromHref($href)
    {
        if (! is_string($href) || ! preg_match('~/transactions/([A-Za-z0-9]{20,40})/?$~', $href, $m)) {
            return '';
        }

        return $m[1];
    }

    /**
     * Token de la cabecera Authorization del login, sin el prefijo "Bearer ".
     *
     * @param array<string, string> $headers Cabeceras con nombre en minúsculas.
     * @return string
     */
    public static function tokenFromHeaders($headers)
    {
        $value = trim((string) ($headers['authorization'] ?? ''));

        return trim((string) preg_replace('/^Bearer\s+/i', '', $value));
    }

    /**
     * UUID del TimbreFiscalDigital de un CFDI timbrado, en mayúsculas; '' si no lo tiene.
     *
     * @param string $xml
     * @return string
     */
    public static function uuidFromXml($xml)
    {
        if (! is_string($xml) || ! str_contains($xml, 'TimbreFiscalDigital')) {
            return '';
        }
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET)) {
            return '';
        }
        $nodes = $doc->getElementsByTagNameNS('http://www.sat.gob.mx/TimbreFiscalDigital', 'TimbreFiscalDigital');

        return $nodes->length ? strtoupper((string) $nodes->item(0)->getAttribute('UUID')) : '';
    }

    /**
     * Valida un UUID y lo devuelve en mayúsculas.
     *
     * @param mixed $uuid
     * @return string
     * @throws InvalidArgumentException Si no es un UUID.
     */
    public static function normalizeUuid($uuid)
    {
        $uuid = is_string($uuid) ? strtoupper(trim($uuid)) : '';
        if (! preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $uuid)) {
            throw new InvalidArgumentException('Tredicom: UUID inválido');
        }

        return $uuid;
    }

    /**
     * Valida un RFC (12 o 13 caracteres) y lo devuelve en mayúsculas.
     *
     * @param mixed $rfc
     * @return string
     * @throws InvalidArgumentException Si no es un RFC.
     */
    public static function checkRfc($rfc)
    {
        $rfc = is_string($rfc) ? strtoupper(trim($rfc)) : '';
        if (! preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $rfc)) {
            throw new InvalidArgumentException('Tredicom: RFC inválido');
        }

        return $rfc;
    }

    /**
     * Valida un id de transacción; acepta también el href completo.
     *
     * @param mixed $id
     * @return string
     * @throws InvalidArgumentException Si no es un id.
     */
    public static function checkId($id)
    {
        $id = is_string($id) ? trim($id) : '';
        if (str_contains($id, '/')) {
            $id = self::idFromHref($id);
        }
        if (! preg_match('/^[A-Za-z0-9]{20,40}$/', $id)) {
            throw new InvalidArgumentException('Tredicom: id de transacción inválido');
        }

        return $id;
    }

    /* ------------------------------------------------------------------------------------------
     * Sesión y transporte
     * ---------------------------------------------------------------------------------------- */

    /**
     * Token vigente del servicio; inicia sesión si no hay o venció.
     *
     * @param 'gateway'|'api' $service
     * @param bool $renew true = descartar el token guardado.
     * @return string
     * @throws RuntimeException Si las credenciales no son válidas.
     */
    public function token($service, $renew = false)
    {
        $saved = $this->tokens[$service] ?? null;
        if (! $renew && $saved && $saved['expires'] > time()) {
            return $saved['token'];
        }
        if ($this->usuario === '' || $this->password === '') {
            throw new RuntimeException('Tredicom: faltan usuario y contraseña');
        }
        $response = $this->send($service, 'POST', '/login', [
            'headers' => ['Authorization: Basic '.base64_encode($this->usuario.':'.$this->password)],
        ]);
        $token = self::tokenFromHeaders($response['headers']);
        if ($response['status'] >= 300 || $token === '') {
            throw new RuntimeException('Tredicom: login rechazado en '.$service.' (HTTP '.$response['status'].')');
        }
        $this->tokens[$service] = ['token' => $token, 'expires' => time() + self::TOKEN_TTL];

        return $token;
    }

    /**
     * Petición autenticada; ante un 401 renueva el token y reintenta una vez.
     *
     * @param 'gateway'|'api' $service
     * @param string $method
     * @param string $path
     * @param array{query?: array<string, string>, json?: array, multipart?: array<string, mixed>, headers?: array<int, string>} $options
     * @return array{status: int, headers: array<string, string>, body: string, error: string}
     * @throws RuntimeException Si falla la conexión o el login.
     */
    protected function request($service, $method, $path, $options = [])
    {
        $headers = $options['headers'] ?? [];
        $options['headers'] = array_merge($headers, ['Authorization: Bearer '.$this->token($service)]);
        $response = $this->send($service, $method, $path, $options);
        if ($response['status'] === 401) {
            $options['headers'] = array_merge($headers, ['Authorization: Bearer '.$this->token($service, true)]);
            $response = $this->send($service, $method, $path, $options);
        }

        return $response;
    }

    /**
     * @param string $path
     * @return string
     * @throws RuntimeException Si la descarga falla.
     */
    protected function download($path)
    {
        $response = $this->request('api', 'GET', $path);
        if ($response['status'] !== 200) {
            $error = self::parseJson($response['status'], $response['body']);
            throw new RuntimeException('Tredicom: '.$error['errDesc']);
        }

        return $response['body'];
    }

    /**
     * @param string $path '/sync' o '/sync/pure-tfd'
     * @param string $contenido
     * @param array{numCert?: string, filename?: string} $options
     * @return array{success: bool, uuid: string, xml: string, errCode: string, errDesc: string, status: int, raw: mixed}
     */
    protected function sync($path, $contenido, $options)
    {
        $fields = $this->uploadFields($contenido, $options, true);
        $fields['format'] = 'xml';
        $response = $this->request('gateway', 'POST', $path, ['multipart' => $fields]);

        return self::parseSync($response['status'], $response['body']);
    }

    /**
     * Campos multipart comunes del Gateway.
     *
     * @param string $contenido
     * @param array{numCert?: string, filename?: string} $options
     * @param bool $numCert Si el endpoint acepta `numCert`.
     * @return array<string, mixed>
     * @throws InvalidArgumentException Si el contenido está vacío.
     */
    protected function uploadFields($contenido, $options, $numCert)
    {
        if (! is_string($contenido) || trim($contenido) === '') {
            throw new InvalidArgumentException('Tredicom: el documento está vacío');
        }
        $filename = basename((string) ($options['filename'] ?? 'cfdi.xml'));
        $fields = [
            'uploadfile' => new CURLStringFile($contenido, $filename, str_ends_with($filename, '.xml') ? 'application/xml' : 'text/plain'),
            'version' => $this->version,
        ];
        foreach (['origin', 'sender', 'identificador'] as $key) {
            if ($this->{$key} !== '') {
                $fields[$key] = $this->{$key};
            }
        }
        if ($numCert && ! empty($options['numCert'])) {
            $fields['numCert'] = (string) $options['numCert'];
        }

        return $fields;
    }

    /**
     * Ejecuta la petición HTTP con cURL. Las pruebas la sobrescriben para no salir a la red.
     *
     * @param 'gateway'|'api' $service
     * @param string $method
     * @param string $path
     * @param array{query?: array<string, string>, json?: array, multipart?: array<string, mixed>, headers?: array<int, string>} $options
     * @return array{status: int, headers: array<string, string>, body: string, error: string}
     * @throws RuntimeException Si cURL no logra la conexión.
     */
    protected function send($service, $method, $path, $options = [])
    {
        $url = ($service === 'gateway' ? $this->gateway : $this->api).$path;
        if (! empty($options['query'])) {
            $url .= '?'.http_build_query($options['query']);
        }
        $headers = $options['headers'] ?? [];
        $headers[] = 'Accept: application/json, application/xml;q=0.9, */*;q=0.8';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if (isset($options['json'])) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } elseif (isset($options['multipart'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['multipart']);   // cURL arma el multipart/form-data
        } elseif ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return strlen($line);
        });

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        $this->last = ['status' => $status, 'headers' => $responseHeaders, 'body' => is_string($body) ? $body : '', 'error' => $error];
        if ($body === false) {
            throw new RuntimeException('Tredicom: no se pudo conectar con '.$service.': '.$error);
        }

        return $this->last;
    }
}
