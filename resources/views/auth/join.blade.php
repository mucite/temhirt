<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Join {{ $schoolName }} · Temhirt by Easymaz</title>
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
      <div class="text-center mb-8">
        @include("layouts.partials.guest-home-link")
      </div>
      <x-card padding="lg">
        <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.join.title', ['school' => $schoolName]) }}</h1>
        <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('auth.join.helloName', ['name' => $name]) }}</p>

        <form method="POST" action="{{ url('/join/'.$token) }}" class="space-y-4 mt-5">
          @csrf
          <x-input name="email" :label="__('auth.login.email')" :value="$email" disabled />
          <x-input name="phone" :label="__('auth.signup.field.phone')"
                   :placeholder="__('auth.signup.schoolPhonePh')" :value="old('phone')"
                   inputmode="tel" maxlength="16" autocomplete="tel-national"
                   :hint="__('auth.join.phoneHint')" required />
          <x-password name="password" :label="__('auth.reset.newPassword')"
                      autocomplete="new-password" minlength="8"
                      :hint="__('auth.signup.passwordHint')" required />
          @if (session('error'))
            <div class="text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3.5 py-2.5">{{ session('error') }}</div>
          @endif
          <x-button type="submit" full>{{ __('auth.join.activate') }}</x-button>
        </form>
      </x-card>
    </div>
  </div>
</body>
</html>
