<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Google\GoogleOAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Google OAuth callback flow for connecting the LOGGED-IN admin's account.
 *
 * Both routes are auth-gated (web + auth middleware). The redirect generates
 * a CSRF state stored in the session; the callback validates it before
 * trusting the incoming code.
 */
class GoogleOAuthController extends Controller
{
    public function __construct(protected GoogleOAuth $oauth)
    {
    }

    /**
     * Start the OAuth flow. Generates a state token, stashes it in session,
     * sends the user off to Google's consent screen.
     */
    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->oauth->isConfigured()) {
            return redirect('/admin/users')->withErrors([
                'google' => 'Google integration is not configured. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env.',
            ]);
        }

        $state = Str::random(40);
        $request->session()->put('google_oauth_state', $state);

        return redirect()->away(
            $this->oauth->authorizeUrl($state, (int) Auth::id()),
        );
    }

    /**
     * Google's redirect back. Validates state, exchanges code for tokens,
     * stores them on the current user.
     *
     * Three failure modes handled:
     *   - User clicked "Cancel" on consent → `?error=access_denied`
     *   - State mismatch (CSRF) → 419 redirect with notification
     *   - Token exchange failed → redirect with error message
     */
    public function callback(Request $request): RedirectResponse
    {
        $userEditUrl = '/admin/users/' . Auth::id() . '/edit';

        if ($request->filled('error')) {
            return redirect($userEditUrl)->withErrors([
                'google' => 'Google connection cancelled: ' . $request->string('error'),
            ]);
        }

        $sessionState = $request->session()->pull('google_oauth_state');
        $returnedState = (string) $request->query('state');

        if (! $sessionState || ! hash_equals((string) $sessionState, $returnedState)) {
            return redirect($userEditUrl)->withErrors([
                'google' => 'OAuth state mismatch. Try again from the Connect Google button.',
            ]);
        }

        $code = (string) $request->query('code');
        if ($code === '') {
            return redirect($userEditUrl)->withErrors([
                'google' => 'Google did not return an authorisation code.',
            ]);
        }

        try {
            $this->oauth->handleCallback($code, $request->user());
        } catch (\Throwable $e) {
            return redirect($userEditUrl)->withErrors([
                'google' => 'Could not complete Google connection: ' . $e->getMessage(),
            ]);
        }

        return redirect($userEditUrl)->with('status', 'google-connected');
    }

    /**
     * Manual disconnect — wipes local tokens and best-effort revokes on
     * Google's side. Called from the user edit form.
     */
    public function disconnect(Request $request): RedirectResponse
    {
        $this->oauth->disconnect($request->user());

        return redirect('/admin/users/' . Auth::id() . '/edit')
            ->with('status', 'google-disconnected');
    }
}
