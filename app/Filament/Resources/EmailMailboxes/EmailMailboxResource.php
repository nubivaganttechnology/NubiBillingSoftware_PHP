<?php

namespace App\Filament\Resources\EmailMailboxes;

use App\Filament\Resources\EmailMailboxes\Pages\ListEmailMailboxes;
use App\Models\EmailAuditLog;
use App\Models\EmailMailbox;
use App\Models\User;
use App\Services\Email\ImapSyncService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class EmailMailboxResource extends Resource
{
    protected static ?string $model = EmailMailbox::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static UnitEnum|string|null $navigationGroup = 'Email Management';

    protected static ?string $navigationLabel = 'Mailboxes & Sync';

    protected static ?int $navigationSort = 2;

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
            ->columns([
                TextColumn::make('key')->label('Mailbox')->badge()->sortable(),
                TextColumn::make('address')->searchable()->placeholder('Unconfigured'),
                TextColumn::make('health_status')
                    ->label('Health')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        EmailMailbox::HEALTH_HEALTHY => 'success',
                        EmailMailbox::HEALTH_DEGRADED => 'warning',
                        EmailMailbox::HEALTH_UNHEALTHY => 'danger',
                        EmailMailbox::HEALTH_NOT_CHECKED => 'gray',
                        default => 'gray',
                    }),
                IconColumn::make('sent_archive_enabled')->label('Archive Sent')->boolean(),
                IconColumn::make('bounce_monitor_enabled')->label('Bounce Monitor')->boolean(),
                IconColumn::make('auto_retry_enabled')->label('Auto-Retry')->boolean(),
                TextColumn::make('inbox_uid_validity')->label('Inbox UV')->placeholder('—'),
                TextColumn::make('inbox_last_uid')->label('Last UID'),
                TextColumn::make('consecutive_sync_failures')->label('Sync Failures'),
                TextColumn::make('last_sync_status')->label('Last Sync')->badge()->placeholder('—'),
                TextColumn::make('last_sync_completed_at')->dateTime()->placeholder('Never'),
                TextColumn::make('last_sync_error')->limit(40)->placeholder('—'),
            ])
            ->recordActions([
                Action::make('sync_now')
                    ->label('Sync Now')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => self::isAuthorized())
                    ->action(function (EmailMailbox $record): void {
                        abort_unless(self::isAuthorized(), 403);
                        $stats = app(ImapSyncService::class)->syncMailbox($record->key, 'all');
                        $user = auth()->user();
                        EmailAuditLog::query()->create([
                            'actor_user_id' => $user?->id,
                            'actor_role' => $user?->role,
                            'action' => 'MANUAL_IMAP_SYNC',
                            'target_type' => 'email_mailbox',
                            'target_id' => $record->key,
                            'reason' => 'Manual sync triggered by Super Admin',
                            'context' => $stats,
                            'ip_address' => request()->ip(),
                        ]);
                        Notification::make()
                            ->title("Sync complete ({$record->key})")
                            ->body("Scanned: {$stats['scanned']}, DSNs: {$stats['dsns']}, Archived: {$stats['archived']}")
                            ->status($stats['errors'] === [] ? 'success' : 'warning')
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailMailboxes::route('/'),
        ];
    }
}
