<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /api/v1/health for uptime monitors (stage 8-2).
 *
 * 200 when the application answers and the database takes a trivial query, 503 when it
 * does not, so a monitor sees "site up but cannot sell" as down. The body never carries
 * the exception text (it can include the database host and user name); the server log
 * gets the exception class only. Never cached by a proxy or the browser.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');
            $database = true;
        } catch (Throwable $e) {
            Log::warning('Health check: the database is unavailable.', ['exception' => $e::class]);
            $database = false;
        }

        return response()
            ->json([
                'status' => $database ? 'ok' : 'error',
                'app' => config('app.name'),
                'database' => $database ? 'ok' : 'unavailable',
            ], $database ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
