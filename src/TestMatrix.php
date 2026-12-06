<?php

namespace DazzaDev\SifenPy;

use DazzaDev\SifenSender\Responses\ProcessingResult;
use RuntimeException;

/**
 * Runs the minimum test matrix of the SIFEN test guide and returns one report row per case.
 */
class TestMatrix
{
    /**
     * Document types in send order: invoices first, so notes can reference an approved one
     */
    public const TYPES = ['invoice', 'credit-note', 'debit-note', 'self-invoice', 'delivery-note'];

    /**
     * SIFEN document type code (iTiDE) of each type
     */
    private const TYPE_CODES = ['invoice' => 1, 'self-invoice' => 4, 'credit-note' => 5, 'debit-note' => 6, 'delivery-note' => 7];

    /**
     * Disablements per type required by the guide
     */
    private const DISABLEMENTS = ['invoice' => 2, 'credit-note' => 1, 'debit-note' => 1, 'self-invoice' => 1];

    /**
     * @var array<int, array{scenario: string, type: string, number: string, reference: string, status: string, code: string, message: string}>
     */
    private array $rows = [];

    /**
     * @var array<string, int>
     */
    private array $numbers = [];

    /**
     * @var array<string, string[]>
     */
    private array $approved = [];

    /**
     * @var array<string, array>
     */
    private array $firstValid = [];

    /**
     * @var array<int, array{type: string, number: string}>
     */
    private array $batches = [];

    private int $eventId;

    /**
     * @param  int  $batchAttempts  Batch result queries before giving up
     * @param  int  $batchWait  Seconds between batch result queries
     */
    public function __construct(
        private Client $client,
        private int $batchAttempts = 6,
        private int $batchWait = 10,
    ) {
        $this->eventId = (int) date('ymdHi');
    }

    /**
     * Run the matrix
     *
     * @param  array<string, array>  $documents  Base data per type with the taxpayer's real data
     * @param  int  $count  Documents per scenario
     * @return array<int, array{scenario: string, type: string, number: string, reference: string, status: string, code: string, message: string}> Reference is the CDC, batch number or disabled number
     */
    public function run(array $documents, int $count = 5): array
    {
        foreach (self::TYPES as $type) {
            if (! isset($documents[$type])) {
                continue;
            }

            $this->numbers[$type] = (int) ($documents[$type]['number'] ?? 1);

            for ($i = 0; $i < $count; $i++) {
                $this->send('sync-valid', $type, $this->prepare($type, $documents[$type]));
            }
            for ($i = 0; $i < $count; $i++) {
                $this->send('sync-error', $type, $this->mutate($type, $documents[$type], $i));
            }

            $this->sendBatch('batch-valid', $type, array_map(fn () => $this->prepare($type, $documents[$type]), range(1, $count)));
            $this->sendBatch('batch-error', $type, array_map(fn (int $i) => $this->mutate($type, $documents[$type], $i), range(0, $count - 1)));

            foreach (array_slice($this->approved[$type] ?? [], 0, 3) as $cdc) {
                $this->search($type, $cdc);
            }
        }

        $this->cancel($count);
        $this->disable($documents);
        $this->searchBatches();

        foreach (['receiver-events', 'kude', 'qr-scan'] as $scenario) {
            $this->row($scenario, '', '', '', 'Manual', '', 'Requiere un DTE recibido, el PDF del KuDE o escanear el QR.');
        }

        return $this->rows;
    }

