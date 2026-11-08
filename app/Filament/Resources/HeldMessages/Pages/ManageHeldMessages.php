<?php

namespace App\Filament\Resources\HeldMessages\Pages;

use App\Filament\Resources\HeldMessages\HeldMessageResource;
use Filament\Resources\Pages\ManageRecords;

class ManageHeldMessages extends ManageRecords
{
    protected static string $resource = HeldMessageResource::class;

    protected ?string $subheading = 'Messages ContentGuard was unsure about. Only the sender sees them until you decide.';
}
