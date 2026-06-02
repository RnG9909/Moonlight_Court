<?php

namespace App\Filament\Resources\Subscribers\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class SubscribersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->copyMessage('Email copied'),

                TextColumn::make('wp_username')
                    ->label('WP Username')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('wordpress_source')
                    ->label('Source')
                    ->placeholder('Manual')
                    ->formatStateUsing(fn ($state) => $state ? parse_url($state, PHP_URL_HOST) : null)
                    ->badge()
                    ->color(fn ($state) => $state ? 'info' : 'gray')
                    ->sortable(),

                TextColumn::make('registered_at')
                    ->label('Registered (WP)')
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Added')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Filter::make('from_wordpress')
                    ->label('From WordPress')
                    ->query(fn ($query) => $query->whereNotNull('wordpress_id')),

                Filter::make('manual')
                    ->label('Added manually')
                    ->query(fn ($query) => $query->whereNull('wordpress_id')),

                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}
