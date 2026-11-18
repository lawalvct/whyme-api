<?php

namespace App\Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Which optional notifications a person wants (NOT02). Missing row = everything on.
 *
 * @property string $user_id
 * @property bool $requests
 * @property bool $jobs
 * @property bool $listings
 * @property bool $plans
 * @property bool $sms
 */
class NotificationPreference extends Model
{
    public const CREATED_AT = null;

    public const OPTIONAL = ['requests', 'jobs', 'listings', 'plans'];

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected $attributes = [
        'requests' => true,
        'jobs' => true,
        'listings' => true,
        'plans' => true,
        'sms' => true,
    ];

    protected function casts(): array
    {
        return [
            'requests' => 'boolean',
            'jobs' => 'boolean',
            'listings' => 'boolean',
            'plans' => 'boolean',
            'sms' => 'boolean',
        ];
    }

    public static function for(string $userId): self
    {
        $found = static::find($userId);
        if ($found !== null) {
            return $found;
        }
        $fresh = new static;
        $fresh->user_id = $userId;

        return $fresh;
    }

    /** Money and security notices are always on; the rest follow the person's choice. */
    public function allows(string $category): bool
    {
        return ! in_array($category, self::OPTIONAL, true) || (bool) $this->{$category};
    }
}
