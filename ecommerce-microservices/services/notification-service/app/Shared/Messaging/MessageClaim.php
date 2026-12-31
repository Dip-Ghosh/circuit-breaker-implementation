<?php

namespace App\Shared\Messaging;

/** The outcome of trying to claim a message id in processed_messages. */
final class MessageClaim
{
    public const CLAIMED = 'claimed';

    public const DUPLICATE = 'duplicate';

    public const IN_PROGRESS = 'in_progress';

    private function __construct(
        public readonly string $status,
        public readonly string $messageId,
        public readonly ?string $token = null,
    ) {}

    public static function claimed(string $messageId, string $token): self
    {
        return new self(self::CLAIMED, $messageId, $token);
    }

    public static function duplicate(string $messageId): self
    {
        return new self(self::DUPLICATE, $messageId);
    }

    public static function inProgress(string $messageId): self
    {
        return new self(self::IN_PROGRESS, $messageId);
    }

    public function isClaimed(): bool
    {
        return $this->status === self::CLAIMED;
    }
}
