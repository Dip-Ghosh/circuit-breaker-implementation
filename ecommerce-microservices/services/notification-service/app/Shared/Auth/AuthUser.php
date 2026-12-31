<?php

namespace App\Shared\Auth;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The caller, as described by a verified access token. This service keeps
 * no user table: identity belongs to auth-service.
 */
final class AuthUser implements Authenticatable
{
    /** @param list<string> $roles */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly string $name,
        public readonly array $roles = [],
    ) {}

    /** @param array<string, mixed> $claims */
    public static function fromClaims(array $claims): self
    {
        return new self(
            (int) $claims['sub'],
            (string) ($claims['email'] ?? ''),
            (string) ($claims['name'] ?? ''),
            array_values(array_map('strval', (array) ($claims['roles'] ?? []))),
        );
    }

    /** @param list<string>|string $roles */
    public function hasAnyRole(array|string $roles): bool
    {
        $roles = is_array($roles) ? $roles : explode('|', $roles);

        return array_intersect($roles, $this->roles) !== [];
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
