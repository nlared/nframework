<?php

namespace Tests\Unit;

use CURLStringFile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tredicom;

require_once __DIR__ . '/../../sat/pacs/tredicom.php';

/** Cliente con el transporte sustituido: registra las peticiones y responde de una cola. */
class TredicomFake extends Tredicom
{
    public array $calls = [];

    /** @var array<int, array{status: int, headers?: array, body?: string}> */
    public array $queue = [];

    protected function send($service, $method, $path, $options = [])
    {
        $this->calls[] = compact('service', 'method', 'path', 'options');
        if ($path === '/login') {
            return ['status' => 200, 'headers' => ['authorization' => 'Bearer tok-' . count($this->calls)], 'body' => '', 'error' => ''];
        }
        $r = array_shift($this->queue) ?? ['status' => 200];

        return $r + ['headers' => [], 'body' => '', 'error' => ''];
    }
}

class TredicomTest extends TestCase
{
    private const UUID = '5FB2822E-396D-4725-8521-CDC4BDD20CCF';

    private const ID = '2XyQe7bWk3LmN9pR4sT1uV6wZ0a';

    private const TFD = '<?xml version="1.0" encoding="UTF-8"?><cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" Version="4.0"><cfdi:Complemento><tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Version="1.1" UUID="5fb2822e-396d-4725-8521-cdc4bdd20ccf"/></cfdi:Complemento></cfdi:Comprobante>';

    private function pac(): TredicomFake
    {
        return new TredicomFake(['usuario' => 'a@b.com', 'password' => 'x', 'ambiente' => 'desarrollo']);
    }

    public function test_urls_por_ambiente(): void
    {
        $pac = $this->pac();
        $this->assertSame('https://desa-gateway.manager.tredicom.com', $pac->gateway);
        $this->assertSame('https://desa-api.manager.tredicom.com', $pac->api);
        $this->expectException(InvalidArgumentException::class);
        new Tredicom(['ambiente' => 'pruebas']);
    }

    public function test_timbrar_hace_login_basic_y_usa_bearer(): void
    {
        $pac = $this->pac();
        $pac->queue[] = ['status' => 200, 'body' => self::TFD];
        $r = $pac->timbrar('<cfdi/>', ['numCert' => '30001000000500003416']);

        $login = $pac->calls[0];
        $this->assertSame(['gateway', 'POST', '/login'], [$login['service'], $login['method'], $login['path']]);
        $this->assertContains('Authorization: Basic ' . base64_encode('a@b.com:x'), $login['options']['headers']);

        $sync = $pac->calls[1];
        $this->assertSame('/sync/pure-tfd', $sync['path']);
        $this->assertContains('Authorization: Bearer tok-1', $sync['options']['headers']);
        $fields = $sync['options']['multipart'];
        $this->assertInstanceOf(CURLStringFile::class, $fields['uploadfile']);
        $this->assertSame('<cfdi/>', $fields['uploadfile']->data);
        $this->assertSame('xml', $fields['format']);
        $this->assertSame('cfdi40', $fields['version']);
        $this->assertSame('30001000000500003416', $fields['numCert']);

        $this->assertTrue($r['success']);
        $this->assertSame(self::UUID, $r['uuid']);
    }

    public function test_token_se_reutiliza_y_se_renueva_con_401(): void
    {
        $pac = $this->pac();
        $pac->queue = [['status' => 200, 'body' => '{"id":"' . self::ID . '"}'], ['status' => 401], ['status' => 200, 'body' => '{"id":"' . self::ID . '"}']];
        $pac->transaccion(self::ID);
        $pac->transaccion(self::ID);

        $paths = array_column($pac->calls, 'path');
        $this->assertSame(['/login', '/transactions/' . self::ID, '/transactions/' . self::ID, '/login', '/transactions/' . self::ID], $paths);
        $this->assertContains('Authorization: Bearer tok-4', $pac->calls[4]['options']['headers']);
    }

    public function test_sync_con_error(): void
    {
        $r = Tredicom::parseSync(403, json_encode(['error_code' => 403, 'message' => 'transaction rejected']));
        $this->assertFalse($r['success']);
        $this->assertSame('403', $r['errCode']);
        $this->assertSame('transaction rejected', $r['errDesc']);

        $r = Tredicom::parseSync(200, '<a/>');
        $this->assertFalse($r['success']);
        $this->assertSame('NF-SIN-UUID', $r['errCode']);
    }

