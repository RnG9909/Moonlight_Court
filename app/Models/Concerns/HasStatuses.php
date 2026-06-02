<?php

namespace App\Models\Concerns;

use App\Models\Status;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Adds a per-class lookup of valid statuses to the host model.
 *
 * Each row in the `statuses` table carries a `model_name` column holding the
 * fully-qualified class name (e.g. App\Models\Story). This trait:
 *
 *   - exposes Model::statuses() — query for all statuses applicable to the
 *     model class (filtered by model_name = static::class)
 *   - exposes Model::status() — BelongsTo to the currently assigned status
 *   - validates assignment of status_id at runtime: throws if the chosen
 *     status doesn't belong to this model class
 */
trait HasStatuses
{
    /**
     * BelongsTo: the currently assigned status row.
     */
    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    /**
     * Query for all statuses applicable to this model class.
     * Not a true MorphMany (no model_id), but conceptually the same idea.
     *
     * Usage: $story->statuses()->get()  or  Story::query()->first()->statuses()->pluck('name')
     */
    public function statuses()
    {
        return Status::query()->where('model_name', static::class);
    }

    /**
     * Validating mutator on status_id.
     * Throws if the assigned status doesn't belong to this model class.
     */
    protected function statusId(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                if ($value === null) {
                    return $value;
                }

                $status = Status::query()->whereKey($value)->first();

                if (! $status) {
                    throw new InvalidArgumentException(
                        "Status #{$value} does not exist."
                    );
                }

                if ($status->model_name !== static::class) {
                    throw new InvalidArgumentException(sprintf(
                        'Status "%s" (#%d) belongs to %s, not %s.',
                        $status->name,
                        $status->id,
                        $status->model_name ?? 'null',
                        static::class,
                    ));
                }

                return $value;
            },
        );
    }
}
