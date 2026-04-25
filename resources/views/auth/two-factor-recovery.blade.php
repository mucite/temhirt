<x-layouts.app>
<x-slot:title>{{ __('auth.tfa.recovery.title') }}</x-slot:title>

<header class="mb-6">
  <div class="text-xs uppercase tracking-wider text-[var(--color-success)] mb-2">{{ __('auth.tfa.recovery.eyebrow') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('auth.tfa.recovery.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('auth.tfa.recovery.subtitle') }}</p>
</header>

<x-card padding="lg" class="mb-4 border-[var(--color-warning)]/30 bg-[var(--color-warning-bg)]">
  <div class="flex items-start gap-3">
    <x-icon name="alert" class="w-5 h-5 text-[var(--color-warning)] shrink-0 mt-0.5" />
    <div class="text-sm text-[var(--color-ink)]">{{ __('auth.tfa.recovery.warning') }}</div>
  </div>
</x-card>

<x-card padding="lg" class="mb-4">
  <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 font-mono text-sm">
    @foreach ($codes as $code)
      <div class="bg-[var(--color-elevated)] border border-[var(--color-border)] rounded-md px-3 py-2 text-center select-all tabular-nums">
        {{ $code }}
      </div>
    @endforeach
  </div>
  <div class="text-[11px] text-[var(--color-ink-subtle)] mt-3">{{ __('auth.tfa.recovery.hint') }}</div>
</x-card>

<div class="flex justify-end">
  <x-button :href="route('admin.dashboard')">{{ __('auth.tfa.recovery.continue') }}</x-button>
</div>
</x-layouts.app>
