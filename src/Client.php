<?php

namespace DazzaDev\SifenPy;

use DazzaDev\SifenPy\Exceptions\ClientException;
use DazzaDev\SifenPy\Results\BatchResult;
use DazzaDev\SifenPy\Results\DocumentResult;
use DazzaDev\SifenPy\Results\EventResult;
use DazzaDev\SifenSender\Enums\Environments as SenderEnvironments;
use DazzaDev\SifenSender\Responses\BatchResultResponse;
use DazzaDev\SifenSender\Responses\DocumentResponse;
use DazzaDev\SifenSender\Responses\RucResponse;
use DazzaDev\SifenSender\Sender;
use DazzaDev\SifenSender\Transport\CurlTransport;
use DazzaDev\SifenSender\Transport\Transport;
use DazzaDev\SifenSigner\Certificate;
use DazzaDev\SifenSigner\Signer;
use DazzaDev\SifenXmlGenerator\Enums\Environments;
use DazzaDev\SifenXmlGenerator\Factories\DocumentBuilderFactory;
use DazzaDev\SifenXmlGenerator\Factories\EventBuilderFactory;
use DazzaDev\SifenXmlGenerator\Support\QrCode;
use DazzaDev\SifenXmlGenerator\Validation\XsdValidator;
use DOMDocument;
use DOMXPath;

/**
 * Generates, signs, adds the QR and sends DE and events to SIFEN.
 */
class Client
{
    public const NAMESPACE = 'http://ekuatia.set.gov.py/sifen/xsd';

    /**
     * Generic CSC published in the SIFEN test guide
     */
    public const TEST_CSC_ID = '0001';

    public const TEST_CSC = 'ABCD0000000000000000000000000000';

    private Environments $environment;

    private ?Certificate $certificate = null;

    private ?Transport $transport = null;

    private ?string $cscId = null;

    private ?string $csc = null;

    private ?string $filePath = null;

    private ?string $documentType = null;

    private array $documentData = [];

    /**
     * @param  bool  $test  true for sifen-test, false for production
     */
    public function __construct(bool $test = true)
    {
        $this->environment = $test ? Environments::TEST : Environments::PRODUCTION;
    }

    /**
     * Load the taxpayer certificate from a PKCS#12 file
     *
     * @param  array<string, string>  $certificate  Keys path and password
     */
    public function setCertificate(array $certificate): void
    {
        if (! isset($certificate['path'], $certificate['password'])) {
            throw new ClientException('The certificate needs path and password.');
        }

        $this->certificate = Certificate::fromPkcs12($certificate['path'], $certificate['password']);
    }

    /**
     * Use a custom transport instead of cURL with the certificate
     */
    public function setTransport(Transport $transport): void
    {
        $this->transport = $transport;
    }

    /**
     * Set the taxpayer security code (CSC) used in the QR hash
     */
    public function setCsc(string $id, string $code): void
    {
        if (! preg_match('/^\d{1,4}$/', $id)) {
            throw new ClientException('The CSC id must have between 1 and 4 digits.');
        }
        if (trim($code) === '') {
            throw new ClientException('The CSC code is required.');
        }

        $this->cscId = str_pad($id, 4, '0', STR_PAD_LEFT);
        $this->csc = $code;
    }

    /**
     * Save signed XML and responses under this directory
     */
    public function setFilePath(string $filePath): void
    {
        $this->filePath = rtrim($filePath, '/');
    }

    /**
     * Set the document type (invoice, self-invoice, credit-note, debit-note, delivery-note)
     */
    public function setDocumentType(string $documentType): void
    {
        $this->documentType = $documentType;
    }

    /**
     * Set the document data
     */
    public function setDocumentData(array $documentData): void
    {
        $this->documentData = $documentData;
    }

    /**
     * Generate, sign and add the QR to the configured document without sending it
     */
    public function generateDocument(): DocumentResult
    {
        if ($this->documentType === null) {
            throw new ClientException('Set the document type first.');
        }

        return $this->generate($this->documentType, $this->documentData);
    }

    /**
     * Generate the configured document and send it to the synchronous reception service
     */
    public function sendDocument(int|string|null $requestId = null): DocumentResult
    {
        $document = $this->generateDocument();
        $response = $this->sender()->send($requestId ?? $this->requestId(), $document->xml);

        $this->saveResponse($document->path, $response->raw);

        return $document->withResponse($response);
    }

    /**
     * Generate up to 50 documents of the same type and send them as a batch
     *
     * @param  array<int, array>  $documents
     */
    public function sendBatch(string $documentType, array $documents, int|string|null $requestId = null): BatchResult
    {
        $results = array_map(fn (array $data) => $this->generate($documentType, $data), $documents);
        $response = $this->sender()->sendBatch(
            $requestId ?? $this->requestId(),
            array_map(fn (DocumentResult $result) => $result->xml, $results)
        );

        foreach ($results as $result) {
            $this->saveResponse($result->path, $response->raw);
        }

        return new BatchResult($response, $results);
    }

    /**
     * Query the processing result of a batch
     */
    public function searchBatch(string $batchNumber, int|string|null $requestId = null): BatchResultResponse
    {
        return $this->sender()->searchBatch($requestId ?? $this->requestId(), $batchNumber);
    }

