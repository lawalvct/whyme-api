<?php

namespace App\Modules\Trust\Services;

use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Support\ScanResult;
use Normalizer;

/**
 * Detects contact and payment details in user text: phone numbers, bank accounts,
 * emails, links, social handles and "pay me outside" phrasing (SAF02).
 *
 * Runs on the server for every listing, profile and message so no client can
 * bypass it. Clear evasion is blocked with a reason the user can fix; uncertain
 * cases are held for human review, never punished automatically (SAF05). A text
 * filter can't catch every trick, so reporting (SAF08) stays essential.
 */
class ContentGuard
{
    /** Spoken digits in English, Nigerian Pidgin and Igbo (diacritics stripped). */
    private const NUMBER_WORDS = [
        'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5',
        'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9',
        'tree' => '3', 'fo' => '4',
        'efu' => '0', 'otu' => '1', 'abuo' => '2', 'ato' => '3', 'ano' => '4', 'ise' => '5',
        'isii' => '6', 'asaa' => '7', 'asato' => '8', 'itoolu' => '9',
    ];

    private const BANK_WORDS = '(?:account|acct|a\/c|acc no|bank|transfer|opay|palmpay|moniepoint|kuda|gtb|gtbank|zenith|access|uba|first ?bank|fcmb|fidelity|wema|sterling|union ?bank|polaris|stanbic|ecobank|keystone|providus)';

    private const SOCIAL_WORDS = '\b(?:whatsapp|watsapp|whatsap|whats app|wassap|telegram|instagram|insta|facebook|snapchat|tiktok|imo|signal)\b';

    private const CONTACT_PHRASES = '\b(?:call me|text me|chat me|dm me|reach me|ping me|holla(?: at)? me|buzz me|beep me|flash me|my number|my line|my phone|my contact|contact me on|whatsapp me)\b';

    private const PAYMENT_PHRASES = '\b(?:pay(?: me)? outside|pay(?: me)? directly|pay into my|send (?:the )?money to|transfer to my|my account (?:number|details|no)|account details|outside (?:the )?(?:app|whyme|why me))\b';

    public function scan(string $text): ScanResult
    {
        $plain = $this->normalise($text);
        $digits = $this->digitise($plain);

        $reasons = [];
        $hasPhrase = false;

        if (preg_match('/[a-z0-9._%+-]+\s*(?:@|\(at\)|\[at\]|\sat\s)\s*[a-z0-9-]+\s*(?:\.|\(dot\)|\[dot\]|\sdot\s)\s*[a-z]{2,}/', $plain)) {
            $reasons[] = 'email';
        }
        if (preg_match('/(?:https?:\/\/|www\.)\S+|\b(?:wa\.me|t\.me|bit\.ly|tinyurl\.com|linktr\.ee)\b/', $plain)) {
            $reasons[] = 'link';
        } elseif (preg_match('/\b[a-z0-9-]{2,}\.(?:com|ng|net|org|io|me|link|ly|co|app|shop|store)\b/', $plain)) {
            // A bare "name.com" may just be a missing space after a full stop: review, don't block.
            $reasons[] = 'domain';
        }
        if (preg_match('/'.self::SOCIAL_WORDS.'/', $plain)) {
            $reasons[] = 'social_app';
        }
        if (preg_match('/(?:^|\s)@[a-z0-9_.]{3,}/', $plain)) {
            $reasons[] = 'handle';
        }
        if (preg_match('/'.self::CONTACT_PHRASES.'/', $plain)) {
            $reasons[] = 'contact_phrase';
            $hasPhrase = true;
        }
        if (preg_match('/'.self::PAYMENT_PHRASES.'/', $plain)) {
            $reasons[] = 'payment_phrase';
            $hasPhrase = true;
        }

        $bankContext = (bool) preg_match('/'.self::BANK_WORDS.'/', $plain);

        foreach ($this->numberRuns($digits) as $run) {
            if ($this->isListOfAmounts($run)) {
                continue;
            }

            $number = preg_replace('/\D/', '', $run);
            $length = strlen($number);

            if (preg_match('/(?:234|0)[789][01]\d{8}/', $number) || preg_match('/^[789][01]\d{8}$/', $number)) {
                $reasons[] = 'phone_number';
            } elseif (str_starts_with(ltrim($run), '+') && $length >= 11 && $length <= 15) {
                $reasons[] = 'phone_number';
            } elseif ($length === 10 && $bankContext) {
                $reasons[] = 'bank_account';
            } elseif ($length >= 10) {
                $reasons[] = 'long_number';
            } elseif ($length >= 7 && ($hasPhrase || $bankContext)) {
                $reasons[] = 'partial_number';
            }
        }

        $reasons = array_values(array_unique($reasons));

        return new ScanResult($this->verdict($reasons), $reasons);
    }

