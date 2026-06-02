<?php

namespace App\Services\WordPress;

use App\Models\Chapter;
use App\Models\Story;
use Illuminate\Support\Str;

/**
 * Resolves orphan Chapter rows (story_id = null) to their parent Story
 * using the title prefix convention "{ACRONYM} | {chapter text}".
 *
 * Useful when the Fictioneer companion plugin can't be installed (or hasn't
 * been yet) — we trade canonical fictioneer_chapter_story meta for a best-
 * effort title parse that catches the typical author convention.
 *
 * Match strategy (first hit wins):
 *
 *   1. EXACT prefix → Story.chapter_prefix
 *      Configured per-story by the admin. Highest confidence; covers the
 *      "LDL → Lazy Daily Life" case where the WP acronym doesn't follow
 *      our auto-derived short_code.
 *
 *   2. EXACT prefix → Story.short_code
 *      Catches stories where the author happens to use the same shorthand
 *      we derived (e.g. "TEOS | Chapter 1" → short_code "TEOS").
 *
 *   3. EXACT prefix → title acronym (article-stripped)
 *      Generates a candidate acronym from each story's title by stripping
 *      articles (the, a, an) and taking the first letter of each remaining
 *      word. Catches "WA | Chapter 3" → "The White Archduke" → "WA".
 *
 *   4. No match → leave orphan
 *      Reported back so admin can configure chapter_prefix and re-run.
 *
 * All matches are case-insensitive on the prefix (so "ldl" matches "LDL").
 */
class ChapterParentLinker
{
    protected bool $dryRun = false;

    /**
     * Words to skip when generating the title-acronym fallback. Lowercase.
     * Articles + common joiners that authors typically drop from acronyms.
     */
    protected array $stopWords = ['the', 'a', 'an', 'of', 'in', 'on', 'and', 'or', 'to', 'for', 'with'];

    public function dryRun(bool $on = true): static
    {
        $this->dryRun = $on;
        return $this;
    }

