<?php

namespace App\Filament\Resources\Subscribers\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SubscriberForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Contact')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),

                        TextInput::make('url')
                            ->label('Website')
                            ->url()
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Textarea::make('description')
                            ->label('Bio')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('WordPress origin')
                    ->columns(2)
                    ->collapsible()
                    ->collapsed()
                    ->description('Read-only — populated by the WordPress importer.')
                    ->schema([
                        TextInput::make('wordpress_source')->label('WP source URL')->disabled(),
                        TextInput::make('wordpress_id')->label('WP user ID')->numeric()->disabled(),
                        TextInput::make('wp_username')->label('WP username')->disabled(),
                        TextInput::make('wp_slug')->label('WP slug')->disabled(),
                        DateTimePicker::make('registered_at')->label('Registered on WP')->disabled(),
                    ]),
            ]);
    }
}
