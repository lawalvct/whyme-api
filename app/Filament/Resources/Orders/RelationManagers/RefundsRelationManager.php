<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Modules\Identity\Models\Admin;
use App\Modules\Payments\Actions\CheckRefund;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\Refund;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Money sent back to the buyer, newest first. "Requested" and "processing" are not money
 * returned: only "succeeded" is (PAY08).
 */
class RefundsRelationManager extends RelationManager
{
    protected static string $relationship = 'refunds';

    protected static ?string $title = 'Refunds';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('approver'))
            ->columns([
                TextColumn::make('id')->label('Reference')->copyable(),
                TextColumn::make('amount_kobo')->label('Amount')->money('NGN', divideBy: 100),
                TextColumn::make('fee_kobo')
                    ->label('Paystack kept')
                    ->tooltip('Paystack\'s checkout fee share on the refunded part. The buyer bears it (DEC09).')
                    ->money('NGN', divideBy: 100),
                TextColumn::make('to_buyer')
                    ->label('To the buyer')
                    ->state(fn (Refund $record) => $record->toBuyerKobo())
                    ->money('NGN', divideBy: 100),
                TextColumn::make('state')
                    ->badge()
                    ->color(fn (Refund $record) => match ($record->state) {
                        RefundState::Succeeded => 'success',
                        RefundState::Failed => 'danger',
                        RefundState::NeedsAttention => 'warning',
                        default => 'info',
                    })
                    ->description(fn (Refund $record) => match ($record->state) {
                        RefundState::NeedsAttention => 'Paystack needs the buyer\'s bank account: retry from the Paystack dashboard.',
                        RefundState::Failed => $record->failure_reason,
                        default => null,
                    }),
                TextColumn::make('gateway_status')->label('Paystack says')->placeholder('-'),
                TextColumn::make('reason')->label('Reason')->wrap(),
                TextColumn::make('approver.name')->label('Approved by'),
                TextColumn::make('created_at')->label('Requested')->dateTime('j M Y, H:i'),
                TextColumn::make('completed_at')->label('Done')->dateTime('j M Y, H:i')->placeholder('-'),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check with Paystack now')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (Refund $record) => $record->state->isOpen() && $this->canRefund())
                    ->action(function (Refund $record) {
                        $fresh = app(CheckRefund::class)->handle($record, 'staff');
                        Notification::make()->title('Refund: '.$fresh->state->value)->success()->send();
                    }),
            ]);
    }

    private function canRefund(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->can('refunds.approve');
    }
}
