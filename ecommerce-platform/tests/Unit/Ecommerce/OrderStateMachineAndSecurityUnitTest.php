<?php

namespace Tests\Unit\Ecommerce;

use App\Domain\Order\Enums\OrderStatus;
use App\Infrastructure\Observability\Logging\RedactSensitiveDataProcessor;
use App\Infrastructure\Search\ElasticsearchSyncService;
use App\Infrastructure\Search\SemanticProductRepository;
use InvalidArgumentException;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class OrderStateMachineAndSecurityUnitTest extends TestCase
{
    public function test_order_state_machine_enforces_valid_transitions(): void
    {
        $this->assertTrue(OrderStatus::PENDING->canTransitionTo(OrderStatus::CONFIRMED));
        $this->assertTrue(OrderStatus::CONFIRMED->canTransitionTo(OrderStatus::PACKED));
        $this->assertTrue(OrderStatus::PACKED->canTransitionTo(OrderStatus::SHIPPED));
        $this->assertTrue(OrderStatus::SHIPPED->canTransitionTo(OrderStatus::DELIVERED));
        $this->assertTrue(OrderStatus::DELIVERED->canTransitionTo(OrderStatus::PARTIALLY_REFUNDED));

        // Invalid jumps must be blocked
        $this->assertFalse(OrderStatus::PENDING->canTransitionTo(OrderStatus::SHIPPED));
        $this->assertFalse(OrderStatus::PENDING->canTransitionTo(OrderStatus::DELIVERED));
        $this->assertFalse(OrderStatus::CANCELLED->canTransitionTo(OrderStatus::CONFIRMED));
        $this->assertFalse(OrderStatus::REFUNDED->canTransitionTo(OrderStatus::PACKED));
    }

    public function test_monolog_processor_redacts_secrets_and_bearer_tokens(): void
    {
        $processor = new RedactSensitiveDataProcessor;

        $record = new LogRecord(
            datetime: new \DateTimeImmutable,
            channel: 'test',
            level: Level::Info,
            message: 'Auth attempt with Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig failed',
            context: [
                'email' => 'user@example.com',
                'password' => 'super-secret',
                'nested' => [
                    'refresh_token' => 'raw-refresh-123',
                    'card_number' => '4111-1111-1111-1111',
                    'safe_field' => 'ok',
                ],
            ],
        );

        $sanitized = $processor($record);

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $sanitized->message);
        $this->assertStringContainsString('Bearer [REDACTED]', $sanitized->message);
        $this->assertSame('user@example.com', $sanitized->context['email']);
        $this->assertSame('[REDACTED]', $sanitized->context['password']);
        $this->assertSame('[REDACTED]', $sanitized->context['nested']['refresh_token']);
        $this->assertSame('[REDACTED]', $sanitized->context['nested']['card_number']);
        $this->assertSame('ok', $sanitized->context['nested']['safe_field']);
    }

    public function test_semantic_repository_cosine_similarity_and_dimension_guard(): void
    {
        $repo = new SemanticProductRepository(new ElasticsearchSyncService);

        $this->assertEqualsWithDelta(1.0, $repo->cosineSimilarity([1, 0, 0], [1, 0, 0]), 0.0001);
        $this->assertEqualsWithDelta(0.0, $repo->cosineSimilarity([1, 0, 0], [0, 1, 0]), 0.0001);
        $this->assertEqualsWithDelta(-1.0, $repo->cosineSimilarity([1, 0], [-1, 0]), 0.0001);

        $this->expectException(InvalidArgumentException::class);
        $repo->searchByEmbedding([0.1, 0.2, 0.3]);
    }
}
