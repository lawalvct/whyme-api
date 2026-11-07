<?php

namespace App\Modules\Catalogue;

use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\Profile;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class CatalogueServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Short, stable names for media attachments and public media folders,
        // so renaming a class never breaks stored rows or published file paths.
        Relation::morphMap([
            'listing' => Listing::class,
            'profile' => Profile::class,
        ]);
    }
}
