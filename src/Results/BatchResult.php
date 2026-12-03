<?php

namespace DazzaDev\SifenPy\Results;

use DazzaDev\SifenSender\Responses\BatchResponse;

/**
 * Documents sent in a batch and the SIFEN reception response.
 */
class BatchResult
{
    /**
     * @param  DocumentResult[]  $documents
     */
    public function __construct(
        public readonly BatchResponse $response,
        public readonly array $documents,
    ) {}
}
