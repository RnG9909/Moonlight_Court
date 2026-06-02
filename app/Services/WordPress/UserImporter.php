<?php

namespace App\Services\WordPress;

use App\Mail\WelcomeUserMail;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Imports WordPress users via the WP REST API (/wp-json/wp/v2/users).
 *
 * IMPORTANT — password handling:
 *   WordPress's REST API never exposes user_pass under any auth context (by
 *   core security design). This importer therefore generates a strong random
 *   password locally for each imported user and sets password_changed_at to
 *   NULL so the existing ForcePasswordChange middleware forces them through
 *   the change-password page on first login. By default a welcome email is
 *   sent with the new credentials.
 *
 * "First import" truncate behavior:
 *   When the local users table contains no rows with wordpress_id (i.e. no
 *   user has ever been imported), the service considers it a fresh import
 *   and truncates the users table first. Once at least one user with a
 *   wordpress_id exists, subsequent runs are deduped (existing matches are
 *   skipped) without truncation.
 *
 * Usage:
 *   $result = (new UserImporter('https://example.com', 'admin', 'XXXX XXXX XXXX'))
 *       ->maxUsers(100)
 *       ->sendWelcomeEmail(true)
 *       ->dryRun(false)
 *       ->run();
 */
class UserImporter
{
    protected string $baseUrl;

    protected ?string $username = null;

    protected ?string $appPassword = null;

    protected int $maxUsers = 100;

    protected int $perPage = 50;

    protected bool $dryRun = false;

    protected bool $sendWelcomeEmail = true;

    protected bool $allowTruncate = false;

    protected bool $forceTruncate = false;

    protected array $previews = [];

    /**
     * Tracks role/permission work done during this run.
     */
    protected array $roleStats = [
        'roles_created' => 0,
        'role_assignments' => 0,
        'permissions_synced' => 0,
    ];

    /**
     * Cache so we don't re-create / re-permission the same role multiple times.
     * Shape: $roleCache[$wpRoleSlug] = local Spatie Role name.
     */
    protected array $roleCache = [];

    /**
     * Maps a WordPress role slug → local Spatie role name and the Shield
     * permissions that should be granted to it (only on first creation;
     * existing roles are left alone so admin tweaks aren't clobbered).
     *
     * 'permissions' may be:
     *   - the string '*'  → all currently-known Shield permissions
     *   - an array         → exact permission names
     *
     * Unknown WP roles (e.g. custom Fictioneer roles) get auto-created with
     * NO permissions and a stats marker so the admin can review them.
     */
    protected array $roleMap = [
        'administrator' => [
            'name' => 'super_admin',
            'permissions' => '*',  // Shield's super_admin gate bypass handles this automatically
        ],
        'editor' => [
            'name' => 'editor',
            'permissions' => [
                'ViewAny:Story', 'View:Story', 'Create:Story', 'Update:Story', 'Delete:Story',
                'ViewAny:StoryMeta', 'View:StoryMeta', 'Create:StoryMeta', 'Update:StoryMeta', 'Delete:StoryMeta',
                'ViewAny:Category', 'View:Category', 'Create:Category', 'Update:Category', 'Delete:Category',
                'ViewAny:Tag', 'View:Tag', 'Create:Tag', 'Update:Tag', 'Delete:Tag',
                'ViewAny:Genre', 'View:Genre', 'Create:Genre', 'Update:Genre', 'Delete:Genre',
                'ViewAny:User', 'View:User',
            ],
        ],
        'author' => [
            'name' => 'author',
            'permissions' => [
                'ViewAny:Story', 'View:Story', 'Create:Story', 'Update:Story',
                'ViewAny:StoryMeta', 'View:StoryMeta', 'Create:StoryMeta', 'Update:StoryMeta',
                'ViewAny:Category', 'View:Category',
                'ViewAny:Tag', 'View:Tag',
                'ViewAny:Genre', 'View:Genre',
            ],
        ],
        'contributor' => [
            'name' => 'contributor',
            'permissions' => [
                'ViewAny:Story', 'View:Story', 'Create:Story', 'Update:Story',
                'ViewAny:Category', 'View:Category',
                'ViewAny:Genre', 'View:Genre',
            ],
        ],
        // 'subscriber' is intentionally NOT in this map — subscribers are
        // imported into the separate Subscribers module instead. Users with
        // ONLY the subscriber role are skipped by importUser() below.
    ];

