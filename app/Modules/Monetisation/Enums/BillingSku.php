<?php

namespace App\Modules\Monetisation\Enums;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Ledger\Support\Accounts;

/**
 * Digital feature SKUs sold on the website Business Center (MON01–MON03, PAY03, PAY09).
 */
enum BillingSku: string
{
    case VendorPro30d = 'vendor_pro_30d';
    case ProviderPro30d = 'provider_pro_30d';
    case FeaturedListing7d = 'featured_listing_7d';
    case FeaturedListing30d = 'featured_listing_30d';
    case JobStandard30d = 'job_standard_30d';
    case JobFeatured30d = 'job_featured_30d';

    /**
     * @return 'subscription'|'featured_placement'|'job_post'
     */
    public function kind(): string
    {
        return match ($this) {
            self::VendorPro30d, self::ProviderPro30d => 'subscription',
            self::FeaturedListing7d, self::FeaturedListing30d => 'featured_placement',
            self::JobStandard30d, self::JobFeatured30d => 'job_post',
        };
    }

    public function termDays(): int
    {
        return match ($this) {
            self::FeaturedListing7d => 7,
            default => 30,
        };
    }

    public function settingKey(): string
    {
        return "billing.price.{$this->value}_kobo";
    }

    public function defaultPriceKobo(): int
    {
        return match ($this) {
            self::VendorPro30d, self::ProviderPro30d => 500_000,
            self::FeaturedListing7d => 150_000,
            self::FeaturedListing30d => 400_000,
            self::JobStandard30d => 200_000,
            self::JobFeatured30d => 280_000,
        };
    }

    public function revenueAccount(): string
    {
        return match ($this) {
            self::VendorPro30d, self::ProviderPro30d => Accounts::SUBSCRIPTION_REVENUE,
            self::FeaturedListing7d, self::FeaturedListing30d => Accounts::FEATURED_REVENUE,
            self::JobStandard30d, self::JobFeatured30d => Accounts::JOB_POST_REVENUE,
        };
    }

    public function requiredCapability(): ?Capability
    {
        return match ($this) {
            self::VendorPro30d => Capability::Vendor,
            self::ProviderPro30d => Capability::Provider,
            self::JobStandard30d, self::JobFeatured30d => Capability::Employer,
            self::FeaturedListing7d, self::FeaturedListing30d => null, // checked from the target listing's kind
        };
    }

    public function subscriptionPlan(): ?string
    {
        return match ($this) {
            self::VendorPro30d => 'vendor_pro',
            self::ProviderPro30d => 'provider_pro',
            default => null,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::VendorPro30d => 'Vendor Pro (30 days)',
            self::ProviderPro30d => 'Service Provider Pro (30 days)',
            self::FeaturedListing7d => 'Featured Listing Placement (7 days)',
            self::FeaturedListing30d => 'Featured Listing Placement (30 days)',
            self::JobStandard30d => 'Standard Job Post (30 days)',
            self::JobFeatured30d => 'Featured Job Post (30 days)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::VendorPro30d => 'Raises your active product listing cap and photo limits for 30 days.',
            self::ProviderPro30d => 'Raises your active service listing cap and photo limits for 30 days.',
            self::FeaturedListing7d => 'Places your listing in the Sponsored slot for 7 days once approved.',
            self::FeaturedListing30d => 'Places your listing in the Sponsored slot for 30 days once approved.',
            self::JobStandard30d => 'Publishes one standard job vacancy for 30 days.',
            self::JobFeatured30d => 'Publishes or promotes one job vacancy with Featured placement for 30 days.',
        };
    }

    public function iosStoreSku(): string
    {
        return "ng.whyme.{$this->value}";
    }
}
