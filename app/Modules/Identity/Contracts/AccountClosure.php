<?php

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Models\User;

/**
 * One module's part in deleting an account (ACC05, NFR05, AT58). Each module checks and changes
 * only its own tables: `blockers()` says what must be finished first, `close()` removes or
 * anonymises what the person left there. Financial records stay, without personal details,
 * because refunds, disputes and accounting need them.
 */
interface AccountClosure
{
    /**
     * Things that must be finished before the account can go, as code => how many.
     * Codes are translated by the website (account.blockers.<code>).
     *
     * @return array<string, int>
     */
    public function blockers(User $user): array;

    /** Runs inside the deletion transaction, after every module reported no blockers. */
    public function close(User $user): void;
}
