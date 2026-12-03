<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Mail\EmployeePasswordResetMail;
use App\Models\Employee;
use App\Models\EmployeePasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Employee sign-in (e-mail/password and Google), API tokens and password
 * resets. There is no self-registration: only accounts created by an
 * administrator can sign in.
 */
class EmployeeAuthService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly GoogleIdentityVerifier $google,
    ) {}

    /** @return array{token: string, expires_at: string, employee: Employee} */
    public function loginWithPassword(string $email, string $password, string $device): array
    {
        $employee = $this->findByEmail($email);

        // Same answer for unknown e-mail, wrong password and Google-only
        // accounts, so the endpoint cannot be used to discover accounts.
        if (! $employee || ! $employee->hasUsablePassword() || ! Hash::check($password, $employee->password)) {
            $this->audit->record('auth.login_failed', $employee, ['email' => mb_strtolower($email), 'method' => 'password']);

            throw new BusinessRuleException('Incorrect e-mail or password.', 'INVALID_CREDENTIALS', [], 401);
        }

        $this->assertActive($employee);

        return $this->issueToken($employee, $device, 'password');
    }

    /** @return array{token: string, expires_at: string, employee: Employee} */
    public function loginWithGoogle(string $code, string $codeVerifier, string $redirectUri, string $device): array
    {
        $identity = $this->google->verifyAuthorizationCode($code, $codeVerifier, $redirectUri);

        $employee = Employee::query()->where('google_id', $identity['sub'])->first()
            ?? $this->findByEmail($identity['email']);

        if (! $employee) {
            $this->audit->record('auth.login_failed', null, ['email' => $identity['email'], 'method' => 'google', 'reason' => 'no_account']);

            throw new BusinessRuleException(
                'No CRM account uses this Google address. Ask an administrator to create your account.',
                'ACCOUNT_NOT_FOUND', [], 403,
            );
        }

        // An account already linked to another Google identity is never re-linked silently.
        if ($employee->google_id !== null && $employee->google_id !== $identity['sub']) {
            $this->audit->record('auth.login_failed', $employee, ['method' => 'google', 'reason' => 'google_id_mismatch']);

            throw new BusinessRuleException('This account is linked to a different Google account.', 'GOOGLE_ACCOUNT_MISMATCH', [], 403);
        }

        $this->assertActive($employee);

        if ($employee->google_id === null) {
            $employee->forceFill(['google_id' => $identity['sub']])->save();
            $this->audit->record('auth.google_linked', $employee, [], $employee);
        }

        return $this->issueToken($employee, $device, 'google');
    }

    public function logout(Employee $employee): void
    {
        $employee->currentAccessToken()?->delete();
        $this->audit->record('auth.logout', $employee, [], $employee);
    }

    /**
     * E-mails a one-time code. Unknown or inactive addresses are silently
     * ignored (the caller always gets the same response).
     */
    public function sendPasswordReset(string $email, ?Employee $requestedBy = null): void
    {
        $employee = $this->findByEmail($email);

        if (! $employee || ! $employee->is_active) {
            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = (int) config('crm.auth.reset_ttl_minutes');

        DB::transaction(function () use ($employee, $code, $ttl) {
            EmployeePasswordReset::query()->where('employee_id', $employee->id)->whereNull('used_at')
                ->update(['used_at' => now()]);
            EmployeePasswordReset::query()->create([
                'employee_id' => $employee->id,
                'code_hash' => hash('sha256', $code),
                'expires_at' => now()->addMinutes($ttl),
            ]);
        });

        try {
            Mail::to($employee->email)->send(new EmployeePasswordResetMail($employee, $code, $ttl));
        } catch (Throwable $e) {
            Log::error('Password reset e-mail could not be sent', ['employee_id' => $employee->id, 'error' => $e->getMessage()]);

            throw new BusinessRuleException(
                'The e-mail could not be sent right now. Please try again later or contact your administrator.',
                'MAIL_FAILED', [], 503,
            );
        }

        $this->audit->record('auth.password_reset_requested', $employee, $requestedBy ? ['by_admin' => $requestedBy->id] : [], $requestedBy ?? $employee);
    }

    public function resetPassword(string $email, string $code, string $password): void
    {
        $employee = $this->findByEmail($email);
        $reset = $employee
            ? EmployeePasswordReset::query()->where('employee_id', $employee->id)->whereNull('used_at')->latest('id')->first()
            : null;

        $invalid = new BusinessRuleException('This code is invalid or has expired. Request a new one.', 'INVALID_RESET_CODE', [], 422);

        if (! $reset || $reset->expires_at->lte(now()) || $reset->attempts >= (int) config('crm.auth.reset_max_attempts')) {
            throw $invalid;
        }

        if (! hash_equals($reset->code_hash, hash('sha256', trim($code)))) {
            $reset->increment('attempts');

            throw $invalid;
        }

        DB::transaction(function () use ($employee, $reset, $password) {
            $reset->forceFill(['used_at' => now()])->save();
            $this->setPassword($employee, $password);
            // Every existing session ends after a reset.
            $employee->tokens()->delete();
        });

        $this->audit->record('auth.password_reset', $employee, [], $employee);
    }

    public function changePassword(Employee $employee, ?string $current, string $password): void
    {
        if ($employee->hasUsablePassword() && ($current === null || ! Hash::check($current, $employee->password))) {
            throw new BusinessRuleException('The current password is incorrect.', 'INVALID_CREDENTIALS', ['current_password' => ['The current password is incorrect.']], 422);
        }

        $this->setPassword($employee, $password);
        // Keep this device signed in, end the others.
        $currentId = $employee->currentAccessToken()?->getKey();
        $employee->tokens()->when($currentId, fn ($q) => $q->whereKeyNot($currentId))->delete();

        $this->audit->record('auth.password_changed', $employee, [], $employee);
    }

    public function setPassword(Employee $employee, string $password): void
    {
        $employee->forceFill(['password' => $password, 'password_changed_at' => now()])->save();
    }

    public function findByEmail(string $email): ?Employee
    {
        return Employee::query()->where('email', mb_strtolower(trim($email)))->first();
    }

    private function assertActive(Employee $employee): void
    {
        if (! $employee->is_active) {
            $this->audit->record('auth.login_failed', $employee, ['reason' => 'inactive']);

            throw new BusinessRuleException('This account has been deactivated. Contact your administrator.', 'ACCOUNT_DISABLED', [], 403);
        }
    }

    /** @return array{token: string, expires_at: string, employee: Employee} */
    private function issueToken(Employee $employee, string $device, string $method): array
    {
        $expiresAt = now()->addDays(max(1, (int) config('crm.auth.token_ttl_days')));
        $token = $employee->createToken(mb_substr($device, 0, 100), ['*'], $expiresAt);

        $employee->forceFill(['last_login_at' => now(), 'last_login_ip' => request()->ip()])->save();
        $this->audit->record('auth.login', $employee, ['method' => $method, 'device' => mb_substr($device, 0, 100)], $employee);

        return ['token' => $token->plainTextToken, 'expires_at' => $expiresAt->toIso8601String(), 'employee' => $employee];
    }
}
