<?php

namespace App\Jobs\WordPress;

use App\Models\Story;
use App\Services\WordPress\StoryPusher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes a Story to the configured WordPress site.
 *
 * Marked ShouldBeUnique so concurrent edits don't fire two pushes that race
 * each other — Laravel deduplicates by (job class + uniqueId) for up to 1h.
 */
class PushStoryToWordPress implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * Uniqueness window — Laravel won't queue a duplicate within this many
     * seconds. Just long enough to dedupe a typical "save → save again 5s
     * later" burst without dropping subsequent legitimate updates. The lock
     * also releases as soon as the job completes successfully, so sequential
     * edits where the worker keeps up are never affected.
     */
    public int $uniqueFor = 60;

    public function __construct(public int $storyId) {}

    public function uniqueId(): string
    {
        return (string) $this->storyId;
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(): void
    {
        $story = Story::with('author')->find($this->storyId);

        if (! $story) {
            Log::warning('PushStoryToWordPress: story no longer exists', ['story_id' => $this->storyId]);
            return;
        }

        $author = $story->author;

        if (! $author) {
            $story->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => 'Story has no author — set one before pushing to WordPress.',
            ])->saveQuietly();

            return;
        }

        $pusher = StoryPusher::forUser($author);

        if (! $pusher) {
            // Either sync is disabled globally, or the author hasn't supplied
            // WP credentials yet. Be specific so the admin knows what to fix.
            $reason = ! config('wordpress.sync.enabled')
                ? 'WordPress sync is disabled (WORDPRESS_SYNC_ENABLED=false).'
                : (! config('wordpress.sync.url')
                    ? 'No WordPress site URL configured (WORDPRESS_SYNC_URL).'
                    : sprintf(
                        'Author "%s" has not provided WordPress credentials. They can set them under their profile in Users.',
                        $author->name,
                    ));

            $story->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => $reason,
            ])->saveQuietly();

            return;
        }

        try {
            $story->forceFill([
                'wp_sync_status' => 'pending',
                'wp_sync_error' => null,
            ])->saveQuietly();

            $result = $pusher->push($story);

            // Detect "WP coerced our status" — most common cause of confusion.
            // The push succeeds (2xx) but the actual saved status differs from
            // what we asked for. Mark the sync as "synced" but record a warning
            // so the admin sees it didn't go where they expected.
            $warning = null;
            if (! empty($result['status_coerced'])) {
                $warning = sprintf(
                    'WordPress saved this as "%s" even though we asked for "%s". This usually means the WP account lacks the publish_%s capability for this post type.',
                    $result['actual_status'],
                    $result['requested_status'],
                    config('wordpress.sync.post_type'),
                );
            }

            $story->forceFill([
                'wordpress_source' => config('wordpress.sync.url'),
                'wordpress_id' => $result['wp_id'],
                'wp_sync_status' => 'synced',
                'wp_synced_at' => now(),
                'wp_sync_error' => $warning,   // null if no coercion
                'wp_sync_response' => $result,
            ])->saveQuietly();

            Log::info('Story pushed to WordPress', [
                'story_id' => $story->id,
                'wp_id' => $result['wp_id'],
                'method' => $result['method'],
                'requested_status' => $result['requested_status'],
                'actual_status' => $result['actual_status'],
                'coerced' => $result['status_coerced'] ?? false,
            ]);
        } catch (Throwable $e) {
            $story->forceFill([
                'wp_sync_status' => 'failed',
                'wp_sync_error' => mb_substr($e->getMessage(), 0, 5000),
            ])->saveQuietly();

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('PushStoryToWordPress permanently failed', [
            'story_id' => $this->storyId,
            'error' => $exception->getMessage(),
        ]);
    }
}
