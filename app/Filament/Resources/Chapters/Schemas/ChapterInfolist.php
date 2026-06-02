<?php

namespace App\Filament\Resources\Chapters\Schemas;

use App\Models\Chapter;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;

class ChapterInfolist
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
                            Section::make('Content')
                                ->schema([
                                    TextEntry::make('content')
                                        ->hiddenLabel()
                                        ->html()
                                        ->placeholder('No content.'),
                                ]),
                        ])->columnSpan(2),

                        Group::make([
                            Section::make('Parent Story')
                                ->schema([
                                    TextEntry::make('story.title')
                                        ->label('Story')
                                        ->placeholder('— orphan —')
                                        ->url(fn (Chapter $r) => $r->story_id
                                            ? route('filament.admin.resources.stories.view', ['record' => $r->story_id])
                                            : null),
                                ]),

                            Section::make('Publish')
                                ->schema([
                                    TextEntry::make('slug')->label('URL slug')->placeholder('—'),
                                    TextEntry::make('status.name')
                                        ->label('Status')
                                        ->badge()
                                        ->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                                    TextEntry::make('visibility.name')
                                        ->label('Visibility')
                                        ->badge()
                                        ->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                                    TextEntry::make('publish_date')->label('Publish Date')->dateTime('Y-m-d H:i'),
                                    TextEntry::make('author.name')->label('Author'),
                                ]),

                            Section::make('Fictioneer meta')
                                ->schema([
                                    TextEntry::make('list_title')->label('List title')->placeholder('—'),
                                    TextEntry::make('chapter_group')->label('Group')->placeholder('—'),
                                    TextEntry::make('sort_order')->label('Sort order'),
                                ]),

                            Section::make('WordPress sync')
                                ->schema([
                                    TextEntry::make('wp_sync_status')
                                        ->label('Status')
                                        ->badge()
                                        ->color(fn ($state) => match ($state) {
                                            'synced' => 'success',
                                            'pending' => 'info',
                                            'failed' => 'danger',
                                            default => 'gray',
                                        })
                                        ->formatStateUsing(fn ($state) => ucfirst((string) ($state ?: 'idle'))),
                                    TextEntry::make('wp_synced_at')->label('Last synced')->dateTime('Y-m-d H:i'),
                                    TextEntry::make('wordpress_id')->label('WP post id')->placeholder('—'),
                                    TextEntry::make('wp_sync_error')->label('Last error/warning')->placeholder('—'),
                                ])->collapsible(),
                        ])->columnSpan(1),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
