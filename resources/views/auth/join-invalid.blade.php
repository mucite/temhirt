<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>{{ __('auth.join.invalid.title') }}</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter&family=Lora&display=swap" rel="stylesheet">
  @vite(['resources/css/app.css'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)]">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="max-w-sm text-center">
      <div class="font-serif text-2xl text-[var(--color-ink)] mb-2">{{ __('auth.join.invalid.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('auth.join.invalid.desc') }}</p>
    </div>
  </div>
</body>
</html>
