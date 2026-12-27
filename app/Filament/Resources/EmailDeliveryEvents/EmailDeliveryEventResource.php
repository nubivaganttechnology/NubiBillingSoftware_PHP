<?php

namespace App\Filament\Resources\EmailDeliveryEvents;

use App\Filament\Resources\EmailDeliveryEvents\Pages\ListEmailDeliveryEvents;
use App\Models\EmailDeliveryEvent;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class EmailDeliveryEventResource extends Resource
{
    protected static ?string $model = EmailDeliveryEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static UnitEnum|string|null $navigationGroup = 'Email Management';

    protected static ?string $navigationLabel = 'Delivery Events';

    protected static ?int $navigationSort = 3;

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
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->dateTime()->sortable(),
                TextColumn::make('mailbox_key')->label('Mailbox')->badge()->placeholder('—'),
                TextColumn::make('source')->badge(),
                TextColumn::make('event_type')
                    ->badge()
                    ->color(fn (string $state): string => match (true) {
                        in_array($state, ['SMTP_ACCEPTED', 'DELIVERED_DSN', 'ARCHIVE_SYNCED'], true) => 'success',
                        in_array($state, ['BOUNCE_SOFT', 'DELAYED_DSN', 'ARCHIVE_FAILED'], true) => 'warning',
                        str_contains($state, 'HARD') || str_contains($state, 'PERM') || str_contains($state, 'AMBIGUOUS') || str_contains($state, 'AUTH') || $state === 'ARCHIVE_EXHAUSTED' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('status_code')->label('SMTP')->placeholder('—'),
                TextColumn::make('enhanced_code')->label('DSN')->placeholder('—'),
                TextColumn::make('summary')->limit(60)->searchable(),
                TextColumn::make('imap_uid')->label('UID')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('mailbox_key')
                    ->options(['info' => 'INFO', 'support' => 'SUPPORT', 'noreply' => 'NOREPLY']),
                SelectFilter::make('source')
                    ->options([
                        EmailDeliveryEvent::SOURCE_SMTP_SUBMIT => 'SMTP_SUBMIT',
                        EmailDeliveryEvent::SOURCE_IMAP_ARCHIVE => 'IMAP_ARCHIVE',
                        EmailDeliveryEvent::SOURCE_IMAP_BOUNCE => 'IMAP_BOUNCE',
                        EmailDeliveryEvent::SOURCE_RETRY_ENGINE => 'RETRY_ENGINE',
                    ]),
                SelectFilter::make('event_type')
                    ->options([
                        'SMTP_ACCEPTED' => 'SMTP_ACCEPTED',
                        'DELIVERED_DSN' => 'DELIVERED_DSN',
                        'BOUNCE_HARD' => 'BOUNCE_HARD',
                        'BOUNCE_SOFT' => 'BOUNCE_SOFT',
                        'BOUNCE_UNMATCHED' => 'BOUNCE_UNMATCHED',
                        'BOUNCE_AMBIGUOUS' => 'BOUNCE_AMBIGUOUS',
                        'ARCHIVE_SYNCED' => 'ARCHIVE_SYNCED',
                        'ARCHIVE_FAILED' => 'ARCHIVE_FAILED',
                        'ARCHIVE_EXHAUSTED' => 'ARCHIVE_EXHAUSTED',
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmailDeliveryEvents::route('/'),
        ];
    }
}
