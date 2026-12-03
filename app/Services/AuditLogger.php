<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Support\CurrentEmployee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes security-relevant actions to audit_logs. Never throws: an audit
 * failure is logged but must not break the action being audited.
 */
class AuditLogger
{
    /** @param array<string, mixed> $meta */
    public function record(string $action, ?Model $subject = null, array $meta = [], ?Employee $actor = null): void
    {
        try {
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

            AuditLog::query()->create([
                'employee_id' => ($actor ?? CurrentEmployee::get())?->id,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'meta' => $meta === [] ? null : $meta,
            ]);
        } catch (Throwable $e) {
            Log::warning('Audit log write failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
