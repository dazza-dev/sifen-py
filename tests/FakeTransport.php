<?php

namespace DazzaDev\SifenPy\Tests;

use DazzaDev\SifenSender\Transport\Transport;

/**
 * Transport that records requests and returns a fixed response.
 */
class FakeTransport implements Transport
{
    /**
     * @var array<int, array{url: string, body: string}>
     */
    public array $requests = [];

    public function __construct(private string $response) {}

    /**
     * Record the request and return the fixed response
     */
    public function post(string $url, string $body): string
    {
        $this->requests[] = ['url' => $url, 'body' => $body];

        return $this->response;
    }
}
