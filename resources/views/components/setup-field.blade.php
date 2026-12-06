@props(['label', 'description', 'helpId'])

<div {{ $attributes->class('min-w-0') }}>
    <label class="app-label">
        <span>{{ $label }}</span>
        {{ $slot }}
    </label>
    <span id="{{ $helpId }}"
          class="app-help block">
        {{ $description }}
    </span>
</div>
