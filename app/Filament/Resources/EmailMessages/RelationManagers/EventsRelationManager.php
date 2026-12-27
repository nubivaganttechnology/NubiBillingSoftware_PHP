<?php

namespace App\Filament\Resources\EmailMessages\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'Delivery Timeline';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->dateTime()->sortable(),
                TextColumn::make('source')->badge(),
                TextColumn::make('event_type')->badge(),
                TextColumn::make('status_code')->label('SMTP Code')->placeholder('—'),
                TextColumn::make('enhanced_code')->label('Enhanced')->placeholder('—'),
                TextColumn::make('summary')->limit(70),
                TextColumn::make('imap_uid')->label('IMAP UID')->placeholder('—'),
            ]);
    }
}
