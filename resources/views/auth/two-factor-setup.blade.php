<x-layouts.app inline-errors>
<x-slot:title>{{ __('auth.tfa.setup.title') }}</x-slot:title>

<header class="mb-6">
  <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('auth.tfa.setup.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('auth.tfa.setup.subtitle') }}</p>
</header>

@if (session('error'))
  <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
    <div class="text-sm text-[var(--color-danger)]">{{ session('error') }}</div>
  </x-card>
@endif

<x-card padding="lg" class="mb-4">
  <ol class="space-y-5">
    <li class="flex gap-4">
      <div class="w-9 h-9 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] flex items-center justify-center font-serif text-sm shrink-0">1</div>
      <div class="flex-1 min-w-0">
        <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('auth.tfa.setup.step1.title') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)]">{{ __('auth.tfa.setup.step1.desc') }}</p>
      </div>
    </li>
    <li class="flex gap-4">
      <div class="w-9 h-9 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] flex items-center justify-center font-serif text-sm shrink-0">2</div>
      <div class="flex-1 min-w-0">
        <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('auth.tfa.setup.step2.title') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)] mb-3">{{ __('auth.tfa.setup.step2.desc') }}</p>
        <div class="flex flex-col sm:flex-row gap-4 items-start">
          <div class="bg-white p-3 rounded-md border border-[var(--color-border)] shrink-0">
            <img src="{{ $qrSrc }}" alt="QR" class="w-40 h-40 block">
          </div>
          <div class="flex-1 min-w-0">
            <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('auth.tfa.setup.manualKey') }}</div>
            <code class="font-mono text-sm text-[var(--color-ink)] break-all bg-[var(--color-elevated)] border border-[var(--color-border)] rounded p-2 block select-all">{{ $secret }}</code>
            <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('auth.tfa.setup.manualKeyHint') }}</div>
          </div>
        </div>
      </div>
    </li>
    <li class="flex gap-4">
      <div class="w-9 h-9 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] flex items-center justify-center font-serif text-sm shrink-0">3</div>
      <div class="flex-1 min-w-0">
        <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('auth.tfa.setup.step3.title') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)] mb-3">{{ __('auth.tfa.setup.step3.desc') }}</p>
        <form method="POST" action="{{ route('admin.security.setup') }}" class="flex gap-2 max-w-sm">
          @csrf
          <input type="text" name="code" required
                 inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code"
                 placeholder="123456"
                 class="flex-1 bg-[var(--color-bg)] border border-[var(--color-border)] rounded-[var(--radius-md)]
                        px-3.5 h-12 text-sm tabular-nums hover:border-[var(--color-ink-faint)]
                        focus:border-[var(--color-accent)] focus:outline-none">
          <x-button type="submit">{{ __('auth.tfa.setup.confirm') }}</x-button>
        </form>
      </div>
    </li>
  </ol>
</x-card>

{{-- Explicit escape hatch — avoids trapping the user if their phone
     is unreachable mid-setup. Logout returns them to /login cleanly. --}}
<div class="mt-4 text-right">
  <form method="POST" action="{{ route('logout') }}" class="inline">
    @csrf
    <button type="submit" class="text-sm text-[var(--color-ink-subtle)] hover:text-[var(--color-ink)] hover:underline">
      {{ __('auth.tfa.setup.signOut') }}
    </button>
  </form>
</div>
</x-layouts.app>
