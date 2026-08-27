<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ __('auth.tfa.title') }} · Temhirt by Easymaz</title>
  {{-- Auth-flow page: functional, not rankable. noindex,follow keeps it
       out of the index (Google was clustering these near-identical shells
       and picking its own canonical) while still following the links out
       to the pages that should rank. --}}
  <meta name="robots" content="noindex,follow">
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-md">
      <div class="text-center mb-8">
        <x-brand class="font-serif text-2xl text-[var(--color-ink)] block" />
      </div>
      <x-card padding="lg">
        <h1 class="font-serif text-2xl text-[var(--color-ink)] mb-1">{{ __('auth.tfa.title') }}</h1>
        <p class="text-sm text-[var(--color-ink-muted)] mb-5">{{ __('auth.tfa.subtitle') }}</p>

        @if (session('error'))
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-md px-3.5 py-2.5 text-sm mb-4">{{ session('error') }}</div>
        @endif

        <form method="POST" action="{{ route('two-factor.challenge') }}" class="space-y-4">
          @csrf
          <x-input name="code"
                   :label="__('auth.tfa.code')"
                   :hint="__('auth.tfa.codeHint')"
                   placeholder="123456"
                   inputmode="numeric"
                   pattern="\d{6}|[a-z0-9]{4}-[a-z0-9]{4}"
                   maxlength="9"
                   autocomplete="one-time-code"
                   required autofocus />
          <x-button type="submit" full>{{ __('auth.tfa.continue') }}</x-button>
        </form>

        <div class="mt-5 pt-5 border-t border-[var(--color-border)] text-sm text-[var(--color-ink-subtle)]">
          {{ __('auth.tfa.recoveryHint') }}
        </div>
      </x-card>
    </div>
  </div>
</body>
</html>
