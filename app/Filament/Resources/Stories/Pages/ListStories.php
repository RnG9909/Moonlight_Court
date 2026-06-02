<?php

namespace App\Filament\Resources\Stories\Pages;

use App\Filament\Resources\Stories\StoryResource;
use App\Models\Status;
use App\Models\Story;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListStories extends ListRecords
{
    protected static string $resource = StoryResource::class;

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
                ->badge(fn () => Story::count()),
        ];

        foreach (Status::forModel(Story::class)->orderBy('id')->get() as $status) {
            $tabs[$status->name] = Tab::make(ucwords($status->name))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status_id', $status->id))
                ->badge(fn () => Story::where('status_id', $status->id)->count())
                ;
        }

        return $tabs;
    }
}
