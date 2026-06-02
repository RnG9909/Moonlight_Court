<?php

namespace App\Services\WordPress;

use App\Models\Category;
use App\Models\Genre;
use App\Models\Status;
use App\Models\Story;
use App\Models\StoryMeta;
use App\Models\Tag;
use App\Models\User;
use App\Models\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Imports WordPress posts as Stories via the WP REST API.
 *
 * Supports Fictioneer-style sites whose CPT exposes custom taxonomies
 * (fcn_genre, fcn_fandom, fcn_character, fcn_content_warning) and standard
 * categories/tags. Taxonomy terms are resolved in bulk per page (one HTTP
 * request per taxonomy per page, not per post).
 *
 * Usage:
 *   $result = (new StoryImporter('https://example.com', 'admin', 'XXXX XXXX XXXX'))
 *       ->forPostType('fcn_story')
 *       ->forAuthor(auth()->id())
 *       ->forVisibility('public')
 *       ->maxPosts(100)
 *       ->dryRun(false)
 *       ->run();
 */
class StoryImporter
{
    protected string $baseUrl;

    protected ?string $username = null;

    protected ?string $appPassword = null;

    protected int $maxPosts = 100;

    protected int $perPage = 50;

    protected bool $dryRun = false;

    protected ?int $authorId = null;

    protected string $visibilityName = 'public';

    protected string $postType = 'posts';

    protected array $previews = [];

    /**
     * Maps WP post status → our Story status name (in `statuses` table).
     * 'future' → 'scheduled' so future-dated stories aren't lumped in with
     * drafts (matches ChapterImporter's behaviour for consistency).
     */
    protected array $statusMap = [
        'publish' => 'published',
        'draft' => 'draft',
        'pending' => 'pending review',
        'private' => 'unlisted',
        'future' => 'scheduled',
    ];

    /**
     * Taxonomy configuration.
     *
     * Each entry maps a WP post field (the array of term IDs returned on each
     * post — e.g. $post['fcn_genre']) to:
     *   - rest_base: the endpoint we call on /wp-json/wp/v2/{rest_base}
     *   - model:     a local Eloquent model to firstOrCreate on (or null to skip)
     *   - target:    which Story column receives the resolved value
     *   - mode:      'id'   → push local model id onto the column array
     *                'name' → push term name string onto the column array
     */
    protected array $taxonomyMap = [
        'categories' => [
            'rest_base' => 'categories',
            'model' => Category::class,
            'target' => 'categories',
            'mode' => 'id',
        ],
        'tags' => [
            'rest_base' => 'tags',
            'model' => Tag::class,
            'target' => 'tags',
            'mode' => 'name',
        ],
        'fcn_genre' => [
            'rest_base' => 'fcn_genre',
            'model' => Genre::class,
            'target' => 'genres',
            'mode' => 'id',
        ],
        'fcn_content_warning' => [
            'rest_base' => 'fcn_content_warning',
            'model' => null,
            'target' => 'content_warning',
            'mode' => 'name',
        ],
        // Fictioneer extras: dump into the tags array as strings so they're
        // searchable/visible. Could be split into their own tables later.
        'fcn_fandom' => [
            'rest_base' => 'fcn_fandom',
            'model' => null,
            'target' => 'tags',
            'mode' => 'name',
        ],
        'fcn_character' => [
            'rest_base' => 'fcn_character',
            'model' => null,
            'target' => 'tags',
            'mode' => 'name',
        ],
    ];

    /**
     * Cache of resolved terms across the whole import run.
     * Shape: $termCache[$wpField][$wpTermId] = resolved value (int id or string name).
     */
    protected array $termCache = [];

    /**
     * Cache of resolved cover images for this run.
     * Shape: $mediaCache[$wpMediaId] = ['source_url' => ..., 'mime_type' => ...] | null when failed
     */
    protected array $mediaCache = [];

    /**
     * Stats about taxonomy resolution, surfaced in the preview/result.
     */
    protected array $taxonomyStats = [
        'categories_created' => 0,
        'tags_created' => 0,
        'genres_created' => 0,
        'terms_resolved' => 0,
        'terms_failed' => 0,
        'covers_downloaded' => 0,
        'covers_skipped_existing' => 0,
        'covers_failed' => 0,
    ];

