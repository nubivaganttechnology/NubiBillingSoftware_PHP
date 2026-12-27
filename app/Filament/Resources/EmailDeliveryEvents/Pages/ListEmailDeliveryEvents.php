<?php

namespace App\Filament\Resources\EmailDeliveryEvents\Pages;

use App\Filament\Resources\EmailDeliveryEvents\EmailDeliveryEventResource;
use Filament\Resources\Pages\ListRecords;

class ListEmailDeliveryEvents extends ListRecords
{
    protected static string $resource = EmailDeliveryEventResource::class;
}
