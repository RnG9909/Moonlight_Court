<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UsersResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;

class ListUsers extends ListRecords
{
    protected static string $resource = UsersResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make('All')
                ->badge(fn () => \App\Models\User::count()),

            'no_role' => Tab::make('No role')
                ->modifyQueryUsing(fn (Builder $query) => $query->doesntHave('roles'))
                ->badge(fn () => \App\Models\User::doesntHave('roles')->count()),
        ];

        foreach (Role::orderBy('name')->get() as $role) {
            $tabs[$role->name] = Tab::make(ucwords(str_replace('_', ' ', $role->name)))
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas(
                    'roles',
                    fn (Builder $q) => $q->whereKey($role->getKey())
                ))
                ->badge(fn () => \App\Models\User::role($role->name)->count());
        }

        return $tabs;
    }
}
