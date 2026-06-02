<?php

namespace App\Services\WordPress;

use App\Models\Story;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pushes a local Story to a remote WordPress site via the REST API.
 *
 * Decides between CREATE (POST /wp-json/wp/v2/{postType}) and UPDATE
 * (POST /wp-json/wp/v2/{postType}/{wp_id}) based on whether the story
 * already has a wordpress_id from a previous push.
 *
 * On success: returns the updated WP post payload.
 * On failure: throws RuntimeException with a clean message.
 *
 * v1 scope: title, slug, content (HTML), status, publish_date. Cover images,
 * taxonomies (categories/tags/genres/CW) are left for a later iteration —
 * see the TODOs near buildPayload().
 */
class StoryPusher
{
    /**
     * Maps local Story status names → WP post status slugs.
     * Reverse of StoryImporter's $statusMap.
     */
    protected array $statusMap = [
        'published' => 'publish',
        'draft' => 'draft',
        'pending review' => 'pending',
        'unlisted' => 'private',
        'scheduled' => 'future',
    ];

    public function __construct(
        protected string $baseUrl,
        protected string $username,
        protected string $appPassword,
        protected string $postType = 'posts',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');

        if (! $this->isAuthenticated()) {
            throw new RuntimeException('StoryPusher requires both username and Application Password.');
        }
    }

    /**
     * Factory that builds a pusher from a given User's stored WordPress
     * credentials, combined with the site-level URL + post type from config.
     *
     * Returns null in any of these cases:
     *   - WORDPRESS_SYNC_ENABLED is false
     *   - The site URL is missing from config
     *   - The user has no stored WP credentials
     *
     * Callers (the queue job, the manual action) handle null as
     * "skip — there's nothing useful we can do" and surface the reason.
     */
    public static function forUser(User $user): ?self
    {
        $config = config('wordpress.sync');

        if (! ($config['enabled'] ?? false)) {
            return null;
        }

        $url = (string) ($config['url'] ?? '');
        if ($url === '' || ! $user->hasWordPressSyncCredentials()) {
            return null;
        }

        return new self(
            baseUrl: $url,
            username: (string) $user->wp_sync_username,
            appPassword: (string) $user->wp_sync_app_password,
            postType: (string) ($config['post_type'] ?? 'posts'),
        );
    }

    /**
     * Push a story to WordPress. Returns a structured result with the WP id,
     * the actual status WP saved (might differ from what we asked for!),
     * the post permalink, and a warning if WP silently coerced the status.
     *
     * @throws RuntimeException on connection failure, bad credentials, or 4xx/5xx.
     */
    public function push(Story $story): array
    {
        $payload = $this->buildPayload($story);
        $requestedStatus = $payload['status'] ?? null;

        $isUpdate = ! empty($story->wordpress_id)
            && $story->wordpress_source === $this->baseUrl;

        $endpoint = $this->baseUrl . '/wp-json/wp/v2/' . $this->postType
            . ($isUpdate ? '/' . (int) $story->wordpress_id : '');

        try {
            $response = $this->client()->post($endpoint, $payload);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Could not reach WordPress: ' . $e->getMessage(),
                previous: $e,
            );
        }

        if (! $response->successful()) {
            $body = (string) $response->body();

            Log::error('WP story push failed', [
                'story_id' => $story->id,
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'body' => Str::limit($body, 500),
            ]);

            throw new RuntimeException(
                $this->prettyHttpError($response->status(), $body, $story, $isUpdate)
            );
        }

        $data = $response->json();
        $wpId = (int) ($data['id'] ?? 0);

        if ($wpId === 0) {
            throw new RuntimeException('WordPress responded 2xx but returned no post id.');
        }

        $actualStatus = (string) ($data['status'] ?? '');
        $link = (string) ($data['link'] ?? '');

