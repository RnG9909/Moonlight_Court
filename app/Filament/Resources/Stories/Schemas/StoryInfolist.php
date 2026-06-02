<?php

namespace App\Filament\Resources\Stories\Schemas;

use App\Models\Category;
use App\Models\Genre;
use App\Models\Story;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;

class StoryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('title')
                    ->hiddenLabel()
                    ->size(TextSize::Large)
                    ->weight('bold')
                    ->columnSpanFull(),

                Grid::make(3)
                    ->schema([
                        Group::make([
                            Section::make('Description')
                                ->schema([
                                    TextEntry::make('description')
                                        ->hiddenLabel()
                                        ->html()
                                        ->placeholder('No description.'),
                                ]),

                            Section::make('Categorization')
                                ->schema([
                                    TextEntry::make('categories')
                                        ->label('Categories')
                                        ->badge()
                                        ->placeholder('—')
                                        ->state(fn (Story $record) => Category::whereIn('id', (array) $record->categories)->pluck('name')->all()),

                                    TextEntry::make('genres')
                                        ->label('Genres')
                                        ->badge()
                                        ->placeholder('—')
                                        ->state(fn (Story $record) => Genre::whereIn('id', (array) $record->genres)->pluck('name')->all()),

                                    TextEntry::make('tags')
                                        ->label('Tags')
                                        ->badge()
                                        ->placeholder('—')
                                        ->state(fn (Story $record) => collect((array) $record->tags)
                                            ->flatMap(fn ($tag) => array_filter(array_map('trim', explode(',', (string) $tag))))
                                            ->values()
                                            ->all()),

                                    TextEntry::make('content_warning')
                                        ->label('Content Warning')
                                        ->badge()
                                        ->color('warning')
                                        ->placeholder('—')
                                        ->state(fn (Story $record) => (array) $record->content_warning),
                                ]),
                        ])->columnSpan(2),

                        Group::make([
                            Section::make('Publish')
                                ->schema([
                                    TextEntry::make('short_code')->label('Short Code'),
                                    TextEntry::make('status.name')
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
                                                ->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                                    TextEntry::make('visibility.name')
                                                ->label('Visibility')
                                                ->badge()
                                                ->color(fn ($state) => match ($state) {
                                                    'public' => 'success',
                                                    'private' => 'warning',
                                                    'password protected' => 'danger',
                                                    default => 'gray',
                                                })
                                                ->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                                    TextEntry::make('publish_date')->label('Publish Date')->dateTime('Y-m-d H:i'),
                                    TextEntry::make('author.name')->label('Author'),
                                ]),

                            Section::make('Story Metadata')
                                ->schema([
                                    TextEntry::make('latestMeta.status.name')
                                        ->label('Story Progress')
                                        ->badge()
                                        ->color(fn ($state) => match ($state) {
                                            'Completed' => 'success',
                                            'Ongoing' => 'warning',
                                            'On Hold' => 'danger',
                                            default => 'gray',
                                        })
                                        ->state(fn (Story $record) => ucwords($record->metas()->latest('id')->first()?->status?->name))
                                        ->placeholder('No metadata yet.'),

                                    TextEntry::make('latestMeta.age_rating')
                                        ->label('Age Rating')
                                        ->badge()
                                        ->state(fn (Story $record) => $record->metas()->latest('id')->first()?->age_rating)
                                        ->placeholder('—'),
                                ]),

                            Section::make('Cover Image')
                                ->schema([
                                    ImageEntry::make('cover_image')
                                        ->hiddenLabel()
                                        ->disk('public')
                                        ->placeholder('No cover.'),
                                ])->collapsible(),
                        ])->columnSpan(1),
                    ])
                    ->columnSpanFull(),

                Section::make('Activity Log')
                    ->description('Last 20 changes to this story.')
                    ->schema([
                        RepeatableEntry::make('recent_activities')
                            ->hiddenLabel()
                            ->state(fn (Story $record) => $record->activities()
                                ->with('causer')
                                ->latest()
                                ->take(20)
                                ->get())
                            ->placeholder('No activity recorded yet.')
                            ->columns(3)
                            ->schema([
                                TextEntry::make('event')
                                    ->label('Event')
                                    ->badge()
                                    ->color(fn ($state) => match ($state) {
                                        'created' => 'success',
                                        'updated' => 'info',
                                        'deleted' => 'danger',
                                        'restored' => 'warning',
                                        default => 'gray',
                                    })
                                    ->formatStateUsing(fn ($state) => ucfirst((string) $state)),

                                TextEntry::make('causer.name')
                                    ->label('By')
                                    ->placeholder('System')
                                    ->icon(\Filament\Support\Icons\Heroicon::OutlinedUser),

                                TextEntry::make('created_at')
                                    ->label('When')
                                    ->state(fn ($record) => $record->created_at?->diffForHumans())
                                    ->tooltip(fn ($record) => $record->created_at?->format('l, F j, Y \a\t g:i A'))
                                    ->icon(\Filament\Support\Icons\Heroicon::OutlinedClock),

                                TextEntry::make('changes_summary')
                                    ->label('Changes')
                                    ->html()
                                    ->columnSpanFull()
                                    ->state(function ($record) {
                                        $props = $record->properties->toArray();
                                        $new = $props['attributes'] ?? [];
                                        $old = $props['old'] ?? [];

                                        if (empty($new)) {
                                            return '<span class="fi-text-gray-500">No field changes recorded.</span>';
                                        }

                                        $lines = [];
                                        foreach ($new as $field => $value) {
                                            $oldValue = $old[$field] ?? null;
                                            $oldStr = is_array($oldValue) ? json_encode($oldValue) : (string) ($oldValue ?? 'null');
                                            $newStr = is_array($value) ? json_encode($value) : (string) ($value ?? 'null');

                                            $oldStr = mb_substr($oldStr, 0, 80);
                                            $newStr = mb_substr($newStr, 0, 80);

                                            $lines[] = sprintf(
                                                '<div><strong>%s:</strong> <span style="color:#71717a">%s</span> → <span>%s</span></div>',
                                                e($field),
                                                e($oldStr),
                                                e($newStr),
                                            );
                                        }

                                        return implode('', $lines);
                                    }),
                            ]),
                    ])
                    ->collapsible()
                    ->collapsed()
                    ->columnSpanFull(),

            ]);
    }
}
