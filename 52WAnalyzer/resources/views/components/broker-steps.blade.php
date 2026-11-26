@props(['current' => 1])

@php
    $steps = [
        1 => 'Choose broker',
        2 => 'Give permission',
        3 => 'Log in at broker',
        4 => 'Review holdings',
        5 => 'Done',
    ];
@endphp

<nav aria-label="Progress" class="glass-panel rounded-2xl p-4">
    <ol class="grid grid-cols-5 gap-2">
        @foreach($steps as $number => $label)
            @php
                $state = $number < $current ? 'done' : ($number === $current ? 'current' : 'todo');
            @endphp
            <li class="flex min-w-0 flex-col items-center gap-1.5 text-center" @if($state === 'current') aria-current="step" @endif>
                <span class="flex h-8 w-8 items-center justify-center rounded-full text-xs font-extrabold
                    {{ $state === 'done' ? 'bg-emerald-600 text-white' : ($state === 'current' ? 'bg-cyan-600 text-white ring-4 ring-cyan-500/20' : 'bg-slate-200 text-slate-500 dark:bg-slate-800 dark:text-slate-400') }}">
                    @if($state === 'done') ✓ @else {{ $number }} @endif
                </span>
                <span class="text-[10px] font-semibold leading-tight sm:text-xs {{ $state === 'todo' ? 'text-slate-400 dark:text-slate-500' : 'text-slate-800 dark:text-slate-100' }}">{{ $label }}</span>
            </li>
        @endforeach
    </ol>
</nav>
