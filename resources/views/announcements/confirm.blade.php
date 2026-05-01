<x-layouts.app>
<x-slot:title>{{ __('ann.confirm.title') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('announcements') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.announcements') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('ann.confirm.title') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.confirm.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">
    {{ __('ann.confirm.subtitle') }}
  </p>
</header>

@if (session('error'))
  <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
    <div class="text-sm text-[var(--color-danger)]">{{ session('error') }}</div>
  </x-card>
@endif

<x-delivery-window-hint />

{{-- Compose summary — what's about to be sent and to whom --}}
<x-card padding="lg" class="mb-4">
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
    <div>
      <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.type') }}</div>
      <div class="font-serif text-base text-[var(--color-ink)]">{{ __("ann.type.{$draft->type}") }}</div>
    </div>
    <div>
      <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.audience') }}</div>
      <div class="font-serif text-base text-[var(--color-ink)]">
        @if ($className)
          {{ $className }}
        @else
          {{ __('ann.compose.allParents') }}
        @endif
      </div>
      <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">
        {{ __('ann.confirm.recipientCount', ['count' => $recipientCount]) }}
      </div>
    </div>
    @if (! empty($extra['date']))
      <div>
        <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.fieldDate') }}</div>
        <div class="font-serif text-base text-[var(--color-ink)]">{{ ec_date($extra['date'], 'long') }}</div>
        @if (! empty($extra['time']))
          <div class="text-xs text-[var(--color-ink-muted)] mt-0.5 tabular-nums">{{ $extra['time'] }}</div>
        @endif
      </div>
    @endif
  </div>
</x-card>

{{-- SMS preview — what every parent actually sees --}}
<x-card padding="lg" class="mb-4">
  <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
    {{ __('ann.confirm.previewLabel') }}
  </div>

  @php
    $amCount = (int) ($byLang['am'] ?? 0);
    $enCount = (int) ($byLang['en'] ?? 0);
  @endphp

  @if ($amCount > 0)
    <div class="mb-4">
      <div class="flex items-center gap-2 text-xs text-[var(--color-ink-muted)] mb-1.5">
        <x-badge>አማርኛ</x-badge>
        <span>{{ __('ann.confirm.toN', ['n' => $amCount]) }}</span>
      </div>
      <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-3 leading-relaxed whitespace-pre-wrap">{{ $previews['am'] }}</div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mt-1">
        {{ __('ann.confirm.charCount', ['count' => mb_strlen($previews['am'])]) }}
      </div>
    </div>
  @endif

  @if ($enCount > 0)
    <div>
      <div class="flex items-center gap-2 text-xs text-[var(--color-ink-muted)] mb-1.5">
        <x-badge>English</x-badge>
        <span>{{ __('ann.confirm.toN', ['n' => $enCount]) }}</span>
      </div>
      <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-3 leading-relaxed whitespace-pre-wrap">{{ $previews['en'] }}</div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mt-1">
        {{ __('ann.confirm.charCount', ['count' => mb_strlen($previews['en'])]) }}
      </div>
    </div>
  @endif

  <div class="mt-4 text-xs text-[var(--color-warning)] bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20 rounded-md px-3 py-2">
    {{ __('ann.confirm.warning') }}
  </div>
</x-card>

<div class="flex justify-end gap-2 flex-wrap">
  <form method="POST" action="{{ route('announcements.discard', $draft->id) }}">
    @csrf @method('DELETE')
    <x-button type="submit" variant="ghost">{{ __('ann.confirm.discard') }}</x-button>
  </form>
  <a href="{{ route('announcements.edit', $draft->id) }}"
     class="inline-flex items-center justify-center gap-2 font-medium transition-all
            disabled:cursor-not-allowed disabled:opacity-50 select-none active:scale-[0.98]
            bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-ink)]
            hover:bg-[var(--color-elevated)] hover:border-[var(--color-ink-faint)]
            h-9 px-4 text-sm rounded-[var(--radius-md)]">
    {{ __('ann.confirm.editAgain') }}
  </a>
  {{-- Sending fires one SMS per recipient through AfroMessage — for a
       300-parent class that's the slowest user-blocking call in the
       app. Loader is non-negotiable here. --}}
  <form method="POST" action="{{ route('announcements.send', $draft->id) }}"
        x-data="{ submitting: false }" @submit="submitting = true">
    @csrf
    <x-button type="submit" size="lg" loading
              :loadingLabel="__('ann.confirm.submitting', ['count' => $recipientCount])">
      <x-icon name="megaphone" class="w-4 h-4" />
      {{ __('ann.confirm.sendNow', ['count' => $recipientCount]) }}
    </x-button>
  </form>
</div>
</x-layouts.app>
