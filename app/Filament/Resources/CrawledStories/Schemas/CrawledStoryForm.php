<?php

namespace App\Filament\Resources\CrawledStories\Schemas;

use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CrawledStoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Source')
                    ->description('Paste any story URL. The crawler will extract the title, author, and synopsis using Open Graph meta + common selectors.')
                    ->schema([
                        TextInput::make('source_url')
                            ->label('Story URL')
                            ->placeholder('https://example.com/story/title')
                            ->required()
                            ->url()
                            ->maxLength(2048)
                            ->helperText('Must include https:// or http://. Re-crawl available via the row action after creation.'),
                    ]),

                Section::make('Extracted content')
                    ->description('Auto-filled by the crawler. Edit before exporting to Google Docs if you want to tweak.')
                    ->collapsible()
                    ->hiddenOn('create')
                    ->schema([
                        TextInput::make('title')
                            ->label('Title')
                            ->maxLength(500),

                        TextInput::make('author')
                            ->label('Author')
                            ->maxLength(255),

                        Textarea::make('synopsis')
                            ->label('Synopsis')
                            ->rows(8)
                            ->autosize(),

                        Placeholder::make('source_domain_display')
                            ->label('Source domain')
                            ->content(fn ($record) => $record?->source_domain ?: '—'),
                    ]),
            ]);
    }
}
