<?php

namespace App\Modules\Media\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Media\Enums\UploadPurpose;
use App\Modules\Media\Jobs\ProcessUpload;
use App\Modules\Media\Models\Upload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Puts a file in private quarantine and queues it for processing (docs/01 §6.5).
 *
 * Uploads are their own outbox action on the device. `client_id` makes a replay
 * of the same upload return the first one instead of storing the file twice.
 * The client's file name is never stored: it can carry personal details.
 */
class StoreUpload
{
    public function handle(User $owner, UploadPurpose $purpose, UploadedFile $file, ?string $clientId): Upload
    {
        if ($clientId !== null && ($existing = $this->existing($owner, $clientId))) {
            return $existing;
        }

        $upload = new Upload([
            'owner_id' => $owner->getKey(),
            'client_id' => $clientId,
            'purpose' => $purpose,
            'mime' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(),
            'checksum' => hash_file('sha256', $file->getRealPath()),
        ]);
        $upload->id = $upload->newUniqueId();

        $name = 'original.'.($file->guessExtension() ?? 'bin');
        $upload->original_path = Storage::disk(Upload::DISK)->putFileAs($upload->directory(), $file, $name);

        try {
            $upload->save();
        } catch (UniqueConstraintViolationException $e) {
            // Two retries of the same offline upload raced: keep the one that won.
            $upload->deleteFiles();

            return $this->existing($owner, (string) $clientId) ?? throw $e;
        } catch (Throwable $e) {
            // No row means the pruner would never find this file: remove it now.
            $upload->deleteFiles();

            throw $e;
        }

        ProcessUpload::dispatch($upload->id)->afterCommit();

        return $upload;
    }

    private function existing(User $owner, string $clientId): ?Upload
    {
        return Upload::where('owner_id', $owner->getKey())->where('client_id', $clientId)->first();
    }
}
