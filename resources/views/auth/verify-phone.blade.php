<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ __('auth.verify.title') }} · Temhirt by Easymaz</title>
  {{-- Auth-flow page: functional, not rankable. noindex,follow keeps it
       out of the index (Google was clustering these near-identical shells
       and picking its own canonical) while still following the links out
       to the pages that should rank. --}}
  <meta name="robots" content="noindex,follow">
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-md">
      <div class="text-center mb-8">
        <x-brand class="font-serif text-2xl text-[var(--color-ink)] block" />
      </div>

      <x-card padding="lg">
        <h1 class="font-serif text-2xl text-[var(--color-ink)] mb-1">{{ __('auth.verify.title') }}</h1>
        <p class="text-sm text-[var(--color-ink-muted)] mb-5">
          {{ __('auth.verify.subtitle', ['phone' => $phone ?? '-']) }}
        </p>

        @if (session('toast'))
          <div class="bg-[var(--color-success-bg)] border border-[var(--color-success)]/30 text-[var(--color-success)]
                      rounded-md px-3.5 py-2.5 text-sm mb-4">{{ session('toast') }}</div>
        @endif
        @if (session('error'))
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-md px-3.5 py-2.5 text-sm mb-4">{{ session('error') }}</div>
        @endif

        <form method="POST" action="{{ route('verify.phone.submit') }}" class="space-y-4"
              x-data="{ submitting: false }" @submit="submitting = true">
          @csrf
          <x-input name="code"
                   :label="__('auth.verify.code')"
                   :hint="__('auth.verify.codeHint')"
                   placeholder="123456"
                   inputmode="numeric"
                   pattern="\d{6}"
                   maxlength="6"
                   autocomplete="one-time-code"
                   required autofocus />
          <x-button type="submit" full loading :loadingLabel="__('auth.verify.submitting')">
            {{ __('auth.verify.submit') }}
          </x-button>
        </form>

        <div class="mt-5 pt-5 border-t border-[var(--color-border)] flex items-center justify-between text-sm">
          {{-- Resend fires another OTP SMS — slow third-party leg, so
               disable + spinner the link while the request is in flight. --}}
          <form method="POST" action="{{ route('verify.phone.send') }}"
                x-data="{ resending: false }" @submit="resending = true">
            @csrf
            <button type="submit"
                    x-bind:disabled="resending"
                    class="text-[var(--color-accent)] hover:underline disabled:opacity-60 disabled:cursor-wait">
              <span x-show="!resending">{{ __('auth.verify.resend') }}</span>
              <span x-show="resending" class="inline-flex items-center gap-1.5" style="display:none">
                <x-icon name="spinner" class="w-4 h-4 animate-spin" />
                {{ __('auth.verify.resending') }}
              </span>
            </button>
          </form>
          <form method="POST" action="{{ route('verify.phone.skip') }}">
            @csrf
            <button type="submit" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
              {{ __('auth.verify.skip') }}
            </button>
          </form>
        </div>
      </x-card>

      <p class="text-sm text-[var(--color-ink-subtle)] text-center mt-6">
        {{ __('auth.verify.fineprint') }}
      </p>
    </div>
  </div>
</body>
</html>
