<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\ServiceException;

/**
 * A 4xx answer from a peer: a definite "no", not a failure of the peer, so it never trips the breaker.
 * Callers inspect status() and code(), or pass it on with toException().
 */
final class PeerClientError
{
    /** @param array<string, mixed> $body decoded JSON body (CONTRACTS §2.2 shape) */
    public function __construct(public readonly int $status, public readonly array $body = []) {}

    public function status(): int
    {
        return $this->status;
    }

    public function code(): string
    {
        return is_string($this->body['code'] ?? null) ? $this->body['code'] : '';
    }

    public function message(): string
    {
        return is_string($this->body['message'] ?? null) ? $this->body['message'] : 'The request could not be completed.';
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return is_array($this->body['details'] ?? null) ? $this->body['details'] : [];
    }

    public function toException(): ServiceException
    {
        return new ServiceException(
            $this->message(),
            $this->status,
            $this->code() !== '' ? $this->code() : 'CONFLICT',
            is_array($this->body['errors'] ?? null) ? $this->body['errors'] : [],
            $this->details(),
        );
    }
}
