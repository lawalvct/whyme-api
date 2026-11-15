<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\CvSource;
use App\Modules\Jobs\Models\Application;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Media\Models\Upload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RemoveCv
{
    public function handle(User $user, string $cvId): void
    {
        DB::transaction(function () use ($user, $cvId) {
            $cv = Cv::with('upload')
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->findOrFail($cvId);

            $wasDefault = $cv->is_default;
            $source = $cv->source;
            $storagePath = $cv->storage_path;
            $upload = $cv->upload;
            $referencedByApplication = Application::where('cv_id', $cv->getKey())
                ->orWhere('cv_snapshot->storage_path', $storagePath)
                ->exists();

            $cv->delete();

            if (! $referencedByApplication) {
                if ($source === CvSource::Generated) {
                    Storage::disk(Upload::DISK)->delete($storagePath);
                } elseif ($upload) {
                    $upload->deleteFiles();
                    $upload->delete();
                }
            }

            if ($wasDefault) {
                $next = Cv::where('user_id', $user->getKey())
                    ->latest('created_at')
                    ->first();

                if ($next) {
                    $next->forceFill(['is_default' => true])->save();
                }
            }
        });
    }
}