    /**
     * Walk every orphan chapter and try to resolve a parent story.
     *
     * Returns:
     *   [
     *     'matched'        => int total now linked,
     *     'matched_by'     => ['chapter_prefix' => N, 'short_code' => N, 'acronym' => N],
     *     'unmatched'      => int still orphan,
     *     'unmatched_prefixes' => ['LDL' => 60, 'PTC' => 50, ...],
     *     'previews'       => first 50 [chapter_id, title, prefix, story_id, strategy, story_title]
     *     'dry_run'        => bool,
     *   ]
     */
    public function run(): array
    {
        // Build lookup tables ONCE so the chapter loop is O(n) not O(n*m).
        $stories = Story::query()->get(['id', 'short_code', 'chapter_prefix', 'title']);

        $byChapterPrefix = []; // lowercased prefix → story id
        $byShortCode     = []; // lowercased short_code → story id
        $byAcronym       = []; // lowercased acronym  → story id

        foreach ($stories as $story) {
            if ($story->chapter_prefix) {
                $byChapterPrefix[mb_strtolower($story->chapter_prefix)] = $story->id;
            }
            if ($story->short_code) {
                $byShortCode[mb_strtolower($story->short_code)] = $story->id;
            }
            $acronym = $this->titleAcronym((string) $story->title);
            if ($acronym !== '') {
                // Don't overwrite an existing acronym match — first story wins
                // so the user can fix collisions by configuring chapter_prefix.
                $byAcronym[mb_strtolower($acronym)] ??= $story->id;
            }
        }

        $matched = 0;
        $matchedBy = ['chapter_prefix' => 0, 'short_code' => 0, 'acronym' => 0];
        $unmatchedPrefixes = [];
        $previews = [];
        // Track EVERY story the linker touched (not just preview rows). The
        // ChapterImporter uses this to scope short_code normalisation, so
        // capping at 50 would miss stories beyond that and leave their
        // short_code stuck as the slug-derived default.
        $matchedStoryIds = [];

        Chapter::whereNull('story_id')
            ->chunkById(200, function ($chapters) use (
                &$matched,
                &$matchedBy,
                &$unmatchedPrefixes,
                &$previews,
                $byChapterPrefix,
                $byShortCode,
                $byAcronym,
            ) {
                foreach ($chapters as $chapter) {
                    $prefix = $this->extractPrefix((string) $chapter->title);

                    if ($prefix === null) {
                        $unmatchedPrefixes['(no prefix)'] = ($unmatchedPrefixes['(no prefix)'] ?? 0) + 1;
                        continue;
                    }

                    $key = mb_strtolower($prefix);
                    $storyId = null;
                    $strategy = null;

                    if (isset($byChapterPrefix[$key])) {
                        $storyId = $byChapterPrefix[$key];
                        $strategy = 'chapter_prefix';
                    } elseif (isset($byShortCode[$key])) {
                        $storyId = $byShortCode[$key];
                        $strategy = 'short_code';
                    } elseif (isset($byAcronym[$key])) {
                        $storyId = $byAcronym[$key];
                        $strategy = 'acronym';
                    }

                    if ($storyId === null) {
                        $unmatchedPrefixes[$prefix] = ($unmatchedPrefixes[$prefix] ?? 0) + 1;
                        continue;
                    }

                    $matched++;
                    $matchedBy[$strategy]++;
                    $matchedStoryIds[$storyId] = true;

                    if (count($previews) < 50) {
                        $previews[] = [
                            'chapter_id' => $chapter->id,
                            'title'      => $chapter->title,
                            'prefix'     => $prefix,
                            'story_id'   => $storyId,
                            'strategy'   => $strategy,
                        ];
                    }

                    if (! $this->dryRun) {
                        // saveQuietly so the booted() saved hook doesn't queue
                        // a push job — we're only repairing a local link, not
                        // changing the chapter's content.
                        $chapter->story_id = $storyId;

                        // Clear stale "no parent story" failures left over from
                        // import-time push attempts. The chapter is no longer
                        // orphan, so the reason for the failure is gone. Other
                        // failure reasons (auth, network, etc.) are preserved.
                        if ($chapter->wp_sync_status === 'failed'
                            && is_string($chapter->wp_sync_error)
                            && str_contains($chapter->wp_sync_error, 'no parent story')
                        ) {
                            $chapter->wp_sync_status = 'idle';
                            $chapter->wp_sync_error = null;
                        }

                        $chapter->saveQuietly();
                    }
                }
            });

        // Enrich preview rows with story title (one extra query, not per-row).
        if (! empty($previews)) {
            $storyTitles = Story::whereIn('id', array_unique(array_column($previews, 'story_id')))
                ->pluck('title', 'id')
                ->all();
            foreach ($previews as &$row) {
                $row['story_title'] = $storyTitles[$row['story_id']] ?? '?';
            }
        }

        arsort($unmatchedPrefixes);

        return [
            'matched'             => $matched,
            'matched_by'          => $matchedBy,
            'unmatched'           => array_sum($unmatchedPrefixes),
            'unmatched_prefixes'  => $unmatchedPrefixes,
            'previews'            => $previews,
            'matched_story_ids'   => array_keys($matchedStoryIds),
            'dry_run'             => $this->dryRun,
        ];
    }

    /**
     * Pulls the bit before " | " from a chapter title. Returns null when the
     * separator isn't present (e.g. "Epilogue") — those chapters cannot be
     * matched by this strategy.
     */
    protected function extractPrefix(string $title): ?string
    {
        if (! str_contains($title, ' | ')) {
            return null;
        }
        $prefix = trim(explode(' | ', $title, 2)[0]);
        return $prefix === '' ? null : $prefix;
    }

    /**
     * Title → article-stripped acronym. "The White Archduke" → "WA".
     * "May Flowers Bloom in My Arms" → "MFBMA". Strips smart-quote
     * apostrophes so "I've Laid..." → "IL", not "I'L".
     */
    protected function titleAcronym(string $title): string
    {
        // Normalise punctuation to spaces so commas/colons aren't part of words
        $clean = preg_replace('/[\p{P}\p{S}]/u', ' ', $title) ?? $title;
        $words = preg_split('/\s+/', trim($clean)) ?: [];

        $letters = '';
        foreach ($words as $word) {
            $w = mb_strtolower($word);
            if ($w === '' || in_array($w, $this->stopWords, true)) {
                continue;
            }
            $letters .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $letters;
    }
}
