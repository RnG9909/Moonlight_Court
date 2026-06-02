<?php

namespace App\Filament\Resources\Chapters\Pages;

use App\Filament\Resources\Chapters\ChapterResource;
use App\Models\Category;
use App\Models\Chapter;
use App\Models\Status;
use App\Models\Story;
use App\Support\TextNormalizer;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateChapter extends CreateRecord
{
    protected static string $resource = ChapterResource::class;

    protected ?string $submitIntent = null;

    /**
     * Pre-fill story_id from `?story=X` in the URL (used by the "Add New
     * Chapter" button on Story edit). Category auto-fill now happens silently
     * in mutateFormDataBeforeCreate so we don't need to fill it here.
     */
    protected function fillForm(): void
    {
        $data = [];

        $storyId = (int) request()->query('story', 0);
        if ($storyId > 0 && Story::whereKey($storyId)->exists()) {
            $data['story_id'] = $storyId;
        }

        $this->form->fill($data);
    }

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

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $targetStatus = $this->submitIntent === 'published' ? 'published' : 'draft';

        $data['status_id'] = Status::forModel(Chapter::class)
            ->where('name', $targetStatus)
            ->value('id');

        // Default sort_order to current epoch (matches importer convention)
        // when admin didn't supply one.
        if (empty($data['sort_order'])) {
            $data['sort_order'] = time();
        }

        // Auto-assign category by matching the parent story's title to a
        // category of the same name. Smart-quote / curly-quote normalisation
        // is applied to both sides because WordPress-imported titles use
        // curly quotes (Emperor\u{2019}s) while categories on this site use
        // straight ASCII (Emperor's) — without normalising, an exact-match
        // lookup misses 4+ stories.
        if (! empty($data['story_id'])) {
            $story = Story::find($data['story_id']);
            if ($story) {
                $needle = TextNormalizer::quotes($story->title);
                $categoryId = Category::whereNull('deleted_at')
                    ->get(['id', 'name'])
                    ->first(fn ($c) => TextNormalizer::quotes($c->name) === $needle)
                    ?->id;
                if ($categoryId) {
                    $data['categories'] = [$categoryId];
                }
            }
        }

        return $data;
    }
}
