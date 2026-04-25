<x-layouts.app>
<x-slot:title>{{ __('set.section.school') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.school') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.school') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.school.desc') }}</p>
</header>

<x-card padding="lg">
  <form method="POST" action="{{ route('settings.school') }}" class="space-y-4">
    @csrf
    <x-input name="name"    :label="__('auth.signup.schoolName')"  :value="$me->school->name" required />
    <x-input name="phone"   :label="__('auth.signup.schoolPhone')" :value="$me->school->phone"
             inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
             :hint="__('common.phoneHint')" required />
    <x-input name="address" :label="__('set.school.address')"      :value="$me->school->address" />

    <div class="flex justify-end">
      <x-button type="submit">{{ __('btn.save') }}</x-button>
    </div>
  </form>
</x-card>

{{-- SMS sender: read-only. Set by platform staff after operator approval. --}}
@php
  $customSender   = $me->school->effectiveSmsSender();
  $platformSender = config('services.afro.sender', 'Temhirt');
  $supportEmail   = config('services.support.email');
  $supportPhone   = config('services.support.phone');
  // Strip everything but digits and the leading + for the tel: link.
  $supportPhoneTel = preg_replace('/[^\d+]/', '', $supportPhone ?? '');
@endphp
<x-card padding="lg" class="mt-4">
  <div class="flex items-start justify-between gap-3 mb-3 flex-wrap">
    <div>
      <div class="font-serif text-base text-[var(--color-ink)]">{{ __('set.school.sms.title') }}</div>
      <div class="text-xs text-[var(--color-ink-muted)] mt-1">{{ __('set.school.sms.desc') }}</div>
    </div>
    @if ($customSender)
      <x-badge variant="success">{{ __('set.school.sms.badge.custom') }}</x-badge>
    @else
      <x-badge>{{ __('set.school.sms.badge.platform') }}</x-badge>
    @endif
  </div>

  <div class="bg-[var(--color-elevated)] border border-[var(--color-border)] rounded-[var(--radius-md)] px-4 py-3 flex items-center justify-between gap-3">
    <div class="min-w-0">
      <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">
        {{ __('set.school.sms.activeLabel') }}
      </div>
      <div class="font-mono text-base text-[var(--color-ink)] tabular-nums truncate">
        {{ $customSender ?? $platformSender }}
      </div>
    </div>
    <x-icon name="message" class="w-5 h-5 text-[var(--color-ink-subtle)] shrink-0" />
  </div>

  <p class="text-xs text-[var(--color-ink-muted)] mt-3 leading-relaxed">
    @if ($customSender)
      {{ __('set.school.sms.help.custom', ['sender' => $customSender]) }}
    @else
      {{ __('set.school.sms.help.platform') }}
    @endif
  </p>

  {{-- Contact support — visible call-to-action, two channels --}}
  <div class="mt-4 bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              rounded-[var(--radius-md)] p-4">
    <div class="flex items-start gap-3">
      <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-accent-soft)] text-[var(--color-accent)]
                  flex items-center justify-center shrink-0">
        <x-icon name="message" class="w-4 h-4" />
      </div>
      <div class="min-w-0 flex-1">
        <div class="text-sm font-medium text-[var(--color-ink)]">{{ __('support.contactTitle') }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">{{ __('support.contactDesc') }}</div>

        <div class="flex flex-col sm:flex-row gap-2 mt-3">
          @if ($supportEmail)
            <a href="mailto:{{ $supportEmail }}?subject={{ rawurlencode(__('support.smsSubject')) }}"
               class="inline-flex items-center gap-2 px-3 py-2 rounded-[var(--radius-sm)]
                      bg-[var(--color-surface)] border border-[var(--color-border)]
                      hover:border-[var(--color-accent)] hover:bg-[var(--color-elevated)]
                      text-sm text-[var(--color-ink)] transition-colors">
              <x-icon name="message" class="w-4 h-4 text-[var(--color-accent)]" />
              <span class="font-medium">{{ __('support.email') }}</span>
              <span class="text-[var(--color-ink-muted)] truncate">{{ $supportEmail }}</span>
            </a>
          @endif
          @if ($supportPhone)
            <a href="tel:{{ $supportPhoneTel }}"
               class="inline-flex items-center gap-2 px-3 py-2 rounded-[var(--radius-sm)]
                      bg-[var(--color-surface)] border border-[var(--color-border)]
                      hover:border-[var(--color-accent)] hover:bg-[var(--color-elevated)]
                      text-sm text-[var(--color-ink)] transition-colors">
              <x-icon name="user" class="w-4 h-4 text-[var(--color-accent)]" />
              <span class="font-medium">{{ __('support.phone') }}</span>
              <span class="text-[var(--color-ink-muted)] tabular-nums">{{ $supportPhone }}</span>
            </a>
          @endif
        </div>
      </div>
    </div>
  </div>
</x-card>
</x-layouts.app>
