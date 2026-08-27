@php use App\Services\BillingGate;use App\Support\Seo; @endphp
        <!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  @php
    $pageTitle = __('auth.signup.title').' · Temhirt by Easymaz';
    $pageDescription = __('auth.signup.meta.description', ['cap' => BillingGate::trialMessageAllowance()]);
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
    'url'         => Seo::route('register'),
  ])
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
@include("layouts.partials.guest-lang-toggle")
<div class="min-h-screen flex items-center justify-center p-6">
  <div class="w-full max-w-lg">
    <div class="text-center mb-8">
      <x-brand class="font-serif text-2xl text-[var(--color-ink)] block"/>
    </div>

    <x-card padding="lg">
      <div class="mb-6">
        <h1 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('auth.signup.title') }}</h1>
        <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">
          {{ __('auth.signup.subtitle', ['cap' => BillingGate::trialMessageAllowance()]) }}
        </p>
      </div>

      @if ($errors->any())
        <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30
                      text-[var(--color-danger)] rounded-md px-3.5 py-2.5 text-sm mb-4">
          <ul class="space-y-0.5">@foreach ($errors->all() as $e)
              <li>· {{ $e }}</li>
            @endforeach</ul>
        </div>
      @endif

      <form action="{{ route('register') }}" method="POST" class="space-y-4"
            x-data="{ region: @js(old('region', '')), regionOpen: false, submitting: false }"
            @submit="submitting = true">
        @csrf

        {{-- Labels are deliberately short here: the section heading already
             says "Your school", so "School name / School phone number /
             School license number" repeated the noun three times. The
             example that used to live in the hint text now lives in the
             placeholder, which is where a first-time user looks. Hints
             are reserved for information the field itself can't show —
             why we ask, or what the number is used for. --}}
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('auth.signup.section.school') }}</div>
        <x-input name="school_name" :label="__('auth.signup.field.name')" :placeholder="__('auth.signup.schoolNamePh')"
                 :value="old('school_name')" required/>
        <x-input name="school_phone" :label="__('auth.signup.field.phone')"
                 :placeholder="__('auth.signup.schoolPhonePh')" :value="old('school_phone')"
                 inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
                 :hint="__('auth.signup.schoolPhoneHint')" required/>
        <x-input name="license_number" :label="__('auth.signup.field.license')"
                 :placeholder="__('auth.signup.licensePh')" :value="old('license_number')"
                 :hint="__('auth.signup.licenseNumber.hint')" required/>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          {{-- Unified region dropdown — same Alpine pattern as the
               sidebar class switcher and the import flow. Plain <select>
               felt out of place against the rest of the app. --}}
          <div class="relative" @click.outside="regionOpen = false">
            <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('auth.signup.region') }}</label>
            <input type="hidden" name="region" :value="region">
            {{-- regionLabels carries en→localized so we can show the
                 Amharic label while still submitting the English value
                 (DB stays consistent regardless of UI locale). --}}
            @php
              $regionLabels = collect(\App\Http\Controllers\AuthController::REGIONS)
                ->mapWithKeys(fn ($r) => [$r => __($r)])->all();
            @endphp
            <button type="button" @click="regionOpen = !regionOpen"
                    x-data="{ labels: @js($regionLabels) }"
                    class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                             rounded-[var(--radius-md)] px-3.5 h-12 text-sm hover:border-[var(--color-ink-faint)]
                             focus:border-[var(--color-accent)] focus:outline-none transition-colors">
                <span class="truncate"
                      :class="region ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-faint)]'"
                      x-text="region ? labels[region] : '{{ __('common.choose') }}'"></span>
              <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0"
                   :class="regionOpen && 'rotate-180'"
                   fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
              </svg>
            </button>
            <div x-show="regionOpen"
                 x-transition.scale.origin.top
                 class="absolute z-30 left-0 right-0 mt-1
                          bg-[var(--color-surface)] border border-[var(--color-border)]
                          rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
                 style="display: none">
              @foreach (\App\Http\Controllers\AuthController::REGIONS as $r)
                <button type="button"
                        @click="region = '{{ $r }}'; regionOpen = false"
                        :class="region === '{{ $r }}' ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                        class="w-full flex items-center gap-2 py-3 px-3 rounded-[var(--radius-sm)] text-left">
                    <span class="font-serif text-sm flex-1 truncate"
                          :class="region === '{{ $r }}' ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">
                      {{ __($r) }}
                    </span>
                  <template x-if="region === '{{ $r }}'">
                    <x-icon name="check" class="w-5 h-5 text-[var(--color-accent)] shrink-0"/>
                  </template>
                </button>
              @endforeach
            </div>
          </div>
          <x-city-field :value="old('city', '')"/>
        </div>

        {{-- Street-level: kebele / building / landmark. Region + city
             narrow the verifier to a town; this is what tells them
             which specific compound to find. Optional — some rural
             schools have nothing beyond region+city. --}}
        <x-input name="address" :label="__('auth.signup.field.address')"
                 :placeholder="__('auth.signup.addressPh')"
                 :value="old('address')"/>

        {{-- "Your account", not "Principal": this block is the principal's
             identity AND their sign-in credentials, and the shorter
             labels below ("Full name", "Phone number") only read
             unambiguously under a heading that owns them. --}}
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] pt-2">{{ __('auth.signup.section.account') }}</div>
        <x-input name="principal_name" :label="__('auth.signup.field.fullName')" :placeholder="__('auth.signup.namePh')"
                 :value="old('principal_name')"
                 autocomplete="name" required/>
        <x-input name="principal_phone" :label="__('auth.signup.field.phone')"
                 :placeholder="__('auth.signup.schoolPhonePh')" :value="old('principal_phone')"
                 inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
                 :hint="__('auth.signup.principalPhone.hint')" required/>
        <x-input name="email" type="email" :label="__('auth.signup.field.email')"
                 :placeholder="__('auth.signup.emailPh')" :value="old('email')"
                 autocomplete="email" required/>
        {{-- Placeholder carries the 8-character rule, so the hint that
             said the same thing underneath is gone. --}}
        <x-password name="password" :label="__('auth.signup.field.password')"
                    :placeholder="__('auth.signup.passwordPh')"
                    autocomplete="new-password" minlength="8" required/>

        @if (session('error'))
          <div class="text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)]
                        border border-[var(--color-danger)]/20 rounded-md px-3.5 py-2.5">
            {{ session('error') }}
          </div>
        @endif

        {{-- Loading state covers the visible delay between submit and
             the verify-phone redirect: DB transaction + the synchronous
             admin-notify SMS round-trip (~3-5s on AfroMessage). --}}
        <x-button type="submit" full loading :loadingLabel="__('auth.signup.submitting')">
          {{ __('btn.signUp') }}
        </x-button>

        <p class="text-sm text-[var(--color-ink-subtle)] text-center leading-relaxed">
          {!! __('auth.signup.legalConsent', [
            'terms'   => '<a href="/terms" target="_blank" class="text-[var(--color-accent)] hover:underline">'.__('legal.terms.title').'</a>',
            'privacy' => '<a href="/privacy" target="_blank" class="text-[var(--color-accent)] hover:underline">'.__('legal.privacy.title').'</a>',
          ]) !!}
        </p>
      </form>
    </x-card>

    <p class="font-sans text-sm text-[var(--color-ink-muted)] text-center mt-6">
      {{ __('auth.signup.haveAccount') }}
      <a href="{{ route('login') }}" class="text-[var(--color-accent)] hover:underline font-medium">
        {{ __('btn.signIn') }}
      </a>
    </p>
  </div>
</div>
</body>
</html>
