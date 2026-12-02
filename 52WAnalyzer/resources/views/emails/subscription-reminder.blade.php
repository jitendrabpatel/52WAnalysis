<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;padding:28px;border:1px solid #e2e8f0;">
        @php($plan = config('plans.plans.'.$user->subscription_tier.'.name', 'Your'))
        <h1 style="font-size:18px;margin:0 0 16px;">{{ $daysLeft > 0 ? 'Your plan ends soon' : 'Your plan has ended' }}</h1>
        <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Dear {{ $user->name }},</p>
        <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">
            @if($daysLeft > 0)
                Your <strong>{{ $plan }}</strong> plan ends on <strong>{{ $user->subscription_ends_at?->timezone('Asia/Kolkata')->format('j M Y') }}</strong>. Renew now to keep your access without a break; the new period starts when the current one ends.
            @else
                Your <strong>{{ $plan }}</strong> plan ended on {{ $user->subscription_ends_at?->timezone('Asia/Kolkata')->format('j M Y') }}. Renew to get your tools, reports and watchlists back.
            @endif
        </p>
        <p style="margin:16px 0;">
            <a href="{{ route('pricing.checkout', ['tier' => $user->subscription_tier, 'billing' => $user->billing_cycle ?: 'MONTHLY']) }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;font-weight:bold;font-size:13px;padding:10px 16px;border-radius:10px;">Renew my plan</a>
        </p>
        <p style="font-size:11px;line-height:1.5;color:#64748b;margin:0;">{{ config('app.name') }} never asks for passwords or one-time codes.</p>
    </div>
</body>
</html>
