<?php

namespace App\Services\Payments;

/**
 * What the billing code needs from a payment gateway. Razorpay implements it today; another gateway
 * (e.g. Cashfree) can be added without changing the billing rules.
 */
interface PaymentGateway
{
    /** Short code stored on payments, e.g. RAZORPAY. */
    public function code(): string;

    public function isEnabled(): bool;

    /** The public key the browser checkout needs (never the secret). */
    public function publicKey(): ?string;

    /**
     * @param  array<string, string>  $notes
     * @return array{order_id: string, amount: int, currency: string}
     *
     * @throws PaymentGatewayException
     */
    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array;

    public function verifyPaymentSignature(string $orderId, string $paymentId, string $signature): bool;

    public function verifyWebhookSignature(string $rawBody, string $signature): bool;

    /**
     * The payment as the gateway records it.
     *
     * @return array{id: string, order_id: ?string, status: string, amount: int, currency: string, method: ?string, error: ?string}
     *
     * @throws PaymentGatewayException
     */
    public function fetchPayment(string $paymentId): array;

    /**
     * Capture an authorised payment so it is settled to the bank account.
     *
     * @throws PaymentGatewayException
     */
    public function capturePayment(string $paymentId, int $amountPaise, string $currency): void;
}
