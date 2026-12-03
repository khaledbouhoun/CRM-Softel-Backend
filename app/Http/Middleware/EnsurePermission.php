<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard: `permission:catalog.manage`. With `permission:catalog.manage,write`
 * only non-read requests (POST/PUT/PATCH/DELETE) need the permission, so one
 * resource group can stay readable by everyone.
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission, ?string $mode = null): Response
    {
        if ($mode === 'write' && $request->isMethodSafe()) {
            return $next($request);
        }

        $employee = $request->user();

        if (! $employee instanceof Employee || ! $employee->hasPermission($permission)) {
            return ApiResponse::error('You do not have permission to do this.', 403, 'FORBIDDEN');
        }

        return $next($request);
    }
}
