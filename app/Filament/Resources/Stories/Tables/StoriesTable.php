<?php

namespace App\Filament\Resources\Stories\Tables;

use App\Jobs\WordPress\PushStoryToWordPress;
use App\Models\Status;
use App\Models\Story;
use App\Models\Visibility;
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
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class StoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('cover_image')
                    ->label('Cover')
                    ->disk('public')
                    ->height(40)
                    ->width(28)
                    ->square()
                    ->defaultImageUrl(url('/images/no-cover.svg')),

                TextColumn::make('short_code')
                    ->label('Code')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->limit(40),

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

                TextColumn::make('visibility.name')
                    ->label('Visibility')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'public' => 'success',
                        'private' => 'warning',
                        'password protected' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => ucfirst((string) $state))
                    ->sortable(),

                TextColumn::make('author.name')
                    ->label('Author')
                    ->searchable()
                    ->sortable(),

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
                    ->tooltip(fn (Story $record) => $record->wp_sync_error
                        ?: ($record->wp_synced_at?->format('Y-m-d H:i') ?? null))
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status_id')
                    ->label('Status')
                    ->options(fn () => Status::forModel(Story::class)->pluck('name', 'id'))
                    ->multiple()
                    ->preload(),

                SelectFilter::make('visibility_id')
                    ->label('Visibility')
                    ->options(fn () => Visibility::pluck('name', 'id'))
                    ->multiple()
                    ->preload(),

                TrashedFilter::make(),
            ])
            ->recordActions([
                // All five actions collapse into one "..." dropdown so the
                // table row stays clean. The order here is the menu order.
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
                ]),
            ]);
    }

    /**
     * Opens the synced WP post in a new tab. Picks the public permalink when
     * the post was actually published, or the WP admin edit URL when WP saved
     * it as a draft/pending (since the public URL would 404).
     */
    protected static function viewOnWordPressAction(): Action
    {
        return Action::make('viewOnWordPress')
            ->label('View on WP')
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->visible(fn (Story $record) => ! empty($record->wp_sync_response['wp_id'] ?? null))
            ->url(function (Story $record) {
                $resp = $record->wp_sync_response ?? [];
                // Draft/pending/private posts 404 on the public link — use the
                // admin edit URL so the user can actually see them.
                $isPubliclyVisible = ($resp['actual_status'] ?? null) === 'publish';
                return $isPubliclyVisible
                    ? ($resp['link'] ?? null)
                    : ($resp['edit_url'] ?? null);
            }, shouldOpenInNewTab: true);
    }

    /**
     * Manual row action that queues a single Story for push.
     * Always queues the job — never pushes synchronously, so the UI stays fast.
     */
    protected static function pushToWordPressAction(): Action
    {
        return Action::make('pushToWordPress')
            ->label('Push to WP')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('info')
            ->requiresConfirmation()
            ->modalHeading('Push to WordPress?')
            ->modalDescription(function (Story $record) {
                if (! config('wordpress.sync.enabled')) {
                    return 'WordPress sync is currently disabled in .env (WORDPRESS_SYNC_ENABLED=false).';
                }

                $isUpdate = ! empty($record->wordpress_id);

                return $isUpdate
                    ? sprintf('Update WP post #%d on %s with this story\'s current content.', $record->wordpress_id, config('wordpress.sync.url'))
                    : sprintf('Create a new WP post on %s from this story.', config('wordpress.sync.url'));
            })
            ->modalSubmitActionLabel('Queue push')
            ->action(function (Story $record) {
                if (! config('wordpress.sync.enabled')) {
                    Notification::make()
                        ->title('Sync disabled')
                        ->body('Set WORDPRESS_SYNC_ENABLED=true in .env and provide credentials.')
                        ->danger()
                        ->send();
                    return;
                }

                PushStoryToWordPress::dispatch($record->id)
                    ->onConnection(config('wordpress.sync.queue_connection') ?: null)
                    ->onQueue(config('wordpress.sync.queue_name'));

                Notification::make()
                    ->title('Push queued')
                    ->body('A worker will deliver this story to WordPress shortly.')
                    ->success()
                    ->send();
            });
    }
}
