<?php

namespace App\Filament\Pages;

use App\Services\WordPress\ChapterImporter;
use App\Services\WordPress\StoryImporter;
use App\Services\WordPress\SubscriberImporter;
use App\Services\WordPress\UserImporter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * One-click WordPress migration page.
 *
 * Chains the four importers (users → subscribers → stories → chapters) into
 * a single synchronous run. Designed for the initial production migration:
 * fill in WP creds once, hit the button, walk away.
 *
 * Order matters:
 *   1. Users      — creates local accounts with wordpress_id set
 *   2. Subscribers — uses the same WP user listing; stored separately
 *   3. Stories    — stories' WP author is mapped to local User.wordpress_id
 *   4. Chapters   — chapters' WP author + parent story link both depend on
 *                   the previous steps having populated the lookup tables
 *
 * The chapter importer's post-import normalisation (ChapterImporter::
 * normalizeAfterImport) takes care of: title-prefix linking, category
 * auto-fill, and story short_code rewriting.
 */
class RunFullMigration extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.run-full-migration';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static UnitEnum|string|null $navigationGroup = 'Tools';

    protected static ?string $navigationLabel = 'Run Full Migration';

    protected static ?int $navigationSort = -10;

    public ?array $data = [];

    /**
     * Last completed run's aggregated results, surfaced in the view.
     */
    public array $runResults = [];

    public function getTitle(): string
    {
        return 'Run Full Migration from WordPress';
    }

    public function getSubheading(): ?string
    {
        return 'Single-click chain: users → subscribers → stories → chapters. Use for the initial production migration. Each step skips already-imported rows so re-runs are idempotent.';
    }

    public function mount(): void
    {
        $this->form->fill([
            'site_url' => (string) config('wordpress.sync.url'),
            'username' => '',
            'app_password' => '',
            'max_users' => 200,
            'max_subscribers' => 5000,
            'max_stories' => 200,
            'max_chapters' => 5000,
            'send_welcome_email' => false,
            'visibility' => 'public',
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('WordPress source')
                    ->description('The site to migrate FROM.')
                    ->schema([
                        TextInput::make('site_url')
                            ->label('WordPress site URL')
                            ->placeholder('https://example.com')
                            ->required()
                            ->url()
                            ->helperText('Without /wp-json — just the site root.'),

                        TextInput::make('username')
                            ->label('WP admin username')
                            ->required()
                            ->autocomplete('off')
                            ->helperText('Required to import full user details, drafts, scheduled posts, etc.'),

                        TextInput::make('app_password')
                            ->label('WP Application Password')
                            ->password()
                            ->revealable()
                            ->required()
                            ->autocomplete('off')
                            ->helperText('Generated in WP admin → Users → Profile → Application Passwords.'),
                    ]),

                Section::make('Import limits')
                    ->description('Set high enough to catch your entire WP dataset. Anything already imported gets skipped, so over-shooting is harmless.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('max_users')->label('Max users')
                            ->numeric()->minValue(1)->maxValue(5000)->required(),
                        TextInput::make('max_subscribers')->label('Max subscribers')
                            ->numeric()->minValue(1)->maxValue(50000)->required(),
                        TextInput::make('max_stories')->label('Max stories (fcn_story)')
                            ->numeric()->minValue(1)->maxValue(5000)->required(),
                        TextInput::make('max_chapters')->label('Max chapters (fcn_chapter)')
                            ->numeric()->minValue(1)->maxValue(50000)->required(),
                    ]),

                Section::make('Options')
                    ->columns(2)
                    ->schema([
                        TextInput::make('visibility')
                            ->label('Default story visibility')
                            ->default('public')
                            ->helperText('Maps to a row in the visibilities table.'),

                        Toggle::make('send_welcome_email')
                            ->label('Email new users their password')
                            ->helperText('Skip for the initial migration — users are demo accounts. Enable for live launch.')
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('runFullMigration')
                ->label('Run Full Migration')
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->color('primary')
                ->keyBindings(['mod+enter'])
                ->requiresConfirmation()
                ->modalHeading('Run full WordPress migration?')
                ->modalDescription('This runs four importers back-to-back. On an empty database it pulls everything fresh. On a database with prior imports, existing rows are skipped (dedupe by wordpress_id). The operation can take a minute or two depending on dataset size — do not close this tab while it runs.')
                ->modalSubmitActionLabel('Start migration')
                ->action('runFullMigration'),
        ];
    }

    public function runFullMigration(): void
    {
        $state = $this->form->getState();

        $results = [
            'users'       => $this->safeRun('users', fn () => $this->runUserImport($state)),
            'subscribers' => $this->safeRun('subscribers', fn () => $this->runSubscriberImport($state)),
            'stories'     => $this->safeRun('stories', fn () => $this->runStoryImport($state)),
            'chapters'    => $this->safeRun('chapters', fn () => $this->runChapterImport($state)),
        ];

        $this->runResults = $results;

        $totalImported = array_sum(array_map(fn ($r) => $r['imported'] ?? 0, $results));
        $totalFailed   = array_sum(array_map(fn ($r) => $r['failed'] ?? 0, $results));
        $totalErrors   = array_sum(array_map(fn ($r) => count($r['errors'] ?? []), $results));

        $body = sprintf(
            'Users: %d • Subscribers: %d • Stories: %d • Chapters: %d. Total imported: %d, failed: %d.',
            $results['users']['imported'] ?? 0,
            $results['subscribers']['imported'] ?? 0,
            $results['stories']['imported'] ?? 0,
            $results['chapters']['imported'] ?? 0,
            $totalImported,
            $totalFailed,
        );

        $notification = Notification::make()->title('Migration complete')->body($body);

        if ($totalFailed > 0 || $totalErrors > 0) {
            $notification->warning()->persistent();
        } else {
            $notification->success();
        }

        $notification->send();
    }

    /**
     * Wraps each importer call so a single failure doesn't abort the chain —
     * stories can still run even if subscribers had a temporary glitch.
     */
    protected function safeRun(string $label, \Closure $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return [
                'imported' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [$label . ': ' . $e->getMessage()],
            ];
        }
    }

    protected function runUserImport(array $s): array
    {
        return (new UserImporter($s['site_url'], $s['username'] ?: null, $s['app_password'] ?: null))
            ->maxUsers((int) $s['max_users'])
            ->sendWelcomeEmail((bool) ($s['send_welcome_email'] ?? false))
            ->allowTruncate(false)
            ->forceTruncate(false)
            ->dryRun(false)
            ->run();
    }

    protected function runSubscriberImport(array $s): array
    {
        return (new SubscriberImporter($s['site_url'], $s['username'] ?: null, $s['app_password'] ?: null))
            ->maxSubscribers((int) $s['max_subscribers'])
            ->dryRun(false)
            ->run();
    }

    protected function runStoryImport(array $s): array
    {
        return (new StoryImporter($s['site_url'], $s['username'] ?: null, $s['app_password'] ?: null))
            ->forPostType('fcn_story')
            ->forAuthor((int) auth()->id())
            ->forVisibility($s['visibility'] ?? 'public')
            ->maxPosts((int) $s['max_stories'])
            ->dryRun(false)
            ->run();
    }

    protected function runChapterImport(array $s): array
    {
        return (new ChapterImporter($s['site_url'], $s['username'] ?: null, $s['app_password'] ?: null))
            ->forPostType('fcn_chapter')
            ->forAuthor((int) auth()->id())
            ->forVisibility($s['visibility'] ?? 'public')
            ->maxPosts((int) $s['max_chapters'])
            ->dryRun(false)
            ->run();
    }
}
