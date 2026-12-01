@props(['amount'])

<div class="flex items-center justify-between border-t border-neutral-100 py-2 text-sm first:border-t-0 dark:border-neutral-800">
    <span>{{ $slot }}</span>
    <span class="font-medium">{{ $amount }}</span>
</div>
