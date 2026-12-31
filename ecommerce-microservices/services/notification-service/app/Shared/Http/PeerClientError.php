<?php

namespace App\Shared\Http;

use App\Shared\Exceptions\ServiceException;
use Illuminate\Http\Client\Response;

/** A 4xx answer from a peer service. Call ->throw() to pass it on to our caller. */
final class PeerClientError
{
    public function __construct(public readonly Response $response) {}

    public function status(): int
    {
        return $this->response->status();
    }

    public function throw(): never
    {
        throw new ServiceException(
            (string) ($this->response->json('message') ?? 'Request failed.'),
            $this->response->status(),
            (array) ($this->response->json('errors') ?? []),
        );
    }
}
