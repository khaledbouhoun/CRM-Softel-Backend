<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after auth:sanctum. A deactivated employee is rejected on the very
 * next request, and the token used is revoked.
 */
class EnsureEmployeeIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $employee = $request->user();

        if (! $employee instanceof Employee) {
            return ApiResponse::error('Please sign in to continue.', 401, 'UNAUTHENTICATED');
        }

        if (! $employee->is_active) {
            $token = $employee->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            return ApiResponse::error('This account has been deactivated. Contact your administrator.', 403, 'ACCOUNT_DISABLED');
        }

        return $next($request);
    }
}
