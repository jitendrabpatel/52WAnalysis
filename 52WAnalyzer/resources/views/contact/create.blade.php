@extends('layouts.app')

@section('title', 'Contact us - InvestingIQ')

@php
    $field = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-white';
    $label = 'block text-xs font-bold text-slate-700 dark:text-slate-300';
@endphp

@section('content')
<div class="mx-auto max-w-5xl space-y-6">
    <header>
        <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">Contact us</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-600 dark:text-slate-400">
            Complaints, wrong data or AI answers, suggestions, feedback or ideas to improve InvestingIQ: tell us here. Every request gets a reference number you can use to follow it.
        </p>
    </header>

    @if(app(\App\Services\Compliance::class)->isRegistered())
        <p class="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-900/70 dark:text-slate-300">
            Complaints about research recommendations are answered within the time SEBI sets. If you are not satisfied with our reply, you can complain on SEBI SCORES (<a href="{{ config('compliance.scores_url') }}" target="_blank" rel="noopener" class="underline">{{ config('compliance.scores_url') }}</a>) or through online dispute resolution (<a href="{{ config('compliance.odr_url') }}" target="_blank" rel="noopener" class="underline">{{ config('compliance.odr_url') }}</a>).
        </p>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_18rem]">
        <form method="POST" action="{{ route('contact.store') }}" class="glass-card space-y-4 rounded-2xl p-5" novalidate>
            @csrf
            <input type="hidden" name="page_url" value="{{ $pageUrl }}">
            <div class="hidden" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <label class="space-y-1">
                    <span class="{{ $label }}">Your name</span>
                    <input type="text" name="name" value="{{ old('name', $user?->name) }}" required maxlength="120" autocomplete="name" class="{{ $field }}">
                    @error('name')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
                </label>
                <label class="space-y-1">
                    <span class="{{ $label }}">What is it about?</span>
                    <select name="category" required class="{{ $field }}">
                        <option value="">Choose one</option>
                        @foreach($categories as $value => $text)
                            <option value="{{ $value }}" @selected(old('category', $category) === $value)>{{ $text }}</option>
                        @endforeach
                    </select>
                    @error('category')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
                </label>
                <label class="space-y-1">
                    <span class="{{ $label }}">Email</span>
                    <input type="email" name="email" value="{{ old('email', $user?->email) }}" required maxlength="190" autocomplete="email" class="{{ $field }}">
                    @error('email')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
                </label>
                <label class="space-y-1">
                    <span class="{{ $label }}">Mobile number</span>
                    <input type="tel" name="phone" value="{{ old('phone', $user?->phone) }}" required maxlength="20" autocomplete="tel" placeholder="98765 43210" class="{{ $field }}">
                    @error('phone')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
                </label>
            </div>
            <label class="block space-y-1">
                <span class="{{ $label }}">Subject</span>
                <input type="text" name="subject" value="{{ old('subject') }}" required minlength="5" maxlength="200" class="{{ $field }}">
                @error('subject')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
            <label class="block space-y-1">
                <span class="{{ $label }}">Details</span>
                <textarea name="message" rows="7" required minlength="15" maxlength="5000" class="{{ $field }}" placeholder="What happened, where (page or stock), and what you expected. For a data error, mention the stock and the figure.">{{ old('message') }}</textarea>
                @error('message')<span class="text-xs font-semibold text-rose-600">{{ $message }}</span>@enderror
            </label>
            <p class="text-[11px] text-slate-500 dark:text-slate-400">Please do not include passwords, one-time codes or bank details. We use your email and mobile number only to respond to this request.</p>
            <button type="submit" class="rounded-xl bg-indigo-600 px-6 py-3 text-sm font-bold text-white shadow hover:bg-indigo-500">Send request</button>
        </form>

        <aside class="space-y-4">
            <div class="glass-card rounded-2xl p-5 text-sm">
                <h2 class="font-extrabold text-slate-900 dark:text-white">Already wrote to us?</h2>
                <p class="mt-1 text-xs text-slate-600 dark:text-slate-400">Follow your request with its reference number.</p>
                <a href="{{ route('contact.track') }}" class="mt-3 inline-block rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-800 hover:border-indigo-400 dark:border-slate-700 dark:text-slate-100">Track a request</a>
                @auth
                    <a href="{{ route('contact.mine') }}" class="mt-2 block text-xs font-semibold text-indigo-600 hover:underline dark:text-indigo-300">See all my requests →</a>
                @endauth
            </div>
            <div class="glass-card rounded-2xl p-5 text-xs text-slate-600 dark:text-slate-400">
                <h2 class="text-sm font-extrabold text-slate-900 dark:text-white">What happens next</h2>
                <ol class="mt-2 list-decimal space-y-1 pl-4">
                    <li>You get an email with your reference number.</li>
                    <li>We reply within 2 working days; complaints and billing issues first.</li>
                    <li>Every update is emailed to you and shown on the request page.</li>
                </ol>
            </div>
        </aside>
    </div>
</div>
@endsection
