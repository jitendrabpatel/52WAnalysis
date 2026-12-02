<?php

namespace Tests\Feature;

use App\Mail\PaymentReceiptMail;
use App\Mail\SubscriptionReminderMail;
use App\Models\AppSetting;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\InvoiceNumbers;
use App\Services\Payments\RazorpaySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RazorpayCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test_key_secret_123';

    private const WEBHOOK_SECRET = 'whsec_test_456';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        app(RazorpaySettings::class)->save(['key_id' => 'rzp_test_ABC123', 'key_secret' => self::SECRET, 'webhook_secret' => self::WEBHOOK_SECRET, 'enabled' => true]);
    }

    public function test_a_subscriber_pays_and_the_plan_starts_only_after_verification(): void
    {
        $user = User::factory()->create();
        $this->fakeRazorpay(status: 'captured');

        // 1. The server creates the order for the plan price plus 18% GST: ₹500 + ₹90 = ₹590 = 59,000 paise.
        $order = $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'STARTER', 'billing_cycle' => 'MONTHLY'])
            ->assertOk()
            ->assertJson(['order_id' => 'order_TEST1', 'amount' => 59000, 'currency' => 'INR', 'key_id' => 'rzp_test_ABC123'])
            ->assertJsonMissing(['key_secret' => self::SECRET]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/orders') && $request['amount'] === 59000
            && $request->header('Authorization')[0] === 'Basic '.base64_encode('rzp_test_ABC123:'.self::SECRET));
        $this->assertSame(Payment::STATUS_CREATED, Payment::first()->status);
        $this->assertFalse($user->fresh()->isStarter(), 'Creating an order changes nothing.');

        // 2. The browser posts back the checkout result; the signature and the payment are verified.
        $this->actingAs($user)->postJson(route('payment.verify'), $this->checkoutResult('order_TEST1', 'pay_TEST1'))
            ->assertOk()
            ->assertJson(['success' => true, 'redirect' => route('payment.receipt', Payment::first())]);

        $user->refresh();
        $payment = Payment::first();
        $this->assertTrue($user->isStarter());
        $this->assertSame('ACTIVE', $user->subscription_status);
        $this->assertTrue($user->subscription_ends_at->between(now()->addMonth()->subMinute(), now()->addMonth()->addMinute()));
        $this->assertSame([Payment::STATUS_SUCCESS, 'pay_TEST1', 'UPI', 'checkout', 50000, 9000, 59000], [$payment->status, $payment->gateway_payment_id, $payment->payment_method, $payment->verified_via, $payment->base_paise, $payment->gst_paise, $payment->total_paise]);
        $this->assertMatchesRegularExpression('#^IQ/\d{2}-\d{2}/00001$#', $payment->invoice_number);
        $this->assertDatabaseHas('subscription_events', ['user_id' => $user->id, 'action' => 'activated', 'payment_id' => $payment->id]);
        Mail::assertSent(PaymentReceiptMail::class, 1);

        // The receipt is the payer's (and the admin's) only.
        $this->actingAs($user)->get(route('payment.receipt', $payment))->assertOk()->assertSee($payment->invoice_number)->assertSee('₹590.00');
        $this->actingAs(User::factory()->create())->get(route('payment.receipt', $payment))->assertNotFound();

        // Confirming the same payment again (e.g. a double click) changes nothing.
        $this->actingAs($user)->postJson(route('payment.verify'), $this->checkoutResult('order_TEST1', 'pay_TEST1'))->assertOk();
        $this->assertSame(1, DB::table('subscription_events')->count());
        Mail::assertSent(PaymentReceiptMail::class, 1);
    }

    public function test_a_wrong_signature_or_missing_details_never_activate_a_plan(): void
    {
        $user = User::factory()->create();
        $this->fakeRazorpay(status: 'captured');
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'ELITE', 'billing_cycle' => 'ANNUAL'])->assertOk();

        $this->actingAs($user)->postJson(route('payment.verify'), ['razorpay_order_id' => 'order_TEST1', 'razorpay_payment_id' => 'pay_TEST1', 'razorpay_signature' => 'forged'])
            ->assertStatus(400);
        $this->actingAs($user)->postJson(route('payment.verify'), ['razorpay_order_id' => 'order_TEST1'])->assertStatus(400);

        $this->assertFalse($user->fresh()->isElite());
        $this->assertSame(Payment::STATUS_CREATED, Payment::first()->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/payments/'));
    }

    public function test_a_payment_for_a_different_amount_is_not_applied(): void
    {
        $user = User::factory()->create();
        $this->fakeRazorpay(status: 'captured', paidAmount: 100);
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'STARTER', 'billing_cycle' => 'MONTHLY'])->assertOk();

        $this->actingAs($user)->postJson(route('payment.verify'), $this->checkoutResult('order_TEST1', 'pay_TEST1'))
            ->assertStatus(400)->assertJsonPath('message', 'The payment does not match this order, so it was not applied.');
        $this->assertFalse($user->fresh()->isStarter());
    }

    public function test_an_authorised_payment_is_captured_and_an_early_renewal_adds_to_the_current_period(): void
    {
        $endsAt = Carbon::now()->addDays(10)->startOfMinute();
        $user = User::factory()->create(['subscription_tier' => 'STARTER', 'subscription_status' => 'ACTIVE', 'role' => 'starter', 'billing_cycle' => 'MONTHLY', 'subscription_ends_at' => $endsAt]);
        $this->fakeRazorpay(status: 'authorized');
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'STARTER', 'billing_cycle' => 'MONTHLY'])->assertOk();

        $this->actingAs($user)->postJson(route('payment.verify'), $this->checkoutResult('order_TEST1', 'pay_TEST1'))->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payments/pay_TEST1/capture') && $request['amount'] === 59000);
        $this->assertTrue($user->fresh()->subscription_ends_at->equalTo($endsAt->copy()->addMonthNoOverflow()));
        $this->assertDatabaseHas('subscription_events', ['user_id' => $user->id, 'action' => 'renewed']);
    }

    public function test_the_signed_webhook_activates_a_plan_once_when_the_browser_closed(): void
    {
        $user = User::factory()->create();
        $this->fakeRazorpay(status: 'captured');
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'PRO', 'billing_cycle' => 'MONTHLY'])->assertOk();
        auth()->logout();

        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_TEST1', 'order_id' => 'order_TEST1', 'status' => 'captured']]]]);
        $headers = ['X-Razorpay-Signature' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET), 'X-Razorpay-Event-Id' => 'evt_1', 'Content-Type' => 'application/json'];

        $this->call('POST', route('payment.webhook'), [], [], [], $this->serverHeaders($headers), $body)->assertOk()->assertJson(['status' => 'settled']);
        $this->assertTrue($user->fresh()->isPro());
        $this->assertSame('webhook', Payment::first()->verified_via);

        // Razorpay sends the same event again: acknowledged, not processed twice.
        $this->call('POST', route('payment.webhook'), [], [], [], $this->serverHeaders($headers), $body)->assertOk()->assertJson(['status' => 'duplicate']);
        $this->assertSame(1, DB::table('subscription_events')->count());

        // A forged webhook is refused.
        $this->call('POST', route('payment.webhook'), [], [], [], $this->serverHeaders(['X-Razorpay-Signature' => 'forged'] + $headers), $body)->assertStatus(400);
    }

    public function test_a_failed_payment_is_recorded_without_changing_the_plan(): void
    {
        $user = User::factory()->create();
        $this->fakeRazorpay(status: 'captured');
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'PRO', 'billing_cycle' => 'MONTHLY'])->assertOk();

        $body = json_encode(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_X', 'order_id' => 'order_TEST1', 'error_description' => 'Bank declined']]]]);
        $this->call('POST', route('payment.webhook'), [], [], [], $this->serverHeaders(['X-Razorpay-Signature' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET), 'X-Razorpay-Event-Id' => 'evt_2']), $body)->assertOk();

        $this->assertSame([Payment::STATUS_FAILED, 'Bank declined'], [Payment::first()->status, Payment::first()->failure_reason]);
        $this->assertFalse($user->fresh()->isPro());
    }

    public function test_checkout_is_unavailable_until_keys_are_set_and_switched_on(): void
    {
        AppSetting::set(RazorpaySettings::SETTING, ['key_id' => 'rzp_test_ABC123', 'enabled' => false]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('pricing.checkout', ['tier' => 'PRO']))->assertOk()->assertSeeText('Online payment is not available right now');
        $this->actingAs($user)->postJson(route('payment.order'), ['tier' => 'PRO', 'billing_cycle' => 'MONTHLY'])->assertStatus(503);
        $this->assertSame(0, Payment::count());
    }

    public function test_the_admin_manages_the_keys_and_secrets_stay_encrypted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Http::fake(['api.razorpay.com/*' => Http::response(['error' => ['description' => 'Authentication failed']], 401)]);

        $this->actingAs($admin)->put(route('admin.payments.settings'), ['key_id' => 'rzp_live_NEW999', 'key_secret' => 'brand-new-secret', 'enabled' => '1'])->assertRedirect();
        $stored = AppSetting::get(RazorpaySettings::SETTING);
        $this->assertNotSame('brand-new-secret', $stored['key_secret']);
        $this->assertSame('brand-new-secret', app(RazorpaySettings::class)->keySecret());
        $this->assertTrue(app(RazorpaySettings::class)->isLiveMode());

        // A blank secret keeps the saved one.
        $this->actingAs($admin)->put(route('admin.payments.settings'), ['key_id' => 'rzp_live_NEW999', 'key_secret' => '', 'enabled' => '1'])->assertRedirect();
        $this->assertSame('brand-new-secret', app(RazorpaySettings::class)->keySecret());

        $this->actingAs($admin)->get(route('admin.payments.index'))->assertOk()->assertSee('••••cret')->assertDontSee('brand-new-secret')->assertSee(route('payment.webhook'));
        $this->actingAs($admin)->post(route('admin.payments.test'))->assertSessionHas('error', 'Connection failed: Razorpay rejected the API keys.');
        $this->actingAs($admin)->put(route('admin.payments.settings'), ['key_id' => 'not-a-key'])->assertSessionHasErrors('key_id');

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('admin.payments.index'))->assertRedirect(route('dashboard'));
    }

    public function test_reminders_go_out_once_before_a_plan_ends_and_ended_plans_expire(): void
    {
        $soon = User::factory()->create(['subscription_tier' => 'PRO', 'subscription_status' => 'ACTIVE', 'role' => 'pro', 'subscription_ends_at' => now()->addDays(6)->addHours(12)]);
        $ended = User::factory()->create(['subscription_tier' => 'PRO', 'subscription_status' => 'ACTIVE', 'role' => 'pro', 'subscription_ends_at' => now()->subHour()]);

        $this->artisan('subscriptions:maintain')->assertSuccessful();
        $this->artisan('subscriptions:maintain')->assertSuccessful();

        Mail::assertSent(SubscriptionReminderMail::class, fn (SubscriptionReminderMail $mail) => $mail->user->is($soon) && $mail->daysLeft === 7);
        Mail::assertSent(SubscriptionReminderMail::class, 2);
        $this->assertSame('EXPIRED', $ended->fresh()->subscription_status);
    }

    public function test_invoice_numbers_run_on_within_a_financial_year_and_restart_in_april(): void
    {
        $numbers = app(InvoiceNumbers::class);

        $this->assertSame('IQ/26-27/00001', $numbers->next(Carbon::parse('2026-12-02')));
        $this->assertSame('IQ/26-27/00002', $numbers->next(Carbon::parse('2027-03-31')));
        $this->assertSame('IQ/27-28/00001', $numbers->next(Carbon::parse('2027-04-01')));
    }

    private function fakeRazorpay(string $status, int $paidAmount = 0): void
    {
        Http::fake(function (Request $request) use ($status, $paidAmount) {
            if (str_ends_with($request->url(), '/v1/orders')) {
                return Http::response(['id' => 'order_TEST1', 'amount' => $request['amount'], 'currency' => 'INR', 'status' => 'created']);
            }
            if (str_ends_with($request->url(), '/capture')) {
                return Http::response(['id' => 'pay_TEST1', 'status' => 'captured']);
            }
            if (str_contains($request->url(), '/v1/payments/')) {
                $amount = $paidAmount ?: (int) Payment::query()->value('total_paise');

                return Http::response(['id' => 'pay_TEST1', 'order_id' => 'order_TEST1', 'status' => $status, 'amount' => $amount, 'currency' => 'INR', 'method' => 'upi']);
            }

            return Http::response([], 404);
        });
    }

    /**
     * @return array<string, string>
     */
    private function checkoutResult(string $orderId, string $paymentId): array
    {
        return ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $paymentId, 'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, self::SECRET)];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function serverHeaders(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}
