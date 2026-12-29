<?php

namespace App\Http\Controllers\Observability;

use App\Http\Controllers\Controller;
use App\Infrastructure\Observability\PrometheusMetricsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    public function __construct(
        private readonly PrometheusMetricsService $metrics,
    ) {}

    public function __invoke(Request $request): Response
    {
        $token = (string) config('ecommerce.observability.metrics_token', '');
        if ($token !== '' && ! hash_equals($token, (string) $request->bearerToken())) {
            return response('Unauthorized', 401);
        }

        return response($this->metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}
