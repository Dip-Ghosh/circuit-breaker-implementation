<?php

namespace App\Modules\Analytics\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Services\AnalyticsQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly AnalyticsQueryService $queryService,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $days = min(365, max(1, (int) $request->query('days', 30)));

        return response()->json($this->queryService->executiveDashboard($days));
    }
}
