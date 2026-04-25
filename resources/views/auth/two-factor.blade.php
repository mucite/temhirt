<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
  <title>{{ __('auth.tfa.title') }} · Temhirt</title>
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Lora:wght@500;600&display=swap" rel="stylesheet">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-md">
      <div class="text-center mb-8">
        <div class="font-serif text-2xl text-[var(--color-ink)]">{{ __('common.appName') }}</div>
      </div>
      <x-card padding="lg">
        <h1 class="font-serif text-2xl text-[var(--color-ink)] mb-1">{{ __('auth.tfa.title') }}</h1>
        <p class="text-sm text-[var(--color-ink-muted)] mb-5">{{ __('auth.tfa.subtitle') }}</p>

        @if (session('error'))
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-md px-3 py-2 text-sm mb-4">{{ session('error') }}</div>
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

        <div class="mt-5 pt-5 border-t border-[var(--color-border)] text-xs text-[var(--color-ink-subtle)]">
          {{ __('auth.tfa.recoveryHint') }}
        </div>
      </x-card>
    </div>
  </div>
</body>
</html>
