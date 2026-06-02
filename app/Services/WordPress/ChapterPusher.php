<?php

namespace App\Services\WordPress;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pushes a local Chapter to a remote WordPress site via the REST API.
 *
 * Mirrors StoryPusher's contract, with three chapter-specific differences:
 *   - target post type defaults to fcn_chapter (not fcn_story)
 *   - sends fictioneer_chapter_story meta so the chapter is correctly
 *     associated with its parent story on the WP side
 *   - refuses to push if the parent story has no wordpress_id (the chapter
 *     would land orphan on WP, which is worse than failing visibly)
 */
class ChapterPusher
{
    /**
     * Maps local Chapter status names → WP post status slugs.
     * 'scheduled' → 'future' so chapters round-trip correctly: import a
     * future-dated chapter (publish→future→scheduled), edit locally, push
     * back (scheduled→future) and WP keeps the same lifecycle state.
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
        protected string $postType = 'fcn_chapter',
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');

        if (! $this->isAuthenticated()) {
            throw new RuntimeException('ChapterPusher requires both username and Application Password.');
        }
    }

    /**
     * Factory using the chapter author's stored credentials. Returns null when
     * the chapter can't be pushed for reasons the queue job translates into
     * actionable wp_sync_error messages.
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
            // chapter_post_type lets you override per-environment without
            // touching code. Falls back to fcn_chapter (Fictioneer default).
            postType: (string) ($config['chapter_post_type'] ?? 'fcn_chapter'),
        );
    }

    /**
     * @throws RuntimeException on bad creds, network errors, or missing parent.
     */
    public function push(Chapter $chapter): array
    {
        if (! $chapter->story_id) {
            throw new RuntimeException(
                'Chapter has no parent story — set a Story before pushing to WordPress.'
            );
        }

        $parentWpId = $chapter->story?->wordpress_id;
        if (! $parentWpId) {
            throw new RuntimeException(
                'Parent story "' . ($chapter->story?->title ?? '#'.$chapter->story_id) . '" has not been pushed/synced to WordPress yet. Push the story first so the chapter can be associated with it.'
            );
        }

        $payload = $this->buildPayload($chapter, (int) $parentWpId);
        $requestedStatus = $payload['status'] ?? null;

        $isUpdate = ! empty($chapter->wordpress_id)
            && $chapter->wordpress_source === $this->baseUrl;

        $endpoint = $this->baseUrl . '/wp-json/wp/v2/' . $this->postType
            . ($isUpdate ? '/' . (int) $chapter->wordpress_id : '');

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

            Log::error('WP chapter push failed', [
                'chapter_id' => $chapter->id,
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'body' => Str::limit($body, 500),
            ]);

            throw new RuntimeException(
                $this->prettyHttpError($response->status(), $body, $chapter, $isUpdate)
            );
        }

        $data = $response->json();
        $wpId = (int) ($data['id'] ?? 0);

        if ($wpId === 0) {
            throw new RuntimeException('WordPress responded 2xx but returned no post id.');
        }

        $actualStatus = (string) ($data['status'] ?? '');
        $link = (string) ($data['link'] ?? '');
        $coerced = $requestedStatus && $actualStatus && $requestedStatus !== $actualStatus;

        // Cross-check: did fictioneer_chapter_story actually get saved?
        // If the companion plugin isn't installed, WP silently strips the
        // meta and the chapter ends up orphan on the public site. Surface
        // this clearly instead of reporting a fake success.
        $savedParent = (int) ($data['meta']['fictioneer_chapter_story'] ?? 0);
        $metaWarning = null;
        if ($savedParent !== (int) $parentWpId) {
            $metaWarning = sprintf(
                'WordPress did not save fictioneer_chapter_story (expected %d, got %s). Install/upgrade the Moonlight Court companion plugin (v1.1.0+) on WP to expose chapter meta to REST.',
                $parentWpId,
                $savedParent === 0 ? '(not returned)' : (string) $savedParent,
            );
        }

