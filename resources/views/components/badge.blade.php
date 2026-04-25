@props([
  'variant' => 'neutral',   // neutral | success | warning | danger | accent | info
])

@php
  $cls = match($variant) {
    'success' => 'bg-[var(--color-success-bg)] text-[var(--color-success)]',
    'warning' => 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]',
    'danger'  => 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]',
    'accent'  => 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]',
    'info'    => 'bg-[var(--color-info-bg)] text-[var(--color-info)]',
    default   => 'bg-[var(--color-border-soft)] text-[var(--color-ink-muted)]',
  };
@endphp

<span {{ $attributes->class([
    'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium',
    $cls,
]) }}>
  {{ $slot }}
</span>
