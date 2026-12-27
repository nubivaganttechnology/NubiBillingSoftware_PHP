<?php

namespace App\Filament\Resources\EmailMessages\Pages;

use App\Filament\Resources\EmailMessages\EmailMessageResource;
use App\Filament\Widgets\EmailDeliveryStatsWidget;
use Filament\Resources\Pages\ListRecords;

class ListEmailMessages extends ListRecords
{
    protected static string $resource = EmailMessageResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            EmailDeliveryStatsWidget::class,
        ];
    }
}
