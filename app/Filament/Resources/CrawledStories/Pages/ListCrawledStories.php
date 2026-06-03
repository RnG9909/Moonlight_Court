<?php

namespace App\Filament\Resources\CrawledStories\Pages;

use App\Filament\Resources\CrawledStories\CrawledStoryResource;
use App\Models\CrawledStory;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCrawledStories extends ListRecords
{
    protected static string $resource = CrawledStoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Crawl new URL')
                ->icon(\Filament\Support\Icons\Heroicon::OutlinedPlusCircle),
        ];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')
                ->badge(fn () => CrawledStory::count()),

            'crawled' => Tab::make('Crawled')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CrawledStory::STATUS_CRAWLED))
                ->badge(fn () => CrawledStory::where('status', CrawledStory::STATUS_CRAWLED)->count())
                ->badgeColor('info'),

            'exported' => Tab::make('Exported')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CrawledStory::STATUS_EXPORTED))
                ->badge(fn () => CrawledStory::where('status', CrawledStory::STATUS_EXPORTED)->count())
                ->badgeColor('success'),

            'failed' => Tab::make('Failed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CrawledStory::STATUS_FAILED))
                ->badge(fn () => CrawledStory::where('status', CrawledStory::STATUS_FAILED)->count())
                ->badgeColor('danger'),
        ];
    }
}
