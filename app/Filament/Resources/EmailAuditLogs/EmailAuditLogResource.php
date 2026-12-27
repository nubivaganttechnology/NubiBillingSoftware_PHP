<?php

namespace App\Filament\Resources\EmailAuditLogs;

use App\Filament\Resources\EmailAuditLogs\Pages\ListEmailAuditLogs;
use App\Models\EmailAuditLog;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class EmailAuditLogResource extends Resource
{
    protected static ?string $model = EmailAuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static UnitEnum|string|null $navigationGroup = 'Email Management';

    protected static ?string $navigationLabel = 'Email Audit Logs';

    protected static ?int $navigationSort = 4;

    private static function isAuthorized(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isActive() && $user->isPlatformSuperUser();
    }

    public static function canAccess(): bool
    {
        return self::isAuthorized();
    }

    public static function canViewAny(): bool
    {
        return self::isAuthorized();
    }

    public static function canView(Model $record): bool
    {
        return self::isAuthorized();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('actor_role')->badge()->placeholder('—'),
                TextColumn::make('target_type')->placeholder('—'),
                TextColumn::make('target_id')->limit(24)->placeholder('—'),
                TextColumn::make('reason')->limit(60)->placeholder('—'),
                TextColumn::make('ip_address')->label('IP')->placeholder('—'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailAuditLogs::route('/'),
        ];
    }
}
