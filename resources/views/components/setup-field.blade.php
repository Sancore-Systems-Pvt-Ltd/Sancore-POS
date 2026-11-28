@props(['label', 'description', 'helpId'])

<div {{ $attributes->class('group relative') }}>
    <label class="block">
        {{ $label }}
        {{ $slot }}
    </label>
    <span id="{{ $helpId }}"
          class="pointer-events-none absolute top-full left-0 z-10 mt-1 w-max max-w-full rounded bg-gray-900 px-3 py-2 text-sm text-white opacity-0 transition-opacity group-hover:opacity-100 group-focus-within:opacity-100">
        {{ $description }}
    </span>
</div>
