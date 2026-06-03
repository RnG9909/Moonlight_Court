<?php

namespace App\Filament\Resources\CrawledStories\Tables;

use App\Models\CrawledStory;
use App\Services\Crawler\StoryCrawler;
use App\Services\Google\GoogleDocsExporter;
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
use Illuminate\Support\Str;

class CrawledStoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label('Title')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->limit(50)
                    ->description(fn (CrawledStory $r) => $r->author ?: null),

                TextColumn::make('source_domain')
                    ->label('Source')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        CrawledStory::STATUS_EXPORTED => 'success',
                        CrawledStory::STATUS_CRAWLED  => 'info',
                        CrawledStory::STATUS_PENDING  => 'gray',
                        CrawledStory::STATUS_FAILED   => 'danger',
                        default                        => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => ucfirst((string) ($state ?: 'pending')))
                    ->tooltip(fn (CrawledStory $r) => $r->error_message ?: null)
                    ->sortable(),

                TextColumn::make('synopsis')
                    ->label('Synopsis preview')
                    ->formatStateUsing(fn ($state) => Str::limit((string) $state, 80))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('google_doc_url')
                    ->label('Google Doc')
                    ->formatStateUsing(fn ($state) => $state ? 'Open' : '—')
                    ->url(fn ($state) => $state, shouldOpenInNewTab: true)
                    ->icon(fn ($state) => $state ? Heroicon::OutlinedArrowTopRightOnSquare : null)
                    ->toggleable(),

                TextColumn::make('crawled_at')
                    ->label('Crawled')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        CrawledStory::STATUS_PENDING  => 'Pending',
                        CrawledStory::STATUS_CRAWLED  => 'Crawled',
                        CrawledStory::STATUS_EXPORTED => 'Exported',
                        CrawledStory::STATUS_FAILED   => 'Failed',
                    ]),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    ViewAction::make(),
                    self::recrawlAction(),
                    self::exportToGoogleDocAction(),
                    self::openSourceAction(),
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
     * Re-fetches the URL and overwrites the extracted fields. Useful when
     * the source page has been updated since the original crawl, or when
     * the first crawl extracted bad data.
     */
    protected static function recrawlAction(): Action
    {
        return Action::make('recrawl')
            ->label('Re-crawl')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->action(function (CrawledStory $record) {
                try {
                    $data = app(StoryCrawler::class)->crawl($record->source_url);

                    $record->forceFill([
                        'title'         => $data['title'] ?? $record->title,
                        'author'        => $data['author'] ?? $record->author,
                        'synopsis'      => $data['synopsis'] ?? $record->synopsis,
                        'source_domain' => $data['source_domain'] ?? $record->source_domain,
                        'status'        => CrawledStory::STATUS_CRAWLED,
                        'error_message' => null,
                        'crawled_at'    => now(),
                    ])->save();

                    Notification::make()
                        ->title('Re-crawled')
                        ->body('Title and synopsis updated from the source.')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    $record->forceFill([
                        'status'        => CrawledStory::STATUS_FAILED,
                        'error_message' => $e->getMessage(),
                    ])->save();

                    Notification::make()
                        ->title('Re-crawl failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Creates a Google Doc in the LOGGED-IN admin's Drive. The story's
     * author has nothing to do with which Drive it goes to — only the
     * acting admin matters.
     */
    protected static function exportToGoogleDocAction(): Action
    {
        return Action::make('exportToGoogleDoc')
            ->label('Export to Google Doc')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('primary')
            ->visible(fn (CrawledStory $r) => $r->status === CrawledStory::STATUS_CRAWLED
                || $r->status === CrawledStory::STATUS_EXPORTED)
            ->requiresConfirmation()
            ->modalHeading('Export to your Google Drive?')
            ->modalDescription(function (CrawledStory $record) {
                $user = auth()->user();
                if (! $user?->hasGoogleConnection()) {
                    return 'You haven\'t connected a Google account yet. Go to your user profile → Connect Google first.';
                }
                return sprintf(
                    'A new Google Doc will be created in %s\'s Drive titled: "%s"',
                    $user->google_email ?: 'your connected account',
                    Str::limit((string) $record->title, 100),
                );
            })
            ->modalSubmitActionLabel('Create Doc')
            ->action(function (CrawledStory $record) {
                $user = auth()->user();
                if (! $user?->hasGoogleConnection()) {
                    Notification::make()
                        ->title('Google not connected')
                        ->body('Connect your Google account from your user profile first.')
                        ->warning()
                        ->send();
                    return;
                }

                try {
                    app(GoogleDocsExporter::class)->export($record, $user);

                    Notification::make()
                        ->title('Exported to Google Docs')
                        ->body('Click "Open" in the Google Doc column to view.')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Export failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Quick link to the original source page so the admin can compare what
     * was extracted against what's actually on the page.
     */
    protected static function openSourceAction(): Action
    {
        return Action::make('openSource')
            ->label('Open source')
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->url(fn (CrawledStory $r) => $r->source_url, shouldOpenInNewTab: true);
    }
}
