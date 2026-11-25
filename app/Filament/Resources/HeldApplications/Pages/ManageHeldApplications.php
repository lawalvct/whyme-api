<?php

namespace App\Filament\Resources\HeldApplications\Pages;

use App\Filament\Resources\HeldApplications\HeldApplicationResource;
use Filament\Resources\Pages\ManageRecords;

class ManageHeldApplications extends ManageRecords
{
    protected static string $resource = HeldApplicationResource::class;

    protected ?string $subheading = 'Job applications whose cover note ContentGuard was unsure about. The employer doesn\'t see them until you deliver them.';
}
