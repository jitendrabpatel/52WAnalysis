@php
    $bannerUser = auth()->user();
    $banner = null;

    if ($bannerUser && ! $bannerUser->isAdmin() && ! request()->routeIs('pricing.*', 'payment.*', 'phone.*')) {
        $now = now();
        if ($bannerUser->isTrialActive()) {
            $days = (int) ceil($now->floatDiffInDays($bannerUser->trial_ends_at, false));
            $banner = [
                'tone' => $days <= 2 ? 'amber' : 'indigo',
                'text' => $days <= 1
                    ? 'Your free trial ends today.'
                    : "Your free trial ends in {$days} days (".$bannerUser->trial_ends_at->timezone('Asia/Kolkata')->format('d M').').',
                'cta' => 'Choose a plan',
            ];
        } elseif ($bannerUser->subscription_status === 'ACTIVE' && $bannerUser->subscription_ends_at && $bannerUser->subscription_ends_at->isFuture() && $bannerUser->subscription_ends_at->lte($now->copy()->addDays(7))) {
            $days = max(1, (int) ceil($now->floatDiffInDays($bannerUser->subscription_ends_at, false)));
            $banner = [
                'tone' => 'amber',
                'text' => "Your {$bannerUser->subscription_tier} plan ends in {$days} ".($days === 1 ? 'day' : 'days').' ('.$bannerUser->subscription_ends_at->timezone('Asia/Kolkata')->format('d M').').',
                'cta' => 'Renew now',
            ];
        } elseif (! $bannerUser->hasActiveSubscription() && ($bannerUser->trial_ends_at !== null || $bannerUser->subscription_ends_at !== null)) {
            $banner = [
                'tone' => 'rose',
                'text' => $bannerUser->subscription_ends_at !== null ? 'Your plan has ended. Renew to unlock your paid tools again.' : 'Your free trial has ended. Choose a plan to keep using the paid tools.',
                'cta' => 'Choose a plan',
            ];
        }
    }

    $tones = [
        'indigo' => 'border-indigo-500/30 bg-indigo-500/10 text-indigo-900 dark:text-indigo-200',
        'amber' => 'border-amber-500/30 bg-amber-500/10 text-amber-900 dark:text-amber-200',
        'rose' => 'border-rose-500/30 bg-rose-500/10 text-rose-900 dark:text-rose-200',
    ];
@endphp
@if($banner)
    <div class="mb-6 flex flex-col gap-2 rounded-2xl border px-4 py-3 text-xs font-semibold sm:flex-row sm:items-center sm:justify-between sm:text-sm {{ $tones[$banner['tone']] }}" role="status">
        <span>⏳ {{ $banner['text'] }}</span>
        <a href="{{ route('pricing.index') }}" class="shrink-0 rounded-lg bg-indigo-600 px-3.5 py-1.5 text-center text-xs font-bold text-white shadow hover:bg-indigo-500">{{ $banner['cta'] }} →</a>
    </div>
@endif
