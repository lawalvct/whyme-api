<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Actions\AttachUploadedCv;
use App\Modules\Jobs\Actions\GenerateCv;
use App\Modules\Jobs\Actions\RemoveCv;
use App\Modules\Jobs\Actions\SaveSeekerProfile;
use App\Modules\Jobs\Actions\SetDefaultCv;
use App\Modules\Jobs\Http\Requests\AttachCvRequest;
use App\Modules\Jobs\Http\Requests\GenerateCvRequest;
use App\Modules\Jobs\Http\Requests\SaveSeekerProfileRequest;
use App\Modules\Jobs\Http\Resources\CvResource;
use App\Modules\Jobs\Http\Resources\SeekerProfileResource;
use App\Modules\Jobs\Models\Cv;
use App\Modules\Jobs\Models\SeekerProfile;
use App\Modules\Media\Models\Upload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SeekerController
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = SeekerProfile::with('location')
            ->where('user_id', $user->getKey())
            ->first();

        $cvs = Cv::where('user_id', $user->getKey())
            ->orderByDesc('is_default')
            ->latest('created_at')
            ->get();

        return response()->json([
            'data' => [
                'profile' => $profile ? SeekerProfileResource::make($profile) : null,
                'cvs' => CvResource::collection($cvs),
            ],
        ]);
    }

    public function upsert(SaveSeekerProfileRequest $request, SaveSeekerProfile $action): SeekerProfileResource
    {
        $profile = $action->handle($request->user(), $request->validated());

        return SeekerProfileResource::make($profile);
    }

    /**
     * @return AnonymousResourceCollection<CvResource>
     */
    public function indexCvs(Request $request): AnonymousResourceCollection
    {
        $cvs = Cv::where('user_id', $request->user()->getKey())
            ->orderByDesc('is_default')
            ->latest('created_at')
            ->get();

        return CvResource::collection($cvs);
    }

    public function uploadCv(AttachCvRequest $request, AttachUploadedCv $action): JsonResponse
    {
        $cv = $action->handle($request->user(), $request->validated());

        return CvResource::make($cv)
            ->response()
            ->setStatusCode($cv->wasRecentlyCreated ? 201 : 200);
    }

    public function generateCv(GenerateCvRequest $request, GenerateCv $action): JsonResponse
    {
        $cv = $action->handle($request->user(), $request->validated());

        return CvResource::make($cv)->response()->setStatusCode(201);
    }

    public function setDefaultCv(Request $request, string $cv, SetDefaultCv $action): CvResource
    {
        return CvResource::make($action->handle($request->user(), $cv));
    }

    public function destroyCv(Request $request, string $cv, RemoveCv $action): Response
    {
        $action->handle($request->user(), $cv);

        return response()->noContent();
    }

    /**
     * Streams a CV document from `media_private`. Reached only via a short-lived
     * relative-signed link (owner preview or authorised employer in Slice 5, AT13).
     */
    public function streamFile(string $cv): StreamedResponse
    {
        $record = Cv::findOrFail($cv);
        $disk = Storage::disk(Upload::DISK);

        abort_unless($disk->exists($record->storage_path), 404);

        $safeSlug = Str::slug($record->title) ?: 'cv';
        $filename = "{$safeSlug}.{$record->extension()}";

        return $disk->response($record->storage_path, $filename, [
            'Content-Type' => $record->mime,
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
            'Cache-Control' => 'private, max-age=1800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
