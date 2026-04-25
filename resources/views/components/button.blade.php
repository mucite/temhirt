@props([
  'variant' => 'primary',   // primary | secondary | ghost | danger | accent
  'size'    => 'md',        // sm | md | lg | icon
  'full'    => false,
  'href'    => null,
  'type'    => 'button',
])

@php
  $variantClasses = match($variant) {
    'secondary' => 'bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-ink)] hover:bg-[var(--color-elevated)] hover:border-[var(--color-ink-faint)]',
    'ghost'     => 'bg-transparent text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]',
    'danger'    => 'bg-[var(--color-danger)] text-white hover:opacity-90 shadow-sm',
    'accent'    => 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] hover:brightness-95',
    default     => 'bg-[var(--color-accent)] text-white hover:bg-[var(--color-accent-hover)] shadow-sm',
  };

  $sizeClasses = match($size) {
    'sm'   => 'h-8 px-3 text-xs rounded-[var(--radius-sm)]',
    'lg'   => 'h-11 px-6 text-base rounded-[var(--radius-md)]',
    'icon' => 'h-9 w-9 rounded-[var(--radius-md)]',
    default => 'h-9 px-4 text-sm rounded-[var(--radius-md)]',
  };

  $base = "inline-flex items-center justify-center gap-2 font-medium transition-all "
        . "disabled:cursor-not-allowed disabled:opacity-50 select-none active:scale-[0.98]";
  $width = $full ? 'w-full' : '';
  $cls = "{$base} {$variantClasses} {$sizeClasses} {$width}";
@endphp

@if ($href)
  <a href="{{ $href }}" {{ $attributes->class($cls) }}>
    {{ $slot }}
  </a>
@else
  <button type="{{ $type }}" {{ $attributes->class($cls) }}>
    {{ $slot }}
  </button>
@endif
