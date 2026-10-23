@props([
  'label',
  'value',
  'hint'    => null,
  'variant' => 'neutral',   // neutral | success | warning | danger | accent
  'icon'    => null,
])

@php
  $valueColor = match($variant) {
    'success' => 'text-[var(--color-success)]',
    'warning' => 'text-[var(--color-warning)]',
    'danger'  => 'text-[var(--color-danger)]',
    'accent'  => 'text-[var(--color-accent-text)]',
    default   => 'text-[var(--color-ink)]',
  };

  $iconBg = match($variant) {
    'success' => 'bg-[var(--color-success-bg)] text-[var(--color-success)]',
    'warning' => 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]',
    'danger'  => 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]',
    'accent'  => 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]',
    default   => 'bg-[var(--color-border-soft)] text-[var(--color-ink-muted)]',
  };
@endphp

<div {{ $attributes->class([
    'bg-[var(--color-surface)] border border-[var(--color-border)]',
    'rounded-[var(--radius-md)] p-4 flex flex-col gap-2 min-w-0',
]) }}>
  <div class="flex items-center gap-2">
    @if ($icon)
      <span class="inline-flex items-center justify-center w-8 h-8 rounded-[var(--radius-sm)] shrink-0 {{ $iconBg }}">
        <x-icon :name="$icon" class="w-5 h-5" />
      </span>
    @endif
    <span class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] truncate">
      {{ $label }}
    </span>
  </div>
  <div class="font-serif text-3xl leading-none tabular-nums {{ $valueColor }}">
    {{ $value }}
  </div>
  @if ($hint)
    <div class="text-sm text-[var(--color-ink-subtle)]">{{ $hint }}</div>
  @endif
</div>
