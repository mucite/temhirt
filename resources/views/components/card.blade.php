@props([
  'padding' => 'md',     // sm | md | lg | none
])

@php
  $pad = match($padding) {
    'sm'   => 'p-3',
    'lg'   => 'p-6',
    'none' => '',
    default => 'p-4',
  };
@endphp

<div {{ $attributes->class([
    'bg-[var(--color-surface)] border border-[var(--color-border)]',
    'rounded-[var(--radius-lg)]',
    $pad,
]) }}>
  {{ $slot }}
</div>
