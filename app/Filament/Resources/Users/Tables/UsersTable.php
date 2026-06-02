<?php

namespace App\Filament\Resources\Users\Tables;

use App\Mail\WelcomeUserMail;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->sortable(),
                TextColumn::make('email')->label('Email')->searchable()->sortable(),
                TextColumn::make('roles.name')
                    ->label('Roles')
                    ->badge()
                    ->separator(','),
            ])
            ->filters([
                SelectFilter::make('roles')
                    ->label('Role')
                    ->relationship('roles', 'name')
                    ->multiple()
                    ->preload()
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::resendWelcomeAction(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Row action: generates a new strong password, stores its hash, nulls
     * password_changed_at (so the ForcePasswordChange middleware will catch
     * them on next login), and queues the welcome email with the new
     * password. Confirmation modal protects against misclicks.
     */
    protected static function resendWelcomeAction(): Action
    {
        return Action::make('resendWelcome')
            ->label('Resend Welcome')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('warning')
            ->authorize('update')
            ->requiresConfirmation()
            ->modalHeading('Resend welcome email?')
            ->modalDescription(fn (User $record): string => sprintf(
                'A new strong password will be generated and emailed to %s. Their existing password will stop working immediately, and they will be required to set a new one on next login.',
                $record->email,
            ))
            ->modalSubmitActionLabel('Reset & resend')
            ->modalIcon(Heroicon::OutlinedEnvelope)
            ->action(function (User $record): void {
                $plainPassword = Str::password(
                    length: 16,
                    letters: true,
                    numbers: true,
                    symbols: true,
                    spaces: false,
                );

                $record->forceFill([
                    'password' => Hash::make($plainPassword),
                    'password_changed_at' => null,
                ])->save();

                try {
                    Mail::to($record->email)
                        ->send(new WelcomeUserMail($record, $plainPassword));

                    Notification::make()
                        ->title('Welcome email queued')
                        ->body("New credentials will be sent to {$record->email} shortly.")
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Log::error('Resend welcome email failed', [
                        'user_id' => $record->id,
                        'email' => $record->email,
                        'error' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->title('Password reset, but email failed')
                        ->body('The user\'s password was reset, but the email could not be queued. Check the logs.')
                        ->danger()
                        ->send();
                }
            });
    }
}
