<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UsersResource;
use App\Mail\WelcomeUserMail;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CreateUsers extends CreateRecord
{
    protected static string $resource = UsersResource::class;

    /**
     * The plain (un-hashed) password we generated. We hold it here so we can
     * use it both to hash for storage and to send to the new user by email.
     */
    protected string $plainPassword = '';

    /**
     * Generate a strong random password and hash it for storage.
     * The form no longer asks the admin for a password.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->plainPassword = Str::password(
            length: 16,
            letters: true,
            numbers: true,
            symbols: true,
            spaces: false,
        );

        $data['password'] = Hash::make($this->plainPassword);

        return $data;
    }

    /**
     * After the user is saved, send the welcome email with the plain password.
     * Failures are logged but won't block creation (the row is already saved).
     */
    protected function afterCreate(): void
    {
        try {
            Mail::to($this->record->email)
                ->send(new WelcomeUserMail($this->record, $this->plainPassword));
        } catch (\Throwable $e) {
            Log::error('Welcome email failed to send', [
                'user_id' => $this->record->id,
                'email' => $this->record->email,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('User created, but welcome email failed')
                ->body('Check the logs and resend manually.')
                ->warning()
                ->send();
        }
    }

    /**
     * Override the default "Created" notification so the admin knows
     * a welcome email was dispatched.
     */
    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->title('User created')
            ->body("Welcome email sent to {$this->record->email}.")
            ->success();
    }
}
