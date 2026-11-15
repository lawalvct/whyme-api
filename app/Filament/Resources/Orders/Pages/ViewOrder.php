<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Modules\Disputes\Enums\DisputeOutcome;
use App\Modules\Identity\Models\Admin;
use App\Modules\Ledger\Services\Balances;
use App\Modules\Orders\Actions\ChangeOrderState;
use App\Modules\Orders\Actions\ReleaseWithoutConfirmation;
use App\Modules\Orders\Enums\FundsState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\StartRefund;
use App\Modules\Payments\Enums\PaymentState;
use App\Modules\Payments\Enums\RefundState;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use App\Modules\Platform\Exceptions\ApiException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * One order for staff. Finance staff with `refunds.approve` can send money back to the
 * buyer from here (PAY08): through Paystack, on the payment that collected it.
 */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('release_without_buyer')
                ->label('Buyer has not responded: send to release queue')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (Order $record) => $this->canReleaseWithoutBuyer($record))
                ->modalHeading('Send to the release queue without the buyer\'s confirmation')
                ->modalDescription('The seller said it was delivered and the buyer\'s deadline passed with no answer and no reported problem. Before you do this, contact the buyer and read the chat. This does not pay the seller: the order still goes through the release queue\'s checks and approvals. If the buyer has a problem, refund instead.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Why (staff only; kept on the order\'s history)')
                        ->placeholder('e.g. Called the buyer twice and messaged; no reply. Chat shows the item was collected.')
                        ->required()
                        ->minLength(10)
                        ->maxLength(500),
                ])
                ->requiresConfirmation()
                ->action(function (Order $record, array $data) {
                    try {
                        app(ReleaseWithoutConfirmation::class)->handle($record, $this->staff(), $data['reason']);
                    } catch (ApiException $e) {
                        Notification::make()->title(__('errors.'.$e->errorCode))->danger()->send();

                        return;
                    }
                    Notification::make()->title('In the release queue')->success()->send();
                    $this->getRecord()->refresh();
                }),
            Action::make('refund')
                ->label('Refund buyer')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->visible(fn (Order $record) => $this->canRefund($record))
                ->modalHeading('Refund the buyer')
                ->modalDescription(fn (Order $record) => ($record->latestDispute?->outcome === DisputeOutcome::Release
                    ? 'Careful: this order\'s dispute was decided as RELEASE TO THE SELLER. Refund only if that decision has changed. '
                    : '').'Sent through Paystack to the card or account that paid. Up to '.$this->naira($this->refundable($record)).' can be refunded. Paystack keeps its checkout fee on the refunded part, and the buyer bears it: it comes off what they receive. It counts as done only when Paystack confirms it.')
                ->schema(fn (Order $record) => [
                    Select::make('payment')
                        ->label('Payment')
                        ->required()
                        ->options($this->payments($record)->mapWithKeys(fn (PaymentIntent $p) => [
                            $p->id => $p->id.' · '.$this->naira((int) $p->paid_amount_kobo).' · '.($p->channel ?? $p->gateway),
                        ])->all())
                        ->default($this->payments($record)->first()?->id),
                    TextInput::make('amount_naira')
                        ->label('Amount (₦)')
                        ->required()
                        ->numeric()
                        ->minValue(1)
                        ->default($this->suggested($record) / 100)
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get) => $this->feeHint($record, $get('payment'), $get('amount_naira'))),
                    Textarea::make('reason')
                        ->label('Reason (staff only)')
                        ->placeholder('e.g. Seller declined: out of stock. / Dispute decided: one item missing.')
                        ->required()
                        ->minLength(10)
                        ->maxLength(500),
                    TextInput::make('customer_note')
                        ->label('Note to the buyer (optional)')
                        ->maxLength(300)
                        ->default("Refund for WHY ME order {$record->number}"),
                ])
                ->requiresConfirmation()
                ->action(function (Order $record, array $data) {
                    $intent = PaymentIntent::forPayable('order', $record->getKey())->findOrFail($data['payment']);
                    $kobo = (int) round(((float) $data['amount_naira']) * 100);

                    try {
                        $refund = app(StartRefund::class)->handle($intent, $kobo, $data['reason'], $data['customer_note'] ?: null, $this->staff());
                    } catch (ApiException $e) {
                        Notification::make()->title(__('errors.'.$e->errorCode))->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title(match ($refund->state) {
                            RefundState::Succeeded => 'Refunded',
                            RefundState::Failed => 'Paystack refused the refund: '.$refund->failure_reason,
                            default => 'Refund sent to Paystack. It shows as done once Paystack confirms it.',
                        })
                        ->status(match ($refund->state) {
                            RefundState::Succeeded => 'success',
                            RefundState::Failed => 'danger',
                            default => 'info',
                        })
                        ->send();
                    $this->getRecord()->refresh();
                }),
        ];
    }

    private function canReleaseWithoutBuyer(Order $order): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin
            && $admin->can('payouts.approve')
            && $order->attention === ChangeOrderState::BUYER_SILENT
            && $order->funds_state === FundsState::Held
            && ! $order->hasActiveDispute();
    }

    private function canRefund(Order $order): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin
            && $admin->can('refunds.approve')
            && in_array($order->funds_state, [FundsState::Held, FundsState::RefundReserved, FundsState::ReleaseEligible], true)
            && ! $order->hasActiveDispute()
            && ! Refund::forPayable('order', $order->getKey())->whereIn('state', [RefundState::Requested, RefundState::Processing, RefundState::NeedsAttention])->exists()
            && $this->refundable($order) > 0;
    }

    /** Held for the buyer now, per the ledger. */
    private function refundable(Order $order): int
    {
        return max(0, app(Balances::class)->held($order->getKey()));
    }

    /** Paystack's fee share on this refund, which the buyer bears, and what reaches them. */
    private function feeHint(Order $order, mixed $paymentId, mixed $amountNaira): ?string
    {
        $intent = is_string($paymentId) ? $this->payments($order)->firstWhere('id', $paymentId) : null;
        $kobo = is_numeric($amountNaira) ? (int) round(((float) $amountNaira) * 100) : 0;
        if ($intent === null || $kobo <= 0) {
            return null;
        }
        $fee = app(StartRefund::class)->feeShare($intent, $kobo);

        return 'Paystack keeps '.$this->naira($fee).' (its checkout fee share, borne by the buyer). The buyer receives '.$this->naira(max(0, $kobo - $fee)).'.';
    }

    /** What a dispute decided, or everything still held. */
    private function suggested(Order $order): int
    {
        $dispute = $order->latestDispute;
        $decided = $dispute !== null && in_array($dispute->outcome, [DisputeOutcome::RefundFull, DisputeOutcome::RefundPartial], true)
            ? (int) $dispute->refund_kobo
            : null;

        return min($decided ?? PHP_INT_MAX, $this->refundable($order));
    }

    /**
     * @return Collection<int, PaymentIntent>
     */
    private function payments(Order $order)
    {
        return PaymentIntent::forPayable('order', $order->getKey())->where('state', PaymentState::Succeeded)->latest('id')->get();
    }

    private function naira(int $kobo): string
    {
        return '₦'.number_format($kobo / 100, $kobo % 100 === 0 ? 0 : 2);
    }

    private function staff(): Admin
    {
        /** @var Admin $admin */
        $admin = auth('admin')->user();

        return $admin;
    }
}
