<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Scopes a Filament resource's queries so non-super-admin users only see
 * records they created (records whose `created_by` matches their id).
 *
 * Affects: listing tables, view/edit/delete page bindings.
 * Does NOT affect: ad-hoc model queries elsewhere (e.g. dropdown options
 * built via Category::pluck() in another resource's form).
 */
trait ScopesToOwner
{
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (! static::userSeesAllRecords()) {
            $query->where(static::getOwnerColumn(), auth()->id());
        }

        return $query;
    }

    /**
     * True when the current user should see every record (e.g. super admin).
     * Override to customize which roles bypass the scope.
     */
    protected static function userSeesAllRecords(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->hasRole('super_admin');
    }

    /**
     * Override if a model uses something other than `created_by` for ownership.
     */
    protected static function getOwnerColumn(): string
    {
        return 'created_by';
    }
}