    public function test_cancelar_normaliza_folios(): void
    {
        $pac = $this->pac();
        $pac->queue[] = ['status' => 200, 'body' => json_encode([
            'not_found_uuids' => [], 'total_count' => 1,
            'transactions' => [['href' => 'api.manager.tredicom.com/transactions/' . self::ID, 'id' => self::ID, 'status' => 'APPROVED']],
        ])];
        $r = $pac->cancelar('eku9003173c9', [
            ['uuid' => strtolower(self::UUID), 'motivo' => '01', 'folioSustitucion' => '9a8b7c6d-5e4f-4a3b-9c2d-1e0f2a3b4c5d'],
        ]);

        $call = $pac->calls[1];
        $this->assertSame(['api', '/transactions/multi-cancel'], [$call['service'], $call['path']]);
        $this->assertSame([
            'rfc' => 'EKU9003173C9',
            'folios' => [['uuid' => self::UUID, 'motivo' => '01', 'folio_sustitucion' => '9A8B7C6D-5E4F-4A3B-9C2D-1E0F2A3B4C5D']],
        ], $call['options']['json']);
        $this->assertTrue($r['success']);
        $this->assertSame(self::ID, $r['transactions'][0]['id']);
    }

    public function test_cancelacion_sin_uuids_encontrados_falla(): void
    {
        $r = Tredicom::parseCancel(200, json_encode(['not_found_uuids' => [self::UUID], 'total_count' => 0, 'transactions' => []]));
        $this->assertFalse($r['success']);
        $this->assertStringContainsString(self::UUID, $r['errDesc']);
    }

    public function test_cancelar_con_csd_envia_base64_al_gateway(): void
    {
        $pac = $this->pac();
        $pac->queue[] = ['status' => 200, 'body' => json_encode(['transactions' => [['href' => 'api.manager.tredicom.com/transactions/uuid/' . self::UUID, 'uuid' => self::UUID]]])];
        $r = $pac->cancelarConCsd('EKU9003173C9', [['uuid' => self::UUID, 'motivo' => '02']], "\x30\x82cer", "\x30\x82key", 'pass');

        $json = $pac->calls[1]['options']['json'];
        $this->assertSame(['gateway', '/cancel'], [$pac->calls[1]['service'], $pac->calls[1]['path']]);
        $this->assertSame(base64_encode("\x30\x82cer"), $json['cer_file']);
        $this->assertSame(base64_encode("\x30\x82key"), $json['key_file']);
        $this->assertSame('pass', $json['password']);
        $this->assertTrue($r['success']);
    }

    public function test_folios_invalidos(): void
    {
        foreach ([[], [['uuid' => self::UUID, 'motivo' => '05']], [['uuid' => self::UUID, 'motivo' => '01']], [['uuid' => ['$ne' => 1], 'motivo' => '02']]] as $folios) {
            try {
                Tredicom::folios($folios);
                $this->fail('Debió rechazar ' . json_encode($folios));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_errores_con_permisos(): void
    {
        $r = Tredicom::parseJson(403, json_encode(['error_code' => 403, 'codeName' => 'NOT_ENOUGH_PERMISSIONS', 'message' => 'you are not allowed to do this action', 'developerMessage' => 'user not have cfdi.files permission']));
        $this->assertFalse($r['success']);
        $this->assertSame('NOT_ENOUGH_PERMISSIONS', $r['errCode']);
        $this->assertSame('you are not allowed to do this action: user not have cfdi.files permission', $r['errDesc']);
    }

    public function test_transaccion(): void
    {
        $r = Tredicom::parseTransaction(200, json_encode(['id' => self::ID, 'stamp_status' => 'ERROR_TIMBRE', 'last_err' => 'CFDI40145 - ...', 'cfdi' => ['uuid' => strtolower(self::UUID)]]));
        $this->assertTrue($r['success']);
        $this->assertSame('ERROR_TIMBRE', $r['stamp_status']);
        $this->assertSame(self::UUID, $r['uuid']);
        $this->assertSame('CFDI40145 - ...', $r['last_err']);
    }

    public function test_ids_y_tokens(): void
    {
        $this->assertSame(self::ID, Tredicom::idFromHref('api.manager.tredicom.com/transactions/' . self::ID));
        $this->assertSame('', Tredicom::idFromHref('api.manager.tredicom.com/transactions/uuid/' . self::UUID));
        $this->assertSame(self::ID, Tredicom::checkId('https://api.manager.tredicom.com/transactions/' . self::ID));
        $this->assertSame('abc.def', Tredicom::tokenFromHeaders(['authorization' => 'Bearer abc.def']));
        $this->expectException(InvalidArgumentException::class);
        Tredicom::checkId('../../companies');
    }

    public function test_descarga_con_error(): void
    {
        $pac = $this->pac();
        $pac->queue[] = ['status' => 400, 'body' => json_encode(['error_code' => 400, 'message' => 'the transaction is not approved'])];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the transaction is not approved');
        $pac->xml(self::ID);
    }
}
