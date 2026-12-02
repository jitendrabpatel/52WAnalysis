<?php

namespace App\Services\Billing;

use App\Mail\PaymentReceiptMail;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Pay-per-period subscriptions. A checkout creates a gateway order for the plan's price plus GST; the
 * plan is activated only when the payment is confirmed: its signature checks out AND the gateway says
 * the payment for exactly that order and amount was captured. Confirmation can arrive from the browser
 * or from the gateway's webhook (if the browser closed); whichever comes first activates the plan and
 * the other finds it already done.
 *
 * Renewing the same plan early adds the new period after the current one; buying a different plan
 * starts it straight away.
 */
class SubscriptionBilling
{
    public const CYCLES = ['MONTHLY' => 'monthly', 'ANNUAL' => 'annual'];

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly InvoiceNumbers $invoices,
    ) {}

    /**
     * @return array{base_paise: int, gst_paise: int, total_paise: int}
     */
    public function quote(string $tier, string $cycle): array
    {
        $price = config('plans.plans.'.$tier.'.'.(self::CYCLES[$cycle] ?? ''));
        if (! is_numeric($price) || $price <= 0) {
            throw new BillingException('That plan is not available.', 422);
        }
        $base = (int) round($price * 100);
        $gst = (int) round($base * (float) config('plans.gst_rate', 0.18));

        return ['base_paise' => $base, 'gst_paise' => $gst, 'total_paise' => $base + $gst];
    }

    /**
     * Create the payment record and the gateway order the browser checkout opens.
     */
    public function startCheckout(User $user, string $tier, string $cycle): Payment
    {
        if (! $this->gateway->isEnabled()) {
            throw new BillingException('Online payment is not available right now. Please try again later or contact us.', 503);
        }
        $amounts = $this->quote($tier, $cycle);

        $payment = Payment::create([
            'user_id' => $user->id,
            'gateway' => $this->gateway->code(),
            'plan_tier' => $tier,
            'billing_cycle' => $cycle,
            'amount' => $amounts['total_paise'] / 100,
            'currency' => 'INR',
            'payment_method' => 'PENDING',
            'status' => Payment::STATUS_CREATED,
        ] + $amounts);

        try {
            $order = $this->gateway->createOrder($amounts['total_paise'], 'INR', 'IQ-PAY-'.$payment->id, [
                'payment_id' => (string) $payment->id,
                'user_id' => (string) $user->id,
                'plan' => $tier.' '.$cycle,
            ]);
        } catch (PaymentGatewayException $exception) {
            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => mb_substr($exception->getMessage(), 0, 255)]);
            report($exception);

            throw new BillingException($exception->authFailed ? 'Payments are not set up correctly yet. Please contact us.' : 'Could not start the payment. Please try again.', $exception->authFailed ? 401 : 500);
        }

        $payment->update(['gateway_order_id' => $order['order_id']]);

        return $payment;
    }

    /**
     * The browser's checkout result: verify the signature, then settle.
     */
    public function confirmFromCheckout(User $user, string $orderId, string $paymentId, string $signature): Payment
    {
        $payment = Payment::query()->where('gateway', $this->gateway->code())->where('gateway_order_id', $orderId)->where('user_id', $user->id)->first();
        if ($payment === null) {
            throw new BillingException('This payment was not found.', 404);
        }
        if (! $this->gateway->verifyPaymentSignature($orderId, $paymentId, $signature)) {
            throw new BillingException('The payment could not be verified, so your plan has not been changed. If money was taken, it will be confirmed automatically or refunded by Razorpay.', 400);
        }

        return $this->settle($payment, $paymentId, $signature, 'checkout');
    }

    /**
     * A verified webhook event (signature checked by the caller).
     *
     * @param  array<string, mixed>  $event
     */
    public function handleWebhookEvent(array $event): string
    {
        $type = (string) ($event['event'] ?? '');
        $entity = (array) ($event['payload']['payment']['entity'] ?? []);
        $orderId = (string) ($entity['order_id'] ?? ($event['payload']['order']['entity']['id'] ?? ''));
        if ($orderId === '') {
            return 'ignored';
        }
        $payment = Payment::query()->where('gateway', $this->gateway->code())->where('gateway_order_id', $orderId)->first();
        if ($payment === null) {
            return 'unknown order';
        }

        return match ($type) {
            'payment.captured', 'payment.authorized', 'order.paid' => $this->settle($payment, (string) ($entity['id'] ?? ''), null, 'webhook')->isPaid() ? 'settled' : 'pending',
            'payment.failed' => $this->markFailed($payment, (string) ($entity['error_description'] ?? 'Payment failed')),
            default => 'ignored',
        };
    }

    /**
     * Confirm with the gateway, then activate or extend the plan. Safe to call more than once.
     */
    public function settle(Payment $payment, string $paymentId, ?string $signature, string $via): Payment
    {
        if ($paymentId === '') {
            throw new BillingException('The payment reference is missing.', 400);
        }

        $justSettled = false;
        $failure = null;
        try {
            $settled = $this->settleInTransaction($payment, $paymentId, $signature, $via, $justSettled, $failure);
        } catch (BillingException $exception) {
            // Recorded outside the transaction, which the exception rolled back.
            if ($failure !== null) {
                $this->markFailed($payment->fresh(), $failure);
            }

            throw $exception;
        }

        if ($justSettled) {
            try {
                Mail::to($settled->user->email)->send(new PaymentReceiptMail($settled));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $settled;
    }

    private function settleInTransaction(Payment $payment, string $paymentId, ?string $signature, string $via, bool &$justSettled, ?string &$failure): Payment
    {
        return DB::transaction(function () use ($payment, $paymentId, $signature, $via, &$justSettled, &$failure): Payment {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->isPaid()) {
                return $payment;
            }

            try {
                $remote = $this->gateway->fetchPayment($paymentId);
                if ($remote['status'] === 'authorized') {
                    $this->gateway->capturePayment($paymentId, $payment->total_paise, $payment->currency);
                    $remote['status'] = 'captured';
                }
            } catch (PaymentGatewayException $exception) {
                report($exception);

                throw new BillingException('Razorpay could not confirm the payment yet. If money was taken, your plan will be activated automatically within a few minutes.', 502);
            }

            if ($remote['order_id'] !== $payment->gateway_order_id || $remote['amount'] !== $payment->total_paise || $remote['currency'] !== $payment->currency) {
                throw new BillingException('The payment does not match this order, so it was not applied.', 400);
            }
            if ($remote['status'] !== 'captured') {
                $failure = $remote['status'] === 'failed' ? ((string) $remote['error'] ?: 'Payment failed') : null;

                throw new BillingException('The payment has not gone through ('.$remote['status'].').', 400);
            }

            $user = User::query()->whereKey($payment->user_id)->lockForUpdate()->firstOrFail();
            $renewingSamePlan = $user->subscription_tier === $payment->plan_tier && $user->subscription_ends_at?->isFuture();
            $starts = $renewingSamePlan ? $user->subscription_ends_at->copy() : now();
            $ends = $payment->billing_cycle === 'ANNUAL' ? $starts->copy()->addYearNoOverflow() : $starts->copy()->addMonthNoOverflow();

            $payment->update([
                'status' => Payment::STATUS_SUCCESS,
                'gateway_payment_id' => $paymentId,
                'gateway_signature' => $signature ?? $payment->gateway_signature,
                'payment_method' => strtoupper((string) ($remote['method'] ?? 'ONLINE')),
                'invoice_number' => $this->invoices->next(),
                'period_starts_at' => $starts,
                'period_ends_at' => $ends,
                'paid_at' => now(),
                'verified_via' => $via,
                'failure_reason' => null,
            ]);

            $user->forceFill([
                'role' => $user->isAdmin() ? $user->role : strtolower($payment->plan_tier),
                'subscription_tier' => $payment->plan_tier,
                'subscription_status' => 'ACTIVE',
                'billing_cycle' => $payment->billing_cycle,
                'subscription_ends_at' => $ends,
                'trial_ends_at' => null,
            ])->save();

            DB::table('subscription_events')->insert([
                'user_id' => $user->id,
                'action' => $renewingSamePlan ? 'renewed' : 'activated',
                'plan_tier' => $payment->plan_tier,
                'billing_cycle' => $payment->billing_cycle,
                'ends_at' => $ends,
                'payment_id' => $payment->id,
                'notes' => 'Paid '.Payment::rupees($payment->total_paise).' ('.$via.')',
                'created_at' => now(),
            ]);

            $justSettled = true;

            return $payment->fresh();
        });
    }

    public function markFailed(Payment $payment, string $reason): string
    {
        if (! $payment->isPaid()) {
            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => mb_substr($reason, 0, 255)]);
        }

        return 'failed';
    }

    /**
     * The end date a payment for this plan would give the user today (shown at checkout).
     */
    public function periodEndFor(User $user, string $tier, string $cycle): Carbon
    {
        $starts = $user->subscription_tier === $tier && $user->subscription_ends_at?->isFuture() ? $user->subscription_ends_at->copy() : now();

        return $cycle === 'ANNUAL' ? $starts->addYearNoOverflow() : $starts->addMonthNoOverflow();
    }
}
