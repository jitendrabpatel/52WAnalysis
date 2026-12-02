<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Billing\BillingException;
use App\Services\Billing\SubscriptionBilling;
use App\Services\Payments\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Throwable;

/**
 * Razorpay Standard Checkout for plan subscriptions:
 * 1. order:   the server creates the Razorpay order for the plan price plus GST (never trusting a browser amount);
 * 2. verify:  the browser posts back razorpay_order_id / razorpay_payment_id / razorpay_signature, which are
 *             checked (HMAC-SHA256 with the key secret) and confirmed with Razorpay before the plan changes;
 * 3. webhook: Razorpay's signed server-to-server notice, so a payment still counts if the browser closed.
 */
class PaymentController extends Controller
{
    public function order(Request $request, SubscriptionBilling $billing, PaymentGateway $gateway): JsonResponse
    {
        $validated = $request->validate([
            'tier' => ['required', 'string', 'in:'.implode(',', array_keys(config('plans.plans')))],
            'billing_cycle' => ['required', 'in:'.implode(',', array_keys(SubscriptionBilling::CYCLES))],
        ]);
        $user = $request->user();

        try {
            $payment = $billing->startCheckout($user, $validated['tier'], $validated['billing_cycle']);
        } catch (BillingException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        return response()->json([
            'order_id' => $payment->gateway_order_id,
            'amount' => $payment->total_paise,
            'currency' => $payment->currency,
            'key_id' => $gateway->publicKey(),
            'name' => config('app.name'),
            'description' => config('plans.plans.'.$payment->plan_tier.'.name').' plan, '.strtolower($payment->billing_cycle),
            'prefill' => ['name' => $user->name, 'email' => $user->email, 'contact' => (string) $user->phone],
        ]);
    }

    public function verify(Request $request, SubscriptionBilling $billing): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'razorpay_order_id' => ['required', 'string', 'max:100'],
            'razorpay_payment_id' => ['required', 'string', 'max:100'],
            'razorpay_signature' => ['required', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'The payment details are incomplete, so the plan was not changed.'], 400);
        }

        try {
            $payment = $billing->confirmFromCheckout(
                $request->user(),
                (string) $request->input('razorpay_order_id'),
                (string) $request->input('razorpay_payment_id'),
                (string) $request->input('razorpay_signature'),
            );
        } catch (BillingException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        $request->session()->flash('success', 'Payment received. Your '.config('plans.plans.'.$payment->plan_tier.'.name').' plan is active until '.$payment->period_ends_at->timezone('Asia/Kolkata')->format('j M Y').'.');

        return response()->json(['success' => true, 'redirect' => route('payment.receipt', $payment)]);
    }

    public function webhook(Request $request, PaymentGateway $gateway, SubscriptionBilling $billing): JsonResponse
    {
        $raw = $request->getContent();
        if (! $gateway->verifyWebhookSignature($raw, (string) $request->header('X-Razorpay-Signature'))) {
            return response()->json(['status' => 'invalid signature'], 400);
        }

        $event = json_decode($raw, true);
        if (! is_array($event)) {
            return response()->json(['status' => 'invalid payload'], 400);
        }
        $eventId = (string) ($request->header('X-Razorpay-Event-Id') ?: hash('sha256', $raw));

        // Record the event first; a repeat of one already processed is acknowledged and skipped.
        $inserted = DB::table('webhook_events')->insertOrIgnore([
            'gateway' => $gateway->code(),
            'event_id' => $eventId,
            'event_type' => mb_substr((string) ($event['event'] ?? 'unknown'), 0, 60),
            'payload_hash' => hash('sha256', $raw),
            'payload' => $raw,
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $record = DB::table('webhook_events')->where('gateway', $gateway->code())->where('event_id', $eventId)->first();
        if (! $inserted && $record->status !== 'failed') {
            return response()->json(['status' => 'duplicate']);
        }

        try {
            $outcome = $billing->handleWebhookEvent($event);
            DB::table('webhook_events')->where('id', $record->id)->update(['status' => 'processed', 'error' => mb_substr($outcome, 0, 255), 'processed_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $exception) {
            DB::table('webhook_events')->where('id', $record->id)->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 255), 'updated_at' => now()]);
            report($exception);

            // Razorpay retries failed deliveries, so a temporary problem fixes itself.
            return response()->json(['status' => 'retry'], 500);
        }

        return response()->json(['status' => $outcome]);
    }

    public function receipt(Request $request, Payment $payment): View
    {
        abort_unless($payment->user_id === $request->user()->id || $request->user()->isAdmin(), 404);
        abort_unless($payment->isPaid(), 404);

        return view('payments.receipt', ['payment' => $payment->load('user'), 'seller' => config('billing.seller')]);
    }
}
