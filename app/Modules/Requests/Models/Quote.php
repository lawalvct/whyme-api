<?php

namespace App\Modules\Requests\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Requests\Enums\QuoteStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One immutable version of a provider's quote on a service request (ORD05).
 */
class Quote extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'NGN',
        'status' => 'sent',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'amount_kobo' => 'integer',
            'estimated_days' => 'integer',
            'status' => QuoteStatus::class,
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ServiceRequest, $this>
     */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }
}
