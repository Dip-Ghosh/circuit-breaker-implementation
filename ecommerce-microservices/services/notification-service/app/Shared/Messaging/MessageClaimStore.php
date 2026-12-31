<?php

namespace App\Shared\Messaging;

/**
 * Consumer idempotency without a SQL transaction (CONTRACTS section 4, rule 2):
 * a message id is claimed with a lightweight transaction before its handlers
 * run, marked done after they succeed, and released when they fail so the
 * retry can run again.
 *
 * A claim still "processing" is taken over when the caller says the previous
 * holder is gone ($mayTakeOver: RabbitMQ redelivered the message after a
 * consumer died, or this is a retry of a failed attempt) or when its lease
 * expired. Otherwise another consumer is handling a duplicate copy right now:
 * that copy stays unacknowledged until it is handled or retried, so this one
 * can be dropped.
 */
interface MessageClaimStore
{
    public function claim(string $messageId, string $type, bool $mayTakeOver): MessageClaim;

    public function complete(MessageClaim $claim): void;

    public function release(MessageClaim $claim): void;
}
