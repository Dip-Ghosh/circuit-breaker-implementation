<?php

namespace App\Infrastructure\Resilience\CircuitBreaker;

use RuntimeException;

class CircuitOpenException extends RuntimeException {}
