<?php

namespace App\Services\Google;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Google OAuth 2.0 — authorisation code flow with refresh tokens.
 *
 * Raw HTTP, no SDK dependency. The Docs / Drive APIs we use later are equally
 * simple HTTP — keeping the whole integration dependency-free.
 *
 * Flow:
 *   1. authorizeUrl()      — builds the consent-screen URL with a CSRF state
 *   2. handleCallback()    — exchanges the code for tokens, persists on user
 *   3. accessTokenFor()    — returns a valid access token, refreshing if expired
 *   4. disconnect()        — wipes tokens (admin clicks "Disconnect Google")
 */
class GoogleOAuth
{
    protected const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
    protected const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    protected const USERINFO_ENDPOINT = 'https://www.googleapis.com/oauth2/v3/userinfo';
    protected const REVOKE_ENDPOINT = 'https://oauth2.googleapis.com/revoke';

    public function __construct(
        protected ?string $clientId = null,
        protected ?string $clientSecret = null,
        protected ?string $redirectUri = null,
        protected array $scopes = [],
    ) {
        $this->clientId     ??= (string) config('google.client_id');
        $this->clientSecret ??= (string) config('google.client_secret');
        $this->redirectUri  ??= (string) config('google.redirect_uri');
        $this->scopes        = $this->scopes ?: (array) config('google.scopes', []);
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    /**
     * Build the consent-screen URL. `state` is a CSRF token round-tripped
     * through Google and validated in the callback.
     *
     * `access_type=offline` + `prompt=consent` is what gets us a refresh
     * token. Without those, Google only returns a short-lived access token
     * and we lose access an hour later.
     */
    public function authorizeUrl(string $state, int $userId): string
    {
        return self::AUTH_ENDPOINT . '?' . http_build_query([
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri,
            'response_type' => 'code',
            'scope'         => implode(' ', $this->scopes),
            'access_type'   => 'offline',
            // Forces the consent screen even if the user has authorised
            // before — without this, returning users don't get a refresh
            // token on subsequent grants.
            'prompt'        => 'consent',
            'state'         => $state,
            // Lets us correlate the callback to the right local user even
            // if the session expired between redirect and return.
            'login_hint'    => '',
        ]);
    }

    /**
     * Exchange an authorisation code for tokens, look up the Google account
     * email, and persist everything on the local User row.
     *
     * @throws RuntimeException on any Google error
     */
    public function handleCallback(string $code, User $user): User
    {
        $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
            'code'          => $code,
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri'  => $this->redirectUri,
            'grant_type'    => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Google token exchange failed: ' . Str::limit($response->body(), 200),
            );
        }

        $data = $response->json();
        $accessToken  = (string) ($data['access_token'] ?? '');
        $refreshToken = (string) ($data['refresh_token'] ?? '');
        $expiresIn    = (int) ($data['expires_in'] ?? 3600);

        if ($accessToken === '' || $refreshToken === '') {
            throw new RuntimeException(
                'Google did not return both an access token AND a refresh token. ' .
                'This usually means the user already authorised this app — revoke ' .
                'access at https://myaccount.google.com/permissions and retry.',
            );
        }

        // Look up which Google account this is. The userinfo endpoint uses
        // the access token directly — no separate API key.
        $email = null;
        $infoResponse = Http::withToken($accessToken)->get(self::USERINFO_ENDPOINT);
        if ($infoResponse->successful()) {
            $email = (string) ($infoResponse->json('email') ?? '');
        }

        $user->forceFill([
            'google_access_token'      => $accessToken,
            'google_refresh_token'     => $refreshToken,
            'google_token_expires_at'  => now()->addSeconds($expiresIn - 60), // 60s safety margin
            'google_email'             => $email ?: null,
        ])->saveQuietly();

        return $user;
    }

    /**
     * Return a valid access token for the user. If the cached one is expired
     * (or about to be), refreshes it transparently using the stored refresh
     * token. Throws if the user has no Google connection yet.
     */
    public function accessTokenFor(User $user): string
    {
        if (! $user->hasGoogleConnection()) {
            throw new RuntimeException(
                'User has not connected a Google account. Connect at /admin/users → edit → "Connect Google".',
            );
        }

        // Still valid for at least another 60 seconds? Use as-is.
        if ($user->google_access_token
            && $user->google_token_expires_at
            && $user->google_token_expires_at->isFuture()
        ) {
            return (string) $user->google_access_token;
        }

        // Refresh.
        $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $user->google_refresh_token,
            'grant_type'    => 'refresh_token',
        ]);

        if (! $response->successful()) {
            $body = $response->body();
            // 400 invalid_grant means the refresh token is no longer valid
            // (user revoked, password change, etc.). Wipe locally so we
            // don't keep retrying a dead token.
            if (str_contains($body, 'invalid_grant')) {
                $this->disconnect($user);
                throw new RuntimeException(
                    'Google refresh token is no longer valid. The user must reconnect their Google account.',
                );
            }
            throw new RuntimeException('Google token refresh failed: ' . Str::limit($body, 200));
        }

        $data = $response->json();
        $accessToken = (string) ($data['access_token'] ?? '');
        $expiresIn   = (int) ($data['expires_in'] ?? 3600);

        if ($accessToken === '') {
            throw new RuntimeException('Google returned an empty access token on refresh.');
        }

        $user->forceFill([
            'google_access_token'     => $accessToken,
            'google_token_expires_at' => now()->addSeconds($expiresIn - 60),
        ])->saveQuietly();

        return $accessToken;
    }

    /**
     * Wipe the user's Google credentials locally. Best-effort revokes the
     * refresh token on Google's side too so it can't be reused if leaked.
     */
    public function disconnect(User $user): void
    {
        if ($user->google_refresh_token) {
            // Fire-and-forget — even if Google's revoke endpoint is down,
            // we still want the local state cleared.
            try {
                Http::asForm()->post(self::REVOKE_ENDPOINT, [
                    'token' => $user->google_refresh_token,
                ]);
            } catch (\Throwable) {
                // ignore
            }
        }

        $user->forceFill([
            'google_access_token'     => null,
            'google_refresh_token'    => null,
            'google_token_expires_at' => null,
            'google_email'            => null,
        ])->saveQuietly();
    }
}
