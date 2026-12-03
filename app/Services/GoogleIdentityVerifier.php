<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Sign-In for the desktop app (OAuth 2.0 authorization code + PKCE,
 * loopback redirect). The app never sees the client secret and its claims
 * about the user are never trusted: this server exchanges the code with
 * Google and then validates the returned ID token (audience, issuer, expiry,
 * verified e-mail) through Google's tokeninfo endpoint.
 */
class GoogleIdentityVerifier
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * @return array{sub: string, email: string, name: string}
     */
    public function verifyAuthorizationCode(string $code, string $codeVerifier, string $redirectUri): array
    {
        if (! $this->enabled()) {
            throw new BusinessRuleException('Google sign-in is not configured on the server.', 'GOOGLE_NOT_CONFIGURED', [], 503);
        }

        try {
            $tokens = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
                'code' => $code,
                'code_verifier' => $codeVerifier,
                'redirect_uri' => $redirectUri,
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'grant_type' => 'authorization_code',
            ]);
        } catch (ConnectionException) {
            throw new BusinessRuleException('Google could not be reached. Please try again.', 'GOOGLE_UNAVAILABLE', [], 503);
        }

        $idToken = $tokens->successful() ? $tokens->json('id_token') : null;

        if (! is_string($idToken) || $idToken === '') {
            Log::notice('Google code exchange refused', ['status' => $tokens->status(), 'error' => $tokens->json('error')]);

            throw $this->failed();
        }

        return $this->verifyIdToken($idToken);
    }

    /**
     * @return array{sub: string, email: string, name: string}
     */
    public function verifyIdToken(string $idToken): array
    {
        try {
            $response = Http::timeout(15)->get(self::TOKENINFO_URL, ['id_token' => $idToken]);
        } catch (ConnectionException) {
            throw new BusinessRuleException('Google could not be reached. Please try again.', 'GOOGLE_UNAVAILABLE', [], 503);
        }

        $claims = $response->successful() ? (array) $response->json() : [];

        $valid = ($claims['aud'] ?? null) === config('services.google.client_id')
            && in_array($claims['iss'] ?? null, self::ISSUERS, true)
            && (int) ($claims['exp'] ?? 0) > now()->getTimestamp()
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            && filled($claims['sub'] ?? null)
            && filled($claims['email'] ?? null);

        if (! $valid) {
            throw $this->failed();
        }

        return [
            'sub' => (string) $claims['sub'],
            'email' => mb_strtolower((string) $claims['email']),
            'name' => (string) ($claims['name'] ?? ''),
        ];
    }

    private function failed(): BusinessRuleException
    {
        return new BusinessRuleException('Google sign-in failed. Please try again.', 'GOOGLE_AUTH_FAILED', [], 401);
    }
}
