<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\Employee;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Bootstraps (or promotes) an administrator from the server shell. The
 * password is typed at a hidden prompt and never appears in shell history.
 * With --google-only no password is set: the person signs in with Google.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'crm:create-admin
        {email : E-mail address (also the Google account for Google sign-in)}
        {--name= : Display name}
        {--google-only : Do not set a password}';

    protected $description = 'Create a CRM administrator account, or promote/reactivate an existing one';

    public function handle(AuditLogger $audit): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:191']])->fails()) {
            $this->error('Invalid e-mail address.');

            return self::FAILURE;
        }

        $employee = Employee::query()->where('email', $email)->first() ?? new Employee(['email' => $email]);
        $name = trim((string) ($this->option('name') ?: $employee->name ?: $this->ask('Name', 'Administrator')));
        $employee->fill(['name' => $name, 'role' => Employee::ADMIN, 'is_active' => true]);

        if (! $this->option('google-only')) {
            $password = (string) $this->secret('Password (min. '.config('crm.auth.password_min_length').' characters, letters and numbers)');
            $validator = Validator::make(['password' => $password], ['password' => ['required', AuthController::passwordRule()]]);

            if ($validator->fails() || $password !== (string) $this->secret('Repeat the password')) {
                $this->error($validator->fails() ? $validator->errors()->first('password') : 'The passwords do not match.');

                return self::FAILURE;
            }

            $employee->forceFill(['password' => $password, 'password_changed_at' => now()]);
        }

        $created = ! $employee->exists;
        $employee->save();
        $audit->record($created ? 'employee.created' : 'employee.promoted_admin', $employee, ['via' => 'console']);

        $this->info(($created ? 'Administrator created: ' : 'Administrator updated: ').$employee->email);

        return self::SUCCESS;
    }
}
