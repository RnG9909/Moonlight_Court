<?php

namespace App\Filament\Resources\CrawledStories\Pages;

use App\Filament\Resources\CrawledStories\CrawledStoryResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditCrawledStory extends EditRecord
{
    protected static string $resource = CrawledStoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
