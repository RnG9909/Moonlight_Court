<?php

namespace App\Services\WordPress;

use App\Models\Category;
use App\Models\Chapter;
use App\Models\Status;
use App\Models\Story;
use App\Models\User;
use App\Models\Visibility;
use App\Support\TextNormalizer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imports fcn_chapter posts as Chapter rows.
 *
 * Critical detail: each chapter's parent story is linked via the
 * fictioneer_chapter_story meta key, which the WP REST API only exposes if
 * the companion plugin (v1.1.0+) is installed. Without it, every chapter
 * arrives orphan (story_id = null) and the importer flags them in the
 * report so the admin can fix the links from the Filament resource.
 *
 * Usage:
 *   (new ChapterImporter('https://example.com', 'admin', 'XXXX XXXX XXXX'))
 *       ->forPostType('fcn_chapter')
 *       ->forAuthor(auth()->id())
 *       ->maxPosts(500)
 *       ->dryRun(false)
 *       ->run();
 */
class ChapterImporter
{
    protected string $baseUrl;
    protected ?string $username = null;
    protected ?string $appPassword = null;

    protected int $maxPosts = 500;
    // 100 is the WP REST hard cap. Use it — chapter imports are typically
    // hundreds of records; halving page count is worth the bigger payload.
    protected int $perPage = 100;
    protected bool $dryRun = false;
    protected ?int $authorId = null;
    protected string $visibilityName = 'public';
    protected string $postType = 'fcn_chapter';

    protected array $previews = [];

    /**
     * WP post status → local Chapter status name.
     *
     * 'future' (WP's term for posts with a future publish date) is mapped to
     * its own 'scheduled' status locally — NOT 'draft' — so the chapter
     * list distinguishes the 183 queued-up future chapters from the 76
     * actual work-in-progress drafts. Without this, both pile up as
     * "draft" and you can't filter them apart.
     */
    protected array $statusMap = [
        'publish' => 'published',
        'draft' => 'draft',
        'pending' => 'pending review',
        'private' => 'unlisted',
        'future' => 'scheduled',
    ];

    /**
     * In-run cache of parent story lookups. Keyed by the WP story id from
     * the fictioneer_chapter_story meta; value is the LOCAL Story id (or
     * false when the parent doesn't exist locally).
     */
    protected array $storyResolutionCache = [];

    /**
     * Cache of WP author id → local User id. Same pattern as StoryImporter
     * — avoids re-querying the same author once per chapter (361 chapters
     * authored by ~5 users = 361 redundant queries without caching).
     *
     * @var array<int, int|false>
     */
    protected array $authorCache = [];

    /**
     * Cache: local story id → category id (matched by normalised title).
     * Built once on demand for the category auto-fill step.
     *
     * @var array<int, int|false>
     */
    protected array $storyToCategoryCache = [];

    /**
     * Cache: WP category id → local Story id, resolved by matching the WP
     * category name to a Story title (smart-quote normalised). Populated
     * lazily so we only fetch the WP categories endpoint when at least one
     * chapter actually needs the fallback.
     *
     * Stored as int|false: the int is the story id; false means we tried
     * and the WP category doesn't correspond to any local story.
     *
     * @var array<int, int|false>
     */
    protected array $wpCategoryToStoryCache = [];

    /** Whether we've already done the bulk fetch of WP categories. */
    protected bool $wpCategoriesPreloaded = false;

    /** Track which story ids were touched by this run so the post-import
     *  normalisation can scope `short_code` updates to just those stories.
     *
     * @var array<int, true>
     */
    protected array $affectedStoryIds = [];

    /** Stats surfaced in the preview/result for transparency */
    protected array $stats = [
        'parent_linked' => 0,
        'parent_missing_meta' => 0,
        'parent_not_imported_locally' => 0,
        // Re-import case: chapter existed locally as orphan, and on this run
        // we resolved a parent for it (e.g. plugin v1.1.0 now exposes meta).
        // Stored separately so the report shows healing distinct from new imports.
        'orphan_relinked' => 0,
        // Post-import normalisation stats
        'categories_assigned' => 0,
        'short_codes_normalised' => 0,
        'linker_matched' => 0,
        // Parent resolved via the chapter's WP category (fallback when
        // fictioneer_chapter_story meta isn't exposed — works because each
        // fcn_chapter on the source site sits in a category named after its
        // parent story).
        'parent_resolved_by_category' => 0,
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
        $this->postType = trim($type, " /\t\n\r\0\x0B") ?: 'fcn_chapter';
        return $this;
    }

