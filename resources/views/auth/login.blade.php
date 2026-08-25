{{-- Standalone layout — no sidebar --}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#F7F9FC" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0B1220" media="(prefers-color-scheme: dark)">
  @php
    $pageTitle = __('auth.login.title').' · Temhirt by Easymaz';
    $pageDescription = __('auth.login.meta.description');
  @endphp
  <meta name="description" content="{{ $pageDescription }}">
  <title>{{ $pageTitle }}</title>
  {{-- Auth-flow page: functional, not rankable. noindex,follow keeps it
       out of the index (Google was clustering these near-identical shells
       and picking its own canonical) while still following the links out
       to the pages that should rank. --}}
  <meta name="robots" content="noindex,follow">
  @include('layouts.partials.social-meta', [
    'title'       => $pageTitle,
    'description' => $pageDescription,
    'url'         => \App\Support\Seo::route('login'),
  ])
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="apple-touch-icon" href="/icons/icon-192.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="Temhirt">
  <meta name="mobile-web-app-capable" content="yes">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-sm">
      <div class="text-center mb-10">
        <x-brand class="font-serif text-2xl text-[var(--color-ink)] block" />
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

          <x-password name="password" :label="__('auth.login.password')"
                      autocomplete="current-password" required />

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
