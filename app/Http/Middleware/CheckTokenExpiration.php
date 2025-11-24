<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckTokenExpiration
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            $token = $request->user()->currentAccessToken();

            if ($token && $token->expires_at && $token->expires_at->isPast()) {
                $token->delete();

                return response()->json([
                    'success' => false,
                    'message' => 'Token has expired. Please login again.'
                ], 401);
            }
        }

        return $next($request);
    }
}
