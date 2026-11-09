<?php

namespace App\Filament\Resources\Disputes\Pages;

use App\Filament\Resources\Disputes\DisputeResource;
use Filament\Resources\Pages\ListRecords;

class ListDisputes extends ListRecords
{
    protected static string $resource = DisputeResource::class;

    protected ?string $subheading = 'Problems buyers reported. While a case is active, the order\'s money stays held and the buyer can\'t confirm.';
}
