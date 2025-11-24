<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckTokenAbility
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  $ability
     */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        if (!$request->user() || !$request->user()->currentAccessToken()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak terautentikasi',
                'error_code' => 'UNAUTHENTICATED'
            ], 401);
        }

        $token = $request->user()->currentAccessToken();

        if (!$token->can($ability)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Token tidak memiliki izin yang diperlukan.',
                'error_code' => 'FORBIDDEN'
            ], 403);
        }

        return $next($request);
    }
}
