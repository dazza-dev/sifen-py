<?php

namespace DazzaDev\SifenPy\Results;

use DazzaDev\SifenSender\Responses\EventResponse;

/**
 * Signed event and the SIFEN response.
 */
class EventResult
{
    /**
     * @param  string  $xml  Signed gGroupGesEve
     * @param  ?string  $path  Saved XML path, when a file path is configured
     */
    public function __construct(
        public readonly string $xml,
        public readonly EventResponse $response,
        public readonly ?string $path = null,
    ) {}
}
