<?php

namespace App\Filament\Pages;

use App\Models\Visibility;
use App\Services\WordPress\ChapterImporter;
use App\Services\WordPress\StoryImporter;
use App\Services\WordPress\UserImporter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ImportFromWordPress extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.import-from-word-press';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static UnitEnum|string|null $navigationGroup = 'Tools';

    protected static ?string $navigationLabel = 'Import from WordPress';

    /** Resource type constants — keep in sync with the Select options below. */
    public const RESOURCE_STORIES = 'stories';

    public const RESOURCE_USERS = 'users';

    public const RESOURCE_CHAPTERS = 'chapters';

    public ?array $data = [];

    /**
     * Holds the most recent dry-run result so the preview modal can show it.
     * We add a 'resource' key so the modal renders the right partial.
     */
    public array $previewResult = [];

    public function getTitle(): string
    {
        return 'Import from WordPress';
    }

    public function getSubheading(): ?string
    {
        return 'Pull stories or users from a WordPress site via the REST API. The form reveals options relevant to the resource you choose.';
    }

    public function mount(): void
    {
        $this->form->fill([
            'resource' => self::RESOURCE_STORIES,
            'post_type' => 'posts',
            'max_items' => 50,
            'visibility' => 'public',
            'send_welcome_email' => true,
            'dry_run' => true,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Resource')
                    ->description('Pick what you want to import.')
                    ->schema([
                        Select::make('resource')
                            ->label('Resource type')
                            ->options([
                                self::RESOURCE_STORIES  => 'Posts / Stories (default posts or any custom post type)',
                                self::RESOURCE_CHAPTERS => 'Chapters (Fictioneer fcn_chapter — needs companion plugin)',
                                self::RESOURCE_USERS    => 'Users',
                            ])
                            ->default(self::RESOURCE_STORIES)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, $set) {
                                // Switching to Chapters: auto-fill post_type
                                // AND bump max_items, because a real Fictioneer
                                // site has hundreds of chapters (the default 50
                                // would silently truncate). Also flip dry_run
                                // off — chapter imports are long and previewing
                                // 500 rows just slows the user down.
                                if ($state === self::RESOURCE_CHAPTERS) {
                                    $set('post_type', 'fcn_chapter');
                                    $set('max_items', 500);
                                } elseif ($state === self::RESOURCE_STORIES) {
                                    $set('post_type', 'fcn_story');
                                    $set('max_items', 50);
                                } elseif ($state === self::RESOURCE_USERS) {
                                    $set('max_items', 50);
                                }
                            })
                            ->helperText('Switching here changes which fields and preview columns show below.'),
                    ]),

                Section::make('Source')
                    ->description('The WordPress site you want to import from.')
                    ->schema([
                        TextInput::make('site_url')
                            ->label('WordPress site URL')
                            ->placeholder('https://example.com')
                            ->required()
                            ->url()
                            ->helperText('Without /wp-json — just the site root.'),

                        TextInput::make('post_type')
                            ->label('Post type (REST base)')
                            ->placeholder('posts')
                            ->required()
                            ->helperText('Default WP posts → "posts". CPTs use their REST base (e.g. "fcn_story", "fcn_chapter"). Check /wp-json/wp/v2/types.')
                            ->visible(fn (Get $get) => in_array($get('resource'), [self::RESOURCE_STORIES, self::RESOURCE_CHAPTERS])),

                        TextInput::make('username')
                            ->label(fn (Get $get) => match ($get('resource')) {
                                self::RESOURCE_USERS => 'Admin username (recommended)',
                                self::RESOURCE_CHAPTERS => 'WP username (required for full import)',
                                default => 'Username (optional)',
                            })
                            ->autocomplete('off')
                            // For chapters: without auth, WP only returns
                            // published posts, so a real Fictioneer site with
                            // 200+ scheduled chapters would silently come
                            // through as ~100. We hard-require credentials
                            // for chapter imports to prevent that surprise.
                            ->required(fn (Get $get) => in_array($get('resource'), [self::RESOURCE_USERS, self::RESOURCE_CHAPTERS]))
                            ->helperText(fn (Get $get) => match ($get('resource')) {
                                self::RESOURCE_USERS    => 'Required to get real emails, usernames, and roles. Without auth the WP API hides them.',
                                self::RESOURCE_CHAPTERS => 'REQUIRED to import scheduled/draft chapters. Without it WP only returns published — most of your chapters would be missed.',
                                default                 => 'Only needed to import drafts, private, or pending posts.',
                            }),

                        TextInput::make('app_password')
                            ->label('Application Password')
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->required(fn (Get $get) => in_array($get('resource'), [self::RESOURCE_USERS, self::RESOURCE_CHAPTERS]))
                            ->helperText('Generate in WP admin → Users → Profile → Application Passwords.'),
                    ]),

                Section::make('Import options')
                    ->columns(2)
                    ->schema([
                        TextInput::make('max_items')
                            ->label(fn (Get $get) => match ($get('resource')) {
                                self::RESOURCE_USERS    => 'Max users to import',
                                self::RESOURCE_CHAPTERS => 'Max chapters to import',
                                default                 => 'Max posts to import',
                            })
                            ->numeric()
                            ->minValue(1)
                            // Bumped from 1000 → 5000 so chapter-heavy sites
                            // (Fictioneer authors typically have hundreds of
                            // scheduled chapters in flight) can do a single
                            // full sync without hitting the UI cap.
                            ->maxValue(5000)
                            ->required()
                            ->helperText(fn (Get $get) => $get('resource') === self::RESOURCE_CHAPTERS
                                ? 'Set to a number ≥ your total WP chapter count (shown in WP admin → Chapters). The importer auto-skips chapters already imported.'
                                : null),

                        Select::make('visibility')
                            ->label(fn (Get $get) => $get('resource') === self::RESOURCE_CHAPTERS
                                ? 'Visibility for imported chapters'
                                : 'Visibility for imported stories')
                            ->options(fn () => Visibility::pluck('name', 'name'))
                            ->required()
                            ->visible(fn (Get $get) => in_array($get('resource'), [self::RESOURCE_STORIES, self::RESOURCE_CHAPTERS])),

                        Toggle::make('send_welcome_email')
                            ->label('Send welcome email to each new user')
                            ->helperText('Includes the generated temporary password. Users will be forced to change it on first login.')
                            ->visible(fn (Get $get) => $get('resource') === self::RESOURCE_USERS)
                            ->columnSpanFull(),

                        Toggle::make('dry_run')
                            ->label('Dry run (preview only — does not save)')
                            ->helperText('Recommended on first run.')
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('import')
                ->label('Start import')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('primary')
                ->action('runImport'),
        ];
    }

    /**
     * Preview modal — opened programmatically after a successful dry run.
     * Picks the right partial based on what kind of resource was imported.
     */
    public function showPreviewAction(): Action
    {
        return Action::make('showPreview')
            ->modalHeading(fn () => 'Dry run preview — ' . ($this->previewResult['resource'] ?? 'resource'))
            ->modalDescription(fn () => $this->buildPreviewDescription())
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(fn () => $this->renderPreviewContent())
            ->modalSubmitActionLabel('Confirm & import for real')
            ->modalSubmitAction(fn ($action) => empty($this->previewResult['previews'] ?? [])
                ? $action->hidden()
                : $action
            )
            ->action(function () {
                $this->executeImport($this->form->getState(), forceDryRun: false);
            });
    }

    protected function buildPreviewDescription(): string
    {
        $resource = $this->previewResult['resource'] ?? 'resource';
        $count = count($this->previewResult['previews'] ?? []);
        $skipped = $this->previewResult['skipped'] ?? 0;
        $failed = $this->previewResult['failed'] ?? 0;

        return sprintf(
            'Showing %d %s that would be imported. %d would be skipped (already exist). %d failed.',
            $count,
            $resource,
            $skipped,
            $failed,
        );
    }

    protected function renderPreviewContent()
    {
        $resource = $this->previewResult['resource'] ?? self::RESOURCE_STORIES;

        if ($resource === self::RESOURCE_USERS) {
            return view('filament.pages.partials.user-import-preview', [
                'previews' => $this->previewResult['previews'] ?? [],
                'errors' => $this->previewResult['errors'] ?? [],
                'authenticated' => $this->previewResult['has_edit_context'] ?? false,
                'roleStats' => $this->previewResult['role_stats'] ?? [],
            ]);
        }

        if ($resource === self::RESOURCE_CHAPTERS) {
            return view('filament.pages.partials.chapter-import-preview', [
                'previews' => $this->previewResult['previews'] ?? [],
                'errors' => $this->previewResult['errors'] ?? [],
                'chapterStats' => $this->previewResult['chapter_stats'] ?? [],
            ]);
        }

        return view('filament.pages.partials.import-preview', [
            'previews' => $this->previewResult['previews'] ?? [],
            'errors' => $this->previewResult['errors'] ?? [],
            'taxonomyStats' => $this->previewResult['taxonomy_stats'] ?? [],
        ]);
    }

    public function runImport(): void
    {
        $this->executeImport($this->form->getState(), forceDryRun: null);

        if (! empty($this->previewResult) && ($this->previewResult['dry_run'] ?? false)) {
            $this->mountAction('showPreview');
        }
    }

    protected function executeImport(array $state, ?bool $forceDryRun): void
    {
        $dryRun = $forceDryRun ?? (bool) $state['dry_run'];
        $resource = $state['resource'] ?? self::RESOURCE_STORIES;

        try {
            $result = match ($resource) {
                self::RESOURCE_USERS    => $this->runUserImport($state, $dryRun),
                self::RESOURCE_CHAPTERS => $this->runChapterImport($state, $dryRun),
                default                 => $this->runStoryImport($state, $dryRun),
            };
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Import failed to start')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->previewResult = [];

            return;
        }

        $result['resource'] = $resource;
        $this->previewResult = $result;

        $this->sendResultNotification($result, $resource);
    }

    protected function runStoryImport(array $state, bool $dryRun): array
    {
        return (new StoryImporter(
            $state['site_url'],
            $state['username'] ?: null,
            $state['app_password'] ?: null,
        ))
            ->forPostType($state['post_type'] ?: 'posts')
            ->forAuthor((int) auth()->id())
            ->forVisibility($state['visibility'] ?? 'public')
            ->maxPosts((int) $state['max_items'])
            ->dryRun($dryRun)
            ->run();
    }

    protected function runChapterImport(array $state, bool $dryRun): array
    {
        return (new ChapterImporter(
            $state['site_url'],
            $state['username'] ?: null,
            $state['app_password'] ?: null,
        ))
            ->forPostType($state['post_type'] ?: 'fcn_chapter')
            ->forAuthor((int) auth()->id())
            ->forVisibility($state['visibility'] ?? 'public')
            ->maxPosts((int) $state['max_items'])
            ->dryRun($dryRun)
            ->run();
    }

    protected function runUserImport(array $state, bool $dryRun): array
    {
        return (new UserImporter(
            $state['site_url'],
            $state['username'] ?: null,
            $state['app_password'] ?: null,
        ))
            ->maxUsers((int) $state['max_items'])
            ->sendWelcomeEmail((bool) ($state['send_welcome_email'] ?? false))
            ->allowTruncate(false)   // UI never truncates
            ->forceTruncate(false)
            ->dryRun($dryRun)
            ->run();
    }

    protected function sendResultNotification(array $result, string $resource): void
    {
        $title = $result['dry_run'] ? 'Dry run complete' : 'Import complete';

        $body = sprintf(
            '%d imported, %d skipped (already exist), %d failed.',
            $result['imported'],
            $result['skipped'],
            $result['failed'],
        );

        if ($resource === self::RESOURCE_USERS && ! ($result['dry_run'] ?? false) && ($result['emailed'] ?? 0) > 0) {
            $body .= sprintf(' %d welcome emails queued.', $result['emailed']);
        }

        $notification = Notification::make()->title($title)->body($body);

        if ($result['failed'] > 0 || ! empty($result['errors'])) {
            $errorList = implode("\n", array_slice($result['errors'], 0, 5));
            $notification
                ->warning()
                ->body($body . "\n\nFirst errors:\n" . $errorList)
                ->persistent();
        } else {
            $notification->success();
        }

        $notification->send();
    }
}
