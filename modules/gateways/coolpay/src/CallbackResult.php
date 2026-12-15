<?php

namespace CoolPay\Whmcs;

/**
 * The HTTP answer to a CoolPay callback: 2xx stops CoolPay's retries, anything else is retried later.
 */
final class CallbackResult
{
    /** @var int */
    public $status;

    /** @var array<string, mixed> */
    public $body;

    /**
     * @param array<string, mixed> $body
     */
    public function __construct(int $status, array $body)
    {
        $this->status = $status;
        $this->body = $body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($this->body, JSON_UNESCAPED_SLASHES);
    }
}
