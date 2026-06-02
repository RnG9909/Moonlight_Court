<?php

namespace App\Models;

use App\Jobs\WordPress\PushStoryToWordPress;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasStatuses;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Story extends Model
{
    use Auditable, HasFactory, HasStatuses, LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('story')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'short_code',
        'chapter_prefix',
        'title',
        'description',
        'cover_image',
        'status_id',
        'visibility_id',
        'publish_date',
        'categories',
        'tags',
        'genres',
        'author_id',
        'content_warning',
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
            'tags' => 'array',
            'genres' => 'array',
            'categories' => 'array',
            'content_warning' => 'array',
            'wp_sync_response' => 'array',
        ];
    }

    /**
     * Auto-dispatch the push job when a Story is created/updated and config
     * has WORDPRESS_SYNC_ENABLED + WORDPRESS_AUTO_PUSH both turned on.
     *
     * Three guards:
     *  1. Config switches off → skip.
     *  2. Empty save (no field changes AND not a fresh create) → skip. Eloquent
     *     still fires `saved` on a no-op save; without this, clicking Save with
     *     nothing changed would push (and waste a WP API call).
     *  3. Only sync-metadata columns changed → skip. Without this, the job's
     *     own status writes (wp_sync_status, etc.) would re-trigger the
     *     dispatcher and loop.
     */
    protected static function booted(): void
    {
        static::saved(function (Story $story): void {
            if (! config('wordpress.sync.enabled')) {
                return;
            }
            if (! config('wordpress.sync.auto_push_on_save')) {
                return;
            }

            // Guard 0: import-just-happened. Fresh imports always set
            // wordpress_id + wordpress_source on create. Skip the push —
            // we just RECEIVED this data from WP, no reason to send it back
            // immediately. Manual creates never set wordpress_id so the
            // intended "create on WP" path is unaffected.
            if ($story->wasRecentlyCreated && $story->wordpress_id && $story->wordpress_source) {
                return;
            }

            $changes = $story->getChanges();

            // Guard 2: no field changes AND this isn't a fresh insert → skip.
            if (empty($changes) && ! $story->wasRecentlyCreated) {
                return;
            }

            // Guard 3: ping-pong — only sync columns changed.
            $syncColumns = [
                'wp_sync_status', 'wp_synced_at', 'wp_sync_error',
                'wp_sync_response', 'wordpress_id', 'wordpress_source',
                // Audit columns updated by the job itself also count as no-op.
                'updated_at', 'updated_by',
            ];
            if (! empty($changes) && empty(array_diff(array_keys($changes), $syncColumns))) {
                return;
            }

            PushStoryToWordPress::dispatch($story->id)
                ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                ->onQueue(config('wordpress.sync.queue_name'));
        });
    }

    public function visibility(): BelongsTo
    {
        return $this->belongsTo(Visibility::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(StoryMeta::class);
    }

    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class)->orderBy('sort_order');
    }
}
