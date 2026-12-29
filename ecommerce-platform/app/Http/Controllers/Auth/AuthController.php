<?php

namespace App\Http\Controllers\Auth;

use App\Application\Identity\JwtAuthService;
use App\Domain\Shared\Exceptions\ShopException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    public function __construct(
        private readonly JwtAuthService $authService,
    ) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $guestSession = $request->cookie(config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'));

        $result = $this->authService->register(
            $validated,
            $guestSession,
            $request->userAgent(),
            $request->ip(),
        );

        return $this->respondWithTokens($result, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $guestSession = $request->cookie(config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'));

        try {
            $result = $this->authService->login(
                $validated['email'],
                $validated['password'],
                $guestSession,
                $request->userAgent(),
                $request->ip(),
            );
        } catch (ShopException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return $this->respondWithTokens($result);
    }

    public function refresh(Request $request): JsonResponse
    {
        $cookieName = config('ecommerce.auth.refresh_cookie_name', 'ecom_refresh_token');
        $rawToken = $request->cookie($cookieName);

        try {
            $result = $this->authService->refresh($rawToken, $request->userAgent(), $request->ip());
        } catch (ShopException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status())
                ->withCookie($this->forgetRefreshCookie());
        }

        return $this->respondWithTokens($result);
    }

    public function logout(Request $request): JsonResponse
    {
        $cookieName = config('ecommerce.auth.refresh_cookie_name', 'ecom_refresh_token');
        $this->authService->logout($request->cookie($cookieName));

        return response()->json(['message' => 'Logged out successfully.'])
            ->withCookie($this->forgetRefreshCookie());
    }

    public function logoutAll(): JsonResponse
    {
        $user = auth('api')->user();
        $this->authService->logoutAll($user);

        return response()->json(['message' => 'Logged out from all devices.'])
            ->withCookie($this->forgetRefreshCookie());
    }

    public function me(): JsonResponse
    {
        $user = auth('api')->user();

        return response()->json([
            'user' => $this->authService->formatUser($user),
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respondWithTokens(array $result, int $status = 200): JsonResponse
    {
        $body = [
            'user' => $result['user'],
            'access_token' => $result['access_token'],
            'token_type' => $result['token_type'],
            'expires_in' => $result['expires_in'],
        ];

        if (array_key_exists('cart', $result)) {
            $body['cart'] = $result['cart'];
            $body['merge_notices'] = $result['merge_notices'] ?? [];
        }

        $response = response()->json($body, $status)
            ->withCookie($this->makeRefreshCookie($result['refresh_token_raw']));

        if (! empty($result['clear_guest_cart_cookie'])) {
            $response->withCookie(cookie()->forget(
                config('ecommerce.cart.guest_cookie_name', 'ecom_session_token'),
                '/',
            ));
        }

        return $response;
    }

    private function makeRefreshCookie(string $rawToken): Cookie
    {
        $minutes = (int) config('ecommerce.auth.refresh_ttl_days', 14) * 24 * 60;

        return cookie(
            name: config('ecommerce.auth.refresh_cookie_name', 'ecom_refresh_token'),
            value: $rawToken,
            minutes: $minutes,
            path: config('ecommerce.auth.refresh_cookie_path', '/api/v1/auth'),
            domain: null,
            secure: (bool) config('ecommerce.auth.refresh_cookie_secure', false),
            httpOnly: true,
            raw: false,
            sameSite: config('ecommerce.auth.refresh_cookie_same_site', 'strict'),
        );
    }

    private function forgetRefreshCookie(): Cookie
    {
        return cookie()->forget(
            config('ecommerce.auth.refresh_cookie_name', 'ecom_refresh_token'),
            config('ecommerce.auth.refresh_cookie_path', '/api/v1/auth'),
        );
    }
}
