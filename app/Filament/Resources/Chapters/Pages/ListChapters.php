<?php

namespace App\Filament\Resources\Chapters\Pages;

use App\Filament\Resources\Chapters\ChapterResource;
use App\Models\Chapter;
use App\Models\Status;
use App\Services\WordPress\ChapterParentLinker;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListChapters extends ListRecords
{
    protected static string $resource = ChapterResource::class;

    /**
     * Most recent linker run, so the confirm action can re-use the dry-run
     * preview without re-querying the database.
     */
    public array $lastLinkResult = [];

    protected function getHeaderActions(): array
    {
        return [
            // Title-prefix matcher — links orphan chapters to their parent
            // Story by parsing the "PREFIX | Chapter N" convention. Used when
            // the WP companion plugin isn't available to expose the canonical
            // fictioneer_chapter_story meta.
            $this->linkOrphansAction(),

            CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make('All')
                ->badge(fn () => Chapter::count()),

            // Orphan tab — chapters whose parent story link is missing.
            // Surfaces the cleanup workload from imports done before the
            // companion plugin was deployed.
            'orphan' => Tab::make('Orphan')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('story_id'))
                ->badge(fn () => Chapter::whereNull('story_id')->count())
                ->badgeColor('danger'),
        ];

        foreach (Status::forModel(Chapter::class)->orderBy('id')->get() as $status) {
            $tabs[$status->name] = Tab::make(ucwords($status->name))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status_id', $status->id))
                ->badge(fn () => Chapter::where('status_id', $status->id)->count());
        }

        return $tabs;
    }

    /**
     * "Link orphans by title prefix" header action. Two-stage flow:
     *
     *   1. Click → runs a DRY-RUN of ChapterParentLinker, opens a modal
     *      showing how many would be matched (and via which strategy) plus
     *      the unmatched prefixes so the admin can spot patterns.
     *   2. Modal Confirm → re-runs with dry-run off, applies the links,
     *      shows a success toast with totals.
     *
     * Always uses dry-run for the preview so the modal can show real numbers
     * without committing — the actual write happens on confirm.
     */
    protected function linkOrphansAction(): Action
    {
        return Action::make('linkOrphansByTitlePrefix')
            ->label('Link orphans by title')
            ->icon(Heroicon::OutlinedLink)
            ->color('warning')
            ->visible(fn () => Chapter::whereNull('story_id')->exists())
            ->modalHeading('Link orphan chapters to stories')
            ->modalDescription(function () {
                // Compute the preview on modal open so the user sees fresh
                // numbers — they may have just edited chapter_prefix on a
                // story and want to see the impact.
                $this->lastLinkResult = (new ChapterParentLinker())
                    ->dryRun(true)
                    ->run();

                $r = $this->lastLinkResult;
                return sprintf(
                    'Match strategy: configured prefix (%d) + short_code (%d) + title acronym (%d). %d chapters can be linked. %d would stay orphan.',
                    $r['matched_by']['chapter_prefix'],
                    $r['matched_by']['short_code'],
                    $r['matched_by']['acronym'],
                    $r['matched'],
                    $r['unmatched'],
                );
            })
            ->modalWidth(Width::FourExtraLarge)
            ->modalContent(fn () => view('filament.pages.partials.chapter-link-preview', [
                'result' => $this->lastLinkResult,
            ]))
            ->modalSubmitActionLabel(fn () => 'Apply ' . ($this->lastLinkResult['matched'] ?? 0) . ' links')
            ->modalSubmitAction(fn ($action) => ($this->lastLinkResult['matched'] ?? 0) === 0
                ? $action->hidden()
                : $action)
            ->action(function () {
                $result = (new ChapterParentLinker())->dryRun(false)->run();

                $body = sprintf(
                    'Linked %d chapter%s (%d via configured prefix, %d via short_code, %d via title acronym). %d still orphan.',
                    $result['matched'],
                    $result['matched'] === 1 ? '' : 's',
                    $result['matched_by']['chapter_prefix'],
                    $result['matched_by']['short_code'],
                    $result['matched_by']['acronym'],
                    $result['unmatched'],
                );

                Notification::make()
                    ->title('Linker complete')
                    ->body($body)
                    ->success()
                    ->send();
            });
    }
}
