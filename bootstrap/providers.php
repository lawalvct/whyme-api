<?php

use App\Modules\Catalogue\CatalogueServiceProvider;
use App\Modules\Discovery\DiscoveryServiceProvider;
use App\Modules\Disputes\DisputesServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Jobs\JobsServiceProvider;
use App\Modules\Ledger\LedgerServiceProvider;
use App\Modules\Media\MediaServiceProvider;
use App\Modules\Messaging\MessagingServiceProvider;
use App\Modules\Monetisation\MonetisationServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Orders\OrdersServiceProvider;
use App\Modules\Payments\PaymentsServiceProvider;
use App\Modules\Payouts\PayoutsServiceProvider;
use App\Modules\Platform\PlatformServiceProvider;
use App\Modules\Requests\RequestsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;

return [
    AppServiceProvider::class,
    PlatformServiceProvider::class,
    IdentityServiceProvider::class,
    MediaServiceProvider::class,
    CatalogueServiceProvider::class,
    DiscoveryServiceProvider::class,
    MessagingServiceProvider::class,
    RequestsServiceProvider::class,
    JobsServiceProvider::class,
    PaymentsServiceProvider::class,
    LedgerServiceProvider::class,
    OrdersServiceProvider::class,
    MonetisationServiceProvider::class,
    DisputesServiceProvider::class,
    PayoutsServiceProvider::class,
    NotificationsServiceProvider::class,
    AdminPanelProvider::class,
];
