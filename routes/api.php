<?php

use Illuminate\Support\Facades\Route;

// Every module registers its routes under /api/v1 (docs/01 §4, §5.6).
Route::prefix('v1')->group(function () {
    require app_path('Modules/Platform/routes.php');
    require app_path('Modules/Identity/routes.php');
    require app_path('Modules/Taxonomy/routes.php');
    require app_path('Modules/Media/routes.php');
    require app_path('Modules/Catalogue/routes.php');
    require app_path('Modules/Discovery/routes.php');
    require app_path('Modules/Messaging/routes.php');
    require app_path('Modules/Requests/routes.php');
    require app_path('Modules/Jobs/routes.php');
    require app_path('Modules/Orders/routes.php');
    require app_path('Modules/Disputes/routes.php');
    require app_path('Modules/Payouts/routes.php');
    require app_path('Modules/Notifications/routes.php');
});

// Gateway webhooks (/api/webhooks/{gateway}): called by the gateways, so outside /v1.
require app_path('Modules/Payments/routes.php');
