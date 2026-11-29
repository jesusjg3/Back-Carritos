<?php

namespace App\Http\Middleware;

use App\Services\DriverAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckActiveUser
{
    private const INACTIVE_MESSAGE = 'Tu cuenta ha sido desactivada.';

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && !$request->user()->is_active) {
            return response()->json([
                'error' => self::INACTIVE_MESSAGE,
                'message' => self::INACTIVE_MESSAGE,
                'code' => DriverAccessService::CODE_ACCOUNT_INACTIVE,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