        // Detect status coercion — common cause of "successful but invisible"
        // syncs. WP coerces 'publish' → 'draft' when the account lacks the
        // publish_* capability on the post type.
        $coerced = $requestedStatus && $actualStatus && $requestedStatus !== $actualStatus;

        return [
            'wp_id' => $wpId,
            'requested_status' => $requestedStatus,
            'actual_status' => $actualStatus,
            'link' => $link,
            'edit_url' => $this->buildEditUrl($wpId),
            'status_coerced' => $coerced,
            'endpoint' => $endpoint,
            'method' => $isUpdate ? 'UPDATE' : 'CREATE',
        ];
    }

    /**
     * Build the WP admin edit URL for a given post id — handy when the post
     * isn't published and isn't visible on the public site.
     */
    protected function buildEditUrl(int $wpId): string
    {
        return $this->baseUrl . '/wp-admin/post.php?post=' . $wpId . '&action=edit';
    }

    /**
     * Build the JSON payload from the local Story.
     */
    protected function buildPayload(Story $story): array
    {
        $payload = [
            'title' => $story->title,
            'slug' => $story->short_code !== null ? Str::slug($story->short_code) : null,
            'content' => (string) $story->description,
            'status' => $this->mapStatus($story),
            'date' => optional($story->publish_date)->toIso8601String(),
        ];

        // Author — without this, WP silently keeps whoever first authored the
        // post, so reassigning author locally has no effect on WP and you get
        // a "successful sync" that's actually a lie. We use the local author's
        // imported wordpress_id (set during user import). Requires the
        // authenticated WP user to have 'edit_others_posts' capability, which
        // Editor and Administrator both grant. If the local author has no
        // wordpress_id (never imported / never linked), we omit the field —
        // WP then defaults to the authenticated user on create, or keeps the
        // existing author on update.
        $authorWpId = $story->author?->wordpress_id;
        if ($authorWpId) {
            $payload['author'] = (int) $authorWpId;
        }

        // Story meta — story progress + age rating land under WP's `meta`
        // field. By default Fictioneer's `fcn_story` CPT does NOT register
        // these for REST (show_in_rest is false on Fictioneer's meta), so
        // WordPress will silently drop unknown keys here. Once you install
        // the companion mu-plugin (docs/wordpress-companion-plugin/expose-fcn-meta.php),
        // the same payload starts taking effect.
        //
        // Casing matters: Fictioneer expects exactly "Ongoing", "Completed",
        // etc. and singular "Adult" — wrong casing means WP saves the value
        // but the UI doesn't recognize it.
        $latestMeta = $story->metas()->latest('id')->first();
        if ($latestMeta) {
            $payload['meta'] = [
                'fictioneer_story_status' => $this->mapMetaStatus($latestMeta->status?->name),
                'fictioneer_story_rating' => $this->mapAgeRating($latestMeta->age_rating),
            ];
        }

        // TODO: cover image upload (POST to /wp-json/wp/v2/media first, then
        // set featured_media to the returned id).
        // TODO: taxonomies — for each local category/tag/genre, firstOrCreate
        // a matching WP term by slug, then send the array of ids.

        // Remove nulls so we don't send "title: null" etc. on partial updates.
        return array_filter($payload, fn ($v) => $v !== null);
    }

    /**
     * Turn a WordPress REST error response into a human-readable explanation
     * the admin can actually act on. Status 401 vs 403 means very different
     * things in WP's convention:
     *
     *   401  = WP doesn't think anyone is logged in. The credentials we sent
     *          weren't accepted. Likely cause: wrong username (people often
     *          use the display name instead of the LOGIN username), or the
     *          Application Password was revoked / mistyped.
     *
     *   403  = WP did authenticate the user, but they don't have the right
     *          capability for this operation. Fix is to raise the WP role
     *          or use a different post author locally.
     */
    protected function prettyHttpError(int $status, string $body, Story $story, bool $isUpdate): string
    {
        $authorName = $story->author?->name ?? 'unknown';
        $wpUser = $this->username;
        $wpId = $story->wordpress_id;

        $errorCode = null;
        if ($decoded = json_decode($body, true)) {
            $errorCode = $decoded['code'] ?? null;
        }

        // 401 — Authentication failed. WP doesn't recognise the credentials at all.
        if ($status === 401) {
            return sprintf(
                "WP didn't recognise the credentials. "
                . "Author '%s' (sending as WP username '%s') needs to verify: "
                . "(1) the username is the LOGIN username (not the display name), "
                . "(2) the Application Password is current and hasn't been revoked, "
                . "(3) no extra spaces or newlines were pasted. "
                . "Update credentials in /admin/users.",
                $authorName,
                $wpUser,
            );
        }

        // 403 — Authenticated, but missing the right capability.
        if ($status === 403 && $errorCode === 'rest_cannot_edit') {
            return sprintf(
                "WP refused to edit post #%d — the WP account '%s' lacks 'edit_others_posts'. "
                . "Either (a) raise this WP user's role to Editor or Administrator, "
                . "or (b) reassign this story locally to the user whose WP credentials match the post's WP author.",
                (int) $wpId,
                $wpUser,
            );
        }

        if ($status === 403 && $errorCode === 'rest_cannot_create') {
            return sprintf(
                "WP refused to create a new post — the WP account '%s' lacks 'publish_posts' on this CPT. "
                . "Grant the role 'edit_posts' + 'publish_fcn_stories' (or whatever capability your CPT uses).",
                $wpUser,
            );
        }

        if ($status === 403) {
            return sprintf(
                "WP returned 403 forbidden — '%s' authenticated but lacks the required capability. Code: %s",
                $wpUser,
                $errorCode ?: 'unknown',
            );
        }

        if ($status === 404 && $isUpdate) {
            return sprintf(
                "WP post #%d not found — the story was previously synced to this id, but the post is gone "
                . "(deleted on WP?). Reset the story's wordpress_id locally and push again to create a fresh post.",
                (int) $wpId,
            );
        }

        return sprintf(
            'WordPress rejected the push (HTTP %d): %s',
            $status,
            Str::limit($body, 300),
        );
    }

    protected function mapStatus(Story $story): string
    {
        $localStatus = (string) ($story->status?->name ?? 'draft');

        return $this->statusMap[$localStatus] ?? 'draft';
    }

    /**
     * Maps local StoryMeta status name → exact Fictioneer string.
     * Fictioneer's UI dropdown options: Ongoing | Completed | Oneshot | Hiatus | Canceled.
     */
    protected function mapMetaStatus(?string $localName): string
    {
        $map = [
            'ongoing'   => 'Ongoing',
            'completed' => 'Completed',
            'oneshot'   => 'Oneshot',
            'hiatus'    => 'Hiatus',
            'canceled'  => 'Canceled',
        ];

        return $map[strtolower((string) ($localName ?? 'ongoing'))] ?? 'Ongoing';
    }

    /**
     * Maps local age rating → exact Fictioneer string.
     * Fictioneer uses singular "Adult", we store plural "Adults" locally —
     * normalise so the WP dropdown actually matches the stored value.
     */
    protected function mapAgeRating(?string $localRating): string
    {
        $map = [
            'Everyone' => 'Everyone',
            'Teen'     => 'Teen',
            'Mature'   => 'Mature',
            'Adults'   => 'Adult',   // local plural → WP singular
            'Adult'    => 'Adult',
        ];

        return $map[(string) ($localRating ?? 'Everyone')] ?? 'Everyone';
    }

    protected function client(): PendingRequest
    {
        return Http::acceptJson()
            ->withBasicAuth($this->username, $this->appPassword)
            ->connectTimeout(5)
            ->timeout(20)
            ->retry(1, 500, throw: false);
    }

    protected function isAuthenticated(): bool
    {
        return $this->username !== '' && $this->appPassword !== '';
    }
}
