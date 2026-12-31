<?php

namespace App\Shared\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * Verifies RS256 access tokens issued by auth-service (CONTRACTS §3). Keys come from the JWKS
 * (cached 10 minutes, last good copy kept for outages, at most one fetch a minute so an auth-service
 * outage never adds a network wait to every request), falling back to the PEM at JWT_PUBLIC_KEY_PATH.
 * Only RS256 is accepted: `alg: none` and HMAC tokens are refused before any key is chosen.
 *
 * The Redis blocklist is not consulted here: the gateway enforces it, and access tokens live 15 minutes.
 */
class JwtVerifier
{
    private const ALGORITHM = 'RS256';

    private const CACHE_KEY = 'jwt:jwks';

    /** @var array<string, Key>|null */
    private ?array $keys = null;

    private ?Key $pem = null;

    /** @throws InvalidTokenException */
    public function verify(string $token): AuthUser
    {
        $header = $this->header($token);
        if (($header['alg'] ?? null) !== self::ALGORITHM) {
            throw new InvalidTokenException('Unsupported token algorithm.');
        }

        $key = $this->keyFor(is_string($header['kid'] ?? null) ? $header['kid'] : null);

        JWT::$leeway = (int) config('jwt.leeway', 5);
        try {
            $claims = (array) JWT::decode($token, $key);
        } catch (Throwable $e) {
            throw new InvalidTokenException('Invalid or expired token.', previous: $e);
        }

        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        $subject = $claims['sub'] ?? null;

        if (($claims['iss'] ?? null) !== config('jwt.issuer')
            || ! in_array(config('jwt.audience'), $audiences, true)
            || ($claims['typ'] ?? null) !== 'access'
            || ! isset($claims['exp'])
            || ! is_string($subject) || ! ctype_digit($subject) || (int) $subject <= 0) {
            throw new InvalidTokenException('Invalid or expired token.');
        }

        return AuthUser::fromClaims($claims);
    }

    /** @return array<string, mixed> */
    private function header(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new InvalidTokenException('Malformed token.');
        }

        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException|Throwable) {
            throw new InvalidTokenException('Malformed token.');
        }

        return is_array($header) ? $header : throw new InvalidTokenException('Malformed token.');
    }

    private function keyFor(?string $kid): Key
    {
        $keys = $this->jwks(refresh: false);

        if ($kid !== null && ! isset($keys[$kid])) {
            // A new kid means auth-service rotated its key; look again, at most once a minute.
            $keys = $this->jwks(refresh: true);
        }

        if ($kid !== null && isset($keys[$kid])) {
            return $keys[$kid];
        }

        if ($kid === null && count($keys) === 1) {
            return reset($keys);
        }

        return $this->pemKey() ?? throw new InvalidTokenException('Unknown signing key.');
    }

    /** @return array<string, Key> */
    private function jwks(bool $refresh): array
    {
        if ($this->keys !== null && ! $refresh) {
            return $this->keys;
        }

        $url = (string) config('jwt.jwks_url');
        if ($url === '') {
            return $this->keys = [];
        }

        $document = $refresh ? null : Cache::get(self::CACHE_KEY);
        if (! is_array($document) && Cache::add(self::CACHE_KEY.':fetch-gate', 1, (int) config('jwt.jwks_refetch_seconds', 60))) {
            $document = $this->fetch($url);
            if (is_array($document)) {
                Cache::put(self::CACHE_KEY, $document, (int) config('jwt.jwks_cache_seconds', 600));
                Cache::forever(self::CACHE_KEY.':last-good', $document);
            }
        }
        $document = is_array($document) ? $document : Cache::get(self::CACHE_KEY.':last-good');

        try {
            return $this->keys = is_array($document) ? JWK::parseKeySet($document, self::ALGORITHM) : [];
        } catch (Throwable $e) {
            Log::warning('JWKS could not be parsed', ['error' => $e->getMessage()]);

            return $this->keys = [];
        }
    }

    /** @return array<string, mixed>|null */
    private function fetch(string $url): ?array
    {
        try {
            $response = Http::timeout(2)->connectTimeout(1)->acceptJson()->get($url);
            $document = $response->successful() ? $response->json() : null;

            return is_array($document) && is_array($document['keys'] ?? null) ? $document : null;
        } catch (Throwable $e) {
            Log::warning('JWKS fetch failed, using the cached or PEM key', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function pemKey(): ?Key
    {
        if ($this->pem !== null) {
            return $this->pem;
        }

        $pem = config('jwt.public_key');
        $path = (string) config('jwt.public_key_path');
        if (! $pem && $path !== '' && is_readable($path)) {
            $pem = file_get_contents($path);
        }

        return $pem ? $this->pem = new Key((string) $pem, self::ALGORITHM) : null;
    }
}
