<?php

namespace App\Models;

use App\Jobs\WordPress\PushChapterToWordPress;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasStatuses;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Chapter — a single chapter belonging to a Story. Mirrors Story's structure
 * for WP-sync purposes (own wordpress_id, own wp_sync_* columns, own author).
 *
 * The story_id link is intentionally nullable: chapters can land unlinked if
 * the import runs before the WP companion plugin v1.1.0+ is deployed (which
 * exposes the fictioneer_chapter_story meta). Admins fix the link from the
 * chapter edit page.
 */
class Chapter extends Model
{
    use Auditable, HasFactory, HasStatuses, LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('chapter')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'story_id',
        'title',
        'slug',
        'content',
        'list_title',
        'chapter_group',
        'categories',
        'sort_order',
        'status_id',
        'visibility_id',
        'publish_date',
        'author_id',
        'wordpress_source',
        'wordpress_id',
        'wp_sync_status',
        'wp_synced_at',
        'wp_sync_error',
        'wp_sync_response',
    ];

    protected function casts(): array
    {
        return [
            'publish_date' => 'datetime',
            'wp_synced_at' => 'datetime',
            'sort_order' => 'integer',
            'categories' => 'array',
            'wp_sync_response' => 'array',
        ];
    }

    /**
     * Auto-dispatch the push job when a Chapter is created/updated and config
     * has WORDPRESS_SYNC_ENABLED + WORDPRESS_AUTO_PUSH both turned on.
     *
     * Mirrors Story::booted() — same three guards:
     *   1. Config switches off → skip.
     *   2. Empty save (no field changes AND not a fresh create) → skip.
     *      Eloquent fires `saved` on no-op saves; without this guard, clicking
     *      Save with nothing changed would queue a push and waste an API call.
     *   3. Only sync-metadata columns changed → skip. Without this, the job's
     *      own wp_sync_* writes would re-trigger the dispatcher and loop.
     */
    protected static function booted(): void
    {
        static::saved(function (Chapter $chapter): void {
            if (! config('wordpress.sync.enabled')) {
                return;
            }
            if (! config('wordpress.sync.auto_push_on_save')) {
                return;
            }

            // Guard 0: import-just-happened.
            // Fresh imports always set wordpress_id + wordpress_source on
            // create — that's how we know the row originated FROM WP, not
            // from a local admin clicking Create. Pushing back immediately
            // would be a wasted round-trip (and during chapter imports it
            // produces 361 spurious failed jobs because parent links aren't
            // resolved yet). Manual creates never set wordpress_id so this
            // guard only catches imports.
            if ($chapter->wasRecentlyCreated && $chapter->wordpress_id && $chapter->wordpress_source) {
                return;
            }

            $changes = $chapter->getChanges();

            if (empty($changes) && ! $chapter->wasRecentlyCreated) {
                return;
            }

            $syncColumns = [
                'wp_sync_status', 'wp_synced_at', 'wp_sync_error',
                'wp_sync_response', 'wordpress_id', 'wordpress_source',
                'updated_at', 'updated_by',
            ];
            if (! empty($changes) && empty(array_diff(array_keys($changes), $syncColumns))) {
                return;
            }

            PushChapterToWordPress::dispatch($chapter->id)
                ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                ->onQueue(config('wordpress.sync.queue_name'));
        });
    }

    public function story(): BelongsTo
    {
        return $this->belongsTo(Story::class);
    }

    public function visibility(): BelongsTo
    {
        return $this->belongsTo(Visibility::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
