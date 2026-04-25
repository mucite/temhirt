<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
  <title>{{ __('auth.reset.title') }} · Temhirt</title>
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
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

      @if (! $result)
        <x-card padding="lg">
          <h1 class="font-serif text-2xl text-[var(--color-ink)]">Link not found</h1>
          <p class="text-sm text-[var(--color-ink-muted)] mt-2">This reset link is invalid.</p>
          <div class="mt-6">
            <a href="{{ route('password.request') }}" class="text-sm text-[var(--color-accent)] hover:underline">Request a new one</a>
          </div>
        </x-card>
      @elseif (isset($result['invalid']))
        <x-card padding="lg">
          <h1 class="font-serif text-2xl text-[var(--color-ink)]">
            {{ $result['invalid'] === 'used' ? 'Link already used' : 'Link expired' }}
          </h1>
          <p class="text-sm text-[var(--color-ink-muted)] mt-2">
            {{ $result['invalid'] === 'used' ? 'This reset link has already been used.' : 'This reset link has expired.' }}
          </p>
          <div class="mt-6">
            <a href="{{ route('password.request') }}" class="text-sm text-[var(--color-accent)] hover:underline">Request a new one</a>
          </div>
        </x-card>
      @else
        <x-card padding="lg">
          <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.reset.title') }}</h1>
          <p class="text-sm text-[var(--color-ink-muted)] mt-2">
            Hello {{ $result['name'] }} <span class="font-mono text-xs">({{ $result['email'] }})</span>.
          </p>

          <form method="POST" action="{{ url('/reset-password') }}" class="space-y-4 mt-6">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <x-input name="new_password" type="password" :label="__('auth.reset.newPassword')" required />
            @if (session('error'))
              <div class="text-xs text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3 py-2">{{ session('error') }}</div>
            @endif
            <x-button type="submit" full>{{ __('btn.save') }}</x-button>
          </form>
        </x-card>
      @endif
    </div>
  </div>
</body>
</html>