    /**
     * WP roles that mark a user as a passive audience member rather than a
     * panel user. Users whose ONLY role is in this list are not imported.
     */
    protected array $audienceRoles = ['subscriber'];

    public function __construct(string $baseUrl, ?string $username = null, ?string $appPassword = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->appPassword = $appPassword;
    }

    public function maxUsers(int $n): static
    {
        $this->maxUsers = max(1, $n);

        return $this;
    }

    public function dryRun(bool $on = true): static
    {
        $this->dryRun = $on;

        return $this;
    }

    public function sendWelcomeEmail(bool $on = true): static
    {
        $this->sendWelcomeEmail = $on;

        return $this;
    }

    /**
     * When true, the importer is *allowed* to truncate the users table — but
     * only on a truly fresh install (no users exist locally). The UI page
     * passes false so a truncate can never happen via the admin panel.
     */
    public function allowTruncate(bool $on = true): static
    {
        $this->allowTruncate = $on;

        return $this;
    }

    /**
     * Force-truncate even when users already exist locally. Destructive —
     * only set this when the caller explicitly opted in (e.g. an artisan
     * --truncate flag). The UI should never call this.
     */
    public function forceTruncate(bool $on = true): static
    {
        $this->forceTruncate = $on;

        return $this;
    }

    public function run(): array
    {
        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $emailed = 0;
        $emailFailed = 0;
        $errors = [];

        // Fail fast on common URL problems before we kick off the loop.
        if ($preflightError = $this->preflightCheck()) {
            return $this->shortCircuit($preflightError);
        }

        // Truncate semantics:
        //   - dry-run: never truncate (preview only)
        //   - forceTruncate(true): wipe regardless of existing data (CLI --truncate flag)
        //   - allowTruncate(true) AND zero users exist: auto-truncate on a truly empty install
        //   - otherwise: never truncate. Manually-created accounts are preserved.
        $localUserCount = User::count();
        $isFirstImport = $localUserCount === 0;
        $didTruncate = false;

        if (! $this->dryRun) {
            if ($this->forceTruncate) {
                $didTruncate = $this->truncateUsersTable();
            } elseif ($this->allowTruncate && $isFirstImport) {
                $didTruncate = $this->truncateUsersTable();
            }
        }

        $page = 1;

        // context=edit returns the private fields (email, username, roles, etc.)
        // but requires the authenticated user to have edit_users capability.
        // We start by asking for it when authenticated, and fall back below if WP
        // refuses (low-privilege account or unexpected role configuration).
        $useEditContext = $this->isAuthenticated();

        while ($imported + $skipped + $failed < $this->maxUsers) {
            try {
                $query = [
                    'per_page' => min($this->perPage, $this->maxUsers - ($imported + $skipped + $failed)),
                    'page' => $page,
                    '_fields' => 'id,name,slug,description,username,email,first_name,last_name,roles,registered_date,nickname,url',
                ];

                if ($useEditContext) {
                    $query['context'] = 'edit';
                }

                $response = $this->client()
                    ->get($this->baseUrl . '/wp-json/wp/v2/users', $query);

                // If the account doesn't actually have edit_users (or we tried
                // context=edit anonymously), WP returns 401 rest_forbidden_context.
                // Downgrade by dropping context=edit and retry — we'll get only
                // public fields, but the import won't crash.
                if ($response->status() === 401 && $useEditContext) {
                    $body = (string) $response->body();
                    if (str_contains($body, 'rest_forbidden_context')) {
                        $errors[] = 'Auth lacks edit_users capability — falling back to public fields (no real emails/usernames/roles).';
                        $useEditContext = false;
                        unset($query['context']);
                        $response = $this->client()
                            ->get($this->baseUrl . '/wp-json/wp/v2/users', $query);
                    }
                }

                if (! $response->successful()) {
                    $errors[] = "Page {$page}: HTTP {$response->status()} — " . Str::limit((string) $response->body(), 300);
                    break;
                }

                $users = $response->json();
                if (empty($users) || ! is_array($users)) {
                    break;
                }

                foreach ($users as $wpUser) {
                    if ($imported + $skipped + $failed >= $this->maxUsers) {
                        break 2;
                    }

                    try {
                        [$result, $emailResult] = $this->importUser($wpUser);

                        match ($result) {
                            'imported' => $imported++,
                            'skipped' => $skipped++,
                        };

                        if ($emailResult === 'sent') {
                            $emailed++;
                        } elseif ($emailResult === 'failed') {
                            $emailFailed++;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = sprintf('WP user #%s: %s', $wpUser['id'] ?? '?', $e->getMessage());
                        Log::error('WP user import failed', [
                            'wp_id' => $wpUser['id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $totalPages = (int) $response->header('X-WP-TotalPages');
                if ($totalPages > 0 && $page >= $totalPages) {
                    break;
                }
                $page++;

            } catch (\Throwable $e) {
                $errors[] = 'Fetch error: ' . $e->getMessage();
                Log::error('WP user fetch failed', ['error' => $e->getMessage()]);
                break;
            }
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'emailed' => $emailed,
            'email_failed' => $emailFailed,
            'is_first_import' => $isFirstImport,
            'truncated' => $didTruncate,
            'dry_run' => $this->dryRun,
            'authenticated' => $this->isAuthenticated(),
            // True only when context=edit actually worked — i.e. we're seeing real emails/roles.
            'has_edit_context' => $useEditContext,
            'role_stats' => $this->roleStats,
            'errors' => $errors,
            'previews' => $this->previews,
        ];
    }

    /**
     * Transforms one WP user row into a local User.
     * Returns [status, emailStatus] tuple where status is 'imported' or 'skipped'.
     */
    protected function importUser(array $wpUser): array
    {
        $wpId = (int) ($wpUser['id'] ?? 0);
        if ($wpId === 0) {
            throw new \RuntimeException('Missing WP user id.');
        }

        // Anonymous calls don't return email — fall back to a placeholder so we
        // can still create the local row. Users will see a notice to update
        // their email after first login.
        $wpEmail = trim((string) ($wpUser['email'] ?? ''));
        if ($wpEmail === '') {
            $wpEmail = $this->placeholderEmail($wpUser);
        }
        $wpEmail = strtolower($wpEmail);

        // Dedupe: skip if either the WP source+id has already been imported,
        // OR the email already exists locally (could be a manually-created
        // matching account we don't want to clobber).
        $existing = User::where(function ($q) use ($wpId) {
            $q->where('wordpress_source', $this->baseUrl)->where('wordpress_id', $wpId);
        })->orWhere('email', $wpEmail)->first();

        $name = $this->preferredDisplayName($wpUser);
        $wpRoles = (array) ($wpUser['roles'] ?? []);

        // Skip users whose ONLY role is audience-level (e.g. subscriber).
        // These belong in the Subscribers module, not the Users table.
        // Anyone with ANY non-audience role still gets imported.
        if (! empty($wpRoles) && empty(array_diff($wpRoles, $this->audienceRoles))) {
            return ['skipped', null];
        }

        if ($this->dryRun) {
            $this->previews[] = [
                'wp_id' => $wpId,
                'name' => $name,
                'username' => $wpUser['username'] ?? $wpUser['slug'] ?? null,
                'email' => $wpEmail,
                'roles' => $wpRoles,
                'local_roles' => $this->planLocalRoles($wpRoles),
                'would' => $existing ? 'skip (already exists)' : 'create',
            ];

            return [$existing ? 'skipped' : 'imported', null];
        }

        if ($existing) {
            return ['skipped', null];
        }

        $plainPassword = Str::password(
            length: 16,
            letters: true,
            numbers: true,
            symbols: true,
            spaces: false,
        );

        $user = User::create([
            'name' => $name,
            'email' => $wpEmail,
            'password' => Hash::make($plainPassword),
            'password_changed_at' => null,  // force first-login change
            'wordpress_source' => $this->baseUrl,
            'wordpress_id' => $wpId,
            'wp_username' => $wpUser['username'] ?? $wpUser['slug'] ?? null,
            'wp_slug' => $wpUser['slug'] ?? null,
            'wp_description' => $wpUser['description'] ?? null,
        ]);

        $this->assignLocalRoles($user, $wpRoles);

        $emailResult = null;
        if ($this->sendWelcomeEmail && ! $this->looksLikePlaceholderEmail($user->email)) {
            $emailResult = $this->dispatchWelcomeEmail($user, $plainPassword);
        }

        return ['imported', $emailResult];
    }

    /**
     * Returns the local Spatie role names that *would* be created/assigned for
     * the given WP role slugs. Used for the dry-run preview only — does not
     * actually create roles or assign them.
     */
    protected function planLocalRoles(array $wpRoles): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (string $wpRole) => $this->roleMap[$wpRole]['name'] ?? $wpRole,
            $wpRoles,
        ))));
    }

    /**
     * Materialises each mapped local role (firstOrCreate + permission sync on
     * first creation), then assigns them to the user.
     */
    protected function assignLocalRoles(User $user, array $wpRoles): void
    {
        if (empty($wpRoles)) {
            return;
        }

        $localRoleNames = [];

        foreach ($wpRoles as $wpRole) {
            $wpRole = (string) $wpRole;
            if ($wpRole === '') {
                continue;
            }

            // Cached this run?
            if (isset($this->roleCache[$wpRole])) {
                $localRoleNames[] = $this->roleCache[$wpRole];
                continue;
            }

            $mapping = $this->roleMap[$wpRole] ?? null;
            $localName = $mapping['name'] ?? $wpRole;

            $existing = Role::where('name', $localName)->where('guard_name', 'web')->first();
            if (! $existing) {
                $existing = Role::create(['name' => $localName, 'guard_name' => 'web']);
                $this->roleStats['roles_created']++;

                // Only sync permissions on first creation — existing roles
                // are left alone so admin tweaks aren't clobbered on re-import.
                $this->syncPermissionsForRole($existing, $mapping);
            }

            $this->roleCache[$wpRole] = $localName;
            $localRoleNames[] = $localName;
        }

        if (! empty($localRoleNames)) {
            $user->syncRoles(array_unique($localRoleNames));
            $this->roleStats['role_assignments']++;
        }
    }

    /**
     * Grants permissions to a newly-created role according to its mapping.
     * '*' means "all currently-known Shield permissions" (typically used for
     * super_admin, though Shield's gate bypass already covers that).
     */
    protected function syncPermissionsForRole(Role $role, ?array $mapping): void
    {
        if (! $mapping || ! isset($mapping['permissions'])) {
            return;
        }

        $permissionNames = $mapping['permissions'] === '*'
            ? Permission::where('guard_name', 'web')->pluck('name')->all()
            : (array) $mapping['permissions'];

        if (empty($permissionNames)) {
            return;
        }

        // Only assign permissions that actually exist locally — silently skip
        // unknown ones (e.g. if Shield hasn't been generated for a resource yet).
        $existingPermissions = Permission::where('guard_name', 'web')
            ->whereIn('name', $permissionNames)
            ->pluck('name')
            ->all();

        if (empty($existingPermissions)) {
            return;
        }

        $role->syncPermissions($existingPermissions);
        $this->roleStats['permissions_synced'] += count($existingPermissions);
    }

    /**
     * Returns 'sent' on dispatch, 'failed' on exception, or null when skipped.
     */
    protected function dispatchWelcomeEmail(User $user, string $plainPassword): string
    {
        try {
            Mail::to($user->email)->send(new WelcomeUserMail($user, $plainPassword));

            return 'sent';
        } catch (\Throwable $e) {
            Log::error('WP user welcome email failed', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);

            return 'failed';
        }
    }

    /**
     * Picks the best name to show. WP's "name" is usually the display name,
     * but we fall back through first/last/nickname/username/slug if missing.
     */
    protected function preferredDisplayName(array $wpUser): string
    {
        $candidates = [
            $wpUser['name'] ?? null,
            trim(($wpUser['first_name'] ?? '') . ' ' . ($wpUser['last_name'] ?? '')),
            $wpUser['nickname'] ?? null,
            $wpUser['username'] ?? null,
            $wpUser['slug'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $this->decodeHtmlText($candidate);
            }
        }

        return 'Unknown';
    }

    /**
     * Truncates the users table (and any FK-dependent pivots) before a fresh
     * import. Returns true if it actually ran.
     *
     * Foreign keys touching users are gracefully handled: we null out
     * authoring/audit columns and detach role assignments, then truncate.
     */
    protected function truncateUsersTable(): bool
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        try {
            // Detach role/permission assignments tied to users
            DB::table('model_has_roles')->where('model_type', User::class)->delete();
            DB::table('model_has_permissions')->where('model_type', User::class)->delete();

            // Nullify FK columns that reference users so the truncate doesn't fail
            foreach ([
                'stories' => ['author_id', 'created_by', 'updated_by', 'deleted_by'],
                'story_metas' => ['created_by', 'updated_by', 'deleted_by'],
                'statuses' => ['created_by', 'updated_by', 'deleted_by'],
                'visibilities' => ['created_by', 'updated_by', 'deleted_by'],
                'categories' => ['created_by', 'updated_by', 'deleted_by'],
                'tags' => ['created_by', 'updated_by', 'deleted_by'],
                'genres' => ['created_by', 'updated_by', 'deleted_by'],
            ] as $table => $columns) {
                if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                    continue;
                }
                foreach ($columns as $column) {
                    if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                        DB::table($table)->update([$column => null]);
                    }
                }
            }

