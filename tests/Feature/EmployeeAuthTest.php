<?php

namespace Tests\Feature;

use App\Mail\EmployeePasswordResetMail;
use App\Models\AuditLog;
use App\Models\Employee;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Employee sign-in, tokens, Google, password reset and deactivation. */
class EmployeeAuthTest extends TestCase
{
    private const PASSWORD = 'Correct-horse-42';

    protected function setUp(): void
    {
        parent::setUp();
        // These tests exercise real tokens, not the default signed-in admin.
        $this->forgetSignedInEmployee();
    }

    private function forgetSignedInEmployee(): void
    {
        Auth::forgetGuards();
        $this->app['auth']->shouldUse('sanctum');
    }

    private function employee(array $attributes = []): Employee
    {
        return Employee::factory()->withPassword(self::PASSWORD)->create(['email' => 'ahmed@softel.dz', 'name' => 'Ahmed'] + $attributes);
    }

    private function login(string $email = 'ahmed@softel.dz', string $password = self::PASSWORD)
    {
        return $this->postJson(self::API.'/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'PC-1']);
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_the_staff_api_requires_a_token(): void
    {
        $this->getJson(self::API.'/prospects')->assertUnauthorized()->assertJsonPath('error_code', 'UNAUTHENTICATED');
        $this->getJson(self::API.'/dashboard')->assertUnauthorized();
        $this->getJson(self::API.'/health')->assertOk();
    }

    public function test_email_login_returns_a_working_expiring_token(): void
    {
        $employee = $this->employee();

        $response = $this->login()->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.employee.email', 'ahmed@softel.dz')
            ->assertJsonPath('data.employee.role', 'employee')
            ->assertJsonMissingPath('data.employee.password');

        $token = $response->json('data.token');
        $this->assertMatchesRegularExpression('/^\d+\|crm_[A-Za-z0-9]+$/', $token);
        $this->assertNotNull(PersonalAccessToken::findToken($token)->expires_at);

        $this->forgetSignedInEmployee();
        $this->getJson(self::API.'/auth/me', $this->bearer($token))->assertOk()->assertJsonPath('data.id', $employee->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'employee_id' => $employee->id]);
    }

    public function test_login_is_case_insensitive_on_the_email(): void
    {
        $this->employee();

        $this->login('Ahmed@Softel.DZ')->assertOk();
    }

    public function test_invalid_credentials_give_one_generic_answer(): void
    {
        $this->employee();
        Employee::factory()->create(['email' => 'google-only@softel.dz']);

        foreach ([['ahmed@softel.dz', 'wrong-password-1'], ['nobody@softel.dz', self::PASSWORD], ['google-only@softel.dz', self::PASSWORD]] as [$email, $password]) {
            $this->login($email, $password)->assertUnauthorized()
                ->assertJsonPath('error_code', 'INVALID_CREDENTIALS')
                ->assertJsonPath('message', 'Incorrect e-mail or password.');
        }

        $this->assertSame(3, AuditLog::query()->where('action', 'auth.login_failed')->count());
    }

    public function test_login_is_rate_limited(): void
    {
        $this->employee();

        for ($i = 0; $i < 5; $i++) {
            $this->login('ahmed@softel.dz', 'wrong-password-'.$i)->assertUnauthorized();
        }

        $this->login()->assertStatus(429);
    }

    public function test_deactivated_employees_cannot_sign_in_and_lose_their_session(): void
    {
        $employee = $this->employee();
        $token = $this->login()->json('data.token');

        $employee->forceFill(['is_active' => false])->save();
        $this->forgetSignedInEmployee();

        $this->getJson(self::API.'/prospects', $this->bearer($token))->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_DISABLED');
        $this->assertNull(PersonalAccessToken::findToken($token), 'The token used is revoked.');
        $this->login()->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_DISABLED');
    }

    public function test_logout_revokes_the_token(): void
    {
        $this->employee();
        $token = $this->login()->json('data.token');

        $this->forgetSignedInEmployee();
        $this->postJson(self::API.'/auth/logout', [], $this->bearer($token))->assertOk();

        $this->forgetSignedInEmployee();
        $this->getJson(self::API.'/auth/me', $this->bearer($token))->assertUnauthorized();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $this->employee();
        $token = $this->login()->json('data.token');

        $this->travel((int) config('crm.auth.token_ttl_days') + 1)->days();
        $this->forgetSignedInEmployee();

        $this->getJson(self::API.'/auth/me', $this->bearer($token))->assertUnauthorized();
    }

    public function test_password_reset_by_emailed_code(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $oldToken = $this->login()->json('data.token');

        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'ahmed@softel.dz'])->assertOk();

