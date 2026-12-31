<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use RuntimeException;

/** The broker did not confirm an outbox batch; the rows stay pending and are retried. */
final class OutboxRelayFailed extends RuntimeException {}
