<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\EmployeeResource;
use App\Http\Responses\ApiResponse;
use App\Services\EmployeeAuthService;
use App\Services\GoogleIdentityVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/**
 * Employee sign-in for the desktop app. Public routes (login, Google,
 * password reset) are rate limited; the others need a valid token.
 */
class AuthController extends Controller
{
    /** Loopback redirect used by the desktop app for Google (RFC 8252). */
    private const LOOPBACK = '#^http://(127\.0\.0\.1|localhost):\d{2,5}(/[A-Za-z0-9/_-]*)?$#';

    public function __construct(private readonly EmployeeAuthService $auth) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->signedIn($this->auth->loginWithPassword($data['email'], $data['password'], $this->device($data)));
    }

    public function google(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2048'],
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
            'redirect_uri' => ['required', 'string', 'max:255', 'regex:'.self::LOOPBACK],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->signedIn($this->auth->loginWithGoogle($data['code'], $data['code_verifier'], $data['redirect_uri'], $this->device($data)));
    }

    /** Public: lets the app show or hide the Google button. The client id is not a secret. */
    public function googleConfig(GoogleIdentityVerifier $google): JsonResponse
    {
        return ApiResponse::success([
            'enabled' => $google->enabled(),
            'client_id' => $google->enabled() ? config('services.google.client_id') : null,
        ], 'Google sign-in configuration.');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:191']]);

        $this->auth->sendPasswordReset($data['email']);

        return ApiResponse::success(null, 'If this address belongs to an active CRM account, a reset code has been sent.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:191'],
            'code' => ['required', 'string', 'max:12'],
            'password' => ['required', 'string', 'confirmed', $this->passwordRule()],
        ]);

        $this->auth->resetPassword($data['email'], $data['code'], $data['password']);

        return ApiResponse::success(null, 'Your password has been changed. You can now sign in.');
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(new EmployeeResource($request->user()), 'Signed-in employee.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['nullable', 'string', 'max:200'],
            'password' => ['required', 'string', 'confirmed', $this->passwordRule()],
        ]);

        $this->auth->changePassword($request->user(), $data['current_password'] ?? null, $data['password']);

        return ApiResponse::success(null, 'Password changed. Your other devices have been signed out.');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user());

        return ApiResponse::success(null, 'Signed out.');
    }

    public static function passwordRule(): Password
    {
        return Password::min((int) config('crm.auth.password_min_length'))->letters()->numbers();
    }

    private function signedIn(array $result): JsonResponse
    {
        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => $result['expires_at'],
            'employee' => (new EmployeeResource($result['employee']))->full(),
        ], 'Signed in.');
    }

    private function device(array $data): string
    {
        $name = trim((string) ($data['device_name'] ?? ''));

        return $name !== '' ? $name : 'CRM Softel desktop';
    }
}
