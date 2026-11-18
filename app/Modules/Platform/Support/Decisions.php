<?php

namespace App\Modules\Platform\Support;

use App\Modules\Identity\Models\Admin;
use App\Modules\Platform\Models\Setting;
use App\Modules\Platform\Services\Audit;
use App\Modules\Platform\Services\Settings;

/**
 * The owner's decisions that live in `settings` (MON06): changed by the super-admin on
 * Settings → Platform decisions, without a release. Each entry maps a form field (in ₦,
 * %, hours…) to its stored setting (kobo, basis points…). Every change is audited.
 */
final class Decisions
{
    /**
     * field => [setting key, default stored value, kind]. Kinds: naira (stored as kobo),
     * percent (stored as basis points), int, bool, text.
     *
     * @var array<string, array{0: string, 1: mixed, 2: 'naira'|'percent'|'int'|'bool'|'text'}>
     */
    public const FIELDS = [
        // Money (docs/01 §8.3, MON07, DEC09, DEC15)
        'commission_percent' => ['orders.commission_bps', 0, 'percent'],
        'second_approval_above_naira' => ['payouts.second_approval_above_kobo', 50_000_000, 'naira'],
        'daily_second_approval_above_naira' => ['payouts.daily_second_approval_above_kobo', 50_000_000, 'naira'],
        'cooling_off_hours' => ['payouts.cooling_off_hours', 24, 'int'],
        // How long a buyer has to confirm or report a problem after the seller says it was delivered (DEC07).
        'confirm_window_days' => ['orders.confirm_window_days', 3, 'int'],
        'require_verified_seller' => ['payouts.require_verified_seller', true, 'bool'],
        // Text messages for the few essential notices (new paid order, confirm delivery, refund or payout problem). Each costs money.
        'notification_sms' => ['notifications.sms_enabled', false, 'bool'],
        // Plans and limits (PRD §12, DEC12)
        'listing_cap_product' => ['listings.cap.basic.product', 5, 'int'],
        'listing_cap_service' => ['listings.cap.basic.service', 3, 'int'],
        'listing_max_photos' => ['listings.max_photos.basic', 5, 'int'],
        'profile_max_photos' => ['profiles.max_photos.basic', 8, 'int'],
        'request_max_photos' => ['requests.max_photos.basic', 5, 'int'],
        'job_free_term_days' => ['jobs.free_term_days', 30, 'int'],
        // Pro limits and digital feature prices (MON01–MON06, DEC10–DEC13)
        'listing_cap_pro_product' => ['listings.cap.pro.product', 50, 'int'],
        'listing_cap_pro_service' => ['listings.cap.pro.service', 25, 'int'],
        'listing_max_photos_pro' => ['listings.max_photos.pro', 10, 'int'],
        'profile_max_photos_pro' => ['profiles.max_photos.pro', 16, 'int'],
        'price_vendor_pro_naira' => ['billing.price.vendor_pro_30d_kobo', 500_000, 'naira'],
        'price_provider_pro_naira' => ['billing.price.provider_pro_30d_kobo', 500_000, 'naira'],
        'price_featured_7d_naira' => ['billing.price.featured_listing_7d_kobo', 150_000, 'naira'],
        'price_featured_30d_naira' => ['billing.price.featured_listing_30d_kobo', 400_000, 'naira'],
        'price_job_standard_naira' => ['billing.price.job_standard_30d_kobo', 200_000, 'naira'],
        'price_job_featured_naira' => ['billing.price.job_featured_30d_kobo', 280_000, 'naira'],
        // Support and apps (DEC22, docs/01 §5.6)
        'support_contact' => ['support.contact', null, 'text'],
        'min_version_android' => ['app.min_version.android', '0.0.0', 'text'],
        'min_version_ios' => ['app.min_version.ios', '0.0.0', 'text'],
    ];

    public function __construct(private readonly Settings $settings) {}

    /**
     * Current values, in the form's units.
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $values = [];
        foreach (self::FIELDS as $field => [$key, $default, $kind]) {
            $values[$field] = $this->toForm($this->settings->get($key, $default), $kind);
        }

        return $values;
    }

    /**
     * Saves what changed and audits each change. Returns the changed setting keys.
     *
     * @param  array<string, mixed>  $input  form values
     * @return list<string>
     */
    public function save(array $input, Admin $owner): array
    {
        $changed = [];
        foreach (self::FIELDS as $field => [$key, $default, $kind]) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $old = $this->settings->get($key, $default);
            $new = $this->toStored($input[$field], $kind);
            if ($old === $new) {
                continue;
            }

            $this->settings->set($key, $new);
            Audit::record('setting.changed', Setting::where('key', $key)->first(), old: [$key => $old], new: [$key => $new], actor: $owner);
            $changed[] = $key;
        }

        return $changed;
    }

    private function toForm(mixed $stored, string $kind): mixed
    {
        return match ($kind) {
            'naira' => (int) $stored / 100,
            'percent' => (int) $stored / 100,
            'int' => (int) $stored,
            'bool' => (bool) $stored,
            default => $stored === null ? null : (string) $stored,
        };
    }

    private function toStored(mixed $value, string $kind): mixed
    {
        return match ($kind) {
            'naira', 'percent' => (int) round(((float) $value) * 100),
            'int' => (int) $value,
            'bool' => (bool) $value,
            default => ($value === null || trim((string) $value) === '') ? null : trim((string) $value),
        };
    }
}
