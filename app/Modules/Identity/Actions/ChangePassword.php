<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Platform\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A signed-in person changes their password (ACC03). The current password is required, and every
 * other session (other browsers and phones) is signed out; this one stays signed in.
 */
class ChangePassword
{
    public function handle(User $user, string $current, string $new, ?PersonalAccessToken $keep): void
    {
        if (! Hash::check($current, $user->password)) {
            throw ApiException::field('password_incorrect', 'current_password');
        }
        if (Hash::check($new, $user->password)) {
            throw ApiException::field('password_unchanged', 'password');
        }

        DB::transaction(function () use ($user, $new, $keep) {
            $user->forceFill(['password' => Hash::make($new), 'remember_token' => null])->save();
            $others = $user->tokens();
            if ($keep !== null) {
                $others->whereKeyNot($keep->getKey());
            }
            $others->delete();
            $user->devices()->whereNotNull('token_id')->when($keep, fn ($q) => $q->where('token_id', '!=', $keep->getKey()))->update(['token_id' => null]);
        });

        Audit::record('user.password_changed', $user, actor: $user);
    }
}