    public function __construct(string $baseUrl, ?string $username = null, ?string $appPassword = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = $username;
        $this->appPassword = $appPassword;
    }

    public function forAuthor(int $userId): static
    {
        $this->authorId = $userId;

        return $this;
    }

    public function forVisibility(string $name): static
    {
        $this->visibilityName = $name;

        return $this;
    }

    public function maxPosts(int $n): static
    {
        $this->maxPosts = max(1, $n);

        return $this;
    }

    public function dryRun(bool $on = true): static
    {
        $this->dryRun = $on;

        return $this;
    }

    public function forPostType(string $type): static
    {
        $this->postType = trim($type, " /\t\n\r\0\x0B") ?: 'posts';

        return $this;
    }

    public function run(): array
    {
        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];
        $page = 1;

        // Fail fast on URL typos / dead hosts before kicking off the loop.
        if ($preflightError = $this->preflightCheck()) {
            return [
                'imported' => 0, 'skipped' => 0, 'failed' => 0,
                'errors' => [$preflightError],
                'dry_run' => $this->dryRun,
                'previews' => [],
                'taxonomy_stats' => $this->taxonomyStats,
            ];
        }

        // Ensure we know whose author_id to write before we fetch anything.
        $resolvedAuthorId = $this->authorId ?? auth()->id();
        if (! $resolvedAuthorId) {
            return [
                'imported' => 0, 'skipped' => 0, 'failed' => 0,
                'errors' => ['No author id available — pass an authenticated user via forAuthor() or run while logged in.'],
                'dry_run' => $this->dryRun, 'previews' => [], 'taxonomy_stats' => $this->taxonomyStats,
            ];
        }
        $this->authorId = $resolvedAuthorId;

        $defaultStatusId = Status::forModel(Story::class)->where('name', 'draft')->value('id');
        $visibilityId = Visibility::where('name', $this->visibilityName)->value('id')
            ?? Visibility::where('name', 'public')->value('id');
        $metaStatusId = Status::forModel(StoryMeta::class)->where('name', 'ongoing')->value('id');

        // Status parameter strategy:
        //   - Unauthenticated: omit entirely. WP defaults to 'publish' and accepts the request.
        //     Passing even 'status=publish' explicitly works, but adding any non-public value
        //     (draft/pending/private/future) makes WP reject the whole request as forbidden.
        //   - Authenticated: try the full set. If WP returns rest_forbidden_status (e.g. the
        //     account doesn't actually have edit_posts on this CPT), fall back to omitting.
        $includeNonPublic = $this->isAuthenticated();

        // Include taxonomy fields AND featured_media so we can resolve covers.
        $fields = array_merge(
            ['id', 'date', 'slug', 'status', 'title', 'content', 'modified', 'featured_media', 'author'],
            array_keys($this->taxonomyMap),
        );

