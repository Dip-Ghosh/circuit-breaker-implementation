<?php

namespace App\Modules\Observability\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Observability\Services\PrometheusMetricsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    public function __construct(
        private readonly PrometheusMetricsService $metrics,
    ) {}

    public function __invoke(Request $request): Response
    {
        $token = (string) env('METRICS_BEARER_TOKEN', '');
        if ($token !== '' && $request->bearerToken() !== $token) {
            return response('Unauthorized', 401);
        }

        return response($this->metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}
