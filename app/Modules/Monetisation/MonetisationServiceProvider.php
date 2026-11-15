<?php

namespace App\Modules\Monetisation;

use App\Modules\Monetisation\Actions\MarkPurchasePaid;
use App\Modules\Monetisation\Console\ExpireEntitlementsCommand;
use App\Modules\Monetisation\Models\BillingPurchase;
use App\Modules\Monetisation\Models\FeaturedPlacement;
use App\Modules\Monetisation\Models\Subscription;
use App\Modules\Payments\Services\Payables;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class MonetisationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ExpireEntitlementsCommand::class]);
        }

        Relation::morphMap([
            'billing_purchase' => BillingPurchase::class,
            'subscription' => Subscription::class,
            'featured_placement' => FeaturedPlacement::class,
        ]);

        $this->app->make(Payables::class)->register('billing_purchase', MarkPurchasePaid::class);

        Route::prefix('api/v1')
            ->middleware('api')
            ->as('v1.')
            ->group(__DIR__.'/routes.php');
    }
}
