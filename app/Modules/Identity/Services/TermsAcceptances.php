<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\TermsAcceptance;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Services\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;

/**
 * Records and checks acceptance of the platform terms (ACC07, SAF09). Uses the existing
 * `terms_acceptances` table (the same one seller activation writes to): the version and language
 * come from the terms row, plus when, and from where. "Current" is the newest published version
 * in any language: the version string identifies what was agreed, so a translation published
 * later doesn't ask people again.
 */
class TermsAcceptances
{
    /** The terms people should have accepted now, in the reader's language when published, else English. */
    public function current(string $type = TermsVersion::TYPE_PLATFORM): ?TermsVersion
    {
        $newest = TermsVersion::published()->where('type', $type)->orderByDesc('published_at')->orderByDesc('id')->first();
        if ($newest === null) {
            return null;
        }

        return TermsVersion::published()
            ->where('type', $type)
            ->where('version', $newest->version)
            ->whereIn('locale', array_unique([App::getLocale(), 'en']))
            ->orderByRaw('locale = ? desc', [App::getLocale()])
            ->first() ?? $newest;
    }

    /** Idempotent: accepting a version (in any language) twice keeps the first record. Null when no terms are published yet. */
    public function accept(User $user, string $type = TermsVersion::TYPE_PLATFORM): ?TermsAcceptance
    {
        $terms = $this->current($type);
        if ($terms === null) {
            return null;
        }
        $existing = $this->acceptedQuery($user, $terms)->first();
        if ($existing !== null) {
            return $existing;
        }

        $acceptance = TermsAcceptance::create([
            'user_id' => $user->getKey(),
            'terms_version_id' => $terms->getKey(),
            'locale' => $terms->locale,
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'accepted_at' => now(),
        ]);
        Audit::record('terms.accepted', $user, new: ['type' => $type, 'version' => $terms->version], actor: $user);

        return $acceptance;
    }

    /** Does this person still need to accept the current version? False when none is published. */
    public function pending(User $user, string $type = TermsVersion::TYPE_PLATFORM): bool
    {
        $terms = $this->current($type);

        return $terms !== null && ! $this->acceptedQuery($user, $terms)->exists();
    }

    /** @return Builder<TermsAcceptance> */
    private function acceptedQuery(User $user, TermsVersion $terms)
    {
        return TermsAcceptance::where('user_id', $user->getKey())
            ->whereIn('terms_version_id', TermsVersion::where('type', $terms->type)->where('version', $terms->version)->select('id'));
    }
}
