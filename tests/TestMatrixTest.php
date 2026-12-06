<?php

namespace DazzaDev\SifenPy\Tests;

use DazzaDev\SifenPy\Client;
use DazzaDev\SifenPy\TestMatrix;
use DazzaDev\SifenXmlGenerator\Support\Cdc;
use PHPUnit\Framework\TestCase;

class TestMatrixTest extends TestCase
{
    use ClientFixtures;

    /**
     * Fake SIFEN: rejects the invalid stamp and repeated CDC, approves the rest
     */
    private function sifen(): FakeTransport
    {
        $seen = [];

        return new FakeTransport(function (string $url, string $body) use (&$seen): string {
            $ns = 'xmlns:ns2="http://ekuatia.set.gov.py/sifen/xsd"';

            if (str_contains($url, '/sync/recibe.wsdl')) {
                preg_match('/<DE[^>]* Id="(\d{44})"/', $body, $match);
                $duplicated = isset($seen[$match[1]]);
                $seen[$match[1]] = true;
                $rejected = $duplicated || str_contains($body, '<dNumTim>99999999</dNumTim>');

                return self::soap("rRetEnviDe {$ns}><ns2:rProtDe><ns2:Id>{$match[1]}</ns2:Id>"
                    .'<ns2:dEstRes>'.($rejected ? 'Rechazado' : 'Aprobado').'</ns2:dEstRes>'
                    .'<ns2:gResProc><ns2:dCodRes>'.($duplicated ? '1001' : '0260').'</ns2:dCodRes>'
                    .'<ns2:dMsgRes>'.($duplicated ? 'CDC duplicado' : 'Procesado').'</ns2:dMsgRes></ns2:gResProc></ns2:rProtDe></ns2:rRetEnviDe>');
            }

            return match (true) {
                str_contains($url, 'recibe-lote') => self::soap("rResEnviLoteDe {$ns}><ns2:dCodRes>0300</ns2:dCodRes><ns2:dMsgRes>Lote recibido</ns2:dMsgRes><ns2:dProtConsLote>777</ns2:dProtConsLote></ns2:rResEnviLoteDe>"),
                str_contains($url, 'consulta-lote') => self::soap("rResEnviConsLoteDe {$ns}><ns2:dCodResLot>0362</ns2:dCodResLot><ns2:dMsgResLot>Concluido</ns2:dMsgResLot>"
                    .'<ns2:gResProcLote><ns2:id>1</ns2:id><ns2:dEstRes>Aprobado</ns2:dEstRes></ns2:gResProcLote></ns2:rResEnviConsLoteDe>'),
                str_contains($url, 'consulta.wsdl') => self::soap("rEnviConsDeResponse {$ns}><ns2:dCodRes>0422</ns2:dCodRes><ns2:dMsgRes>CDC encontrado</ns2:dMsgRes></ns2:rEnviConsDeResponse>"),
                default => self::soap("rRetEnviEventoDe {$ns}><ns2:gResProcEVe><ns2:dEstRes>Aprobado</ns2:dEstRes><ns2:id>1</ns2:id></ns2:gResProcEVe></ns2:rRetEnviEventoDe>"),
            };
        });
    }

    public function test_runs_every_scenario_of_the_guide(): void
    {
        $transport = $this->sifen();
        $client = new Client(true);
        $client->setCertificate(['path' => $this->pkcs12(), 'password' => self::PASSWORD]);
        $client->setTransport($transport);

        $note = $this->invoiceData(10);
        unset($note['transaction_type']);
        $note += ['reason' => 2, 'associated_documents' => [['type' => 1, 'cdc' => Cdc::build(1, '80069563', 1, '001', '001', '0000050', 2, '20261130', 1, '000000777')]]];

        $rows = (new TestMatrix($client, batchAttempts: 1, batchWait: 0))->run(['invoice' => $this->invoiceData(1), 'credit-note' => $note]);

        $count = fn (string $scenario, string $type) => count(array_filter($rows, fn (array $row) => $row['scenario'] === $scenario && $row['type'] === $type));
        foreach (['invoice', 'credit-note'] as $type) {
            foreach (['sync-valid', 'sync-error', 'batch-valid', 'batch-error'] as $scenario) {
                $this->assertSame(5, $count($scenario, $type), "{$scenario} {$type}");
            }
            $this->assertSame(3, $count('search', $type));
        }
        $this->assertSame(5, $count('cancellation', 'invoice') + $count('cancellation', 'credit-note'));
        $this->assertSame(2, $count('disablement', 'invoice'));
        $this->assertSame(1, $count('disablement', 'credit-note'));
        $this->assertSame(4, $count('batch-result', 'invoice') + $count('batch-result', 'credit-note'));
        $this->assertSame(3, count(array_filter($rows, fn (array $row) => $row['status'] === 'Manual')));

        $valid = array_values(array_filter($rows, fn (array $row) => $row['scenario'] === 'sync-valid'));
        $this->assertSame('Aprobado', $valid[0]['status']);
        $this->assertSame('001-001-0000001', $valid[0]['number']);
        $this->assertSame('001-001-0000002', $valid[1]['number']);

        $errors = array_values(array_filter($rows, fn (array $row) => $row['scenario'] === 'sync-error' && $row['type'] === 'invoice'));
        $this->assertSame('Rechazado', $errors[0]['status']);
        $this->assertSame($valid[0]['reference'], $errors[4]['reference']);
        $this->assertSame('1001', $errors[4]['code']);

        $noteRequest = current(array_filter($transport->requests, fn (array $request) => str_contains($request['body'], '<iTiDE>5</iTiDE>')));
        $this->assertNotFalse($noteRequest);
        $this->assertStringContainsString('<dCdCDERef>'.$valid[0]['reference'].'</dCdCDERef>', $noteRequest['body']);

        $disabled = array_values(array_filter($rows, fn (array $row) => $row['scenario'] === 'disablement' && $row['type'] === 'invoice'));
        $this->assertSame(['19', '20'], array_column($disabled, 'reference'), 'Duplicates reuse a number, so 18 is the last one used.');

        $csv = TestMatrix::toCsv($rows);
        $this->assertStringStartsWith("scenario,type,number,reference,status,code,message\n", $csv);
        $this->assertSame(count($rows) + 1, substr_count($csv, "\n"));
    }
}