        $code = null;
        Mail::assertSent(EmployeePasswordResetMail::class, function (EmployeePasswordResetMail $mail) use (&$code, $employee) {
            $code = $mail->code;

            return $mail->hasTo($employee->email) && preg_match('/^\d{6}$/', $mail->code) === 1;
        });

        $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $code === '000000' ? '111111' : '000000', 'password' => 'New-password-77', 'password_confirmation' => 'New-password-77'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'INVALID_RESET_CODE');

        $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $code, 'password' => 'New-password-77', 'password_confirmation' => 'New-password-77'])
            ->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($oldToken), 'A reset signs out every device.');
        $this->login('ahmed@softel.dz', 'New-password-77')->assertOk();
        $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $code, 'password' => 'Other-password-88', 'password_confirmation' => 'Other-password-88'])
            ->assertUnprocessable();
    }

    public function test_reset_codes_expire_and_unknown_addresses_reveal_nothing(): void
    {
        Mail::fake();
        $this->employee();

        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'nobody@softel.dz'])->assertOk();
        Mail::assertNothingSent();

        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'ahmed@softel.dz'])->assertOk();
        $code = Mail::sent(EmployeePasswordResetMail::class)->first()->code;

        $this->travel((int) config('crm.auth.reset_ttl_minutes') + 1)->minutes();
        $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $code, 'password' => 'New-password-77', 'password_confirmation' => 'New-password-77'])
            ->assertUnprocessable()->assertJsonPath('error_code', 'INVALID_RESET_CODE');
    }

    public function test_reset_code_is_locked_after_too_many_attempts(): void
    {
        Mail::fake();
        $this->employee();
        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'ahmed@softel.dz'])->assertOk();
        $code = Mail::sent(EmployeePasswordResetMail::class)->first()->code;
        $wrong = $code === '123456' ? '654321' : '123456';
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < (int) config('crm.auth.reset_max_attempts'); $i++) {
            $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $wrong, 'password' => 'New-password-77', 'password_confirmation' => 'New-password-77'])->assertUnprocessable();
        }

        $this->postJson(self::API.'/auth/reset-password', ['email' => 'ahmed@softel.dz', 'code' => $code, 'password' => 'New-password-77', 'password_confirmation' => 'New-password-77'])
            ->assertUnprocessable();
    }

    public function test_mail_delivery_failure_is_reported(): void
    {
        $this->employee();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'ahmed@softel.dz'])
            ->assertStatus(503)->assertJsonPath('error_code', 'MAIL_FAILED');
    }

    private function fakeGoogle(array $claims, bool $exchangeOk = true): void
    {
        config(['services.google.client_id' => 'desktop-client.apps.googleusercontent.com', 'services.google.client_secret' => 'test-secret']);

        Http::fake([
            'oauth2.googleapis.com/token' => $exchangeOk ? Http::response(['id_token' => 'header.payload.sig']) : Http::response(['error' => 'invalid_grant'], 400),
            'oauth2.googleapis.com/tokeninfo*' => Http::response($claims + [
                'aud' => 'desktop-client.apps.googleusercontent.com',
                'iss' => 'https://accounts.google.com',
                'exp' => (string) (now()->getTimestamp() + 600),
                'email_verified' => 'true',
                'sub' => 'google-sub-1',
            ]),
        ]);
    }

    private function googleLogin()
    {
        return $this->postJson(self::API.'/auth/google', [
            'code' => '4/abc', 'code_verifier' => str_repeat('v', 64), 'redirect_uri' => 'http://127.0.0.1:53123/callback', 'device_name' => 'PC-1',
        ]);
    }

    public function test_google_login_links_an_existing_employee(): void
    {
        $employee = $this->employee();
        $this->fakeGoogle(['email' => 'Ahmed@softel.dz']);

        $this->googleLogin()->assertOk()->assertJsonPath('data.employee.id', $employee->id);

        $this->assertSame('google-sub-1', $employee->fresh()->google_id);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/token') && $r['client_secret'] === 'test-secret' && $r['code_verifier'] === str_repeat('v', 64));
    }

    public function test_google_login_never_creates_accounts(): void
    {
        $this->fakeGoogle(['email' => 'stranger@gmail.com']);

        $this->googleLogin()->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_NOT_FOUND');
        $this->assertSame(1, Employee::query()->count(), 'Only the default test admin exists.');
    }

    public function test_google_tokens_for_another_client_or_unverified_email_are_rejected(): void
    {
        $this->employee();

        $this->fakeGoogle(['email' => 'ahmed@softel.dz', 'aud' => 'someone-elses-client']);
        $this->googleLogin()->assertUnauthorized()->assertJsonPath('error_code', 'GOOGLE_AUTH_FAILED');

        $this->fakeGoogle(['email' => 'ahmed@softel.dz', 'email_verified' => 'false']);
        $this->googleLogin()->assertUnauthorized();

        $this->fakeGoogle(['email' => 'ahmed@softel.dz'], exchangeOk: false);
        $this->googleLogin()->assertUnauthorized();
    }

    public function test_an_account_linked_to_another_google_identity_is_not_relinked(): void
    {
        $this->employee()->forceFill(['google_id' => 'other-sub'])->save();
        $this->fakeGoogle(['email' => 'ahmed@softel.dz']);

        $this->googleLogin()->assertForbidden()->assertJsonPath('error_code', 'GOOGLE_ACCOUNT_MISMATCH');
    }

    public function test_google_redirect_must_be_a_loopback_address(): void
    {
        $this->fakeGoogle(['email' => 'ahmed@softel.dz']);

        $this->postJson(self::API.'/auth/google', ['code' => 'x', 'code_verifier' => str_repeat('v', 64), 'redirect_uri' => 'https://evil.example/cb'])
            ->assertUnprocessable();
    }

    public function test_google_config_exposes_only_the_client_id(): void
    {
        config(['services.google.client_id' => 'desktop-client.apps.googleusercontent.com', 'services.google.client_secret' => 'test-secret']);

        $this->getJson(self::API.'/auth/google/config')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.client_id', 'desktop-client.apps.googleusercontent.com')
            ->assertDontSee('test-secret');
    }

    public function test_change_password_keeps_this_device_and_signs_out_the_others(): void
    {
        $this->employee();
        $first = $this->login()->json('data.token');
        $second = $this->login()->json('data.token');

        $this->forgetSignedInEmployee();
        $this->postJson(self::API.'/auth/change-password', ['current_password' => self::PASSWORD, 'password' => 'Brand-new-pass-9', 'password_confirmation' => 'Brand-new-pass-9'], $this->bearer($second))
            ->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($first));
        $this->assertNotNull(PersonalAccessToken::findToken($second));
    }

    public function test_the_network_allow_list_can_be_required_or_relaxed(): void
    {
        $this->employee();
        config(['crm.allowed_networks' => ['10.0.0.0/8'], 'crm.require_allowed_network' => true]);

        $this->login()->assertForbidden()->assertJsonPath('error_code', 'NETWORK_NOT_ALLOWED');

        config(['crm.require_allowed_network' => false]);
        $this->login()->assertOk();
    }

    public function test_a_guest_without_json_headers_still_gets_a_json_401(): void
    {
        $this->app['auth']->forgetGuards();

        $this->get('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'UNAUTHENTICATED');
    }
}
