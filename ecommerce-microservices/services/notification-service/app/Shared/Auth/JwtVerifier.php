<?php

namespace App\Shared\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use RuntimeException;
use Throwable;

/**
 * Verifies RS256 access tokens issued by auth-service with its public key.
 * Checks signature, expiry, issuer, audience and that it is an access token.
 */
class JwtVerifier
{
    private ?Key $key = null;

    /** @throws InvalidTokenException */
    public function verify(string $token): AuthUser
    {
        JWT::$leeway = (int) config('jwt.leeway', 30);

        try {
            $claims = (array) JWT::decode($token, $this->key());
        } catch (Throwable $e) {
            throw new InvalidTokenException('Invalid or expired token.', previous: $e);
        }

        $audience = (array) ($claims['aud'] ?? []);
        if (($claims['iss'] ?? null) !== config('jwt.issuer')
            || ! in_array(config('jwt.audience'), $audience, true)
            || ($claims['typ'] ?? null) !== 'access'
            || ! isset($claims['sub'])) {
            throw new InvalidTokenException('Invalid or expired token.');
        }

        return AuthUser::fromClaims($claims);
    }

    private function key(): Key
    {
        if ($this->key) {
            return $this->key;
        }

        $pem = config('jwt.public_key');
        if (! $pem && ($path = config('jwt.public_key_path')) && is_readable($path)) {
            $pem = file_get_contents($path);
        }
        if (! $pem) {
            throw new RuntimeException('JWT public key is not configured (JWT_PUBLIC_KEY or JWT_PUBLIC_KEY_PATH).');
        }

        return $this->key = new Key(str_replace('\n', "\n", (string) $pem), 'RS256');
    }
}
