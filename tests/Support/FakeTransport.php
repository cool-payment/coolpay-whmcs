<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Support;

use CoolPay\Http\Request;
use CoolPay\Http\Response;
use CoolPay\Http\TransportInterface;

/**
 * Records requests and answers them from a queue of responses.
 */
final class FakeTransport implements TransportInterface
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response> */
    private array $queue = [];

    /**
     * @param array<mixed>|string   $body
     * @param array<string, string> $headers
     */
    public function push(int $status, array|string $body = [], array $headers = []): self
    {
        $this->queue[] = new Response($status, $headers, is_string($body) ? $body : (string) json_encode($body));

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        if ($this->queue === []) {
            throw new \LogicException('FakeTransport: no response queued for ' . $request->getMethod() . ' ' . $request->getUrl());
        }

        return array_shift($this->queue);
    }

    /**
     * @return array<string, mixed>
     */
    public function body(int $index = 0): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
