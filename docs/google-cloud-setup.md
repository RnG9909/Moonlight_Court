# Google Cloud setup for the Story Crawler module

The **Tools → Story Crawler** module can export crawled story synopses straight into a user's Google Docs. Each admin connects their own Google account once via OAuth; subsequent exports happen silently using a stored refresh token.

This document walks through the one-time Google Cloud Console setup needed before any admin can connect their account.

## What you'll create

1. A Google Cloud **project** (free, ~30 seconds)
2. Two **APIs enabled** on it: Google Docs API + Google Drive API
3. One **OAuth 2.0 Client ID** (Web application type)
4. Two values pasted into your `.env`: `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`

Total time: ~10 minutes.

## Step 1 — Create the project

1. Go to <https://console.cloud.google.com>
2. Top bar → click the project selector → **NEW PROJECT**
3. Project name: `Moonlight Court` (or any name)
4. Click **Create**, wait ~10 seconds, then make sure the new project is selected in the top bar

## Step 2 — Enable the APIs

For each of the two APIs below:

1. Top-left burger menu → **APIs & Services** → **Library**
2. Search the API name → click the result → click **Enable**

The two APIs to enable:

| API | Why |
|---|---|
| **Google Docs API** | Create + edit the actual Doc content |
| **Google Drive API** | Required as a transitive permission of the `drive.file` scope |

You should see "API enabled" on both. If you skip either, exports will fail with a 403 from Google.

## Step 3 — Configure the OAuth consent screen

Before you can create an OAuth client, Google requires the consent screen ("This app wants to access your Google Account...") to be configured.

1. Left menu → **APIs & Services** → **OAuth consent screen**
2. User Type:
   - **External** if any admin uses a personal `@gmail.com` account → continue and click **Create**
   - **Internal** if your entire team uses a Google Workspace organization → continue and click **Create**
3. **App information**:
   - **App name**: `Moonlight Court`
   - **User support email**: your email
   - **App logo**: optional
4. **Developer contact information**: your email
5. **Save and Continue**
6. **Scopes** page → click **Add or Remove Scopes** → search for and check:
   - `https://www.googleapis.com/auth/drive.file` — Create / edit only files this app made
   - `https://www.googleapis.com/auth/userinfo.email` — Read user's email for display
   - `openid`
7. **Update** → **Save and Continue**
8. **Test users** page (External only):
   - Add the Gmail addresses of every admin who'll be using the export feature. While the app is in "Testing" mode, only listed test users can authorize. Maximum 100 testers.
   - **Save and Continue**

You don't need to publish the app — for internal-team use, leaving it in Testing mode is fine and avoids Google's app verification process.

## Step 4 — Create the OAuth 2.0 Client ID

1. Left menu → **APIs & Services** → **Credentials**
2. Top bar → **+ Create Credentials** → **OAuth client ID**
3. Application type: **Web application**
4. Name: `Moonlight Court Web Client` (any name)
5. **Authorized redirect URIs** → **+ Add URI** → paste your **exact** redirect URI:
   - Local development: `https://mlc-admin-panel.test/auth/google/callback`
   - Production: `https://your-prod-domain.com/auth/google/callback`
   - You can add both — Google allows multiple redirect URIs on one client
6. Click **Create**

A dialog appears showing your **Client ID** and **Client Secret**. Copy both.

## Step 5 — Paste into `.env`

```dotenv
GOOGLE_CLIENT_ID=123456789012-abc...apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=GOCSPX-...
GOOGLE_REDIRECT_URI=https://mlc-admin-panel.test/auth/google/callback
```

If `GOOGLE_REDIRECT_URI` is blank, the app falls back to `{APP_URL}/auth/google/callback` — so as long as `APP_URL` is correct, you can leave the redirect URI blank locally.

After editing `.env`, clear config cache so the new values take effect:

```bash
php artisan config:clear
```

## Step 6 — Connect an admin's Google account

1. Log into the admin panel
2. Go to **Users → (yourself) → Edit**
3. Scroll to **Google account** section → click **Connect Google**
4. Google's consent screen appears → choose your Google account → review the scopes → **Allow**
5. You're bounced back to your user edit page with **"Connected as your-email@gmail.com"** showing

That's the user side complete. Now you can use **Export to Google Doc** on any crawled story.

## Troubleshooting

| Symptom | Fix |
|---|---|
| `redirect_uri_mismatch` error after clicking Connect | The redirect URI in `.env` doesn't match what's registered in the Google Cloud OAuth client. Compare exactly — protocol, host, port, path. Add the missing variant in Google Cloud → Credentials → your OAuth client → Authorized redirect URIs |
| `access_denied` after pressing Allow | You're not on the OAuth consent screen's Test Users list (External + Testing mode). Add your email under OAuth consent screen → Test Users |
| `Google did not return both an access token AND a refresh token` | The user previously authorised this app and Google is now suppressing the refresh token. Have them visit https://myaccount.google.com/permissions → find Moonlight Court → Remove access → try again |
| Export fails with HTTP 403 / `PERMISSION_DENIED` | Either Docs API or Drive API isn't enabled on the project. Go back to Step 2 |
| Refresh fails with `invalid_grant` after working for a while | User changed their Google password, revoked access, or hasn't used the app in 6 months (Google expires refresh tokens for testing-mode apps after 7 days; production-status apps never expire). Have them disconnect + reconnect |

## Production considerations

While the app is in **Testing** mode in the Google Cloud Console:

- Only Test Users (max 100) can authorise
- Refresh tokens **expire after 7 days** of disuse — users will need to reconnect periodically
- The consent screen shows a "This app isn't verified" warning that users must click through

To remove all three limits:

1. OAuth consent screen → **Publishing status** → **Publish App**
2. Submit for verification (only required if you use sensitive scopes — `drive.file` does NOT require verification, so you can usually skip this)
3. Once published-without-verification, refresh tokens are long-lived and any Google user can connect

For your internal-team use case, staying in Testing mode is usually fine. Just add new admins as Test Users when they join.

## Scopes used and why

The app requests the **minimum necessary** scopes:

| Scope | What it allows | What it does NOT allow |
|---|---|---|
| `drive.file` | Create + read + edit files THIS APP created | Reading user's other Drive files |
| `userinfo.email` | Read user's email for display in the UI | Reading user's name, photo, or other profile fields |
| `openid` | Identifying the user (part of standard OAuth) | Anything beyond identification |

If a user removes access at https://myaccount.google.com/permissions, the docs ALREADY created remain in their Drive (they own them) — Google just stops issuing fresh access tokens to us. Disconnecting in the admin panel is a clean way for the user to revoke our access.

## Security notes

- Both `google_access_token` and `google_refresh_token` are stored **encrypted at rest** via Laravel's `encrypted` cast. A leaked DB row alone can't be used to call Google APIs.
- The redirect URI is validated server-side via a CSRF state token; a leaked Client ID cannot be used to phish admins via a forged consent screen.
- The `drive.file` scope makes a stolen refresh token strictly less dangerous: even with it, an attacker can only see / modify files this app created — not the user's broader Drive.
