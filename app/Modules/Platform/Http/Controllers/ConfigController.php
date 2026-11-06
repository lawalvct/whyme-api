<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Platform\Services\Features;
use App\Modules\Platform\Services\Languages;
use App\Modules\Platform\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * Everything the apps need before (and without) signing in, cached on the
 * device so it works offline: languages, minimum versions, public flags and settings.
 *
 * The typed variables below are what the OpenAPI spec (and so the generated
 * TypeScript client) is built from; keep their annotations accurate.
 */
class ConfigController
{
    public function __invoke(Languages $languages, Settings $settings, Features $features): JsonResponse
    {
        /** @var list<array{code: string, name: string, native_name: string}> $languageList */
        $languageList = [];
        foreach ($languages->enabled() as $language) {
            $languageList[] = [
                'code' => $language['code'],
                'name' => $language['name'],
                'native_name' => $language['native_name'],
            ];
        }

        /** @var string $android */
        $android = (string) $settings->get('app.min_version.android', config('whyme.app_versions.android'));
        /** @var string $ios */
        $ios = (string) $settings->get('app.min_version.ios', config('whyme.app_versions.ios'));

        /** @var array<string, bool> $publicFeatures */
        $publicFeatures = $features->public();
        /** @var array<string, mixed> $publicSettings */
        $publicSettings = $settings->public();

        return response()->json(['data' => [
            'locale' => App::getLocale(),
            'default_language' => $languages->default(),
            'languages' => $languageList,
            'min_supported_version' => ['android' => $android, 'ios' => $ios],
            'features' => $publicFeatures,
            'settings' => $publicSettings,
            'server_time' => now()->toIso8601String(),
        ]]);
    }
}
