<?php

namespace DazzaDev\SifenPy\Results;

use DazzaDev\SifenSender\Responses\ReceptionResponse;

/**
 * Signed DE with its QR and, once sent, the SIFEN response.
 */
class DocumentResult
{
    /**
     * @param  string  $xml  Signed rDE with gCamFuFD
     * @param  ?string  $path  Saved XML path, when a file path is configured
     */
    public function __construct(
        public readonly string $cdc,
        public readonly string $number,
        public readonly string $xml,
        public readonly string $qrUrl,
        public readonly ?string $path = null,
        public readonly ?ReceptionResponse $response = null,
    ) {}

    /**
     * Copy of the result with the SIFEN response
     */
    public function withResponse(ReceptionResponse $response): self
    {
        return new self($this->cdc, $this->number, $this->xml, $this->qrUrl, $this->path, $response);
    }
}
