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
});
