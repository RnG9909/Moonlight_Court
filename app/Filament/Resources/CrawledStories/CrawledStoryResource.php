<?php

namespace App\Filament\Resources\CrawledStories;

use App\Filament\Resources\CrawledStories\Pages\CreateCrawledStory;
use App\Filament\Resources\CrawledStories\Pages\EditCrawledStory;
use App\Filament\Resources\CrawledStories\Pages\ListCrawledStories;
use App\Filament\Resources\CrawledStories\Schemas\CrawledStoryForm;
use App\Filament\Resources\CrawledStories\Tables\CrawledStoriesTable;
use App\Models\CrawledStory;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class CrawledStoryResource extends Resource
{
    protected static ?string $model = CrawledStory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static UnitEnum|string|null $navigationGroup = 'Tools';

    protected static ?string $navigationLabel = 'Story Crawler';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return CrawledStoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CrawledStoriesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListCrawledStories::route('/'),
            'create' => CreateCrawledStory::route('/create'),
            'edit'   => EditCrawledStory::route('/{record}/edit'),
        ];
    }
}
