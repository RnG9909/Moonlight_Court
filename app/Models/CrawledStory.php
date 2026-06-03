<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A row in the crawl pipeline: paste a URL → fetch → extract synopsis →
 * optionally export to Google Docs. Each row tracks one URL through the
 * pipeline so the admin can see what worked, retry failures, and find
 * already-exported docs without re-crawling.
 */
class CrawledStory extends Model
{
    use Auditable, HasFactory, LogsActivity, SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('crawled_story')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public const STATUS_PENDING  = 'pending';
    public const STATUS_CRAWLED  = 'crawled';
    public const STATUS_FAILED   = 'failed';
    public const STATUS_EXPORTED = 'exported';

    protected $fillable = [
        'source_url',
        'source_domain',
        'title',
        'author',
        'synopsis',
        'status',
        'google_doc_id',
        'google_doc_url',
        'error_message',
        'crawled_at',
        'exported_at',
    ];

    protected function casts(): array
    {
        return [
            'crawled_at' => 'datetime',
            'exported_at' => 'datetime',
        ];
    }
}
