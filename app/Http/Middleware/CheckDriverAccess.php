<?php

namespace App\Http\Middleware;

use App\Services\DriverAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckDriverAccess
{
    public function __construct(protected DriverAccessService $driverAccess)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $denial = $user ? $this->driverAccess->cachedDenialFor($user) : null;

        if ($denial) {
            return response()->json([
                'error' => $denial['message'],
                'message' => $denial['message'],
                'code' => $denial['code'],
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
