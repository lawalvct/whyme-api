<?php

namespace App\Modules\Platform\Services;

use App\Modules\Platform\Models\Language;
use Illuminate\Support\Facades\Cache;

class Languages
{
    private const CACHE_KEY = 'platform:languages';

    /**
     * Enabled languages in display order. Cached as plain arrays: Laravel 13 won't
     * unserialize objects from the cache (`cache.serializable_classes` is false),
     * so models and collections must never be cached here.
     *
     * @return list<array{code: string, name: string, native_name: string, is_default: bool}>
     */
    public function enabled(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, fn () => Language::where('enabled', true)
            ->orderBy('sort')
            ->get()
            ->map(fn (Language $l) => [
                'code' => $l->code,
                'name' => $l->name,
                'native_name' => $l->native_name,
                'is_default' => $l->is_default,
            ])
            ->values()
            ->all());
    }

    /**
     * @return list<string>
     */
    public function enabledCodes(): array
    {
        $codes = array_column($this->enabled(), 'code');

        return $codes === [] ? [config('app.fallback_locale')] : $codes;
    }

    public function isEnabled(?string $code): bool
    {
        return $code !== null && in_array($code, $this->enabledCodes(), true);
    }

    public function default(): string
    {
        foreach ($this->enabled() as $language) {
            if ($language['is_default']) {
                return $language['code'];
            }
        }

        return config('app.fallback_locale');
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
