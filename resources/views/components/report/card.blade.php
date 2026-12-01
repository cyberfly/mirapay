@props(['title', 'export' => null])

<div {{ $attributes->class('rounded-xl border border-neutral-200 p-5 dark:border-neutral-700') }}>
    <div class="mb-3 flex items-center justify-between">
        <flux:heading size="lg">{{ $title }}</flux:heading>
        @if ($export)
            <flux:button size="sm" icon="arrow-down-tray" :href="$export">CSV</flux:button>
        @endif
    </div>
    {{ $slot }}
</div>
