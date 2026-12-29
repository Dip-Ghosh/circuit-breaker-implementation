<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShortUrlRequest;
use App\Jobs\RecordUrlClickJob;
use App\Models\ShortUrl;
use App\Models\UrlClickEvent;
use App\Services\Base62TokenRangeService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UrlShortenerController extends Controller
{
    private const CACHE_PREFIX = 'short_url:';

    private const NOT_FOUND_SENTINEL = '__NOT_FOUND__';

    private const VALID_TTL_SECONDS = 60;

    private const NEGATIVE_TTL_SECONDS = 300; // 5 min negative cache for 404 floods

    public function __construct(
        private readonly Base62TokenRangeService $idAllocator
    ) {}

    public function store(StoreShortUrlRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $isCustom = ! empty($validated['custom_alias']);
        $shortCode = $isCustom ? $validated['custom_alias'] : $this->idAllocator->nextCode();

        try {
            $record = ShortUrl::create([
                'short_code' => $shortCode,
                'long_url' => $validated['long_url'],
                'user_id' => $request->user()?->id,
                'is_custom' => $isCustom,
                'is_blocked' => false,
                'expires_at' => $validated['expires_at'] ?? null,
            ]);
        } catch (QueryException $e) {
            // Unique PK violation on concurrent custom alias request
            if ($e->getCode() === '23000' || $e->getCode() === '23505') {
                return response()->json(['error' => 'custom_alias is already taken.'], 409);
            }
            throw $e;
        }

        // Warm cache (also clears any prior negative-cache entry)
        Cache::put(
            self::CACHE_PREFIX.$shortCode,
            $record->toArray(),
            now()->addSeconds(self::VALID_TTL_SECONDS)
        );

        return response()->json([
            'short_code' => $record->short_code,
            'short_url' => url($record->short_code),
            'long_url' => $record->long_url,
            'expires_at' => $record->expires_at?->toIso8601String(),
        ], 201);
    }

    public function redirect(Request $request, string $shortCode): RedirectResponse|JsonResponse
    {
        $record = $this->fetchWithStampedeLock($shortCode);

        if ($record === null) {
            return response()->json(['error' => 'Short URL not found.'], 404);
        }

        if (! empty($record['is_blocked'])) {
            return response()->json(['error' => 'This link has been disabled.'], 403);
        }

        // Lazy expiration check
        if (! empty($record['expires_at']) && strtotime($record['expires_at']) <= time()) {
            ShortUrl::where('short_code', $shortCode)->delete();
            Cache::forget(self::CACHE_PREFIX.$shortCode);

            return response()->json(['error' => 'This short URL has expired.'], 410);
        }

        // Async fire-and-forget click analytics (never blocks redirect)
        RecordUrlClickJob::dispatch(
            shortCode: $shortCode,
            referrer: $request->headers->get('referer', 'direct'),
            ipHash: substr(hash('sha256', (string) $request->ip()), 0, 12),
            clickedAt: now()->toIso8601String(),
        );

        // HTTP 302 Found ensures repeat visits still hit the server for analytics
        return redirect()->away($record['long_url'], 302);
    }

    public function analytics(string $shortCode): JsonResponse
    {
        if (! ShortUrl::where('short_code', $shortCode)->exists()) {
            return response()->json(['error' => 'Short URL not found.'], 404);
        }

        $totalClicks = UrlClickEvent::where('short_code', $shortCode)->count();
        $referrers = UrlClickEvent::where('short_code', $shortCode)
            ->select('referrer', DB::raw('COUNT(*) as count'))
            ->groupBy('referrer')
            ->orderByDesc('count')
            ->limit(10)
            ->pluck('count', 'referrer');

        return response()->json([
            'short_code' => $shortCode,
            'total_clicks' => $totalClicks,
            'referrers' => $referrers,
        ]);
    }

    public function destroy(string $shortCode): JsonResponse
    {
        $deleted = ShortUrl::where('short_code', $shortCode)->delete();
        if (! $deleted) {
            return response()->json(['error' => 'Short URL not found.'], 404);
        }

        Cache::forget(self::CACHE_PREFIX.$shortCode);

        return response()->json(null, 204);
    }

    /**
     * Cache-aside with negative caching and atomic lock (prevents cache stampedes).
     */
    private function fetchWithStampedeLock(string $shortCode): ?array
    {
        $cacheKey = self::CACHE_PREFIX.$shortCode;
        $cached = Cache::get($cacheKey);

        if ($cached === self::NOT_FOUND_SENTINEL) {
            return null;
        }
        if (is_array($cached)) {
            return $cached;
        }

        // Single-flight lock so only one worker queries DB on hot-key expiry
        return Cache::lock("lock:{$cacheKey}", 5)->block(3, function () use ($cacheKey, $shortCode) {
            $retry = Cache::get($cacheKey);
            if ($retry === self::NOT_FOUND_SENTINEL) {
                return null;
            }
            if (is_array($retry)) {
                return $retry;
            }

            $model = ShortUrl::find($shortCode);
            if (! $model) {
                Cache::put($cacheKey, self::NOT_FOUND_SENTINEL, now()->addSeconds(self::NEGATIVE_TTL_SECONDS));

                return null;
            }

            $data = $model->toArray();
            $ttl = self::VALID_TTL_SECONDS;
            if ($model->expires_at !== null) {
                $remaining = now()->diffInSeconds($model->expires_at, false);
                $ttl = $remaining > 0 ? min($ttl, $remaining) : 1;
            }

            Cache::put($cacheKey, $data, now()->addSeconds($ttl));

            return $data;
        });
    }
}
