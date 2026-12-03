<?php

namespace DazzaDev\SifenPy\Tests;

use Closure;
use DazzaDev\SifenSender\Transport\Transport;

/**
 * Transport that records requests and returns a fixed response or one built from the request.
 */
class FakeTransport implements Transport
{
    /**
     * @var array<int, array{url: string, body: string}>
     */
    public array $requests = [];

    /**
     * @param  string|Closure(string, string): string  $response
     */
    public function __construct(private string|Closure $response) {}

    /**
     * Record the request and return the response
     */
    public function post(string $url, string $body): string
    {
        $this->requests[] = ['url' => $url, 'body' => $body];

        return is_string($this->response) ? $this->response : ($this->response)($url, $body);
    }
}