        return [
            'wp_id' => $wpId,
            'requested_status' => $requestedStatus,
            'actual_status' => $actualStatus,
            'link' => $link,
            'edit_url' => $this->buildEditUrl($wpId),
            'status_coerced' => $coerced,
            'parent_wp_id' => (int) $parentWpId,
            'parent_meta_saved' => $savedParent === (int) $parentWpId,
            'meta_warning' => $metaWarning,
            'endpoint' => $endpoint,
            'method' => $isUpdate ? 'UPDATE' : 'CREATE',
        ];
    }

    protected function buildEditUrl(int $wpId): string
    {
        return $this->baseUrl . '/wp-admin/post.php?post=' . $wpId . '&action=edit';
    }

    protected function buildPayload(Chapter $chapter, int $parentWpId): array
    {
        $payload = [
            'title' => $chapter->title,
            'slug' => $chapter->slug ? Str::slug($chapter->slug) : null,
            'content' => (string) $chapter->content,
            'status' => $this->mapStatus($chapter),
            'date' => optional($chapter->publish_date)->toIso8601String(),
            // Meta block. Fictioneer reads fictioneer_chapter_story directly
            // to render the parent-story link on the chapter page and to
            // group chapters under a story. Without this, the chapter is
            // orphan on the public site even if our local DB knows the link.
            'meta' => array_filter([
                'fictioneer_chapter_story' => $parentWpId,
                'fictioneer_chapter_list_title' => $chapter->list_title ?: null,
                'fictioneer_chapter_group' => $chapter->chapter_group ?: null,
            ], fn ($v) => $v !== null),
        ];

        // Author — same logic as StoryPusher. Requires edit_others_posts cap.
        $authorWpId = $chapter->author?->wordpress_id;
        if ($authorWpId) {
            $payload['author'] = (int) $authorWpId;
        }

        return array_filter($payload, fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Status-code-aware error translation. Same conventions as StoryPusher:
     *   401 = creds rejected (auth failure)
     *   403 = authenticated but missing capability
     */
    protected function prettyHttpError(int $status, string $body, Chapter $chapter, bool $isUpdate): string
    {
        $authorName = $chapter->author?->name ?? 'unknown';
        $wpUser = $this->username;
        $wpId = $chapter->wordpress_id;

        $errorCode = null;
        if ($decoded = json_decode($body, true)) {
            $errorCode = $decoded['code'] ?? null;
        }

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

        if ($status === 403 && $errorCode === 'rest_cannot_edit') {
            return sprintf(
                "WP refused to edit chapter post #%d — '%s' lacks 'edit_others_posts'. "
                . "Either raise the WP role to Editor or Administrator, "
                . "or reassign the chapter locally to a user whose WP credentials match the post's author.",
                (int) $wpId,
                $wpUser,
            );
        }

        if ($status === 403 && $errorCode === 'rest_cannot_create') {
            return sprintf(
                "WP refused to create a new chapter — '%s' lacks 'publish_posts' on the fcn_chapter CPT.",
                $wpUser,
            );
        }

        if ($status === 403) {
            return sprintf(
                "WP returned 403 — '%s' authenticated but lacks the required capability. Code: %s",
                $wpUser,
                $errorCode ?: 'unknown',
            );
        }

        if ($status === 404 && $isUpdate) {
            return sprintf(
                "WP chapter post #%d not found — was previously synced but the post is gone. "
                . "Reset the chapter's wordpress_id locally and push again to create a fresh post.",
                (int) $wpId,
            );
        }

        return sprintf('WordPress rejected the push (HTTP %d): %s', $status, Str::limit($body, 300));
    }

    protected function mapStatus(Chapter $chapter): string
    {
        $localStatus = (string) ($chapter->status?->name ?? 'draft');
        return $this->statusMap[$localStatus] ?? 'draft';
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
