<?php

namespace DazzaDev\SifenPy\Tests;

use DazzaDev\SifenPy\Client;
use DazzaDev\SifenPy\Exceptions\ClientException;
use DazzaDev\SifenSigner\Verifier;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    private const PASSWORD = 'secreto';

    private const CSC = 'ABCD0000000000000000000000000000';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sifen-py-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * Self-signed .p12 for the fixture issuer RUC
     */
    private function pkcs12(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'EMPRESA DE PRUEBA S.A.', 'serialNumber' => 'RUC80069563-1', 'countryName' => 'PY'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_pkcs12_export($certificate, $content, $key, self::PASSWORD);

        $path = $this->directory.'/certificate.p12';
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Invoice data with two items taxed at 10%
     */
    private function invoiceData(int $number = 1): array
    {
        return [
            'date' => date('Y-m-d H:i:s'),
            'number' => $number,
            'transaction_type' => 1,
            'security_code' => '123456789',
            'stamp' => ['number' => '12345678', 'establishment' => '001', 'emission_point' => '001', 'start_date' => '2026-01-01'],
            'issuer' => [
                'ruc' => '80069563', 'taxpayer_type' => 2, 'regime_type' => 8, 'name' => 'Empresa de Prueba S.A.',
                'address' => 'Avda. Mariscal López', 'house_number' => '1234', 'city' => 1, 'phone' => '021123456',
                'email' => 'facturacion@example.com',
                'economic_activities' => [['code' => '62010', 'description' => 'Actividades de programación informática']],
            ],
            'receiver' => [
                'nature' => 1, 'operation_type' => 1, 'taxpayer_type' => 2, 'ruc' => '80000001',
                'name' => 'Cliente de Prueba S.A.', 'address' => 'Calle Palma', 'house_number' => '100', 'city' => 1,
            ],
            'items' => [
                ['code' => 'P001', 'description' => 'Servicio de soporte', 'quantity' => 1, 'unit_price' => 150000],
                ['code' => 'P002', 'description' => 'Licencia mensual', 'quantity' => 1, 'unit_price' => 150000],
            ],
        ];
    }

    /**
     * Client configured with the test certificate, CSC, file path and a fake transport
     */
    private function client(string $response = ''): Client
    {
        $client = new Client(true);
        $client->setCertificate(['path' => $this->pkcs12(), 'password' => self::PASSWORD]);
        $client->setCsc('1', self::CSC);
        $client->setFilePath($this->directory.'/documents');
        $client->setTransport(new FakeTransport($response));

        return $client;
    }

    private static function soap(string $body): string
    {
        return '<env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body>'
            .'<ns2:'.$body.'</env:Body></env:Envelope>';
    }

    private static function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', Client::NAMESPACE);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        return $xpath;
    }

    public function test_generate_document_signs_and_appends_the_qr(): void
    {
        $client = $this->client();
        $client->setDocumentType('invoice');
        $client->setDocumentData($this->invoiceData());

        $document = $client->generateDocument();

        Verifier::verify($document->xml);

        $xpath = self::xpath($document->xml);
        $this->assertSame($document->cdc, $xpath->evaluate('string(/s:rDE/s:DE/@Id)'));
        $this->assertSame('gCamFuFD', $xpath->evaluate('local-name(/s:rDE/*[last()])'));
        $this->assertSame('Signature', $xpath->evaluate('local-name(/s:rDE/*[last()-1])'));
        $this->assertSame($document->qrUrl, $xpath->evaluate('string(/s:rDE/s:gCamFuFD/s:dCarQR)'));
        $this->assertStringContainsString('&amp;IdCSC=0001&amp;cHashQR=', $document->xml);

        $this->assertStringStartsWith('https://ekuatia.set.gov.py/consultas-test/qr?nVersion=150&Id='.$document->cdc, $document->qrUrl);
        [$query, $hash] = explode('&cHashQR=', substr($document->qrUrl, strpos($document->qrUrl, '?') + 1));
        $this->assertSame(hash('sha256', $query.self::CSC), $hash);
        $this->assertStringContainsString('&dRucRec=80000001&', $query);
        $this->assertStringContainsString('&cItems=2&', $query);
        $digest = $xpath->evaluate('string(//ds:DigestValue)');
        $this->assertStringContainsString('&DigestValue='.bin2hex($digest).'&', $query);

        $this->assertSame('001-001-0000001', $document->number);
        $this->assertNotNull($document->path);
        $this->assertStringEndsWith('/documents/80069563/'.date('Y-m').'/'.$document->cdc.'.xml', $document->path);
        $this->assertSame($document->xml, file_get_contents($document->path));
        $this->assertNull($document->response);
    }

    public function test_send_document_posts_the_signed_xml_and_saves_the_response(): void
    {
        $response = self::soap('rRetEnviDe xmlns:ns2="http://ekuatia.set.gov.py/sifen/xsd"><ns2:rProtDe>'
            .'<ns2:dFecProc>2026-12-02T10:00:00-03:00</ns2:dFecProc><ns2:dEstRes>Aprobado</ns2:dEstRes>'
            .'<ns2:dProtAut>123</ns2:dProtAut><ns2:gResProc><ns2:dCodRes>0260</ns2:dCodRes>'
            .'<ns2:dMsgRes>Autorización del DE satisfactoria</ns2:dMsgRes></ns2:gResProc></ns2:rProtDe></ns2:rRetEnviDe>');

        $transport = new FakeTransport($response);
        $client = $this->client();
        $client->setTransport($transport);
        $client->setDocumentType('invoice');
        $client->setDocumentData($this->invoiceData());

        $document = $client->sendDocument(42);

        $this->assertTrue($document->response?->isApproved());
        $this->assertSame('https://sifen-test.set.gov.py/de/ws/sync/recibe.wsdl', $transport->requests[0]['url']);

        $request = self::xpath($transport->requests[0]['body']);
        $this->assertSame('42', $request->evaluate('string(//s:rEnviDe/s:dId)'));
        $this->assertSame($document->cdc, $request->evaluate('string(//s:rEnviDe/s:xDE/s:rDE/s:DE/@Id)'));
        $this->assertSame($document->qrUrl, $request->evaluate('string(//s:xDE/s:rDE/s:gCamFuFD/s:dCarQR)'));

        $this->assertSame($response, file_get_contents(substr((string) $document->path, 0, -4).'-response.xml'));
    }

    public function test_send_batch_generates_every_document(): void
    {
        $transport = new FakeTransport(self::soap('rResEnviLoteDe xmlns:ns2="http://ekuatia.set.gov.py/sifen/xsd">'
            .'<ns2:dCodRes>0300</ns2:dCodRes><ns2:dMsgRes>Lote recibido</ns2:dMsgRes><ns2:dProtConsLote>555</ns2:dProtConsLote></ns2:rResEnviLoteDe>'));
        $client = $this->client();
        $client->setTransport($transport);

        $batch = $client->sendBatch('invoice', [$this->invoiceData(1), $this->invoiceData(2)]);

        $this->assertTrue($batch->response->isReceived());
        $this->assertSame('555', $batch->response->batchNumber);
        $this->assertCount(2, $batch->documents);
        $this->assertNotSame($batch->documents[0]->cdc, $batch->documents[1]->cdc);
        $this->assertSame('https://sifen-test.set.gov.py/de/ws/async/recibe-lote.wsdl', $transport->requests[0]['url']);
    }

    public function test_send_event_signs_the_cancellation(): void
    {
        $transport = new FakeTransport(self::soap('rRetEnviEventoDe xmlns:ns2="http://ekuatia.set.gov.py/sifen/xsd">'
            .'<ns2:dFecProc>2026-12-02T10:00:00-03:00</ns2:dFecProc><ns2:gResProcEVe><ns2:dEstRes>Aprobado</ns2:dEstRes>'
            .'<ns2:id>9</ns2:id></ns2:gResProcEVe></ns2:rRetEnviEventoDe>'));
        $client = $this->client();
        $client->setDocumentType('invoice');
        $client->setDocumentData($this->invoiceData());
        $cdc = $client->generateDocument()->cdc;
        $client->setTransport($transport);

        $event = $client->sendEvent('cancellation', ['id' => 9, 'cdc' => $cdc, 'reason' => 'Error en el precio']);

        Verifier::verify($event->xml);
        $this->assertTrue($event->response->isApproved());
        $this->assertSame('https://sifen-test.set.gov.py/de/ws/eventos/evento.wsdl', $transport->requests[0]['url']);
        $this->assertSame($cdc, self::xpath($transport->requests[0]['body'])->evaluate('string(//s:dEvReg/s:gGroupGesEve//s:rGeVeCan/s:Id)'));
        $this->assertStringEndsWith('/documents/80069563/events/9-cancellation.xml', (string) $event->path);
        $this->assertFileExists(substr((string) $event->path, 0, -4).'-response.xml');
    }

    public function test_missing_configuration_is_rejected(): void
    {
        $client = new Client(true);
        $client->setDocumentType('invoice');
        $client->setDocumentData($this->invoiceData());

        try {
            $client->generateDocument();
            $this->fail('Generated without CSC.');
        } catch (ClientException $exception) {
            $this->assertStringContainsString('CSC', $exception->getMessage());
        }

        $client->setCsc('1', self::CSC);

        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('certificate');
        $client->generateDocument();
    }

    public function test_invalid_csc_id_is_rejected(): void
    {
        $this->expectException(ClientException::class);

        (new Client(true))->setCsc('12345', self::CSC);
    }
}
