<?php

namespace Tests\Unit;

use Detecno;
use DOMDocument;
use DOMXPath;
use DateTimeImmutable;
use InvalidArgumentException;
use PhpCfdi\Credentials\Certificate;
use PhpCfdi\Credentials\Credential;
use PhpCfdi\Credentials\PrivateKey;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../sat/pacs/detecno.php';

/** Cliente con el transporte sustituido: registra la petición y devuelve una respuesta fija. */
class DetecnoFake extends Detecno
{
    public array $calls = [];

    public array $response = ['status' => 200, 'body' => '{}', 'error' => ''];

    protected function request($method, $path, $query = [], $headers = [], $body = null, $auth = true)
    {
        $this->calls[] = compact('method', 'path', 'query', 'headers', 'body', 'auth');

        return $this->response;
    }
}

class DetecnoTest extends TestCase
{
    private const UUID = '5FB2822E-396D-4725-8521-CDC4BDD20CCF';

    private const TFD = '<?xml version="1.0" encoding="UTF-8"?><cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" Version="4.0"><cfdi:Complemento><tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Version="1.1" UUID="5fb2822e-396d-4725-8521-cdc4bdd20ccf"/></cfdi:Complemento></cfdi:Comprobante>';

    private static function credential(): Credential
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'ESCUELA KEMPER URGATE', 'x500UniqueIdentifier' => 'EKU9003173C9'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30, [], 123456789);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);

        return new Credential(new Certificate($certPem), new PrivateKey($keyPem, ''));
    }

    public function test_timbrar_envia_cabeceras_y_xml_crudo(): void
    {
        $pac = new DetecnoFake(['usuario' => 'u', 'password' => 'p', 'origen' => 'ERP-X']);
        $pac->response = ['status' => 200, 'body' => json_encode([
            'success' => true, 'docId' => 'D1', 'xmlTfd' => self::TFD, 'strQr' => 'qr', 'correlationId' => 'c1',
        ]), 'error' => ''];

        $r = $pac->timbrar('<cfdi/>');

        $this->assertSame('POST', $pac->calls[0]['method']);
        $this->assertSame('/api/v1/timbrado', $pac->calls[0]['path']);
        $this->assertSame('<cfdi/>', $pac->calls[0]['body']);
        $this->assertContains('X-Origen: ERP-X', $pac->calls[0]['headers']);
        $this->assertTrue($r['success']);
        $this->assertSame(self::UUID, $r['uuid']);
        $this->assertSame('D1', $r['docId']);
        $this->assertSame('c1', $r['correlationId']);
    }

    public function test_rechazo_del_pac_con_http_200(): void
    {
        $r = Detecno::parseTimbrado(200, json_encode(['success' => false, 'errCode' => '301', 'errDesc' => 'XML mal formado']));
        $this->assertFalse($r['success']);
        $this->assertSame('301', $r['errCode']);
        $this->assertSame('XML mal formado', $r['errDesc']);
    }

    public function test_exito_sin_timbre_no_cuenta_como_exito(): void
    {
        $r = Detecno::parseTimbrado(200, json_encode(['success' => true, 'xmlTfd' => '<a/>']));
        $this->assertFalse($r['success']);
        $this->assertSame('NF-SIN-UUID', $r['errCode']);
    }

    public function test_errores_http(): void
    {
        $r = Detecno::parseGeneric(400, json_encode(['error' => 'Falta X-Origen']));
        $this->assertFalse($r['success']);
        $this->assertSame('HTTP-400', $r['errCode']);
        $this->assertSame('Falta X-Origen', $r['errDesc']);

        $r = Detecno::parseGeneric(500, '');
        $this->assertSame('HTTP 500', $r['errDesc']);
    }

    public function test_cancelar_envia_rfc_en_query(): void
    {
        $pac = new DetecnoFake(['usuario' => 'u', 'password' => 'p']);
        $pac->response = ['status' => 200, 'body' => '{"success":true}', 'error' => ''];
        $r = $pac->cancelar('<Cancelacion/>', 'eku9003173c9');

        $this->assertSame('/api/v1/cancelacion', $pac->calls[0]['path']);
        $this->assertSame(['rfcEmisor' => 'EKU9003173C9'], $pac->calls[0]['query']);
        $this->assertTrue($r['success']);
    }

    public function test_cancelar_rechaza_rfc_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DetecnoFake)->cancelar('<Cancelacion/>', ['$ne' => 1]);
    }

    public function test_normalize_uuid(): void
    {
        $this->assertSame(self::UUID, Detecno::normalizeUuid(strtolower(self::UUID)));
        $this->expectException(InvalidArgumentException::class);
        Detecno::normalizeUuid('no-es-uuid');
    }

    public function test_cancelacion_xml_firmado_y_verificable(): void
    {
        $csd = self::credential();
        $xml = Detecno::cancelacionXml($csd, [
            ['uuid' => strtolower(self::UUID), 'motivo' => '01', 'folioSustitucion' => '11111111-2222-3333-4444-555555555555'],
        ], new DateTimeImmutable('2026-11-29 10:00:00'));

        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('c', Detecno::NS_CANCELACION);
        $xp->registerNamespace('ds', Detecno::NS_DSIG);

        $this->assertSame('EKU9003173C9', $doc->documentElement->getAttribute('RfcEmisor'));
        $this->assertSame('2026-11-29T10:00:00', $doc->documentElement->getAttribute('Fecha'));
        $folio = $xp->query('/c:Cancelacion/c:Folios/c:Folio')->item(0);
        $this->assertSame(self::UUID, $folio->getAttribute('UUID'));
        $this->assertSame('01', $folio->getAttribute('Motivo'));
        $this->assertSame('123456789', $xp->evaluate('string(//ds:X509SerialNumber)'));

        // Verificación como lo haría el SAT: firma sobre SignedInfo y digest sin el nodo Signature.
        $signedInfo = $xp->query('//ds:SignedInfo')->item(0);
        $signature = base64_decode($xp->evaluate('string(//ds:SignatureValue)'));
        $this->assertTrue($csd->verify($signedInfo->C14N(), $signature, OPENSSL_ALGO_SHA1));

        $digest = $xp->evaluate('string(//ds:DigestValue)');
        $sig = $xp->query('//ds:Signature')->item(0);
        $sig->parentNode->removeChild($sig);
        $this->assertSame(base64_encode(sha1($doc->documentElement->C14N(), true)), $digest);
    }

    public function test_motivo_01_requiere_sustituto(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Detecno::cancelacionXml(self::credential(), [['uuid' => self::UUID, 'motivo' => '01']]);
    }

    public function test_motivo_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Detecno::cancelacionXml(self::credential(), [['uuid' => self::UUID, 'motivo' => '05']]);
    }
}
