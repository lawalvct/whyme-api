<?php

namespace App\Modules\Catalogue\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A listing someone saved to look at later. Only the owner sees their saved items.
 */
class SavedListing extends Model
{
    public const UPDATED_AT = null;

    /** Plenty for one person; stops one account filling the table. */
    public const LIMIT = 500;

    protected $fillable = ['user_id', 'listing_id'];

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }
}
