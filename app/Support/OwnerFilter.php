<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The employee filter shared by every list, calendar and statistics endpoint.
 *
 * Query parameter `owner`:
 *   me (default)  records the current employee created or is assigned to
 *   all           everyone's records                 (records.view_all)
 *   unassigned    records with no owner at all        (records.view_all)
 *   {id}          one employee's records              (records.view_all, or your own id)
 *
 * resolve() returns the value for the ownedBy() scope: null = no filter,
 * 0 = unassigned, otherwise an employee id. It is enforced here, on the
 * server, so editing the request cannot widen what an employee may see.
 */
final class OwnerFilter
{
    public const UNASSIGNED = 0;

    public static function resolve(Request $request): ?int
    {
        $employee = $request->user();

        if (! $employee instanceof Employee) {
            throw new AuthorizationException('Please sign in to continue.');
        }

        $raw = trim((string) $request->query('owner', 'me'));

        if ($raw === '' || $raw === 'me' || $raw === (string) $employee->id) {
            return $employee->id;
        }

        if (! in_array($raw, ['all', 'unassigned'], true) && ! ctype_digit($raw)) {
            throw ValidationException::withMessages(['owner' => ['The owner filter must be "me", "all", "unassigned" or an employee id.']]);
        }

        if (! $employee->hasPermission('records.view_all')) {
            throw new AuthorizationException('You can only view your own records.');
        }

        return match ($raw) {
            'all' => null,
            'unassigned' => self::UNASSIGNED,
            default => Employee::query()->whereKey((int) $raw)->exists()
                ? (int) $raw
                : throw ValidationException::withMessages(['owner' => ['Unknown employee.']]),
        };
    }

    /** Echoed in list responses so the app can show which filter is applied. */
    public static function describe(Request $request): string
    {
        $raw = trim((string) $request->query('owner', 'me'));

        return $raw === '' ? 'me' : $raw;
    }
}
