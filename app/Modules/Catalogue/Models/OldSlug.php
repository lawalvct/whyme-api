<?php

namespace App\Modules\Catalogue\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A slug a listing or seller page used before its title changed. Kept so shared links
 * redirect to the current address, and so it is never given to another record.
 */
class OldSlug extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['type', 'slug', 'target_id'];
}
