<x-layouts.app inline-errors>
<x-slot:title>{{ __('ann.confirm.title') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('announcements') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.announcements') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('ann.confirm.title') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.confirm.title') }}</h1>
</header>

@if (session('error'))
  <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
    <div class="text-sm text-[var(--color-danger)]">{{ session('error') }}</div>
  </x-card>
@endif

{{-- Compose summary — what's about to be sent and to whom --}}
<x-card padding="lg" class="mb-4">
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
    <div>
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.type') }}</div>
      <div class="font-serif text-base text-[var(--color-ink)]">{{ __("ann.type.{$draft->type}") }}</div>
    </div>
    <div>
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.audience') }}</div>
      <div class="font-serif text-base text-[var(--color-ink)]">
        @if ($className)
          {{ $className }}
        @else
          {{ __('ann.compose.allParents') }}
        @endif
      </div>
    </div>
    @if (! empty($extra['date']))
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1.5">{{ __('ann.compose.fieldDate') }}</div>
        <div class="font-serif text-base text-[var(--color-ink)]">{{ ec_date($extra['date'], 'long') }}</div>
        @if (! empty($extra['time']))
          <div class="text-sm text-[var(--color-ink-muted)] mt-0.5 tabular-nums">{{ $extra['time'] }}</div>
        @endif
      </div>
    @endif
  </div>
</x-card>

{{-- SMS preview — what every parent actually sees --}}
<x-card padding="lg" class="mb-4">
  <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
    {{ __('ann.confirm.previewLabel') }}
  </div>

  @php
    $amCount = (int) ($byLang['am'] ?? 0);
    $enCount = (int) ($byLang['en'] ?? 0);
  @endphp

  @if ($amCount > 0)
    <div class="mb-4">
      <div class="flex items-center gap-2 text-sm text-[var(--color-ink-muted)] mb-1.5">
        <x-badge>አማርኛ</x-badge>
        <span>{{ __('ann.confirm.toN', ['n' => $amCount]) }}</span>
      </div>
      <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-3 leading-relaxed whitespace-pre-wrap">{{ $previews['am'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">
        {{ __('ann.confirm.charCount', ['count' => mb_strlen($previews['am'])]) }}
      </div>
    </div>
  @endif

  @if ($enCount > 0)
    <div>
      <div class="flex items-center gap-2 text-sm text-[var(--color-ink-muted)] mb-1.5">
        <x-badge>English</x-badge>
        <span>{{ __('ann.confirm.toN', ['n' => $enCount]) }}</span>
      </div>
      <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-3 leading-relaxed whitespace-pre-wrap">{{ $previews['en'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">
        {{ __('ann.confirm.charCount', ['count' => mb_strlen($previews['en'])]) }}
      </div>
    </div>
  @endif

</x-card>

{{-- What happens when you press Send, said once, right above it:
     the delivery-window hint (only outside SMS hours) and the
     can't-recall warning. --}}
<x-delivery-window-hint />
<div class="mb-4 text-sm text-[var(--color-warning)] bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20 rounded-md px-3 py-2">
  {{ __('ann.confirm.warning') }}
</div>

{{-- Phones: Send on top and full width, Discard last. DOM order stays
     discard / edit / send so desktop reads left to right with the
     primary action at the end. --}}
<div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:flex-wrap">
  <form method="POST" action="{{ route('announcements.discard', $draft->id) }}">
    @csrf @method('DELETE')
    <x-button type="submit" variant="ghost" size="lg" class="w-full sm:w-auto">{{ __('ann.confirm.discard') }}</x-button>
  </form>
  <x-button variant="secondary" size="lg" class="w-full sm:w-auto" :href="route('announcements.edit', $draft->id)">
    {{ __('ann.confirm.editAgain') }}
  </x-button>
  {{-- Sending fires one SMS per recipient through AfroMessage — for a
       300-parent class that's the slowest user-blocking call in the
       app. Loader is non-negotiable here. --}}
  <form method="POST" action="{{ route('announcements.send', $draft->id) }}"
        x-data="{ submitting: false }" @submit="submitting = true">
    @csrf
    <x-button type="submit" size="lg" loading class="w-full sm:w-auto"
              :loadingLabel="__('ann.confirm.submitting', ['count' => $recipientCount])">
      <x-icon name="megaphone" class="w-5 h-5" />
      {{ __('ann.confirm.sendNow', ['count' => $recipientCount]) }}
    </x-button>
  </form>
</div>
</x-layouts.app>
