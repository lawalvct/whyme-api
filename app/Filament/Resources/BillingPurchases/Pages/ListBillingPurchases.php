<?php

namespace App\Filament\Resources\BillingPurchases\Pages;

use App\Filament\Resources\BillingPurchases\BillingPurchaseResource;
use Filament\Resources\Pages\ListRecords;

class ListBillingPurchases extends ListRecords
{
    protected static string $resource = BillingPurchaseResource::class;
}
