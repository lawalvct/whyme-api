<?php

namespace App\Filament\Resources\Disputes\Pages;

use App\Filament\Resources\Disputes\DisputeResource;
use App\Modules\Disputes\Actions\AddStatement;
use App\Modules\Disputes\Actions\ModerateDispute;
use App\Modules\Disputes\Enums\DisputeOutcome;
use App\Modules\Disputes\Enums\DisputeState;
use App\Modules\Disputes\Models\Dispute;
use App\Modules\Identity\Models\Admin;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * One dispute. The header holds the staff steps (DSP04); each one is audited and
 * refreshes both people's order pages.
 */
class ViewDispute extends ViewRecord
{
    protected static string $resource = DisputeResource::class;

    protected function getHeaderActions(): array
    {
        $active = fn (Dispute $record) => $record->state->isActive();

        return [
            Action::make('assign')
                ->label('Handle this case')
                ->icon(Heroicon::OutlinedUserPlus)
                ->visible(fn (Dispute $record) => $active($record) && $record->assigned_to !== auth('admin')->id())
                ->action(function (Dispute $record) {
                    app(ModerateDispute::class)->assignToMe($record, $this->staff());
                    Notification::make()->title('You are handling this case')->success()->send();
                    $this->getRecord()->refresh();
                }),

            Action::make('write')
                ->label('Write to both')
                ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                ->visible($active)
                ->modalDescription('The buyer and the seller both see this, signed "WHY ME".')
                ->schema([
                    Textarea::make('body')->label('Message')->required()->minLength(2)->maxLength(2000),
                ])
                ->action(function (Dispute $record, array $data) {
                    app(AddStatement::class)->handle($this->staff(), $record, $data['body']);
                    Notification::make()->title('Sent to both')->success()->send();
                    $this->getRecord()->refresh();
                }),

            Action::make('evidence')
                ->label('Ask for evidence')
                ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                ->visible($active)
                ->modalDescription('Say what you need, from whom, and by when. Both people see the request.')
                ->schema([
                    Textarea::make('message')
                        ->label('Request (shown to both)')
                        ->placeholder('e.g. Seller: please share the delivery receipt. Buyer: describe what was missing.')
                        ->required()
                        ->maxLength(1000),
                    DateTimePicker::make('due_at')
                        ->label('Evidence due by')
                        ->required()
                        ->minDate(now())
                        ->default(now()->addDays(3)->setTime(18, 0)),
                ])
                ->action(function (Dispute $record, array $data) {
                    app(ModerateDispute::class)->requestEvidence($record, $this->staff(), $data['message'], CarbonImmutable::parse($data['due_at']));
                    Notification::make()->title('Evidence requested')->success()->send();
                    $this->getRecord()->refresh();
                }),

            Action::make('review')
                ->label('Mark under review')
                ->icon(Heroicon::OutlinedEye)
                ->visible(fn (Dispute $record) => $active($record) && $record->state !== DisputeState::UnderReview)
                ->requiresConfirmation()
                ->action(function (Dispute $record) {
                    app(ModerateDispute::class)->markUnderReview($record, $this->staff());
                    Notification::make()->title('Under review')->success()->send();
                    $this->getRecord()->refresh();
                }),

            Action::make('resolve')
                ->label('Decide')
                ->icon(Heroicon::OutlinedScale)
                ->color('success')
                ->visible($active)
                ->modalHeading('Decide this case')
                ->modalDescription('Choosing an outcome does not move money by itself: a refund or release follows as its own step. A refund reaches the buyer less Paystack\'s checkout fee share, which the buyer bears. Both people see the outcome and your reason.')
                ->schema([
                    Select::make('outcome')
                        ->label('Outcome')
                        ->required()
                        ->live()
                        ->options([
                            DisputeOutcome::RefundFull->value => 'Full refund to the buyer',
                            DisputeOutcome::RefundPartial->value => 'Partial refund, the rest to the seller',
                            DisputeOutcome::Release->value => 'Release to the seller (delivered as agreed)',
                            DisputeOutcome::Rework->value => 'Seller corrects or redoes it (money stays held)',
                        ]),
                    TextInput::make('refund_naira')
                        ->label('Refund to the buyer (₦)')
                        ->numeric()
                        ->minValue(1)
                        ->visible(fn (Get $get) => $get('outcome') === DisputeOutcome::RefundPartial->value)
                        ->required(fn (Get $get) => $get('outcome') === DisputeOutcome::RefundPartial->value),
                    Textarea::make('note')
                        ->label('Reason (shown to both)')
                        ->required()
                        ->minLength(10)
                        ->maxLength(1000),
                ])
                ->action(function (Dispute $record, array $data) {
                    $refund = isset($data['refund_naira']) && $data['refund_naira'] !== '' ? (int) round(((float) $data['refund_naira']) * 100) : null;
                    app(ModerateDispute::class)->resolve($record, $this->staff(), DisputeOutcome::from($data['outcome']), $refund, $data['note']);
                    Notification::make()->title('Decision recorded')->success()->send();
                    $this->getRecord()->refresh();
                }),

        ];
    }

    private function staff(): Admin
    {
        /** @var Admin $admin */
        $admin = auth('admin')->user();

        return $admin;
    }
}
