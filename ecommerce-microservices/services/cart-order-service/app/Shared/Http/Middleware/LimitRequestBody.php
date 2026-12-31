<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Exceptions\ServiceException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** CONTRACTS §2.2: JSON APIs refuse bodies over 100 KB with 413 PAYLOAD_TOO_LARGE before parsing them. */
class LimitRequestBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = (int) config('app.max_body_bytes', 102400);
        $declared = (int) $request->server('CONTENT_LENGTH', 0);

        if ($declared > $limit || strlen((string) $request->getContent()) > $limit) {
            throw new ServiceException('The request is too large.', 413, 'PAYLOAD_TOO_LARGE', [], ['limit_bytes' => $limit]);
        }

        return $next($request);
    }
}