        while ($imported + $skipped + $failed < $this->maxPosts) {
            try {
                $query = [
                    'per_page' => min($this->perPage, $this->maxPosts - ($imported + $skipped + $failed)),
                    'page' => $page,
                    '_fields' => implode(',', $fields),
                ];

                if ($includeNonPublic) {
                    $query['status'] = 'publish,draft,pending,private,future';
                }

                $response = $this->client()
                    ->get($this->baseUrl . '/wp-json/wp/v2/' . $this->postType, $query);

                // If our authenticated user doesn't actually have edit_posts on this CPT,
                // WP returns 400 with rest_forbidden_status. Downgrade to public-only and retry.
                if ($response->status() === 400 && $includeNonPublic) {
                    $body = (string) $response->body();
                    if (str_contains($body, 'rest_forbidden_status')) {
                        $errors[] = 'Account lacks edit_posts capability on this CPT — falling back to published-only.';
                        $includeNonPublic = false;
                        unset($query['status']);
                        $response = $this->client()
                            ->get($this->baseUrl . '/wp-json/wp/v2/' . $this->postType, $query);
                    }
                }

                if (! $response->successful()) {
                    $errors[] = "Page {$page}: HTTP {$response->status()} — " . Str::limit($response->body(), 300);
                    break;
                }

                $posts = $response->json();

                if (empty($posts) || ! is_array($posts)) {
                    break;
                }

                // Preload all taxonomy terms referenced by this page of posts.
                // Falls back gracefully — taxonomies that don't exist on this site
                // are just skipped without aborting the import.
                $this->preloadTermsForPosts($posts, $errors);

                // Preload media metadata (source_url) for every featured_media id on this page.
                $this->preloadMediaForPosts($posts, $errors);

                foreach ($posts as $post) {
                    if ($imported + $skipped + $failed >= $this->maxPosts) {
                        break 2;
                    }

                    try {
                        $result = $this->importPost($post, $defaultStatusId, $visibilityId, $metaStatusId);
                        $result ? $imported++ : $skipped++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = sprintf('WP post #%s: %s', $post['id'] ?? '?', $e->getMessage());
                        Log::error('WP import failed for post', [
                            'wp_id' => $post['id'] ?? null,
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
                Log::error('WP import fetch failed', ['error' => $e->getMessage()]);
                break;
            }
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => $errors,
            'dry_run' => $this->dryRun,
            'previews' => $this->previews,
            'taxonomy_stats' => $this->taxonomyStats,
        ];
    }

    protected function importPost(array $post, int $defaultStatusId, int $visibilityId, ?int $metaStatusId): bool
    {
        $wpId = (int) $post['id'];

        $existing = Story::where('wordpress_source', $this->baseUrl)
            ->where('wordpress_id', $wpId)
            ->first();

        if ($existing) {
            return false;
        }

        $title = $this->decodeHtmlText((string) ($post['title']['rendered'] ?? 'Untitled'));
        if ($title === '') {
            $title = 'Untitled';
        }
        $content = (string) ($post['content']['rendered'] ?? '');
        $slug = (string) ($post['slug'] ?? '');
        $shortCode = $this->buildShortCode($slug, $wpId);
        $publishDate = ! empty($post['date']) ? \Carbon\Carbon::parse($post['date']) : now();

        $wpStatus = (string) ($post['status'] ?? 'publish');
        $statusName = $this->statusMap[$wpStatus] ?? 'draft';
        $statusId = Status::forModel(Story::class)->where('name', $statusName)->value('id') ?? $defaultStatusId;

        // Resolve all taxonomies into Story column buckets.
        $buckets = $this->resolveTaxonomies($post);

        // Cover image — only resolves to a real local path on non-dry runs.
        $wpMediaId = (int) ($post['featured_media'] ?? 0);
        $coverPath = $this->resolveCover($wpMediaId);

        if ($this->dryRun) {
            $this->previews[] = [
                'wp_id' => $wpId,
                'title' => $title,
                'short_code' => $shortCode,
                'status' => $statusName,
                'publish_date' => $publishDate?->format('Y-m-d H:i'),
                'description_preview' => Str::limit(strip_tags($content), 180),
                'categories_count' => count($buckets['categories']),
                'tags_count' => count($buckets['tags']),
                'genres_count' => count($buckets['genres']),
                'content_warning_count' => count($buckets['content_warning']),
                'has_cover' => $wpMediaId > 0 && ! empty($this->mediaCache[$wpMediaId]['source_url']),
            ];

            return true;
        }

        // Resolve the WordPress author to a local User. Each user imported
        // earlier via UserImporter has wordpress_id set; if that matches the
        // WP post's `author` field, we attribute the story to that local user.
        // Falls back to the importing admin if no local user is linked.
        $authorId = $this->resolveLocalAuthor($post);

        $story = Story::create([
            'wordpress_source' => $this->baseUrl,
            'wordpress_id' => $wpId,
            'title' => $title,
            'short_code' => $shortCode,
            'description' => $content,
            'cover_image' => $coverPath,
            'status_id' => $statusId,
            'visibility_id' => $visibilityId,
            'publish_date' => $publishDate,
            'categories' => array_values(array_unique($buckets['categories'])),
            'tags' => array_values(array_unique($buckets['tags'])),
            'genres' => array_values(array_unique($buckets['genres'])),
            'author_id' => $authorId,
            'content_warning' => array_values(array_unique($buckets['content_warning'])),
        ]);

        if ($metaStatusId) {
            $story->metas()->create([
                'status_id' => $metaStatusId,
                'age_rating' => StoryMeta::AGE_RATING_EVERYONE,
            ]);
        }

        return true;
    }

    /**
     * Resolves all configured taxonomies on a post into bucket arrays keyed
     * by their Story column name (categories, tags, genres, content_warning).
     *
     * Returns ['categories' => [...], 'tags' => [...], 'genres' => [...], 'content_warning' => [...]]
     */
    protected function resolveTaxonomies(array $post): array
    {
        $buckets = [
            'categories' => [],
            'tags' => [],
            'genres' => [],
            'content_warning' => [],
        ];

        foreach ($this->taxonomyMap as $wpField => $config) {
            $termIds = $post[$wpField] ?? [];

            if (! is_array($termIds) || empty($termIds)) {
                continue;
            }

            $target = $config['target'];
            if (! isset($buckets[$target])) {
                continue;
            }

            foreach ($termIds as $termId) {
                $resolved = $this->termCache[$wpField][(int) $termId] ?? null;
                if ($resolved === null) {
                    continue;
                }
                $buckets[$target][] = $resolved;
            }
        }

        return $buckets;
    }

    /**
     * Bulk-fetches every taxonomy term referenced anywhere on this page of posts
     * and caches the resolved local value (id or name) per term.
     */
    protected function preloadTermsForPosts(array $posts, array &$errors): void
    {
        foreach ($this->taxonomyMap as $wpField => $config) {
            // Gather every unique term id referenced on this page
            $allIds = collect($posts)
                ->pluck($wpField)
                ->flatten()
                ->map(fn ($v) => (int) $v)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (empty($allIds)) {
                continue;
            }

            // Skip ids we've already cached from earlier pages
            $cached = array_keys($this->termCache[$wpField] ?? []);
            $toFetch = array_values(array_diff($allIds, $cached));

            if (empty($toFetch)) {
                continue;
            }

            // WP REST caps per_page at 100 — chunk if needed
            foreach (array_chunk($toFetch, 100) as $chunk) {
                try {
                    $response = $this->client()
                        ->get($this->baseUrl . '/wp-json/wp/v2/' . $config['rest_base'], [
                            'include' => implode(',', $chunk),
                            'per_page' => count($chunk),
                            '_fields' => 'id,name,slug,description',
                        ]);

                    if (! $response->successful()) {
                        // Taxonomy missing or restricted — log once and move on
                        $errors[] = sprintf(
                            'Taxonomy "%s" returned HTTP %d (skipped). %s',
                            $wpField,
                            $response->status(),
                            Str::limit($response->body(), 200),
                        );
                        $this->taxonomyStats['terms_failed'] += count($chunk);
                        // Cache null entries so we don't refetch on the next page
                        foreach ($chunk as $id) {
                            $this->termCache[$wpField][$id] = null;
                        }
                        continue;
                    }

                    foreach ($response->json() as $term) {
                        $this->cacheResolvedTerm($wpField, $term);
                    }
                } catch (\Throwable $e) {
                    $errors[] = sprintf('Taxonomy "%s" fetch error: %s', $wpField, $e->getMessage());
                    $this->taxonomyStats['terms_failed'] += count($chunk);
                }
            }
        }
    }

    /**
     * Stores a single resolved term in the cache. Will firstOrCreate a local
     * model if the taxonomy is configured with one.
     */
    protected function cacheResolvedTerm(string $wpField, array $term): void
    {
        $config = $this->taxonomyMap[$wpField] ?? null;
        if (! $config) {
            return;
        }

        $wpTermId = (int) ($term['id'] ?? 0);
        $name = $this->decodeHtmlText((string) ($term['name'] ?? ''));
        $slug = trim((string) ($term['slug'] ?? Str::slug($name)));

        if ($wpTermId === 0 || $name === '') {
            return;
        }

        $storedValue = null;

        if ($config['model']) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $config['model'];

            // Match on slug to avoid name-collision and survive renames
            $existing = $modelClass::query()->where('slug', $slug)->first();

            if ($existing) {
                $storedValue = $config['mode'] === 'id' ? $existing->id : $existing->name;
            } else {
                // Bump per-model "would create / created" counter regardless of mode
                $key = $modelClass === Category::class ? 'categories_created'
                    : ($modelClass === Tag::class ? 'tags_created' : 'genres_created');
                $this->taxonomyStats[$key]++;

                if ($this->dryRun) {
                    // PREVIEW ONLY — never write rows on dry runs. Use a negative
                    // placeholder id so the preview's per-post counts still work
                    // without polluting the database. Negative ids cannot collide
                    // with auto-increment ids and would obviously break if ever
                    // saved (which can't happen because dryRun blocks Story::create).
                    $storedValue = $config['mode'] === 'id' ? -$wpTermId : $name;
                } else {
                    $local = $modelClass::create([
                        'name' => $name,
                        'slug' => $slug,
                        'description' => Str::limit(strip_tags((string) ($term['description'] ?? '')), 250),
                    ]);
                    $storedValue = $config['mode'] === 'id' ? $local->id : $local->name;
                }
            }
        } else {
            // No model — store name only
            $storedValue = $name;
        }

        $this->termCache[$wpField][$wpTermId] = $storedValue;
        $this->taxonomyStats['terms_resolved']++;
    }

    /**
     * Bulk-fetches WP media (attachment) metadata for every featured_media id
     * referenced anywhere on this page of posts. Caches the source_url so
     * resolveCover() can download lazily per post without an extra round-trip.
     */
    protected function preloadMediaForPosts(array $posts, array &$errors): void
    {
        $allIds = collect($posts)
            ->pluck('featured_media')
            ->map(fn ($v) => (int) $v)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($allIds)) {
            return;
        }

        $cached = array_keys($this->mediaCache);
        $toFetch = array_values(array_diff($allIds, $cached));

        if (empty($toFetch)) {
            return;
        }

        foreach (array_chunk($toFetch, 100) as $chunk) {
            try {
                $response = $this->client()
                    ->get($this->baseUrl . '/wp-json/wp/v2/media', [
                        'include' => implode(',', $chunk),
                        'per_page' => count($chunk),
                        '_fields' => 'id,source_url,media_type,mime_type',
                    ]);

                if (! $response->successful()) {
                    $errors[] = sprintf(
                        'Media fetch returned HTTP %d (covers will be skipped). %s',
                        $response->status(),
                        Str::limit($response->body(), 200),
                    );
                    foreach ($chunk as $id) {
                        $this->mediaCache[$id] = null;
                    }
                    continue;
                }

                $byId = collect($response->json())->keyBy('id');
                foreach ($chunk as $id) {
                    $media = $byId->get($id);
                    if (! $media || ($media['media_type'] ?? null) !== 'image' || empty($media['source_url'])) {
                        $this->mediaCache[$id] = null;
                        continue;
                    }
                    $this->mediaCache[$id] = [
                        'source_url' => $media['source_url'],
                        'mime_type' => $media['mime_type'] ?? 'image/jpeg',
                    ];
                }
            } catch (\Throwable $e) {
                $errors[] = 'Media fetch error: ' . $e->getMessage();
                foreach ($chunk as $id) {
                    $this->mediaCache[$id] = null;
                }
            }
        }
    }

    /**
     * Returns the local public-disk path for a WP featured_media id, downloading
     * the image to storage/app/public/stories/covers/ if needed.
     *
     * Returns null in three cases:
     *   - The post had no featured_media (wpMediaId === 0)
     *   - The media isn't an image (e.g. a PDF) or couldn't be fetched
     *   - Currently running in dry-run mode (we never write files in dry runs)
     */
    protected function resolveCover(int $wpMediaId): ?string
    {
        if ($wpMediaId === 0) {
            return null;
        }

        $media = $this->mediaCache[$wpMediaId] ?? null;
        if (! is_array($media) || empty($media['source_url'])) {
            return null;
        }

        if ($this->dryRun) {
            // Don't write files during a preview.
            return null;
        }

        $sourceUrl = $media['source_url'];
        $extension = $this->extensionFromUrl($sourceUrl, $media['mime_type'] ?? 'image/jpeg');

        // Prefix with WP media id so multi-site imports don't collide on
        // identical filenames, and re-imports can detect existing files.
        $filename = $wpMediaId . '-' . Str::slug(pathinfo($sourceUrl, PATHINFO_FILENAME)) . '.' . $extension;
        $relativePath = 'stories/covers/' . $filename;

        try {
            if (Storage::disk('public')->exists($relativePath)) {
                $this->taxonomyStats['covers_skipped_existing']++;
                return $relativePath;
            }

            // Cap per-cover download time so a stuck image can't sink a whole batch.
            $imageResponse = Http::connectTimeout(5)->timeout(20)->get($sourceUrl);

            if (! $imageResponse->successful()) {
                Log::warning('WP cover download failed', [
                    'wp_media_id' => $wpMediaId,
                    'url' => $sourceUrl,
                    'status' => $imageResponse->status(),
                ]);
                $this->taxonomyStats['covers_failed']++;
                return null;
            }

            Storage::disk('public')->put($relativePath, $imageResponse->body());
            $this->taxonomyStats['covers_downloaded']++;

            return $relativePath;
        } catch (\Throwable $e) {
            Log::warning('WP cover download error', [
                'wp_media_id' => $wpMediaId,
                'url' => $sourceUrl,
                'error' => $e->getMessage(),
            ]);
            $this->taxonomyStats['covers_failed']++;
            return null;
        }
    }

    /**
     * Derives a clean file extension from the URL, falling back to mime type
     * if the URL has none (e.g. query-string-only image services).
     */
    protected function extensionFromUrl(string $url, string $mimeType): string
    {
        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));

