<?php

namespace App\Models;

use App\Jobs\WordPress\PushStoryToWordPress;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasStatuses;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class StoryMeta extends Model
{
    use Auditable, HasFactory, HasStatuses, LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('story_meta')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public const AGE_RATING_EVERYONE = 'Everyone';

    public const AGE_RATING_TEEN = 'Teen';

    public const AGE_RATING_MATURE = 'Mature';

    public const AGE_RATING_ADULTS = 'Adults';

    public const AGE_RATINGS = [
        self::AGE_RATING_EVERYONE,
        self::AGE_RATING_TEEN,
        self::AGE_RATING_MATURE,
        self::AGE_RATING_ADULTS,
    ];

    protected $fillable = [
        'story_id',
        'status_id',
        'age_rating',
    ];

    public function story(): BelongsTo
    {
        return $this->belongsTo(Story::class);
    }

    /**
     * When a StoryMeta is saved on its own (or via the Story form's afterSave
     * hook), queue a push of the parent story so the WP side gets the latest
     * status / age rating. ShouldBeUnique on the job dedupes against the
     * Story::saved dispatch if both fire in the same lifecycle.
     */
    protected static function booted(): void
    {
        static::saved(function (StoryMeta $meta): void {
            if (! config('wordpress.sync.enabled')) {
                return;
            }
            if (! config('wordpress.sync.auto_push_on_save')) {
                return;
            }
            if (! $meta->story_id) {
                return;
            }

            // Guard 0: meta created as part of a story import.
            // StoryImporter creates the Story first (which has wordpress_id +
            // wordpress_source set) and then creates a StoryMeta for it. The
            // meta is brand-new locally but the underlying story is straight
            // from WP — pushing it back is a wasted round-trip.
            if ($meta->wasRecentlyCreated
                && $meta->story
                && $meta->story->wordpress_id
                && $meta->story->wordpress_source
            ) {
                return;
            }

            // Skip empty saves — only push when meta actually changed (or was
            // just created). Matches the equivalent guard on Story::booted().
            $changes = $meta->getChanges();
            if (empty($changes) && ! $meta->wasRecentlyCreated) {
                return;
            }

            // If only audit timestamps changed, that isn't a real meta update.
            $auditOnly = ['updated_at', 'updated_by', 'created_at', 'created_by'];
            if (! empty($changes) && empty(array_diff(array_keys($changes), $auditOnly))) {
                return;
            }

            PushStoryToWordPress::dispatch($meta->story_id)
                ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                ->onQueue(config('wordpress.sync.queue_name'));
        });
    }
}
