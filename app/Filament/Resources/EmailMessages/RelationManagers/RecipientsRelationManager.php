<?php

namespace App\Filament\Resources\EmailMessages\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RecipientsRelationManager extends RelationManager
{
    protected static string $relationship = 'recipients';

    protected static ?string $title = 'Recipients';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('recipient_type')->label('Type')->badge(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('delivery_status')->badge(),
                TextColumn::make('dsn_action')->label('DSN Action')->placeholder('—'),
                TextColumn::make('dsn_status_code')->label('DSN Code')->placeholder('—'),
                TextColumn::make('remote_mta')->label('Remote MTA')->placeholder('—'),
                TextColumn::make('diagnostic_code')->label('Diagnostic')->limit(50)->placeholder('—'),
                TextColumn::make('bounced_at')->dateTime()->placeholder('—'),
                TextColumn::make('delivered_at')->dateTime()->placeholder('—'),
            ]);
    }
}
