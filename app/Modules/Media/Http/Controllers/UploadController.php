<?php

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Actions\StoreUpload;
use App\Modules\Media\Http\Requests\StoreUploadRequest;
use App\Modules\Media\Http\Resources\UploadResource;
use App\Modules\Media\Models\Upload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UploadController
{
    /**
     * Upload a file into quarantine. Returns at once with `status: processing`;
     * poll `GET /me/uploads/{id}`, or just submit: the server waits for it.
     */
    public function store(StoreUploadRequest $request, StoreUpload $action): JsonResponse
    {
        $upload = $action->handle(
            $request->user(),
            $request->purpose(),
            $request->file('file'),
            $request->validated('client_id'),
        );

        return UploadResource::make($upload)->response()->setStatusCode($upload->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * One of the caller's own uploads. Anyone else's is a 404.
     */
    public function show(Request $request, string $upload): UploadResource
    {
        return UploadResource::make(Upload::where('owner_id', $request->user()->getKey())->findOrFail($upload));
    }

    /**
     * Streams a private size. Reached only through a signed link from MediaUrls.
     */
    public function variant(string $upload, string $variant): StreamedResponse
    {
        $path = Upload::findOrFail($upload)->variantPath($variant);
        abort_if($path === null, 404);

        return Storage::disk(Upload::DISK)->response($path, headers: [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
