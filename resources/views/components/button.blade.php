@props([
  'variant' => 'primary',   // primary | secondary | ghost | danger | accent
  'size'    => 'md',        // sm | md | lg | icon
  'full'    => false,
  'href'    => null,
  'type'    => 'button',
  // When true, renders a swap-to-spinner state driven by a `submitting`
  // boolean in the enclosing Alpine scope. Convention is to wrap the
  // form with: x-data="{ submitting: false }" @submit="submitting = true".
  // Used on any form that waits on a slow third-party call (SMS gateway,
  // Chapa checkout) — without this, the button gives no feedback during
  // the seconds the request spends in flight and principals re-tap it.
  'loading' => false,
  // Localised label shown while submitting. Defaults to a neutral
  // "Working…" string if the caller doesn't supply one.
  'loadingLabel' => null,
])

@php
  $variantClasses = match($variant) {
    'secondary' => 'bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-ink)] hover:bg-[var(--color-elevated)] hover:border-[var(--color-ink-faint)]',
    'ghost'     => 'bg-transparent text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]',
    'danger'    => 'bg-[var(--color-danger)] text-white hover:opacity-90',
    'accent'    => 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] hover:brightness-95',
    // lut.fi primary: black, turns green on hover.
    default     => 'bg-[var(--color-accent)] text-white hover:bg-[var(--color-accent-hover)]',
  };

  // Heights are tap-target sizes, not decoration. Principals and teachers
  // use this on phones, so `md` (the default, and what every primary
  // action uses) sits at 48px and `icon` at 44px — the WCAG 2.5.5 floor.
  // `sm` is 40px: still thumb-reachable, kept smaller for the inline
  // row actions in tables where a 48px button breaks the row rhythm.
  $sizeClasses = match($size) {
    'sm'   => 'h-10 px-3.5 text-sm rounded-[var(--radius-sm)]',
    'lg'   => 'h-14 px-7 text-base rounded-[var(--radius-md)]',
    'icon' => 'h-11 w-11 rounded-[var(--radius-md)]',
    default => 'h-12 px-5 text-sm rounded-[var(--radius-md)]',
  };

  // lut.fi button voice: the heading face, uppercase, a little tracking.
  $base = "inline-flex items-center justify-center gap-2 font-serif font-semibold uppercase tracking-[0.03em] transition-all "
        . "disabled:cursor-not-allowed disabled:opacity-50 select-none active:scale-[0.98]";
  $width = $full ? 'w-full' : '';
  $cls = "{$base} {$variantClasses} {$sizeClasses} {$width}";
@endphp

@if ($href)
  <a href="{{ $href }}" {{ $attributes->class($cls) }}>
    {{ $slot }}
  </a>
@elseif ($loading)
  {{-- Both state spans get `inline-flex items-center gap-2` so an
       icon-plus-text slot stays centered the same way it did pre-
       wrapping. Without this, the outer button's flex sees a single
       <span> child and the inner svg drops to baseline alignment —
       the button looks taller / lopsided even though h-12 is fixed. --}}
  <button type="{{ $type }}"
          x-bind:disabled="submitting"
          x-bind:aria-busy="submitting"
          {{ $attributes->class($cls) }}>
    <span x-show="!submitting" class="inline-flex items-center gap-2">{{ $slot }}</span>
    <span x-show="submitting" class="inline-flex items-center gap-2" style="display:none">
      <x-icon name="spinner" class="w-5 h-5 animate-spin" />
      {{ $loadingLabel ?? __('common.submitting') }}
    </span>
  </button>
@else
  <button type="{{ $type }}" {{ $attributes->class($cls) }}>
    {{ $slot }}
  </button>
@endif
