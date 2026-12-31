<?php

namespace Tests\Support;

use Firebase\JWT\JWT;

/**
 * Mints RS256 access tokens the way auth-service does, with a key pair made
 * for the test run, and points this service's verifier at the public half.
 */
trait IssuesTokens
{
    private static ?array $testKeyPair = null;

    protected function setUpTokens(): void
    {
        if (! self::$testKeyPair) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);
            self::$testKeyPair = [$private, openssl_pkey_get_details($key)['key']];
        }

        config(['jwt.public_key' => self::$testKeyPair[1], 'jwt.public_key_path' => null]);
    }

    /** @param list<string> $roles */
    protected function tokenFor(int $userId = 1, array $roles = ['Customer'], array $overrides = []): string
    {
        $this->setUpTokens();
        $now = time();

        return JWT::encode(array_merge([
            'iss' => config('jwt.issuer'),
            'aud' => config('jwt.audience'),
            'sub' => (string) $userId,
            'typ' => 'access',
            'email' => "user{$userId}@example.com",
            'name' => "User {$userId}",
            'roles' => $roles,
            'iat' => $now,
            'exp' => $now + 900,
            'jti' => bin2hex(random_bytes(8)),
        ], $overrides), self::$testKeyPair[0], 'RS256');
    }

    /** @return array<string, string> */
    protected function authHeaders(int $userId = 1, array $roles = ['Customer']): array
    {
        return ['Authorization' => 'Bearer '.$this->tokenFor($userId, $roles)];
    }

    /** @return array<string, string> */
    protected function internalHeaders(): array
    {
        config(['services.internal_token' => 'test-internal-token']);

        return ['X-Internal-Token' => 'test-internal-token'];
    }
}
