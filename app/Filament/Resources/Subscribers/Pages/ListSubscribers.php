<?php

namespace App\Filament\Resources\Subscribers\Pages;

use App\Filament\Resources\Subscribers\SubscriberResource;
use App\Services\WordPress\SubscriberImporter;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListSubscribers extends ListRecords
{
    protected static string $resource = SubscriberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->pullFromWordPressAction(),
            CreateAction::make(),
        ];
    }

    /**
     * Header button that opens a modal with WP source/auth fields, then runs
     * the SubscriberImporter. The button always shows. Auth is required (the
     * REST API doesn't expose role membership anonymously), so the form
     * makes username/password required.
     */
    protected function pullFromWordPressAction(): Action
    {
        return Action::make('pullFromWordPress')
            ->label('Pull from WordPress')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('primary')
            ->modalHeading('Pull subscribers from WordPress')
            ->modalDescription('Imports WP users with role=subscriber into this table. Existing rows are skipped. WP admin credentials are required so we can read role membership.')
            ->modalWidth('xl')
            ->modalSubmitActionLabel('Run import')
            ->fillForm([
                'max_subscribers' => 200,
                'dry_run' => true,
            ])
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
                    ->helperText('Must be an account with edit_users / list_users capability (typically Administrator).'),

                TextInput::make('app_password')
                    ->label('Application Password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->helperText('Generate in WP admin → Users → Profile → Application Passwords.'),

                TextInput::make('max_subscribers')
                    ->label('Max subscribers per run')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(5000)
                    ->required(),

                Toggle::make('dry_run')
                    ->label('Dry run (preview only)')
                    ->helperText('On = report what would happen without writing rows.'),
            ])
            ->action(function (array $data) {
                $result = (new SubscriberImporter(
                    $data['site_url'],
                    $data['username'] ?: null,
                    $data['app_password'] ?: null,
                ))
                    ->maxSubscribers((int) $data['max_subscribers'])
                    ->dryRun((bool) $data['dry_run'])
                    ->run();

                $title = $result['dry_run'] ? 'Dry run complete' : 'Subscribers imported';
                $body = sprintf(
                    '%d imported, %d skipped (already exist), %d failed.',
                    $result['imported'],
                    $result['skipped'],
                    $result['failed'],
                );

                if (! empty($result['used_local_filter'])) {
                    $body .= sprintf(
                        ' (Used local filter — scanned %d users to find subscribers.)',
                        $result['users_scanned'],
                    );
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
            });
    }
}
