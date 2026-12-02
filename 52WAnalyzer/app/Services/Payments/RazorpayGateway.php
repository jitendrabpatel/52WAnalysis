<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Razorpay over its REST API (https://razorpay.com/docs/api/): orders, payments, capture, and the
 * HMAC-SHA256 signatures that prove a checkout result or webhook really came from Razorpay.
 */
class RazorpayGateway implements PaymentGateway
{
    public function __construct(private readonly RazorpaySettings $settings) {}

    public function code(): string
    {
        return 'RAZORPAY';
    }

    public function isEnabled(): bool
    {
        return $this->settings->isEnabled();
    }

    public function publicKey(): ?string
    {
        return $this->settings->keyId();
    }

    public function createOrder(int $amountPaise, string $currency, string $receipt, array $notes = []): array
    {
        if ($amountPaise < 100) {
            throw new PaymentGatewayException('The amount must be at least ₹1 (100 paise).');
        }

        $order = $this->json($this->call(fn (PendingRequest $http) => $http->post('/orders', [
            'amount' => $amountPaise,
            'currency' => $currency,
            'receipt' => substr($receipt, 0, 40),
            'notes' => $notes,
        ])));

        return ['order_id' => (string) $order['id'], 'amount' => (int) $order['amount'], 'currency' => (string) $order['currency']];
    }

    /**
     * Razorpay signs order_id|payment_id with the key secret.
     */
    public function verifyPaymentSignature(string $orderId, string $paymentId, string $signature): bool
    {
        $secret = (string) $this->settings->keySecret();
        if ($secret === '' || $orderId === '' || $paymentId === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $orderId.'|'.$paymentId, $secret), $signature);
    }

    /**
     * Webhooks are signed over the exact raw body with the webhook secret.
     */
    public function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        $secret = (string) $this->settings->webhookSecret();
        if ($secret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public function fetchPayment(string $paymentId): array
    {
        $payment = $this->json($this->call(fn (PendingRequest $http) => $http->get('/payments/'.rawurlencode($paymentId))));

        return [
            'id' => (string) $payment['id'],
            'order_id' => $payment['order_id'] ?? null,
            'status' => (string) $payment['status'],
            'amount' => (int) $payment['amount'],
            'currency' => (string) $payment['currency'],
            'method' => $payment['method'] ?? null,
            'error' => $payment['error_description'] ?? null,
        ];
    }

    public function capturePayment(string $paymentId, int $amountPaise, string $currency): void
    {
        $this->json($this->call(fn (PendingRequest $http) => $http->post('/payments/'.rawurlencode($paymentId).'/capture', [
            'amount' => $amountPaise,
            'currency' => $currency,
        ])));
    }

    /**
     * Check the keys by listing one order (used by the admin "Test connection" button).
     */
    public function testConnection(): void
    {
        $this->json($this->call(fn (PendingRequest $http) => $http->get('/orders', ['count' => 1])));
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     */
    private function call(callable $send): Response
    {
        if (! $this->settings->isConfigured()) {
            throw new PaymentGatewayException('Razorpay keys are not set. Add them in Admin > Payments.', true);
        }

        try {
            return $send(Http::baseUrl((string) config('billing.razorpay.api_url'))
                ->withBasicAuth((string) $this->settings->keyId(), (string) $this->settings->keySecret())
                ->timeout((int) config('billing.razorpay.timeout_seconds', 20))
                ->acceptJson()
                ->asJson());
        } catch (ConnectionException) {
            throw new PaymentGatewayException('Could not reach Razorpay. Please try again in a moment.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        if ($response->status() === 401) {
            throw new PaymentGatewayException('Razorpay rejected the API keys.', true);
        }
        if (! $response->successful()) {
            throw new PaymentGatewayException('Razorpay error: '.($response->json('error.description') ?: 'HTTP '.$response->status()));
        }

        return (array) $response->json();
    }
}
