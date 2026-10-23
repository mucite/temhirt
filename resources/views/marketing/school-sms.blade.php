@php
  // Standalone marketing/reference page for the query "school SMS Ethiopia".
  // This URL used to render the signup form; a form has nothing for a search
  // engine to rank, and Google was clustering it with /login as a duplicate
  // shell. The form now lives at /signup and this URL carries real content.
  //
  // Locale is pinned by URL (GuideController), same as the landing page:
  // `/school-sms-ethiopia` is English, `/am/school-sms-ethiopia` Amharic.
  // Each declares the other as its alternate, so a cookie-less crawler
  // gets one stable language per URL and both can rank on their own.
  $isAm        = app()->getLocale() === 'am';
  $urlEn       = \App\Support\Seo::url('/school-sms-ethiopia');
  $urlAm       = \App\Support\Seo::url('/am/school-sms-ethiopia');
  $pageUrl     = $isAm ? $urlAm : $urlEn;
  // Home in the page's own language — the Amharic guide linking to the
  // English landing page sent its internal links (and the breadcrumb)
  // out of the Amharic cluster.
  $homeUrl     = $isAm ? route('home.am') : route('home');
  $homeSeoUrl  = \App\Support\Seo::url($isAm ? '/am' : '/');
  // Short brand suffix: the full "Temhirt by Easymaz" pushed this title
  // to 80 characters, well past where Google truncates (~60), so the
  // brand was cut mid-word and the keyword phrase lost its tail.
  $pageTitle   = __('guide.meta.title').' · '.__('common.appName');
  $description = __('guide.meta.description');
  // See App\Support\PlanCopy — one source for every plan number the
  // public copy quotes, including the per-student figures this page's
  // prose works out from the price.
  $planVars    = \App\Support\PlanCopy::vars();
  $faq         = [1, 2, 3, 4, 5];
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#FFFFFF" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0A0A0A" media="(prefers-color-scheme: dark)">

  {{-- Apply dark mode before paint to avoid flash --}}
  <script>
    (function() {
      var t = localStorage.getItem('tmh-theme') || 'system';
      var dark = t === 'dark' || (t === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
      if (dark) document.documentElement.classList.add('dark');
    })();
  </script>

  <title>{{ $pageTitle }}</title>
  <meta name="description" content="{{ $description }}">
  <meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">
  <link rel="canonical" href="{{ $pageUrl }}">
  <link rel="alternate" hreflang="en" href="{{ $urlEn }}">
  <link rel="alternate" hreflang="am" href="{{ $urlAm }}">
  <link rel="alternate" hreflang="x-default" href="{{ $urlEn }}">
  @include('layouts.partials.social-meta', [
    'title'       => $pageTitle,
    'description' => $description,
    'url'         => $pageUrl,
    'ogType'      => 'article',
  ])
  <link rel="icon" href="{{ brand_icon('/favicon.svg') }}" type="image/svg+xml">
  @vite(['resources/css/app.css', 'resources/js/app.js'])

  @php
    // FAQPage + Article. Built in a @php block because Blade's directive
    // scanner would otherwise hijack the `@context` key — same reason as
    // the landing page's schema block.
    $jsonOpts = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $schemas = [
      [
        '@context' => 'https://schema.org', '@type' => 'FAQPage',
        'mainEntity' => array_map(fn ($i) => [
          '@type' => 'Question', 'name' => __("guide.faq.q{$i}"),
          'acceptedAnswer' => ['@type' => 'Answer', 'text' => __("guide.faq.a{$i}", $planVars)],
        ], $faq),
      ],
      [
        '@context' => 'https://schema.org', '@type' => 'Article',
        'headline' => __('guide.h1'),
        'description' => $description,
        'inLanguage' => app()->getLocale(),
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $pageUrl],
        'author' => ['@type' => 'Organization', 'name' => 'Easymaz'],
        'publisher' => ['@type' => 'Organization', 'name' => 'Easymaz'],
        'about' => 'School-to-parent SMS in Ethiopia',
      ],
      [
        '@context' => 'https://schema.org', '@type' => 'BreadcrumbList',
        'itemListElement' => [
          ['@type' => 'ListItem', 'position' => 1, 'name' => __('guide.backHome'), 'item' => $homeSeoUrl],
          ['@type' => 'ListItem', 'position' => 2, 'name' => __('guide.h1'), 'item' => $pageUrl],
        ],
      ],
    ];
  @endphp
  @foreach ($schemas as $schema)
    <script type="application/ld+json">{!! json_encode($schema, $jsonOpts) !!}</script>
  @endforeach
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <main class="max-w-3xl mx-auto px-6 py-12">
    {{-- Language is pinned by the URL, so the switch is a link to the
         other-language URL (same as the topic pages). The shared cookie
         toggle posted lang=… and bounced back to this same URL, so it
         never switched — and put a CSRF form in a publicly cached page. --}}
    <nav class="flex items-center justify-between gap-4 text-sm">
      <a href="{{ $homeUrl }}" class="text-[var(--color-accent-text)] hover:underline">← {{ __('guide.backHome') }}</a>
      <a href="{{ $isAm ? route('guide.schoolSms') : route('guide.schoolSms.am') }}"
         hreflang="{{ $isAm ? 'en' : 'am' }}" rel="alternate"
         class="px-3 py-2.5 rounded-[var(--radius-sm)] border border-[var(--color-border)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
        {{ $isAm ? 'English' : 'አማርኛ' }}
      </a>
    </nav>

    <header class="mt-6 mb-10">
      <h1 class="font-serif text-3xl sm:text-4xl leading-tight text-[var(--color-ink)]">{{ __('guide.h1') }}</h1>
      <p class="mt-4 text-base leading-relaxed text-[var(--color-ink-muted)]">{{ __('guide.lede') }}</p>
    </header>

    {{-- ── Why SMS ─────────────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s1.title') }}</h2>
      <p class="text-[var(--color-ink)] leading-relaxed mb-4">{{ __('guide.s1.p1') }}</p>
      <p class="text-[var(--color-ink)] leading-relaxed">{{ __('guide.s1.p2') }}</p>

      <h3 class="font-serif text-lg text-[var(--color-ink)] mt-8 mb-3">{{ __('guide.compare.title') }}</h3>
      {{-- Wide table scrolls inside its own box so the page body never
           scrolls sideways on a phone. --}}
      <div class="overflow-x-auto border border-[var(--color-border)] rounded-[var(--radius-md)]">
        <table class="w-full text-sm min-w-[36rem]">
          <thead class="bg-[var(--color-elevated)] text-left">
            <tr>
              @foreach (['channel', 'reach', 'cost', 'proof'] as $col)
                <th class="px-4 py-3 font-medium text-[var(--color-ink-muted)]">{{ __("guide.compare.col.{$col}") }}</th>
              @endforeach
            </tr>
          </thead>
          <tbody>
            @foreach (['sms', 'chat', 'letter', 'call'] as $row)
              <tr class="border-t border-[var(--color-border)] {{ $row === 'sms' ? 'bg-[var(--color-surface)]' : '' }}">
                <td class="px-4 py-3 {{ $row === 'sms' ? 'font-medium text-[var(--color-ink)]' : 'text-[var(--color-ink)]' }}">{{ __("guide.compare.{$row}.channel") }}</td>
                <td class="px-4 py-3 text-[var(--color-ink-muted)]">{{ __("guide.compare.{$row}.reach") }}</td>
                <td class="px-4 py-3 text-[var(--color-ink-muted)]">{{ __("guide.compare.{$row}.cost") }}</td>
                <td class="px-4 py-3 text-[var(--color-ink-muted)]">{{ __("guide.compare.{$row}.proof") }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </section>

    {{-- ── How it travels ──────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s2.title') }}</h2>
      <p class="text-[var(--color-ink)] leading-relaxed mb-4">{{ __('guide.s2.p1') }}</p>
      <p class="text-[var(--color-ink)] leading-relaxed">{{ __('guide.s2.p2') }}</p>

      <div class="mt-6 p-5 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]">
        <div class="font-medium text-[var(--color-ink)] mb-2">{{ __('guide.s2.callout.title') }}</div>
        <p class="text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __('guide.s2.callout.body') }}</p>
      </div>
    </section>

    {{-- ── What to send, when ──────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s3.title') }}</h2>
      <p class="text-[var(--color-ink)] leading-relaxed mb-6">{{ __('guide.s3.intro') }}</p>
      {{-- One parent's day on their own phone, in the order the rules
           below send it: the absence in the morning, a fee reminder
           mid-morning, the grade held to 5 PM, all for the same child. Same texts
           as the landing page previews, which match what the templates send. --}}
      <figure class="mb-8">
        <x-sms-phone clock="5:01" :groups="[
          ['chip' => __('guide.phone.chip1'), 'messages' => [__('landing.preview.sms1')]],
          ['chip' => __('guide.phone.chip2'), 'messages' => [__('landing.preview.sms2')]],
          ['chip' => __('guide.phone.chip3'), 'messages' => [__('landing.demo.gradesSms')]],
        ]" />
        <figcaption class="mt-3 text-sm text-center text-[var(--color-ink-subtle)]">{{ __('guide.phone.caption') }}</figcaption>
      </figure>
      <dl class="space-y-5">
        @foreach ([1, 2, 3, 4, 5] as $i)
          <div class="pl-4 border-l-2 border-[var(--color-border)]">
            <dt class="font-medium text-[var(--color-ink)]">{{ __("guide.s3.i{$i}.title") }}</dt>
            <dd class="mt-1 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("guide.s3.i{$i}.desc") }}</dd>
          </div>
        @endforeach
      </dl>
      <p class="mt-6 text-sm text-[var(--color-ink-subtle)]">{{ __('guide.s3.quiet') }}</p>
    </section>

    {{-- ── Cost ────────────────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s4.title') }}</h2>
      <p class="text-[var(--color-ink)] leading-relaxed mb-4">{{ __('guide.s4.p1', $planVars) }}</p>
      <p class="text-[var(--color-ink)] leading-relaxed">{{ __('guide.s4.p2', $planVars) }}</p>

      <div class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-3">
        @foreach ([1, 2, 3, 4] as $i)
          <div class="p-4 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]">
            <div class="font-serif text-lg text-[var(--color-ink)]">{{ __("guide.s4.stat{$i}.value", $planVars) }}</div>
            <div class="mt-1 text-sm text-[var(--color-ink-muted)]">{{ __("guide.s4.stat{$i}.label", $planVars) }}</div>
          </div>
        @endforeach
      </div>
    </section>

    {{-- ── Launch checklist ────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s5.title') }}</h2>
      <p class="text-[var(--color-ink)] leading-relaxed mb-6">{{ __('guide.s5.intro') }}</p>
      <ol class="space-y-5">
        @foreach ([1, 2, 3, 4, 5, 6] as $i)
          <li class="flex gap-4">
            <span class="shrink-0 w-7 h-7 rounded-full bg-[var(--color-elevated)] border border-[var(--color-border)]
                         text-sm font-medium text-[var(--color-ink-muted)] flex items-center justify-center">{{ $i }}</span>
            <div>
              <div class="font-medium text-[var(--color-ink)]">{{ __("guide.s5.step{$i}.title") }}</div>
              <p class="mt-1 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("guide.s5.step{$i}.desc", $planVars) }}</p>
            </div>
          </li>
        @endforeach
      </ol>
    </section>

    {{-- ── Mistakes ────────────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.s6.title') }}</h2>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        @foreach ([1, 2, 3, 4] as $i)
          <div class="p-4 rounded-[var(--radius-md)] border border-[var(--color-border)]">
            <div class="font-medium text-[var(--color-ink)]">{{ __("guide.s6.i{$i}.title") }}</div>
            <p class="mt-1 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("guide.s6.i{$i}.desc") }}</p>
          </div>
        @endforeach
      </div>
    </section>

    {{-- ── FAQ ─────────────────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.faq.title') }}</h2>
      <div class="divide-y divide-[var(--color-border)] border-t border-b border-[var(--color-border)]">
        @foreach ($faq as $i)
          <details class="group py-4">
            <summary class="cursor-pointer list-none flex items-start justify-between gap-4 text-[var(--color-ink)] font-medium">
              <span>{{ __("guide.faq.q{$i}") }}</span>
              <span class="shrink-0 text-[var(--color-ink-subtle)] transition-transform group-open:rotate-45">+</span>
            </summary>
            <p class="mt-3 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("guide.faq.a{$i}", $planVars) }}</p>
          </details>
        @endforeach
      </div>
    </section>

    {{-- ── CTA ─────────────────────────────────────────────── --}}
    <section class="p-6 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)] text-center">
      <h2 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('guide.cta.title') }}</h2>
      <p class="mt-2 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __('guide.cta.body', $planVars) }}</p>
      <div class="mt-5 flex flex-wrap gap-3 justify-center">
        <a href="{{ route('register') }}"
           class="text-sm font-medium px-4 py-3 rounded-[var(--radius-sm)]
                  bg-[var(--color-ink)] text-[var(--color-bg)] hover:opacity-90 transition-opacity">
          {{ __('landing.hero.cta') }}
        </a>
        <a href="{{ $homeUrl }}"
           class="text-sm px-4 py-3 rounded-[var(--radius-sm)] border border-[var(--color-border)]
                  text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hover:bg-[var(--color-elevated)]">
          {{ __('guide.cta.secondary') }}
        </a>
      </div>
    </section>

    <footer class="mt-10 pt-6 border-t border-[var(--color-border)] flex flex-wrap gap-4 text-sm">
      <a href="{{ $homeUrl }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('guide.backHome') }}</a>
      @foreach (\App\Http\Controllers\TopicController::PAGES as $topicSlug => $topic)
        <a href="{{ $isAm ? route("topic.{$topicSlug}.am") : route("topic.{$topicSlug}") }}"
           class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __("topic.{$topic['key']}.h1") }}</a>
      @endforeach
      <a href="{{ route('legal.terms') }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.terms.title') }}</a>
      <a href="{{ route('legal.privacy') }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.privacy.title') }}</a>
    </footer>
  </main>
</body>
</html>
