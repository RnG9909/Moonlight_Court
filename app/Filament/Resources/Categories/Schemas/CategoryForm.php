<?php

namespace App\Filament\Resources\Categories\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function ($state, $get, $set, string $operation) {
                        // Auto-fill slug from name only on create, and only if user hasn't customised it
                        if ($operation === 'create' && blank($get('slug'))) {
                            $set('slug', Str::slug((string) $state));
                        }
                    })
                    ->helperText('The name is how it appears on your site.'),

                TextInput::make('slug')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->helperText('URL-friendly version of the name. Lowercase, letters, numbers, and hyphens only.'),

                Textarea::make('description')
                    ->maxLength(255)
                    ->rows(4)
                    ->helperText('Optional. Some themes may show it.'),
            ]);
    }
}
