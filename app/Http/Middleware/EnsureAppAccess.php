<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Settings\AppAvailabilityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAppAccess
{
    public function __construct(
        private readonly AppAvailabilityService $availability,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        $denial = $this->availability->accessDenial(
            $user,
            $request->header(AppAvailabilityService::APP_VERSION_HEADER),
        );

        if ($denial !== null) {
            return response()->json([
                'success' => false,
                'message' => $denial['message'],
                'errors' => null,
            ], $denial['status']);
        }

        return $next($request);
    }
}
