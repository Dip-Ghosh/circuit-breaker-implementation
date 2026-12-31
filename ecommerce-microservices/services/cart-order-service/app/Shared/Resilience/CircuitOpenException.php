<?php

namespace App\Shared\Resilience;

use RuntimeException;

class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $circuit, public readonly int $retryAfterSeconds = 1)
    {
        parent::__construct("Circuit '{$circuit}' is open");
    }
}
