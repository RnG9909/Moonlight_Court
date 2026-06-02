<?php

namespace App\Jobs\WordPress;

use App\Models\Chapter;
use App\Services\WordPress\ChapterPusher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mirror of PushStoryToWordPress for chapter records. Same uniqueness window,
 * same retry/backoff strategy, same wp_sync_* persistence pattern — only the
 * pusher class and the model differ.
 */
class PushChapterToWordPress implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    public function __construct(public int $chapterId) {}

    public function uniqueId(): string
    {
        return (string) $this->chapterId;
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(): void
    {
        $chapter = Chapter::with(['author', 'story'])->find($this->chapterId);

        if (! $chapter) {
            Log::warning('PushChapterToWordPress: chapter no longer exists', ['chapter_id' => $this->chapterId]);
            return;
        }

        // Refuse without a parent story — pushing a chapter without
        // fictioneer_chapter_story makes it orphan on the public site.
        if (! $chapter->story_id || ! $chapter->story) {
            $chapter->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => 'Chapter has no parent story — set one before pushing to WordPress.',
            ])->saveQuietly();
            return;
        }

        $author = $chapter->author;

        if (! $author) {
            $chapter->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => 'Chapter has no author — set one before pushing to WordPress.',
            ])->saveQuietly();
            return;
        }

        $pusher = ChapterPusher::forUser($author);

        if (! $pusher) {
            $reason = ! config('wordpress.sync.enabled')
                ? 'WordPress sync is disabled (WORDPRESS_SYNC_ENABLED=false).'
                : (! config('wordpress.sync.url')
                    ? 'No WordPress site URL configured (WORDPRESS_SYNC_URL).'
                    : sprintf(
                        'Author "%s" has not provided WordPress credentials. They can set them under their profile in Users.',
                        $author->name,
                    ));

            $chapter->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => $reason,
            ])->saveQuietly();

            return;
        }

        try {
            $chapter->forceFill([
                'wp_sync_status' => 'pending',
                'wp_sync_error' => null,
            ])->saveQuietly();

            $result = $pusher->push($chapter);

            // Status coercion warning — WP saved a status different from what
            // we asked for, usually due to publish_* capability missing.
            $warnings = [];
            if (! empty($result['status_coerced'])) {
                $warnings[] = sprintf(
                    'WordPress saved this as "%s" even though we asked for "%s". The WP account likely lacks the publish_* capability for the chapter CPT.',
                    $result['actual_status'],
                    $result['requested_status'],
                );
            }
            // Meta warning — fictioneer_chapter_story didn't round-trip.
            if (! empty($result['meta_warning'])) {
                $warnings[] = $result['meta_warning'];
            }

            $chapter->forceFill([
                'wordpress_source' => config('wordpress.sync.url'),
                'wordpress_id' => $result['wp_id'],
                'wp_sync_status' => 'synced',
                'wp_synced_at' => now(),
                'wp_sync_error' => $warnings ? implode("\n\n", $warnings) : null,
                'wp_sync_response' => $result,
            ])->saveQuietly();

            Log::info('Chapter pushed to WordPress', [
                'chapter_id' => $chapter->id,
                'wp_id' => $result['wp_id'],
                'parent_wp_id' => $result['parent_wp_id'],
                'method' => $result['method'],
                'coerced' => $result['status_coerced'] ?? false,
            ]);
        } catch (Throwable $e) {
            $chapter->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => mb_substr($e->getMessage(), 0, 5000),
            ])->saveQuietly();

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('PushChapterToWordPress permanently failed', [
            'chapter_id' => $this->chapterId,
            'error' => $exception->getMessage(),
        ]);
    }
}
