<?php

namespace App\Modules\Discovery\Models;

use App\Modules\Discovery\Services\Synonyms;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One group of words that mean the same thing to a buyer, in any of English,
 * Pidgin and Igbo, e.g. ["ac", "air conditioner", "aircon"].
 */
#[Fillable(['terms', 'note'])]
class SearchSynonym extends Model
{
    protected function casts(): array
    {
        return [
            'terms' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SearchSynonym $synonym) {
            $synonym->terms = Synonyms::normaliseAll($synonym->terms ?? []);
        });
        static::saved(fn () => Synonyms::forget());
        static::deleted(fn () => Synonyms::forget());
    }
}
