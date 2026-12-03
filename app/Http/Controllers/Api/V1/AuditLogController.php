<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PaginationRequest;
use App\Http\Resources\Api\V1\AuditLogResource;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;

/** Read-only audit trail (audit.view). */
class AuditLogController extends Controller
{
    public function index(PaginationRequest $request): JsonResponse
    {
        $paginator = AuditLog::query()->with('employee:id,name')
            ->when($request->query('employee_id'), fn ($q, $id) => $q->where('employee_id', (int) $id))
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', 'like', addcslashes((string) $a, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', config('crm.pagination.default_per_page')), config('crm.pagination.max_per_page')));

        return ApiResponse::paginated($paginator, AuditLogResource::class, 'Audit log retrieved successfully.');
    }
}
