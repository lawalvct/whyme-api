<?php

namespace App\Modules\Jobs\Actions;

use App\Modules\Identity\Enums\Capability;
use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\EmployerProfile;
use App\Modules\Jobs\Models\Vacancy;
use App\Modules\Platform\Exceptions\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a new vacancy as a private draft. Draft creation never consumes the
 * employer's first-free-job entitlement (JOB06). `client_id` makes a replayed
 * create return the same draft (OFF05).
 */
class CreateVacancy
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $employer, array $data): Vacancy
    {
        if (! $employer->hasCapability(Capability::Employer)) {
            throw new ApiException('capability_required', 403, data: ['capability' => Capability::Employer->value]);
        }

        if (! empty($data['client_id']) && ($existing = $this->existing($employer, (string) $data['client_id']))) {
            return $existing;
        }

        return DB::transaction(function () use ($employer, $data) {
            $companyName = trim((string) ($data['company_name'] ?? ''));
            if ($companyName === '') {
                $companyName = EmployerProfile::where('user_id', $employer->getKey())->value('company_name')
                    ?? $employer->publicName();
            }

            $vacancy = new Vacancy([
                ...$data,
                'employer_id' => $employer->getKey(),
                'company_name' => $companyName,
                'application_method' => 'in_app',
            ]);
            $vacancy->refreshSearchText();

            try {
                $vacancy->save();
            } catch (UniqueConstraintViolationException $e) {
                return $this->existing($employer, (string) ($data['client_id'] ?? '')) ?? throw $e;
            }

            return $vacancy;
        });
    }

    private function existing(User $employer, string $clientId): ?Vacancy
    {
        return Vacancy::where('employer_id', $employer->getKey())->where('client_id', $clientId)->first();
    }
}
