<?php

return [
    /*
     |--------------------------------------------------------------------------
     | Google OAuth — for per-user Google Docs export
     |--------------------------------------------------------------------------
     |
     | Each admin connects their OWN Google account once via the OAuth flow at
     | /auth/google/redirect. We store the resulting refresh token on the user
     | row (encrypted) and use it to mint short-lived access tokens on demand.
     |
     | Setup checklist (see docs/google-cloud-setup.md):
     |   1. Create a project at https://console.cloud.google.com
     |   2. Enable the Google Docs API + Google Drive API
     |   3. Create an OAuth 2.0 Client ID (type: Web application)
     |   4. Add the redirect URI shown in `redirect_uri` below to the client
     |   5. Copy client id + secret into .env
     */

    'client_id'     => env('GOOGLE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CLIENT_SECRET'),

    // Where Google sends the user back after they authorise. MUST EXACTLY
    // match what's registered in the Google Cloud console — including the
    // protocol, host, and path. Mismatch = redirect_uri_mismatch error.
    'redirect_uri'  => env('GOOGLE_REDIRECT_URI', env('APP_URL') . '/auth/google/callback'),

    // Scopes requested at authorisation time. We ask for the MINIMUM needed:
    //   - drive.file: create / edit ONLY the files this app created. Cannot
    //     read or modify the user's existing Drive content. Less scary on
    //     the OAuth consent screen, and reduces our blast radius.
    //   - userinfo.email: so we can show "Connected as foo@gmail.com" in the
    //     UI without an extra lookup.
    'scopes' => [
        'https://www.googleapis.com/auth/drive.file',
        'https://www.googleapis.com/auth/userinfo.email',
        'openid',
    ],
];
