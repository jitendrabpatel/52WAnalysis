<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;padding:28px;border:1px solid #e2e8f0;">
        <h1 style="font-size:18px;margin:0 0 4px;">Payment received</h1>
        <p style="font-size:12px;color:#64748b;margin:0 0 16px;">Invoice {{ $payment->invoice_number }} · {{ $payment->paid_at?->timezone('Asia/Kolkata')->format('j M Y, g:i A') }}</p>
        <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Dear {{ $payment->user->name }},</p>
        <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">
            Thank you. Your <strong>{{ config('plans.plans.'.$payment->plan_tier.'.name') }}</strong> plan ({{ strtolower($payment->billing_cycle) }}) is active until
            <strong>{{ $payment->period_ends_at?->timezone('Asia/Kolkata')->format('j M Y') }}</strong>.
        </p>
        <table style="width:100%;font-size:14px;border-collapse:collapse;margin:0 0 12px;">
            <tr><td style="padding:4px 0;color:#475569;">Plan price</td><td style="padding:4px 0;text-align:right;">{{ \App\Models\Payment::rupees($payment->base_paise) }}</td></tr>
            <tr><td style="padding:4px 0;color:#475569;">GST ({{ (int) round(config('plans.gst_rate', 0.18) * 100) }}%)</td><td style="padding:4px 0;text-align:right;">{{ \App\Models\Payment::rupees($payment->gst_paise) }}</td></tr>
            <tr><td style="padding:6px 0;font-weight:bold;border-top:1px solid #e2e8f0;">Total paid</td><td style="padding:6px 0;text-align:right;font-weight:bold;border-top:1px solid #e2e8f0;">{{ \App\Models\Payment::rupees($payment->total_paise) }}</td></tr>
        </table>
        <p style="margin:16px 0;">
            <a href="{{ route('payment.receipt', $payment) }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;font-weight:bold;font-size:13px;padding:10px 16px;border-radius:10px;">View or print your receipt</a>
        </p>
        <p style="font-size:11px;line-height:1.5;color:#64748b;margin:0;">Razorpay payment {{ $payment->gateway_payment_id }}. Questions? Reply through the Contact Us page. {{ config('app.name') }} never asks for passwords or one-time codes.</p>
    </div>
</body>
</html>
