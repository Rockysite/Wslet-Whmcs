<?php

namespace Wslet\Whmcs;

final class ApiResponse
{
    private $status;
    private $body;
    private $networkError;

    /**
     * @param int        $status       HTTP status, 0 when no answer was received
     * @param array|null $body         decoded JSON object, null when the answer is not one
     * @param string     $networkError transport error, empty when there was an answer
     */
    public function __construct(int $status, $body, string $networkError = '')
    {
        $this->status = $status;
        $this->body = $body;
        $this->networkError = $networkError;
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300 && is_array($this->body);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): array
    {
        return is_array($this->body) ? $this->body : [];
    }

    public function errorCode(): string
    {
        $error = $this->error();

        return isset($error['code']) && is_string($error['code']) ? $error['code'] : '';
    }

    /**
     * True when the request may or may not have been carried out: no answer,
     * a server error, a limit, or an answer that is not from the API.
     */
    public function isInconclusive(): bool
    {
        if ($this->ok()) {
            return false;
        }

        return $this->status === 0
            || $this->status === 429
            || $this->status >= 500
            || $this->errorCode() === ''
            || $this->errorCode() === 'idempotency_key_in_use';
    }

    /** One line for the Gateway Log. */
    public function describe(): string
    {
        if ($this->networkError !== '') {
            return 'No answer from Wslet: ' . $this->networkError;
        }

        $error = $this->error();
        if ($this->errorCode() === '') {
            return 'Unexpected answer from Wslet (HTTP ' . $this->status . ').';
        }

        $line = 'HTTP ' . $this->status . ' ' . $error['code'];
        if (isset($error['message']) && is_string($error['message'])) {
            $line .= ': ' . $error['message'];
        }
        if (isset($error['request_id']) && is_string($error['request_id'])) {
            $line .= ' [' . $error['request_id'] . ']';
        }

        return $line;
    }

    private function error(): array
    {
        $body = $this->body();

        return isset($body['error']) && is_array($body['error']) ? $body['error'] : [];
    }
}
