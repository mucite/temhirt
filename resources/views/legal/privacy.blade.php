<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  @php
    $pageTitle = __('legal.privacy.title').' · '.__('common.appName');
    // Opening paragraph, trimmed to snippet length. The old description was
    // the title again, which is a duplicate Google discards outright.
    $pageDescription = Str::limit(__('legal.privacy.intro'), 155);
  @endphp
  <title>{{ $pageTitle }}</title>
  <meta name="description" content="{{ $pageDescription }}">
  {{-- See auth/signup.blade.php for the rationale on route() over url()->current(). --}}
  <link rel="canonical" href="{{ \App\Support\Seo::route('legal.privacy') }}">
  @include('layouts.partials.legal-hreflang', ['url' => \App\Support\Seo::route('legal.privacy')])
  @include('layouts.partials.social-meta', [
    'title'       => $pageTitle,
    'description' => $pageDescription,
    'url'         => \App\Support\Seo::route('legal.privacy'),
    'ogType'      => 'article',
  ])
  @vite(['resources/css/app.css'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  @include("layouts.partials.guest-lang-toggle")
  <main class="max-w-2xl mx-auto p-6 py-12">
    <a href="/" class="text-sm text-[var(--color-accent-text)] hover:underline">← {{ __('common.appName') }}</a>
    <header class="mt-6 mb-8">
      <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('legal.privacy.title') }}</h1>
      <p class="text-sm text-[var(--color-ink-subtle)] mt-2">{{ __('legal.lastUpdated', ['date' => '2026-04-25']) }}</p>
    </header>

    <article class="space-y-5 text-[var(--color-ink)] leading-relaxed">
      <p>{{ __('legal.privacy.intro') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s1.title') }}</h2>
      <p>{{ __('legal.privacy.s1.body') }}</p>
      <ul class="list-disc pl-5 space-y-1.5 text-sm">
        <li>{{ __('legal.privacy.s1.b1') }}</li>
        <li>{{ __('legal.privacy.s1.b2') }}</li>
        <li>{{ __('legal.privacy.s1.b3') }}</li>
        <li>{{ __('legal.privacy.s1.b4') }}</li>
      </ul>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s2.title') }}</h2>
      <p>{{ __('legal.privacy.s2.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s3.title') }}</h2>
      <p>{{ __('legal.privacy.s3.body') }}</p>
      <ul class="list-disc pl-5 space-y-1.5 text-sm">
        <li><strong>AfroMessage</strong>: {{ __('legal.privacy.s3.afromessage') }}</li>
        <li><strong>Chapa</strong>: {{ __('legal.privacy.s3.chapa') }}</li>
      </ul>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s4.title') }}</h2>
      <p>{{ __('legal.privacy.s4.body', ['retention' => config('services.sms.retention_days')]) }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s5.title') }}</h2>
      <p>{{ __('legal.privacy.s5.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s6.title') }}</h2>
      <p>{{ __('legal.privacy.s6.body') }}</p>

      <h2 class="font-serif text-xl text-[var(--color-ink)] mt-6">{{ __('legal.privacy.s7.title') }}</h2>
      <p>{{ __('legal.privacy.s7.body', ['email' => config('services.support.email'), 'phone' => config('services.support.phone')]) }}</p>
    </article>

    <footer class="mt-10 pt-6 border-t border-[var(--color-border)] flex gap-4 text-sm">
      <a href="/" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.nav.home') }}</a>
      <a href="/terms" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.terms.title') }}</a>
      <a href="/dpa" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.dpa.title') }}</a>
    </footer>
  </main>
</body>
</html>