            DB::table('users')->truncate();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }

        return true;
    }

    protected function placeholderEmail(array $wpUser): string
    {
        $local = (string) ($wpUser['username'] ?? $wpUser['slug'] ?? ('wpuser-' . ($wpUser['id'] ?? 'unknown')));
        $local = preg_replace('/[^a-z0-9._-]/i', '', $local) ?: ('wpuser-' . $wpUser['id'] ?? 'unknown');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'imported.local';

        return strtolower($local . '@' . $host);
    }

    protected function looksLikePlaceholderEmail(?string $email): bool
    {
        if (! $email) {
            return true;
        }

        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        return $host !== null && str_ends_with($email, '@' . $host);
    }

    protected function decodeHtmlText(string $value): string
    {
        return trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    protected function client(): PendingRequest
    {
        // Aggressive timeouts so a slow/unreachable WP doesn't hang the admin
        // request long enough to hit nginx's 60s gateway timeout. Worst-case
        // total per HTTP call: connect(5s) + total(15s) × (1 + 1 retry) = ~30s
        // — well within nginx 60s. For larger imports use the artisan command,
        // not the UI.
        $client = Http::acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->retry(1, 500, throw: false);

        if ($this->isAuthenticated()) {
            $client = $client->withBasicAuth($this->username, $this->appPassword);
        }

        return $client;
    }

    protected function isAuthenticated(): bool
    {
        return ! empty($this->username) && ! empty($this->appPassword);
    }

    /**
     * Quick reachability test that fails fast on common URL problems
     * (typos that don't resolve, dead hosts, not-a-WordPress-site, etc.).
     * Returns a human-readable error string on failure, or null on success.
     */
    protected function preflightCheck(): ?string
    {
        try {
            // Hit the WP REST root — it's tiny, doesn't require auth, and
            // tells us in one round-trip that both DNS + WP are reachable.
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(8)
                ->get($this->baseUrl . '/wp-json/');

            if ($response->status() === 404) {
                return "The host responded but /wp-json/ returned 404 — is {$this->baseUrl} actually a WordPress site with the REST API enabled?";
            }

            if (! $response->successful()) {
                return "Reached {$this->baseUrl} but got HTTP {$response->status()}.";
            }

            return null;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return $this->prettyConnectionError($e->getMessage());
        } catch (\Throwable $e) {
            return 'Could not reach ' . $this->baseUrl . ' — ' . $e->getMessage();
        }
    }

    /**
     * Translate common cURL errors into a one-line message that says what
     * to actually do about it, instead of dumping the raw libcurl text.
     */
    protected function prettyConnectionError(string $raw): string
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: $this->baseUrl;

        if (str_contains($raw, 'Could not resolve host') || str_contains($raw, 'cURL error 6')) {
            return "DNS could not resolve \"{$host}\". Check the URL for typos (extra letters, wrong TLD, etc.) and that the site is online.";
        }
        if (str_contains($raw, 'cURL error 7') || str_contains($raw, 'Failed to connect')) {
            return "The server at \"{$host}\" refused the connection. It may be offline or blocking your IP.";
        }
        if (str_contains($raw, 'cURL error 28') || str_contains($raw, 'Operation timed out')) {
            return "The server at \"{$host}\" took too long to respond (timed out). The site may be slow or down.";
        }
        if (str_contains($raw, 'cURL error 35') || str_contains($raw, 'SSL')) {
            return "SSL/TLS handshake failed for \"{$host}\". The certificate may be expired or misconfigured.";
        }

        return "Could not connect to \"{$host}\" — {$raw}";
    }

    /**
     * Return a fully-shaped result for an early-exit case (preflight fail).
     */
    protected function shortCircuit(string $error): array
    {
        return [
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'emailed' => 0,
            'email_failed' => 0,
            'is_first_import' => false,
            'truncated' => false,
            'dry_run' => $this->dryRun,
            'authenticated' => $this->isAuthenticated(),
            'has_edit_context' => false,
            'role_stats' => $this->roleStats,
            'errors' => [$error],
            'previews' => [],
        ];
    }
}
