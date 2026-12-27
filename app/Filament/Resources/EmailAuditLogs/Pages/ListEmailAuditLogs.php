<?php

namespace App\Filament\Resources\EmailAuditLogs\Pages;

use App\Filament\Resources\EmailAuditLogs\EmailAuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListEmailAuditLogs extends ListRecords
{
    protected static string $resource = EmailAuditLogResource::class;
}
