<?php

namespace App\Filament\Resources\ServiceRequests\Pages;

use App\Filament\Resources\ServiceRequests\ServiceRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListServiceRequests extends ListRecords
{
    protected static string $resource = ServiceRequestResource::class;

    protected ?string $subheading = 'Customer service requests. Requests ContentGuard was unsure about start as "held" until a moderator delivers or refuses them.';
}
