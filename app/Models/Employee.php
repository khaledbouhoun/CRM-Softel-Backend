<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A CRM staff account. Accounts are created by an administrator (or the
 * crm:create-admin command), never by public registration, and are
 * deactivated instead of deleted so historical ownership stays intact.
 */
class Employee extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;

    public const ADMIN = 'admin';

    public const MANAGER = 'manager';

    public const EMPLOYEE = 'employee';

    public const ROLES = [self::ADMIN, self::MANAGER, self::EMPLOYEE];

    /** Database defaults, also present on models that were never reloaded (strict mode). */
    protected $attributes = [
        'role' => self::EMPLOYEE,
        'is_active' => true,
        'password' => null,
        'google_id' => null,
        'can_view_all_records' => null,
        'job_title' => null,
        'phone' => null,
        'last_login_at' => null,
        'last_login_ip' => null,
        'password_changed_at' => null,
    ];

    protected $fillable = ['name', 'email', 'role', 'job_title', 'phone', 'can_view_all_records', 'is_active'];

    protected $hidden = ['password', 'google_id', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_view_all_records' => 'boolean',
            'last_login_at' => LocalDateTime::class,
            'password_changed_at' => LocalDateTime::class,
        ];
    }

    /** E-mail addresses are compared case-insensitively everywhere. */
    public function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = mb_strtolower(trim($value));
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ADMIN;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        $granted = config('crm_permissions.roles.'.$this->role, []);

        if (in_array('*', $granted, true)) {
            $granted = self::allPermissions();
        }

        if ($this->can_view_all_records !== null) {
            $granted = array_values(array_filter($granted, fn ($p) => $p !== 'records.view_all'));
            if ($this->can_view_all_records) {
                $granted[] = 'records.view_all';
            }
        }

        sort($granted);

        return array_values(array_unique($granted));
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** @return list<string> */
    public static function allPermissions(): array
    {
        return [
            'records.view_all', 'records.modify_any', 'records.reassign', 'records.delete', 'records.delete_own',
            'catalog.manage', 'billing.manage', 'settings.manage', 'employees.manage', 'audit.view',
        ];
    }

    public function hasUsablePassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }
}
