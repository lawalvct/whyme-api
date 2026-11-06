<?php

use App\Modules\Taxonomy\Http\Controllers\TaxonomyController;
use Illuminate\Support\Facades\Route;

Route::get('taxonomy', TaxonomyController::class)->name('taxonomy.show');
