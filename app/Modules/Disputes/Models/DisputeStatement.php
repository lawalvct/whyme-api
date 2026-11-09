<?php

namespace App\Modules\Disputes\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the buyer, the seller or WHY ME staff wrote on a dispute. Never edited.
 */
#[Fillable(['dispute_id', 'author_type', 'author_id', 'body', 'created_at'])]
class DisputeStatement extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Dispute, $this>
     */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }
}
