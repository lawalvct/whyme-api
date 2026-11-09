<?php

namespace App\Filament\Resources\ReleaseQueue\Pages;

use App\Filament\Resources\ReleaseQueue\ReleaseQueueResource;
use Filament\Resources\Pages\ListRecords;

class ListReleases extends ListRecords
{
    protected static string $resource = ReleaseQueueResource::class;

    protected ?string $subheading = 'Money WHY ME holds that can go to sellers. Approving re-checks the order, reserves the money and sends the transfer through Paystack (or waits for a second approver above the limit).';
}