    /**
     * Query a DE by its CDC
     */
    public function search(string $cdc, int|string|null $requestId = null): DocumentResponse
    {
        return $this->sender()->search($requestId ?? $this->requestId(), $cdc);
    }

    /**
     * Query a taxpayer by RUC, without the check digit
     */
    public function searchRuc(string $ruc, int|string|null $requestId = null): RucResponse
    {
        return $this->sender()->searchRuc($requestId ?? $this->requestId(), $ruc);
    }

    /**
     * Generate, sign and send an event (cancellation, disablement, conformity...)
     */
    public function sendEvent(string $eventType, array $eventData, int|string|null $requestId = null): EventResult
    {
        $signed = $this->signer()->sign(EventBuilderFactory::create($eventType, $eventData)->getXml());
        $xml = (string) $signed->saveXML();

        $path = null;
        if ($this->filePath !== null) {
            $path = $this->save($this->unusedPath($this->filePath.'/'.$this->certificate()->getRuc().'/events/'.$eventData['id'].'-'.$eventType.'.xml'), $xml);
        }

        $response = $this->sender()->sendEvent($requestId ?? $this->requestId(), $signed);
        $this->saveResponse($path, $response->raw);

        return new EventResult($xml, $response, $path);
    }

    /**
     * Build the signed rDE with gCamFuFD and save it
     */
    private function generate(string $documentType, array $documentData): DocumentResult
    {
        if (($this->cscId === null || $this->csc === null) && $this->environment->isTest()) {
            $this->setCsc(self::TEST_CSC_ID, self::TEST_CSC);
        }
        if ($this->cscId === null || $this->csc === null) {
            throw new ClientException('Set the CSC first.');
        }

        $builder = DocumentBuilderFactory::create($this->environment, $documentType, $documentData);
        $signed = $this->signer()->sign($builder->getXml());

        $qrUrl = QrCode::fromSignedXml($signed, $this->environment, $this->cscId, $this->csc);
        $this->appendQr($signed, $qrUrl);

        $errors = XsdValidator::validateSigned($signed);
        if ($errors !== []) {
            throw new ClientException('The signed XML does not match the SIFEN schema: '.$errors[0]);
        }

        $xml = (string) $signed->saveXML();
        $cdc = $builder->getCdc();

        $path = null;
        if ($this->filePath !== null) {
            $xpath = new DOMXPath($signed);
            $xpath->registerNamespace('s', self::NAMESPACE);
            $ruc = $xpath->evaluate('string(//s:gEmis/s:dRucEm)');
            $month = substr((string) $xpath->evaluate('string(//s:gDatGralOpe/s:dFeEmiDE)'), 0, 7);

            $path = $this->save($this->unusedPath("{$this->filePath}/{$ruc}/{$month}/{$cdc}.xml"), $xml);
        }

        return new DocumentResult($cdc, $builder->getDocumentNumber(), $xml, $qrUrl, $path);
    }

    /**
     * Append gCamFuFD with the QR URL at the end of rDE
     */
    private function appendQr(DOMDocument $signed, string $qrUrl): void
    {
        $group = $signed->createElementNS(self::NAMESPACE, 'gCamFuFD');
        $qr = $signed->createElementNS(self::NAMESPACE, 'dCarQR');
        $qr->appendChild($signed->createTextNode($qrUrl));
        $group->appendChild($qr);

        $signed->documentElement?->appendChild($group);
    }

    /**
     * Save the SIFEN response next to the signed XML
     */
    private function saveResponse(?string $xmlPath, string $response): void
    {
        if ($xmlPath !== null) {
            $this->save(substr($xmlPath, 0, -4).'-response.xml', $response);
        }
    }

    /**
     * The path itself, or its first free "-2", "-3"... variant, so an existing XML is never overwritten
     */
    private function unusedPath(string $path): string
    {
        $candidate = $path;
        for ($copy = 2; file_exists($candidate); $copy++) {
            $candidate = substr($path, 0, -4)."-{$copy}.xml";
        }

        return $candidate;
    }

    /**
     * Write a file, creating its directory
     */
    private function save(string $path, string $content): string
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new ClientException("Unable to create directory: {$directory}");
        }
        if (file_put_contents($path, $content) === false) {
            throw new ClientException("Unable to write file: {$path}");
        }

        return $path;
    }

    /**
     * Request id (dId) based on the current time in milliseconds
     */
    private function requestId(): string
    {
        return (string) (int) floor(microtime(true) * 1000);
    }

    /**
     * Loaded certificate
     */
    private function certificate(): Certificate
    {
        if ($this->certificate === null) {
            throw new ClientException('Set the certificate first.');
        }

        return $this->certificate;
    }

    /**
     * Signer for the loaded certificate
     */
    private function signer(): Signer
    {
        return new Signer($this->certificate());
    }

    /**
     * Sender for the current environment, using the certificate for mutual TLS
     */
    private function sender(): Sender
    {
        if ($this->transport === null) {
            $certificate = $this->certificate();

            $pem = "-----BEGIN CERTIFICATE-----\n"
                .chunk_split($certificate->getBody(), 64, "\n")
                ."-----END CERTIFICATE-----\n";

            if (! openssl_pkey_export($certificate->getPrivateKey(), $key)) {
                throw new ClientException('Unable to export the certificate private key.');
            }

            $this->transport = new CurlTransport($pem, $key);
        }

        return new Sender(SenderEnvironments::from($this->environment->value), $this->transport);
    }
}
