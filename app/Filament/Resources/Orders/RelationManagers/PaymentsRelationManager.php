<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Modules\Identity\Models\Admin;
use App\Modules\Payments\Actions\CheckCollection;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Models\PaymentIntent;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every attempt to collect the money, newest first. The reference is what the gateway
 * dashboard shows, for looking a payment up there. Finance can ask the gateway again about
 * a payment that is still open, e.g. one flagged after the automatic checks stopped.
 */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Payments';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('Reference')->copyable(),
                TextColumn::make('gateway'),
                TextColumn::make('state')
                    ->badge()
                    ->color(fn (PaymentIntent $record) => match ($record->state) {
                        PaymentState::Succeeded => 'success',
                        PaymentState::Failed, PaymentState::Cancelled => 'gray',
                        PaymentState::ReconciliationRequired => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('amount_kobo')->label('Asked')->money('NGN', divideBy: 100),
                TextColumn::make('paid_amount_kobo')->label('Paid')->money('NGN', divideBy: 100)->placeholder('-'),
                TextColumn::make('fees_kobo')->label('Gateway fee')->money('NGN', divideBy: 100)->placeholder('-'),
                TextColumn::make('channel')->placeholder('-'),
                TextColumn::make('gateway_response')->label('Gateway says')->placeholder('-'),
                TextColumn::make('check_attempts')->label('Checks'),
                TextColumn::make('created_at')->label('Started')->dateTime('j M Y, H:i'),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check with Paystack now')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (PaymentIntent $record) => $record->state->isOpen() && $record->state !== PaymentState::Created && $this->canCheck())
                    ->action(function (PaymentIntent $record) {
                        $fresh = app(CheckCollection::class)->handle($record, 'staff');
                        Notification::make()->title('Payment: '.$fresh->state->value)->success()->send();
                    }),
            ]);
    }

    private function canCheck(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && ($admin->can('refunds.approve') || $admin->can('payouts.approve'));
    }
}
