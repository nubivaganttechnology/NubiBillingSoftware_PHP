<?php

namespace App\Filament\Resources\EmailMessages;

use App\Filament\Resources\EmailMessages\Pages\ListEmailMessages;
use App\Filament\Resources\EmailMessages\Pages\ViewEmailMessage;
use App\Filament\Resources\EmailMessages\RelationManagers\EventsRelationManager;
use App\Filament\Resources\EmailMessages\RelationManagers\RecipientsRelationManager;
use App\Jobs\ArchiveEmailToSentJob;
use App\Jobs\RetryEmailMessageJob;
use App\Models\EmailAuditLog;
use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class EmailMessageResource extends Resource
{
    protected static ?string $model = EmailMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static UnitEnum|string|null $navigationGroup = 'Email Management';

    protected static ?string $navigationLabel = 'Email Activity';

    protected static ?int $navigationSort = 1;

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

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('tracking_id')->label('Tracking ID')->copyable(),
            TextEntry::make('message_id')->label('Message-ID')->copyable()->placeholder('—'),
            TextEntry::make('mailbox_key')->label('Mailbox')->badge(),
            TextEntry::make('category')->badge(),
            TextEntry::make('subject')->columnSpanFull(),
            TextEntry::make('from_address')->label('From'),
            TextEntry::make('smtp_status')->label('SMTP Status')->badge(),
            TextEntry::make('overall_delivery_status')->label('Delivery Status')->badge(),
            TextEntry::make('archive_status')->label('Sent Archive Status')->badge(),
            IconEntry::make('contains_sensitive_secret')->label('Sensitive (OTP)')->boolean(),
            TextEntry::make('attempt_count')->label('SMTP Attempts'),
            TextEntry::make('max_attempts')->label('Max Attempts'),
            TextEntry::make('smtp_response_code')->label('SMTP Code')->placeholder('—'),
            TextEntry::make('smtp_enhanced_code')->label('Enhanced Code')->placeholder('—'),
            TextEntry::make('last_error_summary')->label('Last SMTP Error')->placeholder('—')->columnSpanFull(),
            TextEntry::make('archive_attempt_count')->label('Archive Attempts'),
            TextEntry::make('archived_imap_uid')->label('Sent IMAP UID')->placeholder('—'),
            TextEntry::make('archived_uid_validity')->label('Sent UIDVALIDITY')->placeholder('—'),
            TextEntry::make('archive_last_error')->label('Last Archive Error')->placeholder('—')->columnSpanFull(),
            TextEntry::make('smtp_submitted_at')->dateTime()->placeholder('—'),
            TextEntry::make('smtp_accepted_at')->dateTime()->placeholder('—'),
            TextEntry::make('archived_at')->dateTime()->placeholder('—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('tracking_id')
                    ->label('Tracking ID')
                    ->searchable()
                    ->copyable()
                    ->limit(20),
                TextColumn::make('mailbox_key')
                    ->label('Mailbox')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'info' => 'info',
                        'support' => 'warning',
                        'noreply' => 'gray',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('category')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subject')
                    ->limit(36)
                    ->searchable(),
                TextColumn::make('smtp_status')
                    ->label('SMTP')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        EmailMessage::SMTP_ACCEPTED => 'success',
                        EmailMessage::SMTP_TEMP_FAILED, EmailMessage::SMTP_RETRY_SCHEDULED => 'warning',
                        EmailMessage::SMTP_PERM_FAILED, EmailMessage::SMTP_DEAD_LETTER, EmailMessage::SMTP_AMBIGUOUS => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('overall_delivery_status')
                    ->label('Delivery')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        EmailMessage::DELIVERY_DELIVERED => 'success',
                        EmailMessage::DELIVERY_SMTP_ACCEPTED => 'info',
                        EmailMessage::DELIVERY_DELAYED, EmailMessage::DELIVERY_SOFT_BOUNCED => 'warning',
                        EmailMessage::DELIVERY_HARD_BOUNCED, EmailMessage::DELIVERY_PARTIALLY_BOUNCED, EmailMessage::DELIVERY_FAILED_AT_SUBMIT, EmailMessage::DELIVERY_AMBIGUOUS => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('archive_status')
                    ->label('Sent Archive')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        EmailMessage::ARCHIVE_ARCHIVED => 'success',
                        EmailMessage::ARCHIVE_PENDING, EmailMessage::ARCHIVE_ARCHIVING => 'info',
                        EmailMessage::ARCHIVE_FAILED, EmailMessage::ARCHIVE_EXHAUSTED => 'danger',
                        default => 'gray',
                    }),
                IconColumn::make('contains_sensitive_secret')
                    ->label('OTP')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('mailbox_key')
                    ->label('Mailbox')
                    ->options([
                        'info' => 'INFO',
                        'support' => 'SUPPORT',
                        'noreply' => 'NOREPLY',
                    ]),
                SelectFilter::make('smtp_status')
                    ->label('SMTP Status')
                    ->options([
                        EmailMessage::SMTP_ACCEPTED => 'SMTP_ACCEPTED',
                        EmailMessage::SMTP_TEMP_FAILED => 'TEMP_FAILED',
                        EmailMessage::SMTP_RETRY_SCHEDULED => 'RETRY_SCHEDULED',
                        EmailMessage::SMTP_PERM_FAILED => 'PERM_FAILED',
                        EmailMessage::SMTP_AMBIGUOUS => 'AMBIGUOUS',
                        EmailMessage::SMTP_DEAD_LETTER => 'DEAD_LETTER',
                    ]),
                SelectFilter::make('overall_delivery_status')
                    ->label('Delivery Status')
                    ->options([
                        EmailMessage::DELIVERY_SMTP_ACCEPTED => 'SMTP_ACCEPTED',
                        EmailMessage::DELIVERY_DELIVERED => 'DELIVERED',
                        EmailMessage::DELIVERY_DELAYED => 'DELAYED',
                        EmailMessage::DELIVERY_SOFT_BOUNCED => 'SOFT_BOUNCED',
                        EmailMessage::DELIVERY_HARD_BOUNCED => 'HARD_BOUNCED',
                        EmailMessage::DELIVERY_PARTIALLY_BOUNCED => 'PARTIALLY_BOUNCED',
                    ]),
                SelectFilter::make('archive_status')
                    ->label('Archive Status')
                    ->options([
                        EmailMessage::ARCHIVE_ARCHIVED => 'ARCHIVED',
                        EmailMessage::ARCHIVE_PENDING => 'PENDING_ARCHIVE',
                        EmailMessage::ARCHIVE_FAILED => 'ARCHIVE_FAILED',
                        EmailMessage::ARCHIVE_EXHAUSTED => 'ARCHIVE_EXHAUSTED',
                        EmailMessage::ARCHIVE_NOT_APPLICABLE => 'NOT_APPLICABLE',
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('retry_email')
                    ->label('Retry')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (EmailMessage $record): bool => self::isAuthorized()
                        && (bool) config('mail.monitoring.manual_retry_enabled', false)
                        && ! $record->contains_sensitive_secret
                        && $record->mailbox_key !== EmailMailbox::KEY_NOREPLY
                        && in_array($record->smtp_status, [EmailMessage::SMTP_TEMP_FAILED, EmailMessage::SMTP_RETRY_SCHEDULED], true)
                        && $record->attempt_count < $record->max_attempts
                        && ! empty($record->payload_encrypted))
                    ->action(function (EmailMessage $record): void {
                        abort_unless(self::isAuthorized(), 403);
                        abort_unless((bool) config('mail.monitoring.manual_retry_enabled', false), 403);
                        abort_if($record->contains_sensitive_secret || $record->mailbox_key === EmailMailbox::KEY_NOREPLY, 403);
                        abort_unless(in_array($record->smtp_status, [EmailMessage::SMTP_TEMP_FAILED, EmailMessage::SMTP_RETRY_SCHEDULED], true) && $record->attempt_count < $record->max_attempts && ! empty($record->payload_encrypted), 422);

                        RetryEmailMessageJob::dispatch($record->id, true)->afterCommit();
                        $user = auth()->user();
                        EmailAuditLog::query()->create([
                            'actor_user_id' => $user?->id,
                            'actor_role' => $user?->role,
                            'action' => 'MANUAL_RETRY_DISPATCHED',
                            'target_type' => 'email_message',
                            'target_id' => $record->id,
                            'reason' => 'Triggered by Super Admin from Email Management dashboard',
                            'context' => ['tracking_id' => $record->tracking_id, 'mailbox' => $record->mailbox_key],
                            'ip_address' => request()->ip(),
                        ]);
                        Notification::make()->title('Retry job queued')->success()->send();
                    }),
                Action::make('resync_archive')
                    ->label('Re-sync Sent')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (EmailMessage $record): bool => self::isAuthorized()
                        && ! $record->contains_sensitive_secret
                        && $record->mailbox_key !== EmailMailbox::KEY_NOREPLY
                        && $record->smtp_status === EmailMessage::SMTP_ACCEPTED
                        && in_array($record->archive_status, [EmailMessage::ARCHIVE_PENDING, EmailMessage::ARCHIVE_FAILED, EmailMessage::ARCHIVE_EXHAUSTED], true))
                    ->action(function (EmailMessage $record): void {
                        abort_unless(self::isAuthorized(), 403);
                        abort_if($record->contains_sensitive_secret || $record->mailbox_key === EmailMailbox::KEY_NOREPLY, 403);
                        abort_unless($record->smtp_status === EmailMessage::SMTP_ACCEPTED, 422);

                        ArchiveEmailToSentJob::dispatch($record->id)->afterCommit();
                        $user = auth()->user();
                        EmailAuditLog::query()->create([
                            'actor_user_id' => $user?->id,
                            'actor_role' => $user?->role,
                            'action' => 'MANUAL_ARCHIVE_RESYNC_DISPATCHED',
                            'target_type' => 'email_message',
                            'target_id' => $record->id,
                            'reason' => 'IMAP Sent re-sync triggered (SMTP email is NOT resent)',
                            'context' => ['tracking_id' => $record->tracking_id, 'mailbox' => $record->mailbox_key],
                            'ip_address' => request()->ip(),
                        ]);
                        Notification::make()->title('Sent archive re-sync queued')->success()->send();
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RecipientsRelationManager::class,
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailMessages::route('/'),
            'view' => ViewEmailMessage::route('/{record}'),
        ];
    }
}
