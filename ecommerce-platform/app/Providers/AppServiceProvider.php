<?php

namespace App\Providers;

use App\Application\Messaging\DeliverIntegrationEventLocally;
use App\Application\Payment\Gateways\SandboxPaymentGateway;
use App\Domain\Payment\Contracts\PaymentGateway;
use App\Infrastructure\Messaging\IntegrationEventEmitted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The sandbox payment page takes no money, so it is never used in
        // production, whatever PAYMENT_GATEWAY says (fail closed).
        if (config('ecommerce.payments.gateway') === 'sandbox') {
            if ($this->app->isProduction()) {
                Log::warning('PAYMENT_GATEWAY=sandbox is ignored in production.');
            } else {
                $this->app->singleton(PaymentGateway::class, SandboxPaymentGateway::class);
            }
        }
    }

    public function boot(): void
    {
        $production = $this->app->isProduction();

        Event::listen(IntegrationEventEmitted::class, DeliverIntegrationEventLocally::class);

        // Catch lazy loading, silently discarded attributes and missing
        // attributes during development and tests, never in production.
        Model::shouldBeStrict(! $production);

        // Block migrate:fresh, db:wipe and similar on production databases.
        DB::prohibitDestructiveCommands($production);

        // Generate https:// links when the public URL is https (TLS usually ends
        // at the load balancer, so PHP itself only ever sees plain HTTP).
        if (str_starts_with((string) config('app.url'), 'https://') || config('app.force_https')) {
            URL::forceScheme('https');
        }

        Password::defaults(fn () => $production
            ? Password::min(10)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8));
    }
}
