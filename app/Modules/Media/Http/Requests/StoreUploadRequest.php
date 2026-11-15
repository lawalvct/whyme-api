<?php

namespace App\Modules\Media\Http\Requests;

use App\Modules\Media\Enums\UploadPurpose;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * Multipart upload. The apps shrink photos to about 1600 px before sending
 * (docs/01 §6.5); these limits stop oversized or hostile files reaching the
 * image decoder (pixel limits are read from the header, before decoding).
 */
class StoreUploadRequest extends FormRequest
{
    public const MIN_EDGE = 320;

    public const MAX_EDGE = 6000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $purpose = UploadPurpose::tryFrom((string) $this->input('purpose'));

        return [
            'purpose' => ['required', Rule::enum(UploadPurpose::class)],
            'client_id' => ['nullable', 'string', 'max:64'],
            'file' => ['required', $purpose ? $this->fileRule($purpose) : 'file'],
        ];
    }

    public function purpose(): UploadPurpose
    {
        return UploadPurpose::from($this->validated('purpose'));
    }

    private function fileRule(UploadPurpose $purpose): File
    {
        if (! $purpose->isImage()) {
            return File::types($purpose->extensions())
                ->max($purpose->maxKilobytes());
        }

        return File::image()
            ->types($purpose->extensions())
            ->max($purpose->maxKilobytes())
            ->dimensions(Rule::dimensions()
                ->minWidth(self::MIN_EDGE)->minHeight(self::MIN_EDGE)
                ->maxWidth(self::MAX_EDGE)->maxHeight(self::MAX_EDGE));
    }
}
