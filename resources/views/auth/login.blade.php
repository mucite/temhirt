{{-- Standalone layout — no sidebar --}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
  <meta name="theme-color" content="#F7F9FC" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0B1220" media="(prefers-color-scheme: dark)">
  <meta name="description" content="Sign in to Temhirt — the school-parent SMS bridge for Ethiopian schools. Send attendance, grades, and announcements to parents in Amharic or English.">
  <title>{{ __('auth.login.title') }} · Temhirt</title>
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="apple-touch-icon" href="/icons/icon-192.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="Temhirt">
  <meta name="mobile-web-app-capable" content="yes">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Lora:wght@500;600&display=swap" rel="stylesheet">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-sm">
      <div class="text-center mb-10">
        <div class="font-serif text-2xl text-[var(--color-ink)]">{{ __('common.appName') }}</div>
      </div>

      <x-card padding="lg">
        <div class="mb-6">
          <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.login.title') }}</h1>
          <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">{{ __('auth.login.subtitle') }}</p>
        </div>

        <form action="{{ route('login') }}" method="POST" class="space-y-4">
          @csrf

          <div>
            <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">
              {{ __('auth.login.email') }}
            </label>
            <input
              type="email" name="email" required autocomplete="email"
              value="{{ old('email') }}"
              placeholder="you@school.et"
              class="w-full bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3 py-2.5 text-sm
                     placeholder:text-[var(--color-ink-faint)]
                     hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none"
            >
            @error('email')
              <p class="mt-1 text-xs text-[var(--color-danger)]">{{ $message }}</p>
            @enderror
          </div>

          <div>
            <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">
              {{ __('auth.login.password') }}
            </label>
            <input
              type="password" name="password" required autocomplete="current-password"
              class="w-full bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3 py-2.5 text-sm
                     hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none"
            >
            @error('password')
              <p class="mt-1 text-xs text-[var(--color-danger)]">{{ $message }}</p>
            @enderror
          </div>

          @if (session('error'))
            <div class="text-xs text-[var(--color-danger)] bg-[var(--color-danger-bg)]
                        border border-[var(--color-danger)]/20 rounded-md px-3 py-2">
              {{ session('error') }}
            </div>
          @endif

          <x-button type="submit" full size="md">
            {{ __('btn.signIn') }}
          </x-button>

          <div class="text-center">
            <a href="{{ route('password.request') }}"
               class="font-sans text-xs text-[var(--color-ink-subtle)] hover:text-[var(--color-accent)] hover:underline">
              {{ __('auth.login.forgot') }}
            </a>
          </div>
        </form>
      </x-card>

      <p class="font-sans text-sm text-[var(--color-ink-muted)] text-center mt-6">
        {{ __('auth.login.noAccount') }}
        <a href="{{ route('register') }}"
           class="text-[var(--color-accent)] hover:underline font-medium">
          {{ __('btn.signUp') }}
        </a>
      </p>
    </div>
  </div>
</body>
</html>
