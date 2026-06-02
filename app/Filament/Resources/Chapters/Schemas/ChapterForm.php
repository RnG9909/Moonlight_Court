<?php

namespace App\Filament\Resources\Chapters\Schemas;

use App\Models\Category;
use App\Models\Chapter;
use App\Models\Status;
use App\Models\Story;
use App\Models\User;
use App\Models\Visibility;
use App\Support\TextNormalizer;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ChapterForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->hiddenLabel()
                    ->placeholder('Add chapter title')
                    ->required()
                    ->maxLength(255)
                    ->extraInputAttributes(['style' => 'font-size: 1.5rem; font-weight: 600;'])
                    ->columnSpanFull(),

                Grid::make(3)
                    ->schema([
                        Group::make([
                            Section::make('Content')
                                ->schema([
                                    RichEditor::make('content')
                                        ->hiddenLabel()
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Author')
                                ->schema([
                                    Select::make('author_id')
                                        ->hiddenLabel()
                                        ->options(fn () => User::orderBy('name')->pluck('name', 'id'))
                                        ->default(fn () => auth()->id())
                                        ->required()
                                        ->searchable()
                                        ->preload(),
                                ]),
                        ])->columnSpan(2),

                        Group::make([
                            Section::make('Parent Story')
                                ->description('Required for WordPress sync — the chapter is linked to this story\'s WP post.')
                                ->schema([
                                    Select::make('story_id')
                                        ->label('Story')
                                        ->options(fn () => Story::orderBy('title')->pluck('title', 'id'))
                                        ->searchable()
                                        ->preload()
                                        ->required()
                                        // Live so the Categories Placeholder
                                        // below re-renders the moment a story
                                        // is picked. The actual DB write of
                                        // `categories` still happens silently
                                        // in CreateChapter::mutateFormDataBeforeCreate;
                                        // this just gives the user feedback.
                                        ->live()
                                        ->helperText('Pushing to WP requires the parent story to itself be already synced. Category auto-assigns to match this story.'),
                                ]),

                            Section::make('Publish')
                                ->schema([
                                    TextInput::make('slug')
                                        ->label('URL slug')
                                        ->maxLength(200)
                                        ->helperText('Used as the chapter URL on WordPress. Auto-generated from title if left blank.'),

                                    Select::make('status_id')
                                        ->label('Status')
                                        ->options(fn () => Status::forModel(Chapter::class)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [$id => ucwords($name)]))
                                        ->default(fn () => Status::forModel(Chapter::class)->where('name', 'draft')->value('id'))
                                        ->required()
                                        ->searchable()
                                        ->preload(),

                                    Select::make('visibility_id')
                                        ->label('Visibility')
                                        ->options(fn () => Visibility::pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [$id => ucwords($name)]))
                                        ->default(fn () => Visibility::where('name', 'public')->value('id'))
                                        ->required()
                                        ->searchable()
                                        ->preload(),

                                    DateTimePicker::make('publish_date')
                                        ->label('Publish Date')
                                        ->default(now())
                                        ->seconds(false)
                                        ->native(false),
                                ]),

                            // Categories — auto-assigned to match the parent
                            // story. Always read-only: on create the value is
                            // derived live from the picked story_id; on edit
                            // it shows what's actually stored. The DB write
                            // happens in CreateChapter::mutateFormDataBeforeCreate
                            // so this Placeholder is purely informational.
                            Section::make('Categories')
                                ->description('Assigned from the parent story. Edit via the Categories module if a chapter needs to be re-assigned.')
                                ->collapsible()
                                ->schema([
                                    Placeholder::make('category_display')
                                        ->hiddenLabel()
                                        ->content(function (Get $get, ?Chapter $record) {
                                            // Edit path: show the categories
                                            // actually stored on the record.
                                            if ($record) {
                                                $ids = $record->categories ?: [];
                                                if (empty($ids)) {
                                                    return '— None assigned —';
                                                }
                                                $names = Category::whereIn('id', $ids)
                                                    ->whereNull('deleted_at')
                                                    ->orderBy('name')
                                                    ->pluck('name')
                                                    ->all();
                                                return empty($names)
                                                    ? '— None assigned —'
                                                    : implode(', ', $names);
                                            }

                                            // Create path: derive from the
                                            // currently-picked story_id so the
                                            // user can SEE what'll be assigned
                                            // before saving. Same smart-quote
                                            // normalisation as the actual write
                                            // in CreateChapter so this display
                                            // never disagrees with what gets saved.
                                            $storyId = $get('story_id');
                                            if (! $storyId) {
                                                return '— Pick a story to auto-assign —';
                                            }
                                            $story = Story::find($storyId);
                                            if (! $story) {
                                                return '—';
                                            }
                                            $needle = TextNormalizer::quotes($story->title);
                                            $name = Category::whereNull('deleted_at')
                                                ->get(['id', 'name'])
                                                ->first(fn ($c) => TextNormalizer::quotes($c->name) === $needle)
                                                ?->name;

                                            return $name
                                                ?: sprintf('— No category matches "%s" —', $story->title);
                                        }),
                                ]),

                            Section::make('Display')
                                ->description('Fictioneer chapter display options. Maps to fictioneer_chapter_* meta on push.')
                                ->collapsible()
                                ->schema([
                                    TextInput::make('list_title')
                                        ->label('List title')
                                        ->maxLength(255)
                                        ->helperText('Optional shorter title shown in the chapter list.'),

                                    TextInput::make('chapter_group')
                                        ->label('Group / volume')
                                        ->maxLength(255)
                                        ->helperText('Optional group label (e.g. "Volume 1").'),

                                    TextInput::make('sort_order')
                                        ->label('Sort order')
                                        ->numeric()
                                        ->default(0)
                                        ->helperText('Lower = earlier. Imports use the WP publish timestamp.'),
                                ]),
                        ])->columnSpan(1),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
