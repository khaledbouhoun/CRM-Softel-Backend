<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Colleagues see a short card (for filters and assignment pickers); the
 * employee themself and administrators see the full account.
 *
 * @mixin Employee
 */
class EmployeeResource extends JsonResource
{
    /** Full account (sign-in response, where there is no viewer yet). */
    public bool $full = false;

    public function full(): static
    {
        $this->full = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $full = $this->full || $viewer instanceof Employee && ($viewer->id === $this->id || $viewer->hasPermission('employees.manage'));

        $card = [
            'id' => $this->id,
            'name' => $this->name,
            'role' => $this->role,
            'job_title' => $this->job_title,
            'is_active' => $this->is_active,
        ];

        if (! $full) {
            return $card;
        }

        return $card + [
            'email' => $this->email,
            'phone' => $this->phone,
            'can_view_all_records' => $this->can_view_all_records,
            'permissions' => $this->permissions(),
            'has_password' => $this->hasUsablePassword(),
            'google_linked' => $this->google_id !== null,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'active_sessions' => $this->whenCounted('tokens'),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
