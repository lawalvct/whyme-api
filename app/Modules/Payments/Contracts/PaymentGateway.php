<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Data\CheckoutSession;
use App\Modules\Payments\Data\CollectionResult;
use App\Modules\Payments\Data\GatewayEvent;
use App\Modules\Payments\Data\RefundResult;
use App\Modules\Payments\Data\ResolvedAccount;
use App\Modules\Payments\Data\TransferResult;
use App\Modules\Payments\Exceptions\GatewayRejected;
use App\Modules\Payments\Exceptions\GatewayUnavailable;
use App\Modules\Payments\Exceptions\InvalidWebhook;
use App\Modules\Payments\Models\PaymentIntent;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;

/**
 * One driver per gateway (docs/01 §8.2): collections, refunds, and payouts to sellers
 * (account lookup, recipients, transfers, balance).
 */
interface PaymentGateway
{
    public function name(): string;

    /**
     * Opens the gateway's hosted checkout. The intent's ID is the reference.
     *
     * @throws GatewayUnavailable
     */
    public function initializeCheckout(PaymentIntent $intent, string $email, string $callbackUrl): CheckoutSession;

    /**
     * Asks the gateway what happened to a transaction. The only trusted source of "paid".
     *
     * @throws GatewayUnavailable
     */
    public function verifyCollection(string $reference): CollectionResult;

    /**
     * Refunds part or all of a collected payment, on the same transaction (DSP05). The refund's
     * ID is its reference, so sending it twice can't create two refunds.
     *
     * @throws GatewayUnavailable when the outcome is unknown (ask again with findRefund)
     * @throws GatewayRejected when the gateway refused it
     */
    public function refund(PaymentIntent $intent, Refund $refund): RefundResult;

    /**
     * What happened to a refund, by our reference.
     *
     * @throws GatewayUnavailable
     */
    public function findRefund(string $reference): RefundResult;

    /**
     * Nigerian banks the gateway can pay into, as code => name.
     *
     * @return array<string, string>
     *
     * @throws GatewayUnavailable
     */
    public function banks(): array;

    /**
     * The account's name as the bank knows it (FIN04).
     *
     * @throws GatewayRejected when the bank says the account doesn't exist
     * @throws GatewayUnavailable
     */
    public function resolveAccount(string $bankCode, string $accountNumber): ResolvedAccount;

    /**
     * Registers a bank account to pay into; returns the gateway's recipient code.
     *
     * @throws GatewayRejected
     * @throws GatewayUnavailable
     */
    public function createRecipient(string $name, string $accountNumber, string $bankCode): string;

    /**
     * Pays a seller from the gateway balance. The reference is ours: sending the same
     * reference again never pays twice (FIN05).
     *
     * @throws GatewayRejected e.g. the balance is too low
     * @throws GatewayUnavailable when the outcome is unknown (ask again with verifyTransfer)
     */
    public function transfer(string $reference, int $amountKobo, string $recipientCode, string $reason): TransferResult;

    /**
     * @throws GatewayUnavailable
     */
    public function verifyTransfer(string $reference): TransferResult;

    /**
     * Money available for transfers, in kobo.
     *
     * @throws GatewayUnavailable
     */
    public function balance(): int;

    /**
     * Checks the webhook's signature and reads it.
     *
     * @throws InvalidWebhook
     */
    public function parseWebhook(Request $request): GatewayEvent;
}
