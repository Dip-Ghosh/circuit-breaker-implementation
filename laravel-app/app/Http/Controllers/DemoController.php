<?php

namespace App\Http\Controllers;

use App\Services\ExpressClient;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Throwable;

class DemoController extends Controller
{
    public function __construct(private readonly ExpressClient $express)
    {
    }

    /** Proxies GET /products from the Express app. */
    public function products(): JsonResponse
    {
        $result = $this->express->get('/products', fallback: $this->degraded());

        return $this->toJson($result);
    }

    /** Proxies GET /unstable (fails ~70% of the time) so you can watch the breaker trip. */
    public function unstable(): JsonResponse
    {
        $result = $this->express->get('/unstable', fallback: $this->degraded());

        return $this->toJson($result);
    }

    /** Proxies GET /slow (responds after 5s) to show timeouts counting as failures. */
    public function slow(): JsonResponse
    {
        $result = $this->express->get('/slow', fallback: $this->degraded());

        return $this->toJson($result);
    }

    /** Current breaker state. */
    public function status(): JsonResponse
    {
        $breaker = $this->express->breaker();

        return response()->json([
            'state' => $breaker->state(),
            'failures_in_window' => $breaker->failures(),
        ]);
    }

    /** Manually close the circuit. */
    public function reset(): JsonResponse
    {
        $this->express->breaker()->reset();

        return response()->json(['state' => $this->express->breaker()->state()]);
    }

    private function degraded(): callable
    {
        return fn (Throwable $e) => response()->json([
            'data' => [],
            'degraded' => true,
            'reason' => $e->getMessage(),
            'circuit' => $this->express->breaker()->state(),
        ], 503);
    }

    private function toJson(mixed $result): JsonResponse
    {
        if ($result instanceof Response) {
            return response()->json($result->json(), $result->status());
        }

        return $result;
    }
}
