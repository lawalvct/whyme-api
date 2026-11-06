<?php

namespace App\Modules\Trust\Support;

use App\Modules\Trust\Enums\ScanVerdict;

final readonly class ScanResult
{
    /**
     * @param  list<string>  $reasons  e.g. phone_number, bank_account, link, contact_phrase
     */
    public function __construct(
        public ScanVerdict $verdict,
        public array $reasons = [],
    ) {}

    public function isAllowed(): bool
    {
        return $this->verdict === ScanVerdict::Allow;
    }

    public function isBlocked(): bool
    {
        return $this->verdict === ScanVerdict::Block;
    }

    /**
     * The stricter of two results, for scanning several fields as one.
     */
    public function merge(self $other): self
    {
        $rank = fn (ScanVerdict $v) => match ($v) {
            ScanVerdict::Allow => 0,
            ScanVerdict::Hold => 1,
            ScanVerdict::Block => 2,
        };

        return new self(
            $rank($other->verdict) > $rank($this->verdict) ? $other->verdict : $this->verdict,
            array_values(array_unique([...$this->reasons, ...$other->reasons])),
        );
    }
}
