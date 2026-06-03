<?php

namespace App\Filament\Resources\Users\Schemas;

use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

class UsersForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),

                        TextInput::make('password')
                            ->password()
                            ->revealable()
                            ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                            ->dehydrated(fn ($state) => filled($state))
                            ->hiddenOn('create')
                            ->helperText('Leave blank to keep the current password.')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Select::make('roles')
                            ->relationship('roles', 'name')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->columnSpanFull(),
                    ]),

                Section::make('WordPress sync credentials')
                    ->description('Required for the user\'s stories to be pushed to WordPress automatically. Leave blank if this user shouldn\'t sync.')
                    ->collapsible()
                    ->collapsed()
                    ->columns(2)
                    ->schema([
                        Placeholder::make('wp_sync_site')
                            ->label('Target WordPress site')
                            ->content(fn () => config('wordpress.sync.url') ?: 'Not configured — set WORDPRESS_SYNC_URL in .env')
                            ->columnSpanFull(),

                        // Show the imported WP login username (from the user
                        // import) as a hint. This is the single biggest source
                        // of 401 errors — people type their display name
                        // (e.g. "Rain_ShiNao") instead of the login username
                        // (e.g. "LegendaryBehemoth6634"). When wp_username is
                        // present, surface it prominently so the user knows
                        // exactly what to type into wp_sync_username below.
                        Placeholder::make('wp_username_hint')
                            ->label('Imported WP login username')
                            ->content(fn ($record) => $record?->wp_username
                                ? $record->wp_username . '  ← use this exact value below'
                                : 'No WP user linked — set the username below to whatever you log into WordPress with (NOT the display name).')
                            ->visible(fn ($record) => $record !== null)
                            ->columnSpanFull(),

                        TextInput::make('wp_sync_username')
                            ->label('WP login username')
                            ->autocomplete('off')
                            ->placeholder('your-wp-login-username (e.g. LegendaryBehemoth6634)')
                            ->helperText('This is the LOGIN username you use to sign in to WordPress (shown at the top of your WP profile page). NOT your display name or nickname — WordPress rejects display names with HTTP 401.')
                            ->maxLength(255)
                            // Inline "Test connection" button — pings
                            // /wp-json/wp/v2/users/me with the entered creds
                            // so you find out immediately if the username and
                            // app password actually authenticate, rather than
                            // discovering it later when a push fails.
                            ->suffixAction(self::testConnectionAction()),

                        TextInput::make('wp_sync_app_password')
                            ->label('WP Application Password')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->placeholder('xxxx xxxx xxxx xxxx')
                            ->helperText('Generate at WP admin → Users → Profile → Application Passwords. NOT your regular WP password. Leave blank to keep the existing value.')
                            // Don't overwrite an existing password with empty on edit.
                            ->dehydrated(fn ($state) => filled($state))
                            ->maxLength(255),
                    ]),

                // Google connection — only visible on EDIT (you can't connect
                // Google for a user that doesn't have a row yet). Shows
                // current connection state + a button that hands off to the
                // OAuth controller. Generated docs go into the connected
                // Google account's Drive.
                Section::make('Google account')
                    ->description('Connect a Google account to enable "Export to Google Doc" from the Story Crawler. Docs are created in this account\'s Drive.')
                    ->collapsible()
                    ->collapsed()
                    ->hiddenOn('create')
                    ->visible(fn ($record) => $record !== null && (int) $record->id === (int) auth()->id())
                    ->schema([
                        Placeholder::make('google_status')
                            ->label('Status')
                            ->content(fn ($record) => $record?->hasGoogleConnection()
                                ? 'Connected as ' . ($record->google_email ?: '(email not returned)')
                                : 'Not connected.')
                            ->columnSpanFull(),

                        Placeholder::make('google_actions')
                            ->hiddenLabel()
                            ->content(function ($record) {
                                if (! config('google.client_id')) {
                                    return new \Illuminate\Support\HtmlString(
                                        '<span class="text-amber-600 dark:text-amber-400">Google integration not configured. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env.</span>'
                                    );
                                }
                                if ($record?->hasGoogleConnection()) {
                                    return new \Illuminate\Support\HtmlString(
                                        '<form method="POST" action="' . route('google.disconnect') . '" style="display:inline">' .
                                        csrf_field() .
                                        '<button type="submit" class="fi-btn fi-btn-color-danger fi-btn-size-sm fi-btn-style-outlined" style="padding:0.4rem 0.75rem;border:1px solid #dc2626;color:#dc2626;border-radius:0.5rem;">Disconnect Google</button>' .
                                        '</form>'
                                    );
                                }
                                return new \Illuminate\Support\HtmlString(
                                    '<a href="' . route('google.redirect') . '" class="fi-btn fi-btn-color-primary fi-btn-size-sm" style="padding:0.4rem 0.75rem;background:#0ea5e9;color:white;border-radius:0.5rem;text-decoration:none;">Connect Google</a>'
                                );
                            })
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Inline action attached to the WP username field that pings
     * /wp-json/wp/v2/users/me with the credentials currently in the form.
     *
     * If both fields are filled and the creds authenticate → green toast with
     * the WP user id + roles, so the user knows immediately the values are
     * correct. If not → red toast with the actual WP error code.
     *
     * Saves the round-trip of saving → trying to push a story → debugging the
     * 401 → coming back here → trying different values.
     */
    protected static function testConnectionAction(): Action
    {
        return Action::make('testWpConnection')
            ->label('Test')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->action(function (array $arguments, $get, $record): void {
                $url = (string) config('wordpress.sync.url');
                $username = (string) $get('wp_sync_username');
                // App password is encrypted in DB; the form field is empty on
                // edit unless the user just typed a new one. Fall back to the
                // stored value (decrypted by the cast) for the test.
                $password = (string) $get('wp_sync_app_password')
                    ?: (string) ($record?->wp_sync_app_password ?? '');

                if ($url === '') {
                    Notification::make()
                        ->title('No WordPress URL configured')
                        ->body('Set WORDPRESS_SYNC_URL in .env first.')
                        ->danger()
                        ->send();
                    return;
                }

                if ($username === '' || $password === '') {
                    Notification::make()
                        ->title('Both fields required')
                        ->body('Enter a WP username AND Application Password before testing.')
                        ->warning()
                        ->send();
                    return;
                }

                $endpoint = rtrim($url, '/') . '/wp-json/wp/v2/users/me?context=edit';

                try {
                    $response = Http::acceptJson()
                        ->withBasicAuth($username, $password)
                        ->connectTimeout(5)
                        ->timeout(15)
                        ->get($endpoint);
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Could not reach WordPress')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                    return;
                }

                if ($response->successful()) {
                    $data = $response->json();
                    $wpId = $data['id'] ?? '?';
                    $wpName = $data['name'] ?? '?';
                    $roles = is_array($data['roles'] ?? null)
                        ? implode(', ', $data['roles'])
                        : '(roles not visible)';

                    Notification::make()
                        ->title('Connected successfully')
                        ->body(sprintf(
                            'Authenticated as WP user #%s (%s) with role(s): %s',
                            $wpId,
                            $wpName,
                            $roles,
                        ))
                        ->success()
                        ->send();
                    return;
                }

                $status = $response->status();
                $code = $response->json('code') ?: 'unknown';
                $hint = match (true) {
                    $status === 401 => 'WP didn\'t recognise these credentials. Check the LOGIN username (not display name) and that the Application Password is current.',
                    $status === 403 => 'Credentials accepted but the user lacks REST API access. Check the role.',
                    $status === 404 => 'REST endpoint not found. Is WordPress reachable at the configured URL?',
                    default => 'See WP error code below.',
                };

                Notification::make()
                    ->title("Connection failed (HTTP {$status})")
                    ->body("WP returned: {$code}. {$hint}")
                    ->danger()
                    ->send();
            });
    }
}
