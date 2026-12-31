<?php

namespace App\Shared\Auth;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The caller as described by a verified access token. Identity lives in auth-service; this service
 * keeps no user table.
 */
final class AuthUser implements Authenticatable
{
    /** @param list<string> $roles */
    public function __construct(
        public readonly int $id,
        public readonly string $email = '',
        public readonly string $name = '',
        public readonly array $roles = [],
        public readonly ?string $jti = null,
        public readonly ?int $iat = null,
    ) {}

    /** @param array<string, mixed> $claims already verified */
    public static function fromClaims(array $claims): self
    {
        $roles = is_array($claims['roles'] ?? null) ? $claims['roles'] : [];

        return new self(
            (int) $claims['sub'],
            is_string($claims['email'] ?? null) ? $claims['email'] : '',
            is_string($claims['name'] ?? null) ? $claims['name'] : '',
            array_values(array_filter($roles, 'is_string')),
            is_string($claims['jti'] ?? null) ? $claims['jti'] : null,
            isset($claims['iat']) && is_numeric($claims['iat']) ? (int) $claims['iat'] : null,
        );
    }

    /** True when the user has any of the roles. `admin` is always allowed (CONTRACTS §8). */
    public function hasRole(string ...$roles): bool
    {
        return in_array('admin', $this->roles, true) || array_intersect($roles, $this->roles) !== [];
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): int
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
