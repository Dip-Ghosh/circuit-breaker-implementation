<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use InvalidArgumentException;

/** A message that can never succeed (malformed envelope): dead-lettered at once, never retried. */
final class PoisonMessageException extends InvalidArgumentException {}
