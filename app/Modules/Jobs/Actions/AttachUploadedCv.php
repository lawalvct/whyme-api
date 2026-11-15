<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Enums\CapabilityStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Enums\CvSource;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Enums\UploadStatus;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\DocumentTextExtractor;
use App\Modules\Platform\Exceptions\ApiException;
use App\Modules\Trust\Services\ContentGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Attaches a quarantined CV upload (PDF or DOCX on `media_private`) to the
 * job seeker's account after verifying ContentGuard text screening (JOB02, DEC18).
 */
class AttachUploadedCv
{
    public function __construct(
        private readonly DocumentTextExtractor $extractor,
        private readonly ContentGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data): Cv
    {
        return DB::transaction(function () use ($user, $data) {
            $uploadId = (string) $data['upload_id'];

            $existing = Cv::where('user_id', $user->getKey())
                ->where('upload_id', $uploadId)
                ->first();

            if ($existing) {
                return $existing;
            }

            $count = Cv::where('user_id', $user->getKey())->lockForUpdate()->count();
            if ($count >= Cv::MAX_PER_USER) {
                throw new ApiException(
                    'cv_limit_reached',
                    422,
                    message: __('errors.cv_limit_reached', ['limit' => Cv::MAX_PER_USER]),
                    data: ['limit' => Cv::MAX_PER_USER],
                );
            }

            $upload = Upload::where('owner_id', $user->getKey())
                ->where('purpose', UploadPurpose::CvDocument)
                ->lockForUpdate()
                ->find($uploadId);

            if (! $upload) {
                throw new ApiException('upload_invalid', 422, fields: [
                    'upload_id' => [__('errors.upload_invalid')],
                ]);
            }

            if ($upload->status === UploadStatus::Processing) {
                throw new ApiException('cv_processing', 425, retryable: true);
            }

            if ($upload->status === UploadStatus::Rejected || ! $upload->original_path) {
                if ($upload->rejection_reason === 'content_blocked') {
                    throw new ApiException('content_blocked', 422, fields: [
                        'upload_id' => [__('errors.content_blocked')],
                    ]);
                }

                throw new ApiException('cv_rejected', 422, fields: [
                    'upload_id' => [__('errors.cv_rejected')],
                ]);
            }

            // Re-verify document text on attach as defense-in-depth (DEC18).
            $bytes = (string) Storage::disk(Upload::DISK)->get($upload->original_path);
            try {
                $text = $this->extractor->extract($bytes);
            } catch (RuntimeException) {
                throw new ApiException('cv_rejected', 422, fields: [
                    'upload_id' => [__('errors.cv_rejected')],
                ]);
            }

            $scan = $this->guard->scan($text);
            if ($scan->isBlocked()) {
                throw new ApiException('content_blocked', 422, fields: [
                    'upload_id' => [__('errors.content_blocked')],
                ], data: ['reasons' => $scan->reasons]);
            }

            $hasDefault = Cv::where('user_id', $user->getKey())->where('is_default', true)->exists();
            $makeDefault = (bool) ($data['is_default'] ?? ! $hasDefault);

            if ($makeDefault) {
                Cv::where('user_id', $user->getKey())->update(['is_default' => false]);
            }

            $upload->forceFill(['attached_at' => now()])->save();

            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                $title = 'Uploaded CV ('.now()->format('j M Y').')';
            }

            $cv = Cv::create([
                'user_id' => $user->getKey(),
                'upload_id' => $upload->getKey(),
                'source' => CvSource::Uploaded,
                'title' => $title,
                'locale' => $user->locale ?: 'en',
                'mime' => $upload->mime,
                'size_bytes' => $upload->size_bytes,
                'storage_path' => $upload->original_path,
                'is_default' => $makeDefault,
            ]);

            $user->capabilities()->firstOrCreate(
                ['capability' => Capability::JobSeeker],
                ['status' => CapabilityStatus::Active, 'activated_at' => now()],
            );

            return $cv;
        });
    }
}