    public function run(): array
    {
        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];
        $page = 1;

        if ($preflightError = $this->preflightCheck()) {
            return $this->emptyResult([$preflightError]);
        }

        $resolvedAuthorId = $this->authorId ?? auth()->id();
        if (! $resolvedAuthorId) {
            return $this->emptyResult(['No author id available — pass an authenticated user via forAuthor() or run while logged in.']);
        }
        $this->authorId = $resolvedAuthorId;

        $defaultStatusId = Status::forModel(Chapter::class)->where('name', 'draft')->value('id');
        $visibilityId = Visibility::where('name', $this->visibilityName)->value('id')
            ?? Visibility::where('name', 'public')->value('id');

        // Sanity check: chapter statuses must exist. If the StatusSeeder
        // wasn't re-run after adding Chapter statuses, we'd get null FK
        // violations. Bail with a clear message instead.
        if (! $defaultStatusId) {
            return $this->emptyResult([
                'Chapter statuses not seeded — run "php artisan db:seed --class=StatusSeeder" to create them.',
            ]);
        }

        $includeNonPublic = $this->isAuthenticated();

        // Critical: include meta so we can read fictioneer_chapter_story.
        // Without _fields containing 'meta', WP omits it from the response
        // even when the field IS exposed via the companion plugin.
        // `categories` is the strongest fallback when meta isn't exposed —
        // each fcn_chapter on WP belongs to a category that's named after
        // its parent story (1-to-1 convention used by the source site).
        $fields = ['id', 'date', 'slug', 'status', 'title', 'content', 'modified', 'author', 'meta', 'categories'];

