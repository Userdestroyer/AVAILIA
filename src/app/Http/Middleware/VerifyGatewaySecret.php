<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Внутренние вызовы от Go-гейтвея — только с общим секретом.
 */
class VerifyGatewaySecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('ai.gateway.secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Gateway-Secret')), 403);

        return $next($request);
    }
}
