@php
    $methodLabels = ['password' => 'Password', 'email_code' => 'Email code', 'sms_code' => 'SMS code', 'google' => 'Google', 'passkey' => 'Fingerprint / face', 'register' => 'New account'];
@endphp
<div class="glass-panel space-y-5 rounded-2xl border border-slate-200 p-6 dark:border-slate-800" id="security">
    <h3 class="flex items-center gap-2 text-sm font-bold uppercase tracking-wider text-slate-900 dark:text-white">
        <span>🔐</span> Sign-in &amp; security
    </h3>

    <ul class="grid grid-cols-1 gap-2 text-xs sm:grid-cols-3">
        <li class="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 dark:bg-slate-800/50">
            <span class="text-slate-600 dark:text-slate-300">Email</span>
            @if($user->email_verified_at)
                <span class="font-bold text-emerald-600 dark:text-emerald-400">✓ Verified</span>
            @else
                <a href="{{ route('email.verify') }}" class="font-bold text-amber-600 underline dark:text-amber-400">Confirm now</a>
            @endif
        </li>
        <li class="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 dark:bg-slate-800/50">
            <span class="text-slate-600 dark:text-slate-300">Mobile</span>
            @if($user->phone_verified_at)
                <span class="font-bold text-emerald-600 dark:text-emerald-400">✓ Verified</span>
            @elseif(config('sms.available'))
                <a href="{{ route('phone.verify') }}" class="font-bold text-indigo-600 underline dark:text-indigo-400">Verify now</a>
            @else
                <span class="font-semibold text-slate-500">Not verified yet</span>
            @endif
        </li>
        <li class="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 dark:bg-slate-800/50">
            <span class="text-slate-600 dark:text-slate-300">Google</span>
            <span class="font-bold {{ $user->google_id ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-500' }}">{{ $user->google_id ? '✓ Linked' : 'Not linked' }}</span>
        </li>
    </ul>

    <a href="{{ route('password.change') }}" class="inline-block text-xs font-bold text-indigo-600 underline dark:text-indigo-400">Change password</a>

    <div class="space-y-3" data-passkey-wrap>
        <div>
            <h4 class="text-xs font-bold text-slate-900 dark:text-white">Fingerprint, face or screen-lock sign-in (passkeys)</h4>
            <p class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">Add this device once, then sign in with one touch. Your fingerprint never leaves your device.</p>
        </div>

        @forelse($passkeys as $passkey)
            <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2 text-xs dark:border-slate-800">
                <div class="min-w-0">
                    <div class="truncate font-semibold text-slate-900 dark:text-white">{{ $passkey->name }}</div>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400">
                        Added {{ $passkey->created_at->diffForHumans() }}@if($passkey->last_used_at) · last used {{ $passkey->last_used_at->diffForHumans() }}@endif
                    </div>
                </div>
                <form method="POST" action="{{ route('passkey.destroy', $passkey) }}" onsubmit="return confirm('Remove this passkey? You can add it again later.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-lg px-2.5 py-1 font-bold text-rose-700 hover:bg-rose-500/10 dark:text-rose-300">Remove</button>
                </form>
            </div>
        @empty
            <p class="rounded-xl border border-dashed border-slate-300 px-3 py-2 text-[11px] text-slate-500 dark:border-slate-700 dark:text-slate-400">No passkeys yet.</p>
        @endforelse

        <form data-passkey-register class="flex flex-col gap-2 sm:flex-row">
            <input type="text" name="name" maxlength="60" placeholder="Name this device, e.g. My phone"
                   class="flex-1 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs text-slate-900 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-900 dark:text-white">
            <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white shadow hover:bg-indigo-500 disabled:opacity-60">+ Add this device</button>
            <p data-passkey-message class="hidden sm:basis-full" role="alert"></p>
        </form>
    </div>

    <div>
        <h4 class="mb-2 text-xs font-bold text-slate-900 dark:text-white">Recent sign-ins</h4>
        @if($loginEvents->isEmpty())
            <p class="text-[11px] text-slate-500 dark:text-slate-400">Nothing recorded yet.</p>
        @else
            <ul class="divide-y divide-slate-100 text-xs dark:divide-slate-800">
                @foreach($loginEvents as $event)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-1.5">
                        <span class="font-semibold text-slate-800 dark:text-slate-200">{{ $methodLabels[$event->method] ?? $event->method }}</span>
                        <span class="font-mono text-[11px] text-slate-500 dark:text-slate-400">{{ $event->ip_address }} · {{ $event->created_at->timezone('Asia/Kolkata')->format('d M, h:i A') }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-[11px] text-slate-500 dark:text-slate-400">Don't recognise one? Remove your passkeys above and change your password.</p>
        @endif
    </div>
</div>

@push('scripts')
    @vite('resources/js/passkeys.js')
@endpush