        while ($imported + $skipped + $failed < $this->maxPosts) {
            try {
                $query = [
                    'per_page' => min($this->perPage, $this->maxPosts - ($imported + $skipped + $failed)),
                    'page' => $page,
                    '_fields' => implode(',', $fields),
                    'context' => $includeNonPublic ? 'edit' : 'view',
                ];

                if ($includeNonPublic) {
                    $query['status'] = 'publish,draft,pending,private,future';
                }

                $response = $this->client()
                    ->get($this->baseUrl . '/wp-json/wp/v2/' . $this->postType, $query);

                // Fall back to public-only if auth lacks edit_posts on this CPT.
                if ($response->status() === 400 && $includeNonPublic) {
                    $body = (string) $response->body();
                    if (str_contains($body, 'rest_forbidden_status') || str_contains($body, 'rest_forbidden_context')) {
                        $errors[] = 'Account lacks edit_posts capability on this CPT — falling back to published-only (and "view" context, meta may be hidden).';
                        $includeNonPublic = false;
                        unset($query['status']);
                        $query['context'] = 'view';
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

                foreach ($posts as $post) {
                    if ($imported + $skipped + $failed >= $this->maxPosts) {
                        break 2;
                    }
                    try {
                        $result = $this->importPost($post, $defaultStatusId, $visibilityId, $errors);
                        $result ? $imported++ : $skipped++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = sprintf('WP chapter #%s: %s', $post['id'] ?? '?', $e->getMessage());
                        Log::error('WP chapter import failed for post', [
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
                Log::error('WP chapter import fetch failed', ['error' => $e->getMessage()]);
                break;
            }
        }

        // Post-import normalisation. Three steps, all skip when dry-running:
        //   1. Run ChapterParentLinker so any chapters left orphan because the
        //      WP companion plugin (v1.1.0+) isn't installed get matched via
        //      the title-prefix fallback. This also catches chapters whose
        //      parent meta points to a story imported in a LATER pass.
        //   2. Backfill categories for chapters that got their story_id from
        //      step 1 (and thus weren't auto-categorised at create time).
        //   3. Rewrite each affected story's `short_code` to the dominant
        //      chapter prefix used in its chapters' titles. This is the
        //      "production-ready short_code" the admin would otherwise have
        //      to fix by hand — e.g. "Princess in The Cage" → PTC instead
        //      of PRINCESS, matching the author's WP convention.
        if (! $this->dryRun) {
            $this->normalizeAfterImport($errors);
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => $errors,
            'dry_run' => $this->dryRun,
            'previews' => $this->previews,
            'chapter_stats' => $this->stats,
        ];
    }

    /**
     * One-shot cleanup after all chapters have been pulled. Runs the
     * title-prefix linker, backfills any missing categories, and rewrites
     * story short_codes to match the dominant chapter prefix. Idempotent —
     * safe to re-run on an already-imported dataset.
     */
    protected function normalizeAfterImport(array &$errors): void
    {
        // 1. Title-prefix linker for any chapters left orphan after the
        //    create loop. Returns counts; we surface only the "linker_matched"
        //    figure to the import report.
        try {
            $linkerResult = (new ChapterParentLinker())->dryRun(false)->run();
            $this->stats['linker_matched'] = $linkerResult['matched'] ?? 0;

            // Use matched_story_ids (NOT previews) so we track every story
            // touched, not just the first 50 in the preview window. Critical
            // for sites with many stories — previews-only would silently
            // miss short_code normalisation on stories beyond the 50th.
            foreach ($linkerResult['matched_story_ids'] ?? [] as $sid) {
                $this->affectedStoryIds[$sid] = true;
            }
        } catch (\Throwable $e) {
            $errors[] = 'Post-import linker failed: ' . $e->getMessage();
        }

        // 2. Backfill categories for chapters that got a parent in step 1 but
        //    still have no category. This catches the title-prefix-matched
        //    ones plus any pre-existing orphans that just got healed.
        try {
            $assigned = 0;
            Chapter::whereNull('categories')
                ->whereNotNull('story_id')
                ->chunkById(200, function ($chunk) use (&$assigned) {
                    foreach ($chunk as $chapter) {
                        $catId = $this->resolveStoryCategory($chapter->story_id);
                        if (! $catId) {
                            continue;
                        }
                        $chapter->categories = [$catId];
                        $chapter->saveQuietly();
                        $assigned++;
                    }
                });
            $this->stats['categories_assigned'] += $assigned;
        } catch (\Throwable $e) {
            $errors[] = 'Post-import category backfill failed: ' . $e->getMessage();
        }

        // 3. Rewrite each affected story's short_code to its dominant chapter
        //    prefix. Scope to stories the import touched (either created
        //    chapters under them, or linker matched chapters to them) to
        //    avoid touching stories that don't have chapters in this dataset.
        try {
            $renamed = 0;
            $storyIds = array_keys($this->affectedStoryIds);
            if (! empty($storyIds)) {
                $renamed = $this->normalizeStoryShortCodes($storyIds, $errors);
            }
            $this->stats['short_codes_normalised'] = $renamed;
        } catch (\Throwable $e) {
            $errors[] = 'Post-import short_code normalisation failed: ' . $e->getMessage();
        }
    }

    /**
     * For each given story id, find the dominant chapter-title prefix and
     * rewrite the story's short_code to match. Skips stories with no titled
     * chapters and skips when the rename would collide with another story.
     *
     * @return int number of short_codes actually changed
     */
    protected function normalizeStoryShortCodes(array $storyIds, array &$errors): int
    {
        $changed = 0;

        foreach (Story::whereIn('id', $storyIds)->get() as $story) {
            $chapters = $story->chapters()
                ->where('title', 'like', '% | %')
                ->get(['title']);

            $prefixCounts = [];
            foreach ($chapters as $ch) {
                $prefix = trim(explode(' | ', $ch->title, 2)[0]);
                if ($prefix === '') {
                    continue;
                }
                $prefixCounts[$prefix] = ($prefixCounts[$prefix] ?? 0) + 1;
            }

            if (empty($prefixCounts)) {
                continue;
            }
            arsort($prefixCounts);
            $dominant = (string) array_key_first($prefixCounts);

            // short_code column is varchar(8). Skip any prefix that would
            // overflow rather than silently truncating.
            if (mb_strlen($dominant) > 8) {
                $errors[] = sprintf(
                    'Story #%d (%s): chapter prefix "%s" is %d chars, max 8 — short_code not normalised.',
                    $story->id, $story->title, $dominant, mb_strlen($dominant),
                );
                continue;
            }

            if ($dominant === $story->short_code) {
                continue;
            }

            $collide = Story::where('short_code', $dominant)
                ->where('id', '!=', $story->id)
                ->exists();
            if ($collide) {
                $errors[] = sprintf(
                    'Story #%d "%s": short_code "%s" already in use by another story — left as "%s".',
                    $story->id, $story->title, $dominant, $story->short_code,
                );
                continue;
            }

            // saveQuietly so the booted() saved hook doesn't queue a push job.
            // The short_code rename is local-only; admins push manually if
            // they want the WP slug to follow.
            $story->forceFill(['short_code' => $dominant])->saveQuietly();
            $changed++;
        }

        return $changed;
    }

    protected function importPost(array $post, int $defaultStatusId, int $visibilityId, array &$errors): bool
    {
        $wpId = (int) $post['id'];

        $existing = Chapter::where('wordpress_source', $this->baseUrl)
            ->where('wordpress_id', $wpId)
            ->first();

        if ($existing) {
            // Re-import healing: if the existing local row is orphan, try to
            // resolve a parent now. Same two strategies the create path uses:
            //   1. fictioneer_chapter_story meta (canonical, needs plugin v1.1.0+)
            //   2. WP category match → story by name (works without plugin)
            // Counts as "skipped" for the import total but bumps
            // orphan_relinked so the report shows the healing distinctly.
            if ($existing->story_id === null) {
                $healedStoryId = null;

                $parentWpId = $this->extractParentStoryId($post);
                if ($parentWpId !== null && $parentWpId > 0) {
                    $healedStoryId = $this->resolveLocalStoryId($parentWpId);
                }

                if ($healedStoryId === null) {
                    $wpCatIds = is_array($post['categories'] ?? null) ? $post['categories'] : [];
                    foreach ($wpCatIds as $wpCatId) {
                        $candidate = $this->resolveStoryFromWpCategory((int) $wpCatId, $errors);
                        if ($candidate) {
                            $healedStoryId = $candidate;
                            break;
                        }
                    }
                }

                if ($healedStoryId !== null) {
                    if (! $this->dryRun) {
                        // saveQuietly so the booted() hook doesn't queue a
                        // push job — we're only repairing a local link.
                        $existing->story_id = $healedStoryId;
                        $existing->saveQuietly();
                        $this->affectedStoryIds[$healedStoryId] = true;
                    }
                    $this->stats['orphan_relinked']++;
                }
            }
            return false;
        }

        $title = $this->decodeHtmlText((string) ($post['title']['rendered'] ?? 'Untitled'));
        if ($title === '') {
            $title = 'Untitled';
        }
        $content = (string) ($post['content']['rendered'] ?? '');
        $slug = (string) ($post['slug'] ?? '');
        $publishDate = ! empty($post['date']) ? \Carbon\Carbon::parse($post['date']) : now();

        $wpStatus = (string) ($post['status'] ?? 'publish');
        $statusName = $this->statusMap[$wpStatus] ?? 'draft';
        $statusId = Status::forModel(Chapter::class)->where('name', $statusName)->value('id') ?? $defaultStatusId;

        // Parent story resolution via fictioneer_chapter_story meta.
        // We tolerate it being absent (meta not exposed → plugin missing)
        // OR being set to a story we haven't imported locally yet.
        $parentWpId = $this->extractParentStoryId($post);
        $localStoryId = null;
        $parentReason = null;

        if ($parentWpId === null) {
            // No meta at all — plugin probably not installed.
            $this->stats['parent_missing_meta']++;
            $parentReason = 'fictioneer_chapter_story meta not exposed (install companion plugin v1.1.0+)';
        } else {
            $localStoryId = $this->resolveLocalStoryId($parentWpId);
            if ($localStoryId === null) {
                $this->stats['parent_not_imported_locally']++;
                $parentReason = sprintf('WP story #%d hasn\'t been imported locally yet', $parentWpId);
            } else {
                $this->stats['parent_linked']++;
            }
        }

        // Category-based fallback — works without the v1.1.0 plugin.
        // For each WP category id on this chapter, look up the local Story
        // whose title matches the category name (smart-quote normalised).
        // First hit wins. Critical for sites where author shorthand prefixes
        // (LDL, PDD, MYMS) don't match either the story's short_code or its
        // title acronym, which would otherwise leave the chapter orphan.
        if ($localStoryId === null) {
            $wpCatIds = is_array($post['categories'] ?? null) ? $post['categories'] : [];
            foreach ($wpCatIds as $wpCatId) {
                $candidate = $this->resolveStoryFromWpCategory((int) $wpCatId, $errors);
                if ($candidate) {
                    $localStoryId = $candidate;
                    $parentReason = null;
                    $this->stats['parent_resolved_by_category']++;
                    break;
                }
            }
        }

        // Optional meta fields that round-trip on push.
        $meta = is_array($post['meta'] ?? null) ? $post['meta'] : [];
        $listTitle = $this->decodeHtmlText((string) ($meta['fictioneer_chapter_list_title'] ?? '')) ?: null;
        $group = $this->decodeHtmlText((string) ($meta['fictioneer_chapter_group'] ?? '')) ?: null;

        // Order = unix timestamp so ordering matches WP publish order by default.
        // Admins can reshuffle from the chapter resource later.
        $sortOrder = $publishDate?->timestamp ?? time();

        if ($this->dryRun) {
            $this->previews[] = [
                'wp_id' => $wpId,
                'title' => $title,
                'slug' => $slug,
                'status' => $statusName,
                'publish_date' => $publishDate?->format('Y-m-d H:i'),
                'parent_wp_id' => $parentWpId,
                'parent_local_id' => $localStoryId,
                'parent_reason' => $parentReason,
                'list_title' => $listTitle,
                'group' => $group,
                'content_chars' => strlen($content),
            ];
            return true;
        }

        // Author: prefer the local user whose wordpress_id matches the WP
        // post's author. Falls back to the importing admin when no local
        // user is linked yet.
        $authorId = $this->resolveLocalAuthor($post);

        // Categories: auto-fill by matching parent story title to category
        // of the same name (smart-quote normalised). Done at import time so
        // every chapter lands with the right category from the start —
        // no post-import backfill needed for new imports.
        $categories = null;
        if ($localStoryId) {
            $catId = $this->resolveStoryCategory($localStoryId);
            if ($catId) {
                $categories = [$catId];
                $this->stats['categories_assigned']++;
            }
        }

        Chapter::create([
            'wordpress_source' => $this->baseUrl,
            'wordpress_id' => $wpId,
            'story_id' => $localStoryId,
            'title' => $title,
            'slug' => $slug ?: null,
            'content' => $content,
            'list_title' => $listTitle,
            'chapter_group' => $group,
            'sort_order' => $sortOrder,
            'status_id' => $statusId,
            'visibility_id' => $visibilityId,
            'publish_date' => $publishDate,
            'author_id' => $authorId,
            'categories' => $categories,
        ]);

        if ($localStoryId) {
            $this->affectedStoryIds[$localStoryId] = true;
        }

        return true;
    }

    /**
     * Maps a WP post's `author` integer to a local User id by matching
     * User.wordpress_id. Falls back to the importing admin.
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

    /**
     * Maps a WP category id → local Story id, using the convention that on
     * the source site every fcn_chapter sits in a category named after its
     * parent story. We:
     *
     *   1. Lazy-load the WP categories endpoint ONCE (single API call) to
     *      learn WP cat id → name. Skipped entirely when no chapter needs
     *      this fallback.
     *   2. Cache per-resolution so the same WP category referenced by 60
     *      different chapters resolves with one DB query.
     *
     * Returns null when the WP category doesn't correspond to any local
     * story (e.g. a chapter tagged with a tangential category that isn't
     * a story name).
     */
    protected function resolveStoryFromWpCategory(int $wpCategoryId, array &$errors): ?int
    {
        if ($wpCategoryId <= 0) {
            return null;
        }

        $this->preloadWpCategories($errors);

        if (array_key_exists($wpCategoryId, $this->wpCategoryToStoryCache)) {
            $cached = $this->wpCategoryToStoryCache[$wpCategoryId];
            return $cached === false ? null : $cached;
        }

        // Not in cache means preloadWpCategories didn't know about it OR the
        // resolution failed. Treat as no-match.
        return null;
    }

    /**
     * Fetches every WP category (or every one referenced by chapters
     * imported so far) and maps id → resolved local Story id, populating
     * $wpCategoryToStoryCache. Single API call.
     */
    protected function preloadWpCategories(array &$errors): void
    {
        if ($this->wpCategoriesPreloaded) {
            return;
        }
        $this->wpCategoriesPreloaded = true;

        try {
            // Most Fictioneer sites have <100 categories total; per_page=100
            // covers the typical case in one call. For sites with more,
            // pagination kicks in below.
            $page = 1;
            $allTerms = [];
            do {
                $response = $this->client()->get(
                    $this->baseUrl . '/wp-json/wp/v2/categories',
                    [
                        'per_page' => 100,
                        'page' => $page,
                        '_fields' => 'id,name,slug',
                    ],
                );
                if (! $response->successful()) {
                    $errors[] = sprintf(
                        'Could not preload WP categories for parent-resolution fallback (HTTP %d). Chapters whose meta is missing will stay orphan.',
                        $response->status(),
                    );
                    return;
                }
                $terms = $response->json() ?: [];
                $allTerms = array_merge($allTerms, $terms);
                $totalPages = (int) $response->header('X-WP-TotalPages');
                $page++;
            } while ($totalPages > 0 && $page <= $totalPages && count($allTerms) < 1000);

            // Build the WP cat id → local Story id map. Match by Category
            // NAME, normalised for smart quotes, against Story.title.
            $stories = Story::all(['id', 'title']);
            $storiesByNormalisedTitle = [];
            foreach ($stories as $s) {
                $key = TextNormalizer::quotes($s->title);
                if (! isset($storiesByNormalisedTitle[$key])) {
                    $storiesByNormalisedTitle[$key] = $s->id;
                }
            }

            foreach ($allTerms as $term) {
                $wpCatId = (int) ($term['id'] ?? 0);
                $name = $this->decodeHtmlText((string) ($term['name'] ?? ''));
                if ($wpCatId === 0 || $name === '') {
                    continue;
                }
                $key = TextNormalizer::quotes($name);
                $this->wpCategoryToStoryCache[$wpCatId] = $storiesByNormalisedTitle[$key] ?? false;
            }
        } catch (\Throwable $e) {
            $errors[] = 'WP categories preload failed: ' . $e->getMessage();
        }
    }

    /**
     * Maps a local Story id → matching local Category id (where Category.name
     * matches Story.title, smart-quote normalised). Caches per-run.
     */
    protected function resolveStoryCategory(int $storyId): ?int
    {
        if (array_key_exists($storyId, $this->storyToCategoryCache)) {
            $cached = $this->storyToCategoryCache[$storyId];
            return $cached === false ? null : $cached;
        }

        $story = Story::find($storyId);
        if (! $story) {
            $this->storyToCategoryCache[$storyId] = false;
            return null;
        }

        $needle = TextNormalizer::quotes($story->title);
        $categoryId = Category::whereNull('deleted_at')
            ->get(['id', 'name'])
            ->first(fn ($c) => TextNormalizer::quotes($c->name) === $needle)
            ?->id;

        $this->storyToCategoryCache[$storyId] = $categoryId ?: false;
        return $categoryId ?: null;
    }

    /**
     * Pulls the parent story id from a fcn_chapter REST payload. Returns null
     * if the meta block is missing entirely (plugin not installed) so we can
     * report the cause distinctly from "linked to a story we don't have".
     *
     * Tolerant of multiple shapes WP might return:
     *   - integer:  ['meta' => ['fictioneer_chapter_story' => 296]]
     *   - string:   ['meta' => ['fictioneer_chapter_story' => "296"]]
     *   - missing:  ['meta' => []]  or  meta key absent
     */
    protected function extractParentStoryId(array $post): ?int
    {
        if (! isset($post['meta']) || ! is_array($post['meta'])) {
            return null;
        }
        if (! array_key_exists('fictioneer_chapter_story', $post['meta'])) {
            return null;
        }
        $raw = $post['meta']['fictioneer_chapter_story'];
        if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
            // Explicitly null/zero counts as "no parent set on WP", not
            // "meta missing" — different operational meaning.
            return 0;
        }
        return (int) $raw;
    }

    /**
     * Looks up the local Story id for a given WP story id, caching results
     * across the run. Returns null when no local story matches.
     */
    protected function resolveLocalStoryId(int $wpStoryId): ?int
    {
        if ($wpStoryId === 0) {
            return null;
        }
        if (array_key_exists($wpStoryId, $this->storyResolutionCache)) {
            return $this->storyResolutionCache[$wpStoryId] ?: null;
        }

        $localId = Story::where('wordpress_source', $this->baseUrl)
            ->where('wordpress_id', $wpStoryId)
            ->value('id');

        $this->storyResolutionCache[$wpStoryId] = $localId ?: false;
        return $localId;
    }

    protected function emptyResult(array $errors): array
    {
        return [
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => $errors,
            'dry_run' => $this->dryRun,
            'previews' => [],
            'chapter_stats' => $this->stats,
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

    protected function decodeHtmlText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(strip_tags($decoded));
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
            return 'Could not reach ' . $this->baseUrl . ' — ' . $e->getMessage();
        } catch (\Throwable $e) {
            return 'Could not reach ' . $this->baseUrl . ' — ' . $e->getMessage();
        }
    }
}
