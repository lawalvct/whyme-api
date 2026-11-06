<?php

namespace App\Modules\Catalogue\Enums;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Taxonomy\Enums\CategoryType;

enum ListingKind: string
{
    case Product = 'product';
    case Service = 'service';

    /** Selling products needs the vendor capability; offering services needs provider (ACC01). */
    public function requiredCapability(): Capability
    {
        return match ($this) {
            self::Product => Capability::Vendor,
            self::Service => Capability::Provider,
        };
    }

    public function categoryType(): CategoryType
    {
        return match ($this) {
            self::Product => CategoryType::Product,
            self::Service => CategoryType::Service,
        };
    }
}
