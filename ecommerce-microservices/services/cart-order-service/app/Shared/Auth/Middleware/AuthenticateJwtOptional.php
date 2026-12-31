<?php

namespace App\Shared\Auth\Middleware;

/** `jwt.optional`: guests pass through; a token, when sent, must be valid. */
class AuthenticateJwtOptional extends AuthenticateJwt
{
    protected bool $optional = true;
}
