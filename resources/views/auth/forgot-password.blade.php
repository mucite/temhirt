<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Reset your Temhirt password. Enter the email tied to your school account and we'll text a reset code to the phone on file.">
  <title>{{ __('auth.forgot.title') }} · Temhirt by Easymaz</title>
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
        <div class="mb-6">
          <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.forgot.title') }}</h1>
          <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">{{ __('auth.forgot.subtitle') }}</p>
        </div>
        <form method="POST" action="{{ url('/forgot-password') }}" class="space-y-4"
              x-data="{ submitting: false }" @submit="submitting = true">
          @csrf
          <x-input name="email" type="email" :label="__('auth.login.email')" placeholder="you@school.et" required />
          @if (session('toast'))
            <div class="text-sm text-[var(--color-success)] bg-[var(--color-success-bg)] border border-[var(--color-success)]/20 rounded-md px-3.5 py-2.5">
              {{ session('toast') }}
            </div>
          @endif
          <x-button type="submit" full loading :loadingLabel="__('auth.forgot.submitting')">
            {{ __('btn.send') }}
          </x-button>
        </form>
      </x-card>
      <p class="font-sans text-sm text-[var(--color-ink-muted)] text-center mt-6">
        <a href="{{ route('login') }}" class="text-[var(--color-accent-text)] hover:underline">← {{ __('btn.signIn') }}</a>
      </p>
    </div>
  </div>
</body>
</html>
