<?php

namespace App\Filament\Resources\Payouts\Pages;

use App\Filament\Resources\Payouts\PayoutResource;
use Filament\Resources\Pages\ListRecords;

class ListPayouts extends ListRecords
{
    protected static string $resource = PayoutResource::class;

    protected ?string $subheading = 'Transfers to sellers. "Needs finance" shows failed, unfunded, reversed and unclear payouts.';
}
