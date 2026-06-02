<?php

namespace App\Filament\Resources\Stories\Pages;

use App\Filament\Resources\Stories\StoryResource;
use App\Models\Status;
use App\Models\Story;
use App\Models\StoryMeta;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditStory extends EditRecord
{
    protected static string $resource = StoryResource::class;

    /**
     * Holds the meta fields stripped out before Story::update() runs.
     */
    protected array $metaData = [];

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    /**
     * Load the latest meta values into the form fields on page open
     * so the user sees the current Story Progress and Age Rating.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $meta = $this->record->metas()->latest('id')->first();

        // Use existing meta if present, otherwise fall back to sensible defaults
        // so stories created before the meta wiring still show non-empty fields.
        $data['meta_status_id'] = $meta?->status_id
            ?? Status::forModel(StoryMeta::class)->where('name', 'ongoing')->value('id');

        $data['meta_age_rating'] = $meta?->age_rating
            ?? StoryMeta::AGE_RATING_EVERYONE;

        return $data;
    }

    /**
     * Split the meta fields out before Story::update() — they aren't on
     * the Story model's fillable list, so the meta fields would be
     * rejected otherwise.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->metaData = [
            'status_id' => $data['meta_status_id'] ?? null,
            'age_rating' => $data['meta_age_rating'] ?? StoryMeta::AGE_RATING_EVERYONE,
        ];

        unset($data['meta_status_id'], $data['meta_age_rating']);

        return $data;
    }

    /**
     * Persist the meta changes. Updates the latest meta row if one exists,
     * otherwise creates one (for stories that somehow have no meta yet).
     */
    protected function afterSave(): void
    {
        $meta = $this->record->metas()->latest('id')->first();

        if ($meta) {
            $meta->update($this->metaData);
        } else {
            $this->record->metas()->create($this->metaData);
        }
    }
}
