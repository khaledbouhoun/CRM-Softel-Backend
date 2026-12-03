<?php

namespace App\Models\Concerns;

use App\Models\Employee;
use App\Services\AuditLogger;
use App\Support\CurrentEmployee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Record ownership for employee-related models.
 *
 * - created_by_id is set from the authenticated employee when the record is
 *   created (whatever the client sent) and can never change afterwards.
 * - assigned_to_id (models with OWNERSHIP_HAS_ASSIGNEE) defaults to the
 *   creator and can be reassigned; the creator is kept.
 * - The legacy free-text assignee column (e.g. assigned_employee) is kept in
 *   sync in both directions so existing screens, filters and statistics that
 *   still read the name keep working.
 *
 * Models using it may define:
 *   const OWNERSHIP_HAS_ASSIGNEE = true|false;
 *   const OWNERSHIP_LEGACY_ASSIGNEE = 'assigned_employee'|null;
 */
trait HasOwnership
{
    public static function bootHasOwnership(): void
    {
        static::creating(function ($model) {
            $actor = CurrentEmployee::get();
            // Never trust a submitted creator: only the token decides.
            $model->created_by_id = $actor?->id;

            if ($model->ownershipHasAssignee()) {
                $legacy = $model->ownershipLegacyAssigneeColumn();
                $legacyGiven = $legacy !== null && $model->getAttribute($legacy) !== null;
                $model->syncLegacyAssignee();
                // Default assignee = creator, unless the client chose someone (or "nobody").
                if ($model->assigned_to_id === null && ! $legacyGiven && $actor !== null) {
                    $model->assigned_to_id = $actor->id;
                }
                $model->writeLegacyAssigneeName();
            }
        });

        static::updating(function ($model) {
            if ($model->isDirty('created_by_id')) {
                $model->created_by_id = $model->getOriginal('created_by_id');
            }

            if ($model->ownershipHasAssignee()) {
                $model->syncLegacyAssignee();
                $model->writeLegacyAssigneeName();
            }
        });

        static::updated(function ($model) {
            if ($model->ownershipHasAssignee() && $model->wasChanged('assigned_to_id')) {
                app(AuditLogger::class)->record('record.reassigned', $model, [
                    'from' => $model->getOriginal('assigned_to_id'),
                    'to' => $model->assigned_to_id,
                ]);
            }
        });

        static::deleted(function ($model) {
            if (CurrentEmployee::get() !== null) {
                app(AuditLogger::class)->record('record.deleted', $model);
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_to_id');
    }

    /**
     * Owner filter. null = everyone, OwnerFilter::UNASSIGNED (0) = records with
     * no owner at all, otherwise records the employee created or is assigned to.
     */
    public function scopeOwnedBy(Builder $query, ?int $employeeId): Builder
    {
        if ($employeeId === null) {
            return $query;
        }

        $table = $this->getTable();

        if ($employeeId === 0) {
            return $query->whereNull($table.'.created_by_id')
                ->when($this->ownershipHasAssignee(), fn ($q) => $q->whereNull($table.'.assigned_to_id'));
        }

        return $query->where(function (Builder $q) use ($table, $employeeId) {
            $q->where($table.'.created_by_id', $employeeId);
            if ($this->ownershipHasAssignee()) {
                $q->orWhere($table.'.assigned_to_id', $employeeId);
            }
        });
    }

    public function isOwnedBy(Employee $employee): bool
    {
        return (int) $this->created_by_id === $employee->id
            || ($this->ownershipHasAssignee() && (int) $this->assigned_to_id === $employee->id);
    }

    public function ownershipHasAssignee(): bool
    {
        return defined(static::class.'::OWNERSHIP_HAS_ASSIGNEE') ? (bool) static::OWNERSHIP_HAS_ASSIGNEE : false;
    }

    public function ownershipLegacyAssigneeColumn(): ?string
    {
        return defined(static::class.'::OWNERSHIP_LEGACY_ASSIGNEE') ? static::OWNERSHIP_LEGACY_ASSIGNEE : null;
    }

    /** Legacy name written without an id (old clients): map it to an employee. */
    protected function syncLegacyAssignee(): void
    {
        $column = $this->ownershipLegacyAssigneeColumn();

        // An explicit employee id wins over the name.
        if ($column === null || ! $this->isDirty($column) || ($this->isDirty('assigned_to_id') && $this->assigned_to_id !== null)) {
            return;
        }

        $name = trim((string) $this->getAttribute($column));
        $this->assigned_to_id = $name === ''
            ? null
            : Employee::query()->where('name', $name)->value('id');
    }

    /**
     * Keep the legacy name column consistent with assigned_to_id. A name that
     * matches no employee account (e.g. an external technician) is kept as is.
     */
    protected function writeLegacyAssigneeName(): void
    {
        $column = $this->ownershipLegacyAssigneeColumn();

        if ($column === null || ! $this->isDirty('assigned_to_id')) {
            return;
        }

        if ($this->assigned_to_id !== null) {
            $this->setAttribute($column, Employee::query()->whereKey($this->assigned_to_id)->value('name'));
        } elseif (! $this->isDirty($column)) {
            $this->setAttribute($column, null);
        } elseif (trim((string) $this->getAttribute($column)) === '') {
            $this->setAttribute($column, null);
        }
    }
}
