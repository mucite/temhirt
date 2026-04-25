@props([
  'title'       => null,
  'message'     => null,
  'confirmText' => null,
  'cancelText'  => null,
  'variant'     => 'danger',   // danger | warning | accent
  'size'        => 'sm',
  'icon'        => 'alert',
  'triggerLabel'=> null,
])

@php
  $title        ??= __('confirm.title');
  $message      ??= __('confirm.message');
  $confirmText  ??= __('btn.delete');
  $cancelText   ??= __('btn.cancel');
  $triggerLabel ??= $confirmText;

  $iconBg = match($variant) {
    'warning' => 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]',
    'accent'  => 'bg-[var(--color-accent-soft)] text-[var(--color-accent)]',
    default   => 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]',
  };
@endphp

<div x-data="{ open: false }" class="inline-block">
  {{-- Trigger: same look as the destructive button it replaces --}}
  <x-button
    type="button"
    :variant="$variant === 'accent' ? 'primary' : 'ghost'"
    :size="$size"
    @click="open = true"
    {{ $attributes->only(['class']) }}
  >
    {{ $slot->isEmpty() ? $triggerLabel : $slot }}
  </x-button>

  {{-- Modal --}}
  <template x-if="open">
    <div
      @keydown.escape.window="open = false"
      class="fixed inset-0 z-50 flex items-center justify-center p-4"
    >
      {{-- Backdrop --}}
      <div
        @click="open = false"
        x-transition.opacity
        class="fixed inset-0 bg-black/50 backdrop-blur-[2px]"
      ></div>

      {{-- Dialog --}}
      <div
        @click.stop
        x-transition.scale.origin.center.95
        class="relative bg-[var(--color-surface)] border border-[var(--color-border)]
               rounded-[var(--radius-lg)] shadow-[var(--shadow-lg)] max-w-md w-full p-6"
        role="dialog" aria-modal="true"
      >
        <div class="flex items-start gap-3 mb-5">
          <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 {{ $iconBg }}">
            <x-icon :name="$icon" class="w-5 h-5" />
          </div>
          <div class="min-w-0 flex-1">
            <h3 class="font-serif text-lg text-[var(--color-ink)] leading-tight">{{ $title }}</h3>
            <p class="text-sm text-[var(--color-ink-muted)] mt-1.5">{{ $message }}</p>
          </div>
        </div>

        <div class="flex justify-end gap-2">
          <x-button type="button" variant="secondary" size="sm" @click="open = false">
            {{ $cancelText }}
          </x-button>
          <x-button type="submit" :variant="$variant === 'accent' ? 'primary' : $variant" size="sm">
            {{ $confirmText }}
          </x-button>
        </div>
      </div>
    </div>
  </template>
</div>
