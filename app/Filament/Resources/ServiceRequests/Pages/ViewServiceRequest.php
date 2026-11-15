<?php

namespace App\Filament\Resources\ServiceRequests\Pages;

use App\Filament\Resources\ServiceRequests\ServiceRequestResource;
use App\Modules\Identity\Models\Admin;
use App\Modules\Requests\Actions\ReviewServiceRequest;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\ServiceRequest;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewServiceRequest extends ViewRecord
{
    protected static string $resource = ServiceRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('approve')
                ->label('Deliver to provider')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('The provider will now see this request.')
                ->visible(fn (ServiceRequest $record) => $record->status === RequestStatus::Held && $this->canModerate())
                ->action(function (ServiceRequest $record) {
                    /** @var Admin $admin */
                    $admin = auth('admin')->user();
                    app(ReviewServiceRequest::class)->approve($record, $admin);
                    Notification::make()->title('Request delivered to provider')->success()->send();
                    $this->getRecord()->refresh();
                }),
            Action::make('reject')
                ->label('Refuse request')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->schema([
                    Textarea::make('reason')
                        ->label('Reason (shown to the customer)')
                        ->default('Contact or payment details are not allowed in requests. Keep talking and paying on WHY ME.')
                        ->required()
                        ->maxLength(300),
                ])
                ->visible(fn (ServiceRequest $record) => $record->status === RequestStatus::Held && $this->canModerate())
                ->action(function (ServiceRequest $record, array $data) {
                    /** @var Admin $admin */
                    $admin = auth('admin')->user();
                    app(ReviewServiceRequest::class)->reject($record, $admin, $data['reason']);
                    Notification::make()->title('Request refused')->success()->send();
                    $this->getRecord()->refresh();
                }),
        ];
    }

    private function canModerate(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->can('moderation.review');
    }
}