        if ($ext !== '' && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'], true)) {
            return $ext;
        }

        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/avif' => 'avif',
            default => 'jpg',
        };
    }

    /**
     * Cache of WP author id → local User id so multi-page imports don't
     * re-query the same author repeatedly. `false` cached when a WP author
     * has no matching local user.
     *
     * @var array<int, int|false>
     */
    protected array $authorCache = [];

    /**
     * Maps a WP post's `author` integer (the WP user id) to a local User id
     * by looking up the row that was imported via UserImporter and has
     * `wordpress_id` set to the same value. Falls back to `$this->authorId`
     * (the admin running the import) when no local user is linked, so the
     * row never lands with a null author.
     */
    protected function resolveLocalAuthor(array $post): int
    {
        $wpAuthorId = (int) ($post['author'] ?? 0);

        if ($wpAuthorId > 0) {
            if (! array_key_exists($wpAuthorId, $this->authorCache)) {
                $this->authorCache[$wpAuthorId] = User::where('wordpress_id', $wpAuthorId)
                    ->value('id') ?: false;
            }
            if ($this->authorCache[$wpAuthorId] !== false) {
                return $this->authorCache[$wpAuthorId];
            }
        }

        return $this->authorId ?? (int) auth()->id();
    }

    protected function buildShortCode(string $slug, int $wpId): string
    {
        $base = Str::upper(Str::slug($slug, ''));
        $base = mb_substr($base, 0, 8);

        if ($base === '') {
            $base = 'WP' . $wpId;
            $base = mb_substr($base, 0, 8);
        }

        $candidate = $base;
        $suffix = 0;

        while (Story::where('short_code', $candidate)->exists()) {
            $suffix++;
            $suffixStr = (string) $suffix;
            $candidate = mb_substr($base, 0, 8 - mb_strlen($suffixStr)) . $suffixStr;

            if ($suffix > 999) {
                $candidate = mb_substr('WP' . $wpId, 0, 8);
                break;
            }
        }

        return $candidate;
    }

    protected function client(): PendingRequest
    {
        // Aggressive timeouts so a slow/unreachable WP doesn't hang the admin
        // request long enough to hit nginx's 60s gateway timeout. Worst-case
        // total per HTTP call: connect(5s) + total(15s) × (1 + 1 retry) = ~30s.
        // For larger imports use the artisan command, not the UI.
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
     * Decodes WordPress-rendered HTML strings: turns &#8217;, &#038;, &amp;
     * etc. back into real characters, trims whitespace, and strips any HTML
     * tags. Use on plain-text fields like titles and term names — never on
     * the full post content (we want that to keep its HTML).
     */
    protected function decodeHtmlText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(strip_tags($decoded));
    }

    /**
     * Quick reachability test that fails fast on common URL problems
     * (typos that don't resolve, dead hosts, not-a-WordPress-site, etc.).
     * Returns a human-readable error string on failure, or null on success.
     */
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
}
