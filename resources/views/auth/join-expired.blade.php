<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>{{ __('auth.join.expired') }}</title><meta name="robots" content="noindex,follow">
  @vite(['resources/css/app.css'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)]">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6 pt-20 sm:pt-6">
    <div class="max-w-sm text-center">
      <div class="font-serif text-2xl text-[var(--color-ink)] mb-2">{{ __('auth.join.expired') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('auth.join.expired.desc', ['date' => ec_date($expiresAt, 'short')]) }}</p>
      <a href="{{ route('login') }}" class="inline-block mt-6 text-sm text-[var(--color-accent-text)] hover:underline">← {{ __('btn.signIn') }}</a>
    </div>
  </div>
</body>
</html>
