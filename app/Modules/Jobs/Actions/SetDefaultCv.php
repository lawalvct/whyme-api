<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\Cv;
use Illuminate\Support\Facades\DB;

class SetDefaultCv
{
    public function handle(User $user, string $cvId): Cv
    {
        return DB::transaction(function () use ($user, $cvId) {
            $cv = Cv::where('user_id', $user->getKey())->lockForUpdate()->findOrFail($cvId);

            Cv::where('user_id', $user->getKey())
                ->where('id', '!=', $cv->getKey())
                ->update(['is_default' => false]);

            if (! $cv->is_default) {
                $cv->forceFill(['is_default' => true])->save();
            }

            return $cv;
        });
    }
}
