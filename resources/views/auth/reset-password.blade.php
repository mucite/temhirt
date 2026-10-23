<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ __('auth.reset.title') }} · Temhirt by Easymaz</title>
  {{-- Auth-flow page: functional, not rankable. noindex,follow keeps it
       out of the index (Google was clustering these near-identical shells
       and picking its own canonical) while still following the links out
       to the pages that should rank. --}}
  <meta name="robots" content="noindex,follow">
  <link rel="icon" href="{{ brand_icon('/favicon.svg') }}" type="image/svg+xml">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6 pt-20 sm:pt-6">
    <div class="w-full max-w-md">
      <div class="text-center mb-10">
        @include("layouts.partials.guest-home-link")
      </div>

      <x-card padding="lg">
        <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.reset.title') }}</h1>
        <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('auth.reset.codeBody') }}</p>

        <form method="POST" action="{{ url('/reset-password') }}" class="space-y-4 mt-6">
          @csrf
          <x-input name="email" type="email" :label="__('auth.login.email')"
                   :value="old('email', $email)" placeholder="you@school.et" required />
          <x-input name="code" :label="__('auth.reset.code')"
                   :hint="__('auth.reset.codeHint')"
                   placeholder="ABCD1234"
                   maxlength="8" autocomplete="one-time-code"
                   class="font-serif tracking-[0.18em] uppercase" required />
          {{-- No show/hide eye on the reset flow: typing the password
               twice (new + confirm) already verifies typing, and a
               toggle on a fresh-from-SMS reset adds shoulder-surfing
               risk on shared screens. The server returns a clear error
               if the two fields don't match. --}}
          <x-input type="password" name="new_password" :label="__('auth.reset.newPassword')"
                   autocomplete="new-password" minlength="8"
                   :hint="__('auth.signup.passwordHint')" required />
          <x-input type="password" name="new_password_confirmation" :label="__('auth.reset.confirm')"
                   autocomplete="new-password" minlength="8" required />

          @if (session('error'))
            <div class="text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3.5 py-2.5">{{ session('error') }}</div>
          @endif
          @if (session('toast'))
            <div class="text-sm text-[var(--color-success)] bg-[var(--color-success-bg)] border border-[var(--color-success)]/20 rounded-md px-3.5 py-2.5">{{ session('toast') }}</div>
          @endif

          <x-button type="submit" full>{{ __('auth.reset.cta') }}</x-button>
        </form>

        <div class="text-center mt-4">
          <a href="{{ route('password.request') }}" class="text-sm text-[var(--color-ink-subtle)] hover:text-[var(--color-accent-text)] hover:underline">
            {{ __('auth.reset.requestNew') }}
          </a>
        </div>
      </x-card>

      <p class="font-sans text-sm text-[var(--color-ink-muted)] text-center mt-6">
        <a href="{{ route('login') }}" class="text-[var(--color-accent-text)] hover:underline">← {{ __('btn.signIn') }}</a>
      </p>
    </div>
  </div>
</body>
</html>