    /**
     * Scans several fields (e.g. title and description) as one result.
     *
     * @param  array<string, ?string>  $fields
     */
    public function scanFields(array $fields): ScanResult
    {
        return array_reduce(
            array_filter($fields, fn (?string $value) => $value !== null && $value !== ''),
            fn (ScanResult $carry, string $value) => $carry->merge($this->scan($value)),
            new ScanResult(ScanVerdict::Allow),
        );
    }

    /**
     * @param  list<string>  $reasons
     */
    private function verdict(array $reasons): ScanVerdict
    {
        $blocking = ['phone_number', 'bank_account', 'email', 'link'];

        return match (true) {
            array_intersect($reasons, $blocking) !== [] => ScanVerdict::Block,
            $reasons !== [] => ScanVerdict::Hold,
            default => ScanVerdict::Allow,
        };
    }

    /**
     * Unicode compatibility form (full-width digits → ASCII), no invisible
     * characters, lowercase, diacritics removed (abụọ → abuo).
     */
    private function normalise(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        $text = preg_replace('/[\x{200B}-\x{200F}\x{2060}-\x{2064}\x{FEFF}\x{00AD}]/u', '', $text);
        $text = mb_strtolower($text);
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D) ?: $text;

        return preg_replace('/\p{Mn}+/u', '', $decomposed);
    }

    /**
     * Spoken and disguised digits become real digits: "zero eight", "efu asato",
     * "double three" and look-alike letters inside numbers (O8O3 → 0803).
     */
    private function digitise(string $text): string
    {
        $words = implode('|', array_map('preg_quote', array_keys(self::NUMBER_WORDS)));
        $text = preg_replace_callback("/\b(?:{$words})\b/", fn ($m) => self::NUMBER_WORDS[$m[0]], $text);
        $text = preg_replace_callback('/\b(double|triple)\s*(\d)/', fn ($m) => str_repeat($m[2], $m[1] === 'double' ? 2 : 3), $text);

        // Letters standing in for digits, only in whole tokens that are mostly digits.
        $text = preg_replace_callback('/(?<![a-z])[0-9oil]{3,}(?![a-z])/', function ($m) {
            return preg_match_all('/\d/', $m[0]) >= 2 ? strtr($m[0], ['o' => '0', 'i' => '1', 'l' => '1']) : $m[0];
        }, $text);

        // Thousands separators in prices ("25,000") join their digits.
        return preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $text);
    }

    /**
     * "25000 - 30000" is a price range, not one long number: every group has at
     * least four digits and ends in 00. Phone numbers split into groups don't.
     */
    private function isListOfAmounts(string $run): bool
    {
        $groups = preg_split('/\D+/', trim($run, '+'), -1, PREG_SPLIT_NO_EMPTY);

        if (count($groups) < 2) {
            return false;
        }

        foreach ($groups as $group) {
            if (strlen($group) < 4 || ! str_ends_with($group, '00')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Digit sequences that may be split by spaces, dots, dashes, slashes,
     * brackets or a comma without a following space ("080,312" but not "1, 2").
     *
     * @return list<string>
     */
    private function numberRuns(string $text): array
    {
        preg_match_all('/\+?\d(?:(?:[\s.\-_\/*()|]{1,3}|,(?!\s))?\d)*/', $text, $matches);

        return $matches[0];
    }
}
