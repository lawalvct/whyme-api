<?php

namespace App\Modules\Discovery\Support;

use App\Modules\Discovery\Services\Synonyms;

/**
 * A buyer's search, split into units that must all match. Each unit is a list of
 * alternatives: the word itself plus its synonyms. Multi-word synonyms such as
 * "air conditioner" are found in the query first, so they stay one unit.
 */
final class SearchQuery
{
    public const MAX_UNITS = 6;

    /**
     * MySQL's default full-text stopwords. They aren't indexed, so requiring one
     * would find nothing; they are dropped from queries instead.
     */
    private const STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how',
        'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what',
        'when', 'where', 'who', 'will', 'with', 'und', 'www',
    ];

    /**
     * @param  list<list<string>>  $units
     */
    private function __construct(
        public readonly string $normalised,
        public readonly array $units,
    ) {}

    /**
     * @param  array<string, list<string>>  $synonyms  from Synonyms::map()
     */
    public static function parse(string $raw, array $synonyms = []): self
    {
        $normalised = Synonyms::normalise($raw);
        $remaining = " {$normalised} ";
        $units = [];

        $phrases = array_filter(array_keys($synonyms), fn (string $term) => str_contains($term, ' '));
        usort($phrases, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($phrases as $phrase) {
            if (str_contains($remaining, " {$phrase} ")) {
                $units[] = $synonyms[$phrase];
                $remaining = str_replace(" {$phrase} ", ' ', $remaining);
            }
        }

        $words = array_values(array_filter(explode(' ', $remaining)));
        $meaningful = array_values(array_diff($words, self::STOPWORDS));
        foreach ($meaningful ?: $words as $word) {
            $units[] = $synonyms[$word] ?? [$word];
        }

        // The same group twice ("ac air conditioner") is one unit.
        $unique = [];
        foreach ($units as $unit) {
            $unique[implode('|', $unit)] = $unit;
        }

        return new self($normalised, array_slice(array_values($unique), 0, self::MAX_UNITS));
    }

    public function isEmpty(): bool
    {
        return $this->units === [];
    }
}
