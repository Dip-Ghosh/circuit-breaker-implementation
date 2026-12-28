<?php

namespace App\Modules\Order\Enums;

enum OrderStatus: string
{
    case PENDING = 'PENDING';
    case CONFIRMED = 'CONFIRMED';
    case PACKED = 'PACKED';
    case SHIPPED = 'SHIPPED';
    case DELIVERED = 'DELIVERED';
    case CANCELLED = 'CANCELLED';
    case FAILED = 'FAILED';
    case PARTIALLY_REFUNDED = 'PARTIALLY_REFUNDED';
    case REFUNDED = 'REFUNDED';

    /**
     * Strict allowed state-machine transitions.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PENDING => [self::CONFIRMED, self::CANCELLED, self::FAILED],
            self::CONFIRMED => [self::PACKED, self::CANCELLED, self::PARTIALLY_REFUNDED, self::REFUNDED],
            self::PACKED => [self::SHIPPED, self::CANCELLED],
            self::SHIPPED => [self::DELIVERED, self::REFUNDED],
            self::DELIVERED => [self::PARTIALLY_REFUNDED, self::REFUNDED],
            self::PARTIALLY_REFUNDED => [self::PARTIALLY_REFUNDED, self::REFUNDED],
            self::CANCELLED, self::FAILED, self::REFUNDED => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }
}
