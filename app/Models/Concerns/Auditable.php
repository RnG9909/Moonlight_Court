<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Auto-fills created_by / updated_by / deleted_by audit columns when an
 * authenticated user performs the action. Safe to use on models with or
 * without SoftDeletes — the deleted_by hooks only register if the model
 * uses SoftDeletes.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::creating(function (Model $model): void {
            if ($userId = self::currentUserId()) {
                $model->created_by ??= $userId;
                $model->updated_by ??= $userId;
            }
        });

        static::updating(function (Model $model): void {
            if ($userId = self::currentUserId()) {
                $model->updated_by = $userId;
            }
        });

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::deleting(function (Model $model): void {
                if ($model->isForceDeleting()) {
                    return;
                }

                if ($userId = self::currentUserId()) {
                    $model->deleted_by = $userId;
                    $model->saveQuietly();
                }
            });

            static::restoring(function (Model $model): void {
                $model->deleted_by = null;
            });
        }
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'updated_by');
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'deleted_by');
    }

    protected static function currentUserId(): ?int
    {
        return auth()->check() ? auth()->id() : null;
    }
}
