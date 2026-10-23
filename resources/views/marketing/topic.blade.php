@php
  // One view for every TopicController page. $slug is the English URL
  // path, $page its shape (see TopicController::PAGES); copy is read
  // from `topic.{key}.*`. Locale is pinned by URL, same as the guide:
  // `/{slug}` is English, `/am/{slug}` Amharic, each the other's alternate.
  $isAm        = app()->getLocale() === 'am';
  $k           = 'topic.'.$page['key'];
  $urlEn       = \App\Support\Seo::url("/{$slug}");
  $urlAm       = \App\Support\Seo::url("/am/{$slug}");
  $pageUrl     = $isAm ? $urlAm : $urlEn;
  $homeUrl     = $isAm ? route('home.am') : route('home');
  $pageTitle   = __("{$k}.meta.title").' · '.__('common.appName');
  $description = __("{$k}.meta.description");
  $planVars    = \App\Support\PlanCopy::vars();
  $faq         = range(1, $page['faq']);

  // Cross-links to the other reference pages, in the reader's language —
  // a link here must never hand a crawler a language switch.
  $related = collect(\App\Http\Controllers\TopicController::PAGES)
    ->except($slug)
    ->map(fn ($p, $s) => [
      'href'  => $isAm ? route("topic.{$s}.am") : route("topic.{$s}"),
      'label' => __("topic.{$p['key']}.h1"),
    ])
    ->push([
      'href'  => $isAm ? route('guide.schoolSms.am') : route('guide.schoolSms'),
      'label' => __('guide.h1'),
    ]);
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
    // Built in a @php block so Blade's directive scanner can't hijack the
    // `@context` key — same reason as the landing and guide pages.
    $jsonOpts = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $schemas = [
      [
        '@context' => 'https://schema.org', '@type' => 'FAQPage',
        'mainEntity' => array_map(fn ($i) => [
          '@type' => 'Question', 'name' => __("{$k}.faq.q{$i}"),
          'acceptedAnswer' => ['@type' => 'Answer', 'text' => __("{$k}.faq.a{$i}", $planVars)],
        ], $faq),
      ],
      [
        '@context' => 'https://schema.org', '@type' => 'Article',
        'headline' => __("{$k}.h1"),
        'description' => $description,
        'inLanguage' => app()->getLocale(),
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $pageUrl],
        'author' => ['@type' => 'Organization', 'name' => 'Easymaz'],
        'publisher' => ['@type' => 'Organization', 'name' => 'Easymaz'],
      ],
      [
        '@context' => 'https://schema.org', '@type' => 'BreadcrumbList',
        'itemListElement' => [
          ['@type' => 'ListItem', 'position' => 1, 'name' => __('guide.backHome'), 'item' => \App\Support\Seo::url($isAm ? '/am' : '/')],
          ['@type' => 'ListItem', 'position' => 2, 'name' => __("{$k}.h1"), 'item' => $pageUrl],
        ],
      ],
    ];
  @endphp
  @foreach ($schemas as $schema)
    <script type="application/ld+json">{!! json_encode($schema, $jsonOpts) !!}</script>
  @endforeach
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <main class="max-w-3xl mx-auto px-4 sm:px-6 py-10 sm:py-12">
    <nav class="flex items-center justify-between gap-4 text-sm">
      <a href="{{ $homeUrl }}" class="text-[var(--color-accent-text)] hover:underline">← {{ __('guide.backHome') }}</a>
      <a href="{{ $isAm ? route("topic.{$slug}") : route("topic.{$slug}.am") }}"
         hreflang="{{ $isAm ? 'en' : 'am' }}" rel="alternate"
         class="px-3 py-2.5 rounded-[var(--radius-sm)] border border-[var(--color-border)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
        {{ $isAm ? 'English' : 'አማርኛ' }}
      </a>
    </nav>

    <header class="mt-6 mb-10">
      <h1 class="font-serif text-3xl sm:text-4xl leading-tight text-[var(--color-ink)] text-balance">{{ __("{$k}.h1") }}</h1>
      <p class="mt-4 text-base leading-relaxed text-[var(--color-ink-muted)]">{{ __("{$k}.lede", $planVars) }}</p>
    </header>

    @foreach ($page['sections'] as [$s, $kind, $count])
      <section class="mb-12">
        <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __("{$k}.{$s}.title") }}</h2>

        @if ($kind === 'prose')
          @foreach (range(1, $count) as $i)
            <p class="text-[var(--color-ink)] leading-relaxed {{ $i < $count ? 'mb-4' : '' }}">{{ __("{$k}.{$s}.p{$i}", $planVars) }}</p>
          @endforeach

        @elseif ($kind === 'list')
          <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            @foreach (range(1, $count) as $i)
              <div class="p-4 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]">
                <dt class="font-medium text-[var(--color-ink)]">{{ __("{$k}.{$s}.i{$i}.title") }}</dt>
                <dd class="mt-1 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("{$k}.{$s}.i{$i}.desc", $planVars) }}</dd>
              </div>
            @endforeach
          </dl>

        @elseif ($kind === 'steps')
          <ol class="space-y-5">
            @foreach (range(1, $count) as $i)
              <li class="flex gap-4">
                <span class="shrink-0 w-7 h-7 rounded-full bg-[var(--color-elevated)] border border-[var(--color-border)]
                             text-sm font-medium text-[var(--color-ink-muted)] flex items-center justify-center">{{ $i }}</span>
                <div>
                  <div class="font-medium text-[var(--color-ink)]">{{ __("{$k}.{$s}.step{$i}.title") }}</div>
                  <p class="mt-1 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("{$k}.{$s}.step{$i}.desc", $planVars) }}</p>
                </div>
              </li>
            @endforeach
          </ol>
        @endif
      </section>
    @endforeach

    {{-- ── FAQ ─────────────────────────────────────────────── --}}
    <section class="mb-12">
      <h2 class="font-serif text-2xl text-[var(--color-ink)] mb-4">{{ __('guide.faq.title') }}</h2>
      <div class="divide-y divide-[var(--color-border)] border-t border-b border-[var(--color-border)]">
        @foreach ($faq as $i)
          <details class="group py-4">
            <summary class="cursor-pointer list-none flex items-start justify-between gap-4 text-[var(--color-ink)] font-medium">
              <span>{{ __("{$k}.faq.q{$i}") }}</span>
              <span class="shrink-0 text-[var(--color-ink-subtle)] transition-transform group-open:rotate-45">+</span>
            </summary>
            <p class="mt-3 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __("{$k}.faq.a{$i}", $planVars) }}</p>
          </details>
        @endforeach
      </div>
    </section>

    {{-- ── CTA ─────────────────────────────────────────────── --}}
    <section class="p-6 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)] text-center">
      <h2 class="font-serif text-2xl text-[var(--color-ink)]">{{ __('topic.common.cta.title') }}</h2>
      <p class="mt-2 text-sm leading-relaxed text-[var(--color-ink-muted)]">{{ __('topic.common.cta.body', $planVars) }}</p>
      <div class="mt-5 flex flex-wrap gap-3 justify-center">
        <a href="{{ route('register') }}"
           class="text-sm font-medium px-4 py-3 rounded-[var(--radius-sm)]
                  bg-[var(--color-ink)] text-[var(--color-bg)] hover:opacity-90 transition-opacity">
          {{ __('landing.hero.cta') }}
        </a>
        <a href="{{ $homeUrl }}#pricing"
           class="text-sm px-4 py-3 rounded-[var(--radius-sm)] border border-[var(--color-border)]
                  text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hover:bg-[var(--color-elevated)]">
          {{ __('guide.cta.secondary') }}
        </a>
      </div>
    </section>

    {{-- ── Related ─────────────────────────────────────────── --}}
    <section class="mt-10">
      <h2 class="text-sm font-medium text-[var(--color-ink-subtle)] mb-3">{{ __('topic.common.related') }}</h2>
      <ul class="space-y-2">
        @foreach ($related as $r)
          <li><a href="{{ $r['href'] }}" class="text-[var(--color-accent-text)] hover:underline">{{ $r['label'] }}</a></li>
        @endforeach
      </ul>
    </section>

    <footer class="mt-10 pt-6 border-t border-[var(--color-border)] flex flex-wrap gap-4 text-sm">
      <a href="{{ $homeUrl }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('guide.backHome') }}</a>
      <a href="{{ route('legal.terms') }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.terms.title') }}</a>
      <a href="{{ route('legal.privacy') }}" class="text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('legal.privacy.title') }}</a>
    </footer>
  </main>
</body>
</html>