    /**
     * Report rows as CSV
     *
     * @param  array<int, array<string, string>>  $rows
     */
    public static function toCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary stream.');
        }

        fputcsv($stream, ['scenario', 'type', 'number', 'reference', 'status', 'code', 'message'], escape: '');
        foreach ($rows as $row) {
            fputcsv($stream, array_values($row), escape: '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * Valid document data with the next number, the current date and an approved invoice for notes
     */
    private function prepare(string $type, array $data): array
    {
        $data['number'] = $this->numbers[$type]++;
        $data['date'] = date('Y-m-d H:i:s');
        unset($data['security_code']);

        $invoice = $this->approved['invoice'][0] ?? null;
        if (in_array($type, ['credit-note', 'debit-note'], true) && $invoice !== null) {
            $data['associated_documents'] = [['type' => 1, 'cdc' => $invoice]];
        }

        return $data;
    }

    /**
     * Document data with one deliberate error, a different one for each index
     */
    private function mutate(string $type, array $data, int $index): array
    {
        if ($index % 5 === 4 && isset($this->firstValid[$type])) {
            return $this->firstValid[$type];
        }

        $data = $this->prepare($type, $data);

        match ($index % 5) {
            0 => $data['stamp']['number'] = '99999999',
            1 => $data['stamp']['establishment'] = '999',
            2 => $data['stamp']['start_date'] = '2099-01-01',
            default => $data['date'] = date('Y-m-d H:i:s', strtotime('+10 days')),
        };

        return $data;
    }

    /**
     * Send one document synchronously and record the result
     */
    private function send(string $scenario, string $type, array $data): void
    {
        $this->client->setDocumentType($type);
        $this->client->setDocumentData($data);

        try {
            $document = $this->client->sendDocument();
        } catch (\Throwable $exception) {
            $this->row($scenario, $type, (string) $data['number'], '', 'Error local', '', $exception->getMessage());

            return;
        }

        if ($scenario === 'sync-valid' && ! isset($this->firstValid[$type])) {
            $this->firstValid[$type] = [...$data, 'security_code' => substr($document->cdc, 34, 9)];
        }
        if ($document->response?->isApproved()) {
            $this->approved[$type][] = $document->cdc;
        }

        $this->result($scenario, $type, $document->number, $document->cdc, $document->response);
    }

    /**
     * Send documents as one batch and record the reception
     *
     * @param  array<int, array>  $documents
     */
    private function sendBatch(string $scenario, string $type, array $documents): void
    {
        try {
            $batch = $this->client->sendBatch($type, $documents);
        } catch (\Throwable $exception) {
            $this->row($scenario, $type, '', '', 'Error local', '', $exception->getMessage());

            return;
        }

        foreach ($batch->documents as $document) {
            $this->row($scenario, $type, $document->number, $document->cdc, 'Lote '.($batch->response->batchNumber ?? '-'), (string) $batch->response->code, (string) $batch->response->message);
        }

        if ($batch->response->isReceived() && $batch->response->batchNumber !== null) {
            $this->batches[] = ['type' => $type, 'number' => $batch->response->batchNumber];
        }
    }

    /**
     * Query a document by CDC and record the result
     */
    private function search(string $type, string $cdc): void
    {
        try {
            $response = $this->client->search($cdc);
            $this->row('search', $type, '', $cdc, $response->isFound() ? 'Encontrado' : 'No encontrado', (string) $response->code, (string) $response->message);
        } catch (\Throwable $exception) {
            $this->row('search', $type, '', $cdc, 'Error', '', $exception->getMessage());
        }
    }

    /**
     * Cancel approved documents, the newest of each type first
     */
    private function cancel(int $count): void
    {
        $candidates = [];
        foreach ($this->approved as $type => $cdcs) {
            foreach (array_reverse(array_slice($cdcs, 1)) as $cdc) {
                $candidates[] = [$type, $cdc];
            }
        }

        foreach (array_slice($candidates, 0, $count) as [$type, $cdc]) {
            $this->event('cancellation', $type, $cdc, ['cdc' => $cdc, 'reason' => 'Prueba de cancelación']);
        }
    }

    /**
     * Disable unused numbers after the last one sent of each type
     *
     * @param  array<string, array>  $documents
     */
    private function disable(array $documents): void
    {
        foreach (self::DISABLEMENTS as $type => $times) {
            if (! isset($documents[$type])) {
                continue;
            }

            $stamp = $documents[$type]['stamp'];
            for ($i = 0; $i < $times; $i++) {
                $number = $this->numbers[$type]++;
                $this->event('disablement', $type, (string) $number, [
                    'stamp_number' => $stamp['number'],
                    'establishment' => $stamp['establishment'],
                    'emission_point' => $stamp['emission_point'],
                    'start_number' => $number,
                    'end_number' => $number,
                    'document_type' => self::TYPE_CODES[$type],
                    'reason' => 'Prueba de inutilización',
                ]);
            }
        }
    }

    /**
     * Send an event and record the result
     */
    private function event(string $eventType, string $type, string $reference, array $data): void
    {
        try {
            $event = $this->client->sendEvent($eventType, ['id' => $this->eventId++, ...$data]);
            $this->result($eventType, $type, '', $reference, $event->response->results[0] ?? null);
        } catch (\Throwable $exception) {
            $this->row($eventType, $type, '', $reference, 'Error', '', $exception->getMessage());
        }
    }

    /**
     * Query every received batch until it is processed and record each document result
     */
    private function searchBatches(): void
    {
        foreach ($this->batches as $batch) {
            for ($attempt = 1; $attempt <= $this->batchAttempts; $attempt++) {
                try {
                    $response = $this->client->searchBatch($batch['number']);
                } catch (\Throwable $exception) {
                    $this->row('batch-result', $batch['type'], $batch['number'], '', 'Error', '', $exception->getMessage());
                    break;
                }

                if (! $response->isProcessing() || $attempt === $this->batchAttempts) {
                    if ($response->results === []) {
                        $this->row('batch-result', $batch['type'], $batch['number'], '', 'Lote', (string) $response->code, (string) $response->message);
                    }
                    foreach ($response->results as $result) {
                        $this->result('batch-result', $batch['type'], $batch['number'], (string) $result->id, $result);
                    }
                    break;
                }

                sleep($this->batchWait);
            }
        }
    }

    /**
     * Record a SIFEN processing result
     */
    private function result(string $scenario, string $type, string $number, string $reference, ?ProcessingResult $result): void
    {
        $message = $result?->messages[0] ?? ['code' => '', 'message' => ''];

        $this->row($scenario, $type, $number, $reference, (string) $result?->status, (string) $message['code'], (string) $message['message']);
    }

    /**
     * Add a report row
     */
    private function row(string $scenario, string $type, string $number, string $reference, string $status, string $code, string $message): void
    {
        $this->rows[] = compact('scenario', 'type', 'number', 'reference', 'status', 'code', 'message');
    }
}
