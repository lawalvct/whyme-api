<?php

namespace App\Modules\Catalogue\Enums;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Taxonomy\Enums\CategoryType;

/**
 * A business sells products (LST04); a provider offers services (LST03).
 */
enum ProfileKind: string
{
    case Business = 'business';
    case Provider = 'provider';

    public function requiredCapability(): Capability
    {
        return match ($this) {
            self::Business => Capability::Vendor,
            self::Provider => Capability::Provider,
        };
    }

    public function categoryType(): CategoryType
    {
        return match ($this) {
            self::Business => CategoryType::Product,
            self::Provider => CategoryType::Service,
        };
    }

    /** The listings shown on this profile. */
    public function listingKind(): ListingKind
    {
        return match ($this) {
            self::Business => ListingKind::Product,
            self::Provider => ListingKind::Service,
        };
    }

    /**
     * Fields only this kind has; the others are cleared when saving.
     *
     * @return list<string>
     */
    public function ownFields(): array
    {
        return match ($this) {
            self::Business => ['opening_hours'],
            self::Provider => ['service_area_ids', 'years_experience', 'rate_note'],
        };
    }
}
