<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\Employee;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side ownership rules for every write on the staff API (reads are
 * never blocked here; list filtering is OwnerFilter's job).
 *
 * 1. Modify: any record bound in the route (prospect, intervention,
 *    appointment, follow-up, activity...) must be created by / assigned to the
 *    employee, or be unowned (shared queue, records from before ownership
 *    existed), unless the employee has records.modify_any.
 * 2. Delete: needs records.delete, or records.delete_own on an owned record.
 * 3. Reassign: assigning a record to someone other than yourself
 *    (assigned_to_id / assigned_employee) needs records.reassign.
 *
 * Route model binding has already run (SubstituteBindings), so IDs edited by
 * hand resolve to real records and are checked like any other.
 */
class EnforceRecordOwnership
{
    public function handle(Request $request, Closure $next): Response
    {
        $employee = $request->user();

        if ($request->isMethodSafe() || ! $employee instanceof Employee) {
            return $next($request);
        }

        $owned = array_values(array_filter(
            $request->route()?->parameters() ?? [],
            fn ($value) => $value instanceof Model && method_exists($value, 'isOwnedBy'),
        ));

        foreach ($owned as $record) {
            if (! $this->canModify($employee, $record)) {
                return $this->deny('You can only change records you created or that are assigned to you.');
            }
        }

        $target = end($owned);
        if ($request->isMethod('DELETE') && $target instanceof Model && ! $this->canDelete($employee, $target)) {
            return $this->deny('You do not have permission to delete this record.');
        }

        if (! $this->mayAssign($employee, $request)) {
            return $this->deny('You do not have permission to assign records to other employees.');
        }

        return $next($request);
    }

    private function canModify(Employee $employee, Model $record): bool
    {
        return $employee->hasPermission('records.modify_any')
            || $record->isOwnedBy($employee)
            || $this->isUnowned($record);
    }

    private function canDelete(Employee $employee, Model $record): bool
    {
        return $employee->hasPermission('records.delete')
            || ($employee->hasPermission('records.delete_own') && ($record->isOwnedBy($employee) || $this->isUnowned($record)));
    }

    private function isUnowned(Model $record): bool
    {
        return $record->getAttribute('created_by_id') === null
            && (! $record->ownershipHasAssignee() || $record->getAttribute('assigned_to_id') === null);
    }

    private function mayAssign(Employee $employee, Request $request): bool
    {
        if ($employee->hasPermission('records.reassign')) {
            return true;
        }

        if ($request->filled('assigned_to_id') && (int) $request->input('assigned_to_id') !== $employee->id) {
            return false;
        }

        $name = trim((string) $request->input('assigned_employee', ''));

        return $name === '' || mb_strtolower($name) === mb_strtolower($employee->name);
    }

    private function deny(string $message): Response
    {
        return ApiResponse::error($message, 403, 'FORBIDDEN');
    }
}
