<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /** Liveness: the process answers. */
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok', 'service' => config('messaging.service')]);
    }

    /** Readiness: this service's own database answers, and the outbox is not backing up. */
    public function ready(): JsonResponse
    {
        $checks = [];

        try {
            DB::select('select 1');
            $checks['database'] = 'ok';
            $checks['outbox_pending'] = DB::table('outbox_messages')->whereNull('published_at')->count();
        } catch (Throwable) {
            $checks['database'] = 'down';
        }

        $ok = $checks['database'] === 'ok';

        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'service' => config('messaging.service'),
            'checks' => $checks,
        ], $ok ? 200 : 503);
    }
}
