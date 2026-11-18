<?php

namespace App\Filament\Resources\TermsVersions\Pages;

use App\Filament\Resources\TermsVersions\TermsVersionResource;
use App\Modules\Identity\Models\TermsVersion;
use App\Modules\Platform\Services\Audit;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTermsVersions extends ManageRecords
{
    protected static string $resource = TermsVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Always a draft: publishing is a separate, confirmed step.
            CreateAction::make()
                ->label('New version (draft)')
                ->mutateDataUsing(fn (array $data): array => [...$data, 'published_at' => null])
                ->after(fn (TermsVersion $record) => Audit::record('terms.draft_created', $record, new: ['type' => $record->type, 'version' => $record->version, 'locale' => $record->locale], actor: auth('admin')->user())),
        ];
    }
}
