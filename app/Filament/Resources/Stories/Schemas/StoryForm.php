<?php

namespace App\Filament\Resources\Stories\Schemas;

use App\Models\Category;
use App\Models\Genre;
use App\Models\Status;
use App\Models\Story;
use App\Models\StoryMeta;
use App\Models\User;
use App\Models\Visibility;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class StoryForm
{
    /**
     * Common content warnings shown as a multi-select checkbox list.
     * Stored as an array of strings on the `content_warning` column.
     */
    public const CONTENT_WARNINGS = [
        'Violence' => 'Violence',
        'Strong Language' => 'Strong Language',
        'Sexual Content' => 'Sexual Content',
        'Substance Abuse' => 'Substance Abuse',
        'Death' => 'Death',
        'Self-Harm' => 'Self-Harm',
        'Mental Health' => 'Mental Health',
        'Discrimination' => 'Discrimination',
        'Gore' => 'Gore',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Title row — full width, no card
                TextInput::make('title')
                    ->hiddenLabel()
                    ->placeholder('Add title')
                    ->required()
                    ->maxLength(255)
                    ->extraInputAttributes(['style' => 'font-size: 1.5rem; font-weight: 600;'])
                    ->columnSpanFull(),

                // Two-column body: main (span 2) + sidebar (span 1)
                Grid::make(3)
                    ->schema([
                        // === LEFT / MAIN COLUMN ===
                        Group::make([
                            Section::make('Description')
                                ->schema([
                                    RichEditor::make('description')
                                        ->hiddenLabel(),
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

                            // Content Warning shown read-only on edit only.
                            // Hidden on create; managed via the Stories
                            // import / direct DB / future dedicated action.
                            Section::make('Content Warning')
                                ->hiddenOn('create')
                                ->schema([
                                    Placeholder::make('content_warning_display')
                                        ->hiddenLabel()
                                        ->content(function (?Story $record) {
                                            if (! $record) {
                                                return '—';
                                            }
                                            $values = (array) ($record->content_warning ?? []);
                                            return empty($values)
                                                ? '— None —'
                                                : implode(', ', $values);
                                        }),
                                ]),
                        ])->columnSpan(2),

                        // === RIGHT / SIDEBAR COLUMN ===
                        Group::make([
                            Section::make('Publish')
                                ->schema([
                                    TextInput::make('short_code')
                                        ->label('Short Code')
                                        ->required()
                                        ->maxLength(8)
                                        ->unique(ignoreRecord: true)
                                        ->helperText('Up to 8 characters. Must be unique.'),

                                    TextInput::make('chapter_prefix')
                                        ->label('Chapter title prefix')
                                        ->maxLength(20)
                                        ->placeholder('e.g. LDL, PTC, TEOS')
                                        ->helperText('The shorthand that appears before " | " in WP chapter titles (e.g. "LDL | Chapter 3.2" → "LDL"). Used to auto-link orphan chapters to this story.'),

                                    Select::make('status_id')
                                        ->label('Status')
                                        ->options(fn () => Status::forModel(Story::class)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [ $id => ucwords($name) ]))
                                        ->default(fn () => Status::forModel(Story::class)->where('name', 'draft')->value('id'))
                                        ->required()
                                        ->searchable()
                                        ->preload(),

                                    Select::make('visibility_id')
                                        ->label('Visibility')
                                        ->options(fn () => Visibility::pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [ $id => ucwords($name) ]))
                                        ->default(fn () => Visibility::where('name', 'public')->value('id'))
                                        ->required()
                                        ->searchable()
                                        ->preload(),

                                    DateTimePicker::make('publish_date')
                                        ->label('Publish Date')
                                        ->default(now())
                                        ->seconds(false)
                                        ->native(false)
                                        ->required(),

                                    // "Add New Chapter" button — only shows
                                    // on edit (record exists). Navigates to
                                    // /admin/chapters/create?story={id} so
                                    // CreateChapter::fillForm() can pre-fill
                                    // story_id and auto-select the matching
                                    // category. Hidden on create because no
                                    // story id exists yet — you can't add a
                                    // chapter to a story that isn't saved.
                                    Actions::make([
                                        Action::make('addChapter')
                                            ->label('Add New Chapter')
                                            ->icon(Heroicon::OutlinedPlusCircle)
                                            ->color('primary')
                                            ->url(fn (?Story $record) => $record
                                                ? route('filament.admin.resources.chapters.create', ['story' => $record->id])
                                                : null)
                                            ->visible(fn (?Story $record) => $record !== null),
                                    ])->fullWidth(),
                                ]),

                            Section::make('Story Metadata')
                                ->description('Created together with the story.')
                                ->schema([
                                    Select::make('meta_status_id')
                                        ->label('Story Progress')
                                        ->options(fn () => Status::forModel(StoryMeta::class)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [ $id => ucwords($name) ]))
                                        ->default(fn () => Status::forModel(StoryMeta::class)->where('name', 'ongoing')->value('id'))
                                        ->required()
                                        ->searchable()
                                        ->preload(),

                                    Select::make('meta_age_rating')
                                        ->label('Age Rating')
                                        ->options(array_combine(StoryMeta::AGE_RATINGS, StoryMeta::AGE_RATINGS))
                                        ->default(StoryMeta::AGE_RATING_EVERYONE)
                                        ->required(),
                                ]),

                            Section::make('Cover Image')
                                ->schema([
                                    FileUpload::make('cover_image')
                                        ->hiddenLabel()
                                        ->image()
                                        ->imageEditor()
                                        ->disk('public')
                                        ->directory('stories/covers')
                                        ->visibility('public')
                                        ->maxSize(5120) // 5 MB
                                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                        ->imagePreviewHeight('150')
                                        ->panelLayout('integrated')
                                        ->helperText('JPG, PNG, or WebP. Up to 5 MB.'),
                                ])->collapsible(),

                            // Categories: read-only on edit, hidden on create.
                            // Reduces form noise on a long list. Managed via
                            // the Categories module or the importer.
                            Section::make('Categories')
                                ->hiddenOn('create')
                                ->collapsible()
                                ->schema([
                                    Placeholder::make('category_display')
                                        ->hiddenLabel()
                                        ->content(function (?Story $record) {
                                            if (! $record) {
                                                return '—';
                                            }
                                            $ids = (array) ($record->categories ?? []);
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
                                        }),
                                ]),

                            Section::make('Tags')
                                ->schema([
                                    TagsInput::make('tags')
                                        ->hiddenLabel()
                                        ->separator(',')
                                        ->placeholder('Add a tag and press comma'),
                                ])->collapsible(),

                            // Genres: read-only on edit, hidden on create.
                            // The previous "required" constraint is now
                            // enforced at the row level via DB default rather
                            // than form validation, since the form no longer
                            // exposes the picker on create. New stories ship
                            // with an empty genres array — fill via importer
                            // or future dedicated action.
                            Section::make('Genres')
                                ->hiddenOn('create')
                                ->collapsible()
                                ->schema([
                                    Placeholder::make('genre_display')
                                        ->hiddenLabel()
                                        ->content(function (?Story $record) {
                                            if (! $record) {
                                                return '—';
                                            }
                                            $ids = (array) ($record->genres ?? []);
                                            if (empty($ids)) {
                                                return '— None assigned —';
                                            }
                                            $names = Genre::whereIn('id', $ids)
                                                ->whereNull('deleted_at')
                                                ->orderBy('name')
                                                ->pluck('name')
                                                ->all();

                                            return empty($names)
                                                ? '— None assigned —'
                                                : implode(', ', $names);
                                        }),
                                ]),
                        ])->columnSpan(1),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
