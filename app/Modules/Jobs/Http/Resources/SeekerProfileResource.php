<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\SeekerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SeekerProfile
 */
class SeekerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var list<string> $skills */
        $skills = is_array($this->skills) ? array_values(array_map('strval', $this->skills)) : [];

        /** @var list<array{role: string, company: string, period: string, summary: string|null}> $experience */
        $experience = [];
        foreach (is_array($this->experience) ? $this->experience : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $experience[] = [
                'role' => (string) ($item['role'] ?? ''),
                'company' => (string) ($item['company'] ?? ''),
                'period' => (string) ($item['period'] ?? ''),
                'summary' => isset($item['summary']) ? (string) $item['summary'] : null,
            ];
        }

        /** @var list<array{qualification: string, institution: string, year: string}> $education */
        $education = [];
        foreach (is_array($this->education) ? $this->education : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $education[] = [
                'qualification' => (string) ($item['qualification'] ?? ''),
                'institution' => (string) ($item['institution'] ?? ''),
                'year' => (string) ($item['year'] ?? ''),
            ];
        }

        return [
            'id' => $this->id,
            'location_id' => $this->location_id,
            'location' => $this->location ? [
                'id' => $this->location->id,
                'name' => $this->location->name,
                'type' => $this->location->type->value,
            ] : null,
            'headline' => $this->headline,
            'bio' => $this->bio,
            'skills' => $skills,
            'experience' => $experience,
            'education' => $education,
            'discoverable' => $this->discoverable,
            'version' => $this->version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
