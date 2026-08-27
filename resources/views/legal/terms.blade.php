<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  @php
    $pageTitle = __('legal.terms.title').' · '.__('common.appName');
    // Opening paragraph, trimmed to snippet length. The old description was
    // the title again, which is a duplicate Google discards outright.
    $pageDescription = Str::limit(__('legal.terms.intro'), 155);
  @endphp
  <title>{{ $pageTitle }}</title>
  <meta name="description" content="{{ $pageDescription }}">
  {{-- See auth/signup.blade.php for the rationale on route() over url()->current(). --}}
  <link rel="canonical" href="{{ \App\Support\Seo::route('legal.terms') }}">
  @include('layouts.partials.legal-hreflang', ['url' => \App\Support\Seo::route('legal.terms')])
  @include('layouts.partials.social-meta', [
    'title'       => $pageTitle,
    'description' => $pageDescription,
    'url'         => \App\Support\Seo::route('legal.terms'),
    'ogType'      => 'article',
  ])
  @vite(['resources/css/app.css'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <main class="max-w-2xl mx-auto p-6 py-12">
    <a href="/" class="text-sm text-[var(--color-accent)] hover:underline">← {{ __('common.appName') }}</a>
    <header class="mt-6 mb-8">
      <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('legal.terms.title') }}</h1>
      <p class="text-sm text-[var(--color-ink-subtle)] mt-2">{{ __('legal.lastUpdated', ['date' => '2026-04-25']) }}</p>
    </header>

    <article class="prose prose-sm max-w-none text-[var(--color-ink)] space-y-5 leading-relaxed">
      <p>{{ __('legal.terms.intro') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s1.title') }}</h2>
      <p>{{ __('legal.terms.s1.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s2.title') }}</h2>
      <p>{{ __('legal.terms.s2.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s3.title') }}</h2>
      <p>{{ __('legal.terms.s3.body', [
        'price' => number_format((int) config('services.billing.school_price_etb', 19900)),
        'cap' => \App\Services\BillingGate::trialMessageAllowance(),
        'monthly' => number_format(\App\Services\BillingGate::monthlyMessageAllowance()),
        'daily' => number_format(\App\Services\BillingGate::dailyMessageAllowance()),
      ]) }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s4.title') }}</h2>
      <p>{{ __('legal.terms.s4.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s5.title') }}</h2>
      <p>{{ __('legal.terms.s5.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s6.title') }}</h2>
      <p>{{ __('legal.terms.s6.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s7.title') }}</h2>
      <p>{{ __('legal.terms.s7.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.terms.s8.title') }}</h2>
      <p>{{ __('legal.terms.s8.body', ['email' => config('services.support.email'), 'phone' => config('services.support.phone')]) }}</p>
    </article>

    <footer class="mt-10 pt-6 border-t border-[var(--color-border)] flex gap-4 text-sm">
      <a href="/" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.nav.home') }}</a>
      <a href="/privacy" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.privacy.title') }}</a>
      <a href="/dpa" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.dpa.title') }}</a>
    </footer>
  </main>
</body>
</html>
