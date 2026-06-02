<?php

namespace App\Filament\Resources\Chapters\Tables;

use App\Jobs\WordPress\PushChapterToWordPress;
use App\Models\Chapter;
use App\Models\Status;
use App\Models\Story;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class ChaptersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->limit(50)
                    ->description(fn (Chapter $r) => $r->list_title ?: null),

                TextColumn::make('story.title')
                    ->label('Story')
                    ->searchable()
                    ->sortable()
                    ->limit(30)
                    ->placeholder('— orphan —')
                    ->color(fn (Chapter $r) => $r->story_id ? null : 'danger'),

                TextColumn::make('status.name')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'published' => 'success',
                        'scheduled' => 'primary',
                        'draft' => 'warning',
                        'pending review' => 'danger',
                        'unlisted' => 'info',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => ucfirst((string) $state))
                    ->sortable(),

                TextColumn::make('author.name')
                    ->label('Author')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('publish_date')
                    ->label('Publish')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),

                TextColumn::make('wp_sync_status')
                    ->label('WP Sync')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'synced' => 'success',
                        'pending' => 'info',
                        'failed' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => ucfirst((string) ($state ?: 'idle')))
                    // Tooltip still surfaces any warning detail (e.g. "WP coerced
                    // status to draft") so the info isn't lost — it just no longer
                    // recolours the badge to amber. Synced is always green.
                    ->tooltip(fn (Chapter $record) => $record->wp_sync_error
                        ?: ($record->wp_synced_at?->format('Y-m-d H:i') ?? null))
                    ->sortable()
                    ->toggleable(),
            ])
            ->defaultSort('publish_date', 'desc')
            ->filters([
                SelectFilter::make('story_id')
                    ->label('Story')
                    ->options(fn () => Story::orderBy('title')->pluck('title', 'id'))
                    ->searchable()
                    ->preload(),

                SelectFilter::make('status_id')
                    ->label('Status')
                    ->options(fn () => Status::forModel(Chapter::class)->pluck('name', 'id'))
                    ->multiple()
                    ->preload(),

                TrashedFilter::make(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    ViewAction::make(),
                    self::viewOnWordPressAction(),
                    self::pushToWordPressAction(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    self::pushBulkToWordPressAction(),
                ]),
            ]);
    }

    protected static function viewOnWordPressAction(): Action
    {
        return Action::make('viewOnWordPress')
            ->label('View on WP')
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->visible(fn (Chapter $record) => ! empty($record->wp_sync_response['wp_id'] ?? null))
            ->url(function (Chapter $record) {
                $resp = $record->wp_sync_response ?? [];
                $isPublic = ($resp['actual_status'] ?? null) === 'publish';
                return $isPublic
                    ? ($resp['link'] ?? null)
                    : ($resp['edit_url'] ?? null);
            }, shouldOpenInNewTab: true);
    }

    protected static function pushToWordPressAction(): Action
    {
        return Action::make('pushToWordPress')
            ->label('Push to WP')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('info')
            ->requiresConfirmation()
            ->modalHeading('Push chapter to WordPress?')
            ->modalDescription(function (Chapter $record) {
                if (! config('wordpress.sync.enabled')) {
                    return 'WordPress sync is currently disabled (.env: WORDPRESS_SYNC_ENABLED=false).';
                }
                if (! $record->story_id) {
                    return 'This chapter has no parent story. Set one before pushing — chapters need fictioneer_chapter_story to be linked on the WP side.';
                }
                if (! $record->story?->wordpress_id) {
                    return 'The parent story "' . $record->story?->title . '" has not been pushed to WordPress yet. Push the story first so the chapter can be linked to it.';
                }
                $isUpdate = ! empty($record->wordpress_id);
                return $isUpdate
                    ? sprintf('Update WP chapter post #%d (linked to story "%s").', $record->wordpress_id, $record->story->title)
                    : sprintf('Create a new WP chapter post linked to story "%s" (WP id %d).', $record->story->title, $record->story->wordpress_id);
            })
            ->modalSubmitActionLabel('Queue push')
            ->action(function (Chapter $record) {
                if (! config('wordpress.sync.enabled')) {
                    Notification::make()->title('Sync disabled')->body('Set WORDPRESS_SYNC_ENABLED=true in .env first.')->danger()->send();
                    return;
                }

                PushChapterToWordPress::dispatch($record->id)
                    ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                    ->onQueue(config('wordpress.sync.queue_name'));

                Notification::make()->title('Push queued')->body('A worker will deliver this chapter to WordPress shortly.')->success()->send();
            });
    }

    /**
     * Bulk push — handy after a big import to sync every freshly-imported
     * chapter to WP in one click. Each chapter still goes through its own
     * job (with its own author's credentials) so failures are isolated.
     */
    protected static function pushBulkToWordPressAction(): \Filament\Actions\BulkAction
    {
        return \Filament\Actions\BulkAction::make('pushSelectedToWp')
            ->label('Push selected to WP')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('info')
            ->requiresConfirmation()
            ->modalDescription(fn ($records) => sprintf(
                'Queue %d chapter%s for push. Each runs as its own job using its author\'s credentials.',
                count($records),
                count($records) === 1 ? '' : 's',
            ))
            ->action(function ($records) {
                $queued = 0;
                foreach ($records as $record) {
                    PushChapterToWordPress::dispatch($record->id)
                        ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                        ->onQueue(config('wordpress.sync.queue_name'));
                    $queued++;
                }
                Notification::make()->title('Pushes queued')->body("Queued {$queued} chapters for sync.")->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }
}
