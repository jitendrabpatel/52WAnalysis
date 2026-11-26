@extends('layouts.app')

@section('title', 'Feature Access - InvestingIQ Admin')

@section('content')
@php
    $shortLabels = ['guest' => 'Guest', 'free' => 'No plan', 'trial' => 'Trial', 'starter' => 'Starter', 'pro' => 'Pro', 'elite' => 'Elite'];
    $levelNames = ['public' => 'Everyone', 'auth' => 'Signed-in users', 'starter' => 'Starter+', 'pro' => 'Pro+', 'elite' => 'Elite', 'admin' => 'Admins only'];
@endphp

<div class="space-y-6">
    <div class="glass-panel rounded-3xl border border-indigo-200 bg-gradient-to-r from-indigo-50/80 via-white to-white p-6 dark:border-indigo-500/30 dark:from-indigo-950/30 dark:via-slate-900 dark:to-slate-900">
        <div class="mb-2 inline-flex items-center gap-2 rounded-full border border-rose-500/20 bg-rose-500/10 px-2.5 py-1 text-xs font-bold uppercase tracking-wider text-rose-700 dark:text-rose-400">
            <span aria-hidden="true">🛡️</span> Admin
        </div>
        <h1 class="font-heading text-2xl font-black tracking-tight text-slate-900 dark:text-white">Feature Access</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-600 dark:text-slate-400">
            Choose which users can use each feature. Changes apply immediately and are remembered, so there is nothing to configure in code or
            <code class="rounded bg-slate-100 px-1 font-mono text-xs dark:bg-slate-800">.env</code>.
            Admins always keep access to everything.
        </p>
        <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
            <li><strong>Live</strong> off puts a feature on hold for everyone except admins.</li>
            <li><strong>Ticked</strong> category = that kind of user can use it.</li>
            <li><span class="rounded bg-amber-200/70 px-1.5 py-0.5 font-semibold text-amber-900 dark:bg-amber-500/20 dark:text-amber-200">Amber</span> = differs from the built-in default.</li>
        </ul>
        @if($lastChange)
            <p class="mt-3 text-[11px] text-slate-500 dark:text-slate-400">
                Last change: {{ $lastChange->updated_at->format('d M Y, H:i') }}@if($lastChange->updatedBy) by {{ $lastChange->updatedBy->name }}@endif
            </p>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.features.update') }}" class="space-y-6">
        @csrf
        @method('PUT')

        @foreach($groups as $group => $items)
            <section class="glass-panel rounded-2xl p-5" aria-label="{{ $group }}">
                <h2 class="mb-3 text-sm font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">{{ $group }}</h2>
                <x-ui.data-table :label="$group.' feature access'">
                    <thead>
                        <tr class="border-b border-slate-200 bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-600 dark:border-slate-800 dark:bg-slate-900/90 dark:text-slate-400">
                            <th class="min-w-64 px-4 py-3">Feature</th>
                            <th class="px-4 py-3 text-center">Live</th>
                            @foreach($categories as $category => $name)
                                <th class="px-3 py-3 text-center" title="{{ $name }}">{{ $shortLabels[$category] }}</th>
                            @endforeach
                            <th class="px-4 py-3 text-center">Default</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 dark:divide-slate-800/60">
                        @foreach($items as $feature)
                            @php
                                $key = $feature['key'];
                                $onHold = $features->isOnHold($key);
                                $requiresLogin = $features->requiresLogin($key);
                            @endphp
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40 {{ $onHold ? 'bg-amber-500/5' : '' }}" data-feature-row>
                                <td class="px-4 py-3" data-label="Feature">
                                    <div class="font-bold text-slate-900 dark:text-white">{{ $feature['label'] }}</div>
                                    <div class="text-[11px] text-slate-500 dark:text-slate-400">{{ $feature['description'] }}</div>
                                    @if($features->isCustomised($key))
                                        <span class="mt-1 inline-block rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-bold text-amber-800 dark:text-amber-300">Customised</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-center" data-label="Live">
                                    <input type="hidden" name="live[{{ $key }}]" value="0">
                                    <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs font-semibold">
                                        <input type="checkbox" name="live[{{ $key }}]" value="1" @checked(! $onHold) data-live-toggle
                                               class="h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500"
                                               aria-label="{{ $feature['label'] }} is live">
                                        <span data-live-label class="{{ $onHold ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300' }}">{{ $onHold ? 'On hold' : 'Live' }}</span>
                                    </label>
                                </td>
                                @foreach($categories as $category => $name)
                                    @php
                                        $enabled = $features->categoryEnabled($key, $category);
                                        $changed = $enabled !== $features->defaultFor($key, $category);
                                        $locked = $category === 'guest' && $requiresLogin;
                                    @endphp
                                    <td class="px-3 py-3 text-center {{ $changed ? 'bg-amber-200/40 dark:bg-amber-500/10' : '' }}" data-label="{{ $name }}">
                                        @if($locked)
                                            <span class="text-slate-400" title="This page needs a signed-in user" aria-label="Not available to signed-out visitors">—</span>
                                        @else
                                            <input type="hidden" name="access[{{ $key }}][{{ $category }}]" value="0">
                                            <input type="checkbox" name="access[{{ $key }}][{{ $category }}]" value="1" @checked($enabled)
                                                   class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                                   aria-label="{{ $feature['label'] }} for {{ $name }}">
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-4 py-3 text-center text-[11px] text-slate-500 dark:text-slate-400" data-label="Default">
                                    {{ $levelNames[$feature['default']] ?? $feature['default'] }}
                                    @if($features->isCustomised($key))
                                        <button type="submit" form="reset-{{ $key }}" class="mt-1 block w-full text-[11px] font-bold text-indigo-600 hover:underline dark:text-indigo-300">Reset</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.data-table>
            </section>
        @endforeach

        <div class="sticky bottom-20 z-20 flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white/95 p-4 shadow-xl backdrop-blur md:bottom-4 dark:border-slate-700 dark:bg-slate-900/95">
            <p class="text-xs text-slate-600 dark:text-slate-400">Review your changes, then save. They take effect immediately for all users.</p>
            <button type="submit" data-loading-label="Saving…"
                    class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white shadow-lg shadow-indigo-500/25 transition hover:bg-indigo-500">
                Save changes
            </button>
        </div>
    </form>

    @foreach($groups->flatten(1) as $feature)
        <form id="reset-{{ $feature['key'] }}" method="POST" action="{{ route('admin.features.reset', $feature['key']) }}" class="hidden">
            @csrf
            @method('DELETE')
        </form>
    @endforeach
</div>

<script>
document.querySelectorAll('[data-live-toggle]').forEach((toggle) => {
    toggle.addEventListener('change', () => {
        const label = toggle.closest('td').querySelector('[data-live-label]');
        label.textContent = toggle.checked ? 'Live' : 'On hold';
        label.className = toggle.checked ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300';
        toggle.closest('tr').classList.toggle('bg-amber-500/5', !toggle.checked);
    });
});
</script>
@endsection
