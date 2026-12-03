<?php

namespace DazzaDev\SifenPy\Tests;

use DazzaDev\SifenPy\Client;
use DOMDocument;
use DOMXPath;

/**
 * Temporary directory, self-signed certificate, sample data and helpers for client tests.
 */
trait ClientFixtures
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

    /**
     * SOAP 1.2 envelope around a SIFEN body whose root uses the ns2 prefix
     */
    private static function soap(string $body): string
    {
        return '<env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope"><env:Body>'
            .'<ns2:'.$body.'</env:Body></env:Envelope>';
    }

    /**
     * XPath with the SIFEN and xmldsig prefixes
     */
    private static function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', Client::NAMESPACE);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        return $xpath;
    }
}
