<?php

namespace App\Modules\Platform\Support;

use Normalizer;

/**
 * Lowercase, diacritic-free text for search, so "oku" finds "ọkụ" (I18N07, docs/01 §10).
 * Queries are normalised the same way before matching.
 */
final class SearchText
{
    public static function from(?string ...$parts): string
    {
        $text = mb_strtolower(implode(' ', array_filter($parts)));
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D) ?: $text;
        $plain = preg_replace('/\p{Mn}+/u', '', $decomposed);

        return trim(preg_replace('/\s+/u', ' ', $plain));
    }
}
