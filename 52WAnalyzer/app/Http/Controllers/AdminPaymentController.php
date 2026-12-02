<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\RazorpayGateway;
use App\Services\Payments\RazorpaySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Admin > Payments: the Razorpay keys (secrets stored encrypted and never shown again), a connection
 * test, the webhook address to register in Razorpay, and the latest payments and webhook events.
 */
class AdminPaymentController extends Controller
{
    public function index(RazorpaySettings $settings): View
    {
        return view('admin.payments.index', [
            'settings' => $settings->summary(),
            'webhookUrl' => route('payment.webhook'),
            'payments' => Payment::query()->with('user:id,name,email')->latest('id')->paginate(25),
            'webhookEvents' => DB::table('webhook_events')->latest('id')->limit(10)->get(),
            'totals' => [
                'month_paise' => (int) Payment::query()->where('status', Payment::STATUS_SUCCESS)->where('paid_at', '>=', now()->startOfMonth())->sum('total_paise'),
                'month_count' => Payment::query()->where('status', Payment::STATUS_SUCCESS)->where('paid_at', '>=', now()->startOfMonth())->count(),
                'failed_week' => Payment::query()->where('status', Payment::STATUS_FAILED)->where('updated_at', '>=', now()->subWeek())->count(),
            ],
        ]);
    }

    public function updateSettings(Request $request, RazorpaySettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'key_id' => ['required', 'string', 'max:60', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'],
            'key_secret' => ['nullable', 'string', 'max:100'],
            'webhook_secret' => ['nullable', 'string', 'max:100'],
            'enabled' => ['nullable', 'boolean'],
        ], ['key_id.regex' => 'The Key ID starts with rzp_test_ or rzp_live_.']);

        if (! $settings->summary()['secret_set'] && ! filled($validated['key_secret'] ?? null)) {
            return back()->withInput()->withErrors(['key_secret' => 'Enter the Key Secret from your Razorpay dashboard.']);
        }

        $settings->save($validated + ['enabled' => $request->boolean('enabled')]);

        return back()->with('success', 'Razorpay settings saved. Use "Test connection" to check the keys.');
    }

    public function testConnection(RazorpayGateway $gateway): RedirectResponse
    {
        try {
            $gateway->testConnection();
        } catch (PaymentGatewayException $exception) {
            return back()->with('error', 'Connection failed: '.$exception->getMessage());
        }

        return back()->with('success', 'Connected to Razorpay: the keys work.');
    }
}
