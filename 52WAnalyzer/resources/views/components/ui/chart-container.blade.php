@props(['title' => null, 'description' => null, 'label' => null, 'chart' => null, 'height' => 'h-48'])

<figure {{ $attributes->merge(['class' => 'glass-card min-w-0 rounded-2xl p-4']) }}>
    @if($title || $description)
        <figcaption class="mb-4">
            @if($title)
                <h2 class="text-sm font-bold text-slate-900 dark:text-white">{{ $title }}</h2>
            @endif
            @if($description)
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $description }}</p>
            @endif
        </figcaption>
    @endif
    <div role="img" @if($label) aria-label="{{ $label }}" @endif class="min-w-0">
        @if($chart)
            <div class="relative {{ $height }}"><canvas data-chart="{{ json_encode($chart) }}" aria-hidden="true"></canvas></div>
        @endif
        {{ $slot }}
    </div>
</figure>
