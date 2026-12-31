<?php

namespace Tests\Feature\Shared;

use App\Shared\Messaging\EventHandler;
use App\Shared\Messaging\MessageProcessor;
use App\Shared\Messaging\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Support\HandlesEvents;
use Tests\Support\IssuesTokens;
use Tests\TestCase;

class CountingHandler implements EventHandler
{
    public static int $calls = 0;

    public static bool $fail = false;

    public function handle(array $data, array $envelope): void
    {
        DB::table('outbox_messages')->count(); // touches the DB inside the transaction
        if (self::$fail) {
            throw new RuntimeException('boom');
        }
        self::$calls++;
    }
}

/** Behaviour every service inherits from the shared skeleton. */
class ServiceSkeletonTest extends TestCase
{
    use HandlesEvents, IssuesTokens, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CountingHandler::$calls = 0;
        CountingHandler::$fail = false;
        config(['messaging.subscriptions' => ['skeleton.*' => [CountingHandler::class]]]);

        Route::middleware('jwt')->get('/_test/me', fn () => ['id' => request()->user()->id, 'roles' => request()->user()->roles]);
        Route::middleware(['jwt', 'role:Super Admin'])->get('/_test/admin', fn () => ['ok' => true]);
        Route::middleware('internal')->get('/_test/internal', fn () => ['ok' => true]);
    }

    public function test_health_endpoints(): void
    {
        $this->getJson('/health/live')->assertOk()->assertJsonPath('status', 'ok');
        $this->getJson('/health/ready')->assertOk()->assertJsonPath('checks.database', 'ok');
    }

    public function test_events_are_handled_exactly_once(): void
    {
        $this->assertTrue($this->deliverEvent('skeleton.happened', ['a' => 1], 'b3c1c0a4-0000-4000-8000-000000000001'));
        $this->assertFalse($this->deliverEvent('skeleton.happened', ['a' => 1], 'b3c1c0a4-0000-4000-8000-000000000001'));
        $this->assertSame(1, CountingHandler::$calls);
    }

    public function test_a_failing_handler_leaves_no_idempotency_record_so_it_is_retried(): void
    {
        CountingHandler::$fail = true;
        try {
            $this->deliverEvent('skeleton.happened', [], 'b3c1c0a4-0000-4000-8000-000000000002');
            $this->fail('expected exception');
        } catch (RuntimeException) {
        }
        $this->assertDatabaseMissing('processed_messages', ['message_id' => 'b3c1c0a4-0000-4000-8000-000000000002']);

        CountingHandler::$fail = false;
        $this->assertTrue($this->deliverEvent('skeleton.happened', [], 'b3c1c0a4-0000-4000-8000-000000000002'));
    }

    public function test_outbox_records_an_envelope(): void
    {
        DB::transaction(fn () => app(Outbox::class)->record('skeleton.recorded', ['x' => 1]));
        $data = $this->assertEventPublished('skeleton.recorded');
        $this->assertSame(['x' => 1], $data);
        $this->assertSame(config('messaging.service'), $this->outboxEvents()[0]['source']);
    }

    public function test_topic_matching(): void
    {
        $this->assertTrue(MessageProcessor::matches('order.*', 'order.placed'));
        $this->assertFalse(MessageProcessor::matches('order.*', 'order.placed.v2'));
        $this->assertTrue(MessageProcessor::matches('order.#', 'order'));
        $this->assertTrue(MessageProcessor::matches('order.#', 'order.placed.v2'));
        $this->assertTrue(MessageProcessor::matches('#', 'anything.at.all'));
        $this->assertFalse(MessageProcessor::matches('payment.captured', 'payment.failed'));
    }

    public function test_jwt_middleware(): void
    {
        $this->getJson('/_test/me')->assertUnauthorized();
        $this->getJson('/_test/me', ['Authorization' => 'Bearer nope'])->assertUnauthorized();
        $this->getJson('/_test/me', $this->authHeaders(7))->assertOk()->assertJsonPath('id', 7);

        $expired = $this->tokenFor(7, overrides: ['exp' => time() - 3600]);
        $this->getJson('/_test/me', ['Authorization' => "Bearer {$expired}"])->assertUnauthorized();

        $refresh = $this->tokenFor(7, overrides: ['typ' => 'refresh']);
        $this->getJson('/_test/me', ['Authorization' => "Bearer {$refresh}"])->assertUnauthorized();
    }

    public function test_roles_and_internal_routes(): void
    {
        $this->getJson('/_test/admin', $this->authHeaders(1, ['Customer']))->assertForbidden();
        $this->getJson('/_test/admin', $this->authHeaders(1, ['Super Admin']))->assertOk();

        $this->getJson('/_test/internal')->assertForbidden();
        $this->getJson('/_test/internal', $this->internalHeaders())->assertOk();
    }
}
