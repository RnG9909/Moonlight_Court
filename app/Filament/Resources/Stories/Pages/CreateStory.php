<?php

namespace App\Filament\Resources\Stories\Pages;

use App\Filament\Resources\Stories\StoryResource;
use App\Models\Status;
use App\Models\Story;
use App\Models\StoryMeta;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateStory extends CreateRecord
{
    protected static string $resource = StoryResource::class;

    /**
     * Tracks which submit button was clicked.
     */
    protected ?string $submitIntent = null;

    /**
     * Holds the meta fields stripped out before Story::create() runs.
     */
    protected array $metaData = [];

    /**
     * Two submit intents: Publish / Save as Draft, plus Cancel.
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('publish')
                ->label('Publish')
                ->keyBindings(['mod+s'])
                ->action(function () {
                    $this->submitIntent = 'published';
                    $this->create();
                }),

            Action::make('saveDraft')
                ->label('Save as Draft')
                ->color('gray')
                ->action(function () {
                    $this->submitIntent = 'draft';
                    $this->create();
                }),

            $this->getCancelFormAction(),
        ];
    }

    /**
     * Force the story's status based on which button was clicked, and
     * split off the meta fields before the Story model is filled.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $targetStatus = $this->submitIntent === 'published' ? 'published' : 'draft';

        $data['status_id'] = Status::forModel(Story::class)
            ->where('name', $targetStatus)
            ->value('id');

        // Default array columns to [] when the form omitted them.
        // The form no longer exposes Categories / Genres / Content Warning
        // pickers on create (hidden to reduce noise). `genres` is NOT NULL
        // in the DB so we MUST provide an empty array to avoid a constraint
        // violation; the other two are nullable so [] vs null is cosmetic.
        $data['genres'] = $data['genres'] ?? [];
        $data['categories'] = $data['categories'] ?? [];
        $data['content_warning'] = $data['content_warning'] ?? [];

        // Pull the meta fields out — Story::create() must not see them.
        $this->metaData = [
            'status_id'  => $data['meta_status_id'] ?? null,
            'age_rating' => $data['meta_age_rating'] ?? StoryMeta::AGE_RATING_EVERYONE,
        ];

        unset($data['meta_status_id'], $data['meta_age_rating']);

        return $data;
    }

    /**
     * After the story is saved, create its companion meta row.
     * The Auditable trait fills created_by/updated_by automatically.
     */
    protected function afterCreate(): void
    {
        $this->record->metas()->create($this->metaData);
    }
}
