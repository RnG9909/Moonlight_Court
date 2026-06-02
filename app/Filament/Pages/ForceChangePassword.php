<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class ForceChangePassword extends Page implements HasForms
{
    use InteractsWithForms;

    protected string $view = 'filament.pages.force-change-password';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    /**
     * Hide the page from the sidebar — users only land here via redirect.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->label('New password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->rule(Password::min(8)->letters()->mixedCase()->numbers()->symbols())
                    ->same('password_confirmation'),

                TextInput::make('password_confirmation')
                    ->label('Confirm new password')
                    ->password()
                    ->revealable()
                    ->required(),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('submit')
                ->label('Set new password')
                ->submit('submit'),
        ];
    }

    public function submit(): void
    {
        $state = $this->form->getState();

        $user = auth()->user();
        $user->password = Hash::make($state['password']);
        $user->password_changed_at = now();
        $user->save();

        Notification::make()
            ->title('Password updated')
            ->body('You now have full access to the admin panel.')
            ->success()
            ->send();

        $this->redirect(filament()->getUrl());
    }

    public function getTitle(): string
    {
        return 'Change your password';
    }

    public function getHeading(): string
    {
        return 'Set a new password';
    }

    public function getSubheading(): ?string
    {
        return 'You need to choose your own password before you can use the rest of the panel.';
    }
}
