<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee accounts, password resets, audit log and record ownership.
 *
 * Additive only: the existing free-text name columns (assigned_employee,
 * created_by, converted_by, ...) are kept and stay filled, so historical rows
 * keep their labels. The new *_id columns are nullable: rows created before
 * this migration simply have no owner and appear under "All employees" /
 * "Unassigned". Employees are never deleted (deactivated instead), and the
 * foreign keys use nullOnDelete only as a safety net.
 */
return new class extends Migration
{
    /** table => does it get an assignee column (besides the creator)? */
    private const OWNED = [
        'prospects' => true,
        'interventions' => true,
        'appointments' => true,
        'follow_up_tasks' => true,
        'activities' => false,
    ];

    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 191)->unique();
            $table->string('password')->nullable();
            $table->string('google_id', 64)->nullable()->unique();
            $table->string('role', 20)->default('employee')->index();
            $table->string('job_title', 100)->nullable();
            $table->string('phone', 30)->nullable();
            // null = role default; false/true = per-employee override
            $table->boolean('can_view_all_records')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_password_resets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'used_at']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('action', 60);
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['action', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['employee_id', 'created_at']);
        });

        foreach (self::OWNED as $tableName => $hasAssignee) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $hasAssignee) {
                $table->foreignId('created_by_id')->nullable()->constrained('employees', 'id', $tableName.'_created_by_id_fk')->nullOnDelete();
                if ($hasAssignee) {
                    $table->foreignId('assigned_to_id')->nullable()->constrained('employees', 'id', $tableName.'_assigned_to_id_fk')->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::OWNED as $tableName => $hasAssignee) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $hasAssignee) {
                $table->dropForeign($tableName.'_created_by_id_fk');
                $table->dropColumn('created_by_id');
                if ($hasAssignee) {
                    $table->dropForeign($tableName.'_assigned_to_id_fk');
                    $table->dropColumn('assigned_to_id');
                }
            });
        }

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('employee_password_resets');
        Schema::dropIfExists('employees');
    }
};
