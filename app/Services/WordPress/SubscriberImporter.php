<?php

namespace App\Services\WordPress;

use App\Models\Subscriber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imports WordPress users with role=subscriber as Subscriber records (a
 * separate read-only audience table — no passwords, no login, no role).
 *
 * Requires WP admin credentials with edit_users / list_users capability.
 * Without that, WP hides the roles[] field and we have no way to filter for
 * subscribers (we'd return zero results rather than risk pulling everyone in).
 */
class SubscriberImporter
{
    protected string $baseUrl;

    protected ?string $username = null;

    protected ?string $appPassword = null;

    protected int $maxSubscribers = 200;

    protected int $perPage = 100;

    protected bool $dryRun = false;

    protected array $previews = [];

    public function __construct(string $baseUrl, ?string $username = null, ?string $appPassword = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->appPassword = $appPassword;
    }

    public function maxSubscribers(int $n): static
    {
        $this->maxSubscribers = max(1, $n);

        return $this;
    }

    public function dryRun(bool $on = true): static
    {
        $this->dryRun = $on;

        return $this;
    }

    public function run(): array
    {
        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];

        if ($preflightError = $this->preflightCheck()) {
            return $this->shortCircuit($preflightError);
        }

        if (! $this->isAuthenticated()) {
            return $this->shortCircuit(
                'Subscriber import requires WordPress admin credentials — without them, the API does not expose role membership and we cannot identify which users are subscribers.'
            );
        }

        $page = 1;

        // Capability strategy:
        //   - First attempt uses ?roles=subscriber — requires list_users.
        //   - If WP says rest_user_cannot_view (auth has edit_users but not
        //     list_users), drop the filter and walk all users, filtering
        //     locally on 'subscriber' in $user['roles'].
        //   - We still need context=edit to receive the roles[] field.
        $useRoleFilter = true;
        $localFilterFallback = false;
        $usersScanned = 0;
        // Safety: cap how many pages we walk in local-filter mode so a huge
        // user base doesn't time out the request. perPage * maxPages cap.
        $maxPagesInLocalFilter = 50;

        while ($imported + $skipped + $failed < $this->maxSubscribers) {
            if ($localFilterFallback && $page > $maxPagesInLocalFilter) {
                $errors[] = sprintf(
                    'Reached the safety cap of %d pages (%d users scanned) in local-filter mode without filling the quota. Re-run to continue.',
                    $maxPagesInLocalFilter,
                    $usersScanned,
                );
                break;
            }

            try {
                $query = [
                    'per_page' => $this->perPage,
                    'page' => $page,
                    'context' => 'edit',
                    '_fields' => 'id,name,slug,description,username,email,first_name,last_name,roles,registered_date,nickname,url',
                ];

                if ($useRoleFilter) {
                    $query['roles'] = 'subscriber';
                }

                $response = $this->client()
                    ->get($this->baseUrl . '/wp-json/wp/v2/users', $query);

                // Auth doesn't have list_users — fall back to local filtering.
                if ($response->status() === 401 && $useRoleFilter) {
                    $body = (string) $response->body();
                    if (str_contains($body, 'rest_user_cannot_view')) {
                        $errors[] = 'Auth has edit_users but not list_users — falling back to scanning all users and filtering locally for subscribers. This is slower; re-run if it hits the page cap.';
                        $useRoleFilter = false;
                        $localFilterFallback = true;
                        unset($query['roles']);
                        $response = $this->client()
                            ->get($this->baseUrl . '/wp-json/wp/v2/users', $query);
                    }
                }

                if (! $response->successful()) {
                    $body = (string) $response->body();
                    if ($response->status() === 401 && str_contains($body, 'rest_forbidden_context')) {
                        $errors[] = 'Authenticated, but this account lacks edit_users capability — subscribers can only be listed by an account with edit_users (typically Administrator).';
                        break;
                    }
                    $errors[] = "Page {$page}: HTTP {$response->status()} — " . Str::limit($body, 300);
                    break;
                }

                $rows = $response->json();
                if (empty($rows) || ! is_array($rows)) {
                    break;
                }

                foreach ($rows as $wpUser) {
                    if ($imported + $skipped + $failed >= $this->maxSubscribers) {
                        break 2;
                    }

                    $usersScanned++;

                    // Filter for subscribers — server-side did this when we had
                    // list_users; in fallback mode we do it here.
                    if (! in_array('subscriber', (array) ($wpUser['roles'] ?? []), true)) {
                        // Don't increment skipped — non-subscribers aren't even
                        // candidates. Only "would have imported but already exists"
                        // counts as skipped.
                        continue;
                    }

                    try {
                        $result = $this->importSubscriber($wpUser);
                        $result ? $imported++ : $skipped++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = sprintf('WP user #%s: %s', $wpUser['id'] ?? '?', $e->getMessage());
                        Log::error('WP subscriber import failed', [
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
                Log::error('WP subscriber fetch failed', ['error' => $e->getMessage()]);
                break;
            }
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'users_scanned' => $usersScanned,
            'used_local_filter' => $localFilterFallback,
            'dry_run' => $this->dryRun,
            'authenticated' => $this->isAuthenticated(),
            'errors' => $errors,
            'previews' => $this->previews,
        ];
    }

    protected function importSubscriber(array $wpUser): bool
    {
        $wpId = (int) ($wpUser['id'] ?? 0);
        if ($wpId === 0) {
            throw new \RuntimeException('Missing WP user id.');
        }

        $email = strtolower(trim((string) ($wpUser['email'] ?? '')));
        if ($email === '') {
            $email = $this->placeholderEmail($wpUser);
        }

        // Dedupe by composite WP key OR by email — never duplicate a subscriber.
        $existing = Subscriber::where(function ($q) use ($wpId) {
            $q->where('wordpress_source', $this->baseUrl)->where('wordpress_id', $wpId);
        })->orWhere('email', $email)->first();

        $name = $this->preferredDisplayName($wpUser);
        $registeredAt = ! empty($wpUser['registered_date']) ? Carbon::parse($wpUser['registered_date']) : null;

        if ($this->dryRun) {
            $this->previews[] = [
                'wp_id' => $wpId,
                'name' => $name,
                'email' => $email,
                'username' => $wpUser['username'] ?? $wpUser['slug'] ?? null,
                'registered_at' => $registeredAt?->format('Y-m-d'),
                'would' => $existing ? 'skip (already exists)' : 'create',
            ];

            return ! $existing;
        }

        if ($existing) {
            return false;
        }

        Subscriber::create([
            'name' => $name,
            'email' => $email,
            'url' => $wpUser['url'] ?? null,
            'description' => $wpUser['description'] ?? null,
            'wordpress_source' => $this->baseUrl,
            'wordpress_id' => $wpId,
            'wp_username' => $wpUser['username'] ?? $wpUser['slug'] ?? null,
            'wp_slug' => $wpUser['slug'] ?? null,
            'registered_at' => $registeredAt,
        ]);

        return true;
    }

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
                return trim(strip_tags(html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            }
        }

        return 'Unknown';
    }

    protected function placeholderEmail(array $wpUser): string
    {
        $local = (string) ($wpUser['username'] ?? $wpUser['slug'] ?? ('wpuser-' . ($wpUser['id'] ?? 'unknown')));
        $local = preg_replace('/[^a-z0-9._-]/i', '', $local) ?: ('wpuser-' . $wpUser['id'] ?? 'unknown');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'imported.local';

        return strtolower($local . '@' . $host);
    }

    protected function preflightCheck(): ?string
    {
        try {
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

    protected function prettyConnectionError(string $raw): string
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: $this->baseUrl;

        if (str_contains($raw, 'Could not resolve host') || str_contains($raw, 'cURL error 6')) {
            return "DNS could not resolve \"{$host}\". Check the URL for typos.";
        }
        if (str_contains($raw, 'cURL error 7') || str_contains($raw, 'Failed to connect')) {
            return "The server at \"{$host}\" refused the connection.";
        }
        if (str_contains($raw, 'cURL error 28') || str_contains($raw, 'Operation timed out')) {
            return "The server at \"{$host}\" took too long to respond (timed out).";
        }

        return "Could not connect to \"{$host}\" — {$raw}";
    }

    protected function shortCircuit(string $error): array
    {
        return [
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'users_scanned' => 0,
            'used_local_filter' => false,
            'dry_run' => $this->dryRun,
            'authenticated' => $this->isAuthenticated(),
            'errors' => [$error],
            'previews' => [],
        ];
    }

    protected function client(): PendingRequest
    {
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
}
