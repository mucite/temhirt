@php
  // SEO + content. Bilingual via the URL — `/` for English (the default
  // locale) and `/am` for Amharic. Each gets indexed independently by
  // search engines.
  $locale       = app()->getLocale();
  $isAm         = $locale === 'am';
  $title        = __('landing.meta.title');
  // Every plan number the marketing copy quotes — price, allowances,
  // student cap and the per-student figures derived from them — comes
  // from App\Support\PlanCopy so the landing page and the guide page
  // cannot drift apart, and so nothing derived from the price is typed
  // into a translation string. PricingCopyTest fails if any placeholder
  // reaches the HTML unreplaced, or if a stale figure comes back.
  $planVars = \App\Support\PlanCopy::vars();
  $schoolPriceFormatted = $planVars['price'];
  $topupPriceFormatted  = $planVars['topup'];
  $description  = __('landing.meta.description', $planVars);
  // Crawler-facing URLs come from APP_URL via Seo, not from the request —
  // see App\Support\Seo for why the platform deploy domain would otherwise
  // self-canonicalize into a duplicate copy of the site.
  $urlEn        = \App\Support\Seo::url('/');
  $urlAm        = \App\Support\Seo::url('/am');
  $url          = $isAm ? $urlAm : $urlEn;
  $altUrl       = $isAm ? $urlEn : $urlAm;
  $imageUrl     = \App\Support\Seo::url('/og-image.png');
  $supportEmail = config('services.support.email');
  $supportPhone = config('services.support.phone');
@endphp
<!doctype html>
<html lang="{{ $locale }}">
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

  {{-- Core SEO ─────────────────────────────────────────── --}}
  <title>{{ $title }}</title>
  <meta name="description" content="{{ $description }}">
  <meta name="author" content="Temhirt by Easymaz">
  {{-- application-name is the short label browsers use for "Add to Start"
       tiles and PWA chrome — kept short ("Temhirt") so the tile reads at
       a glance on small surfaces. --}}
  <meta name="application-name" content="Temhirt">
  <meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1">
  <link rel="canonical" href="{{ $url }}">
  {{-- Hreflang now points to the actual distinct URLs — Google can crawl
       and rank each language version on its own merits. --}}
  <link rel="alternate" hreflang="am" href="{{ $urlAm }}">
  <link rel="alternate" hreflang="en" href="{{ $urlEn }}">
  <link rel="alternate" hreflang="x-default" href="{{ $urlEn }}">
  {{-- No google-site-verification tag: Search Console is verified by DNS
       TXT record on the domain instead, which covers http/https/www and
       every subdomain rather than this one URL.

       Bing has no DNS method, so its tag is load-bearing and stays. The
       value is tied to the verified property, so it changes when the
       domain does — this one is temhirt.com. Removing it un-verifies the
       site, which costs the Bing/DuckDuckGo/Ecosia index. --}}
  <meta name="msvalidate.01" content="7A8DF2E1DFE283D47DC0786ECE797E92">

  {{-- Open Graph + Twitter ─────────────────────────────── --}}
  @include('layouts.partials.social-meta', [
    'title'       => $title,
    'description' => $description,
    'url'         => $url,
    'ogImage'     => $imageUrl,
  ])

  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="apple-touch-icon" href="/favicon.svg">

  {{-- Fonts (Inter + Lora) are self-hosted via @fontsource and bundled
       into resources/css/app.css. No third-party connection on first
       paint; LCP is now bound by the local CSS, not by Google's CDN. --}}
  {{-- The hero headline is the LCP element and is set in Lora, so fetch
       that face alongside the CSS instead of after it. Amharic headlines
       render in a system Ethiopic font, so /am skips the preload. --}}
  @unless ($isAm)
    <link rel="preload" href="/fonts/barlow-latin-500-normal.woff2" as="font" type="font/woff2" crossorigin>
  @endunless
  @vite(['resources/css/app.css', 'resources/js/app.js'])

  @php
    // Schema.org JSON-LD blobs — built inside a @php block because Blade's
    // @-directive scanner (Laravel 11+ has @context for context vars)
    // would otherwise hijack the `@context` schema key during compilation.
    $jsonOpts = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    $schemas = [
      // SoftwareApplication — the "what is this product" record. Tells
      // Google this is an EducationalApplication priced in ETB for Ethiopia.
      // One offer: the paid School Pass at the live ChapaService price.
      // There is no free trial (a free demo at the school instead), so no
      // price-0 offer either. Surfacing the paid price here lets Google
      // render an "$X" badge on the SERP listing.
      [
        '@context' => 'https://schema.org', '@type' => 'SoftwareApplication',
        'name' => 'Temhirt by Easymaz', 'description' => $description, 'url' => $url,
        'inLanguage' => ['am', 'en'],
        'applicationCategory' => 'EducationalApplication', 'operatingSystem' => 'Web',
        'offers' => [
          ['@type' => 'Offer',
           'name'           => \App\Services\ChapaService::plans()['school']['name'],
           'price'          => (string) \App\Services\ChapaService::plans()['school']['price'],
           'priceCurrency'  => 'ETB',
           'description'    => __('landing.pricing.subtitle'),
           'availability'   => 'https://schema.org/InStock',
           'category'       => 'Subscription',
           // Quarterly billing — call out the cadence so price comparison
           // tools don't mistake it for a monthly fee.
           'eligibleQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitText' => 'school'],
           'priceSpecification' => [
             '@type' => 'UnitPriceSpecification',
             'price' => (string) \App\Services\ChapaService::plans()['school']['price'],
             'priceCurrency' => 'ETB',
             'billingDuration' => 'P3M',
           ],
          ],
        ],
        'audience' => ['@type' => 'EducationalAudience', 'educationalRole' => 'school administrator',
                       'geographicArea' => ['@type' => 'Country', 'name' => 'Ethiopia']],
      ],
      // Organization — the brand entity. url and logo are the same on both
      // locales: Google reads one organization per site, and a url that
      // flips between / and /am reads as two. The logo must be a square
      // raster of at least 112px — the 1200x630 og:image does not qualify.
      [
        '@context' => 'https://schema.org', '@type' => 'Organization',
        'name' => 'Temhirt by Easymaz', 'alternateName' => ['ትምህርት', 'Temhirt'],
        'url' => $urlEn, 'logo' => \App\Support\Seo::url('/icons/icon-512.png'),
        'email' => $supportEmail, 'telephone' => $supportPhone, 'areaServed' => ['ET'],
        'parentOrganization' => ['@type' => 'Organization', 'name' => 'Easymaz'],
      ],
      // FAQPage — Google now shows FAQ rich results only for government and
      // health sites, so this no longer earns a SERP feature. It stays
      // because the Q&A is still read as page content by search and AI
      // answer engines, and costs nothing.
      [
        '@context' => 'https://schema.org', '@type' => 'FAQPage',
        'mainEntity' => collect(range(1, 11))->map(fn ($n) => [
          '@type' => 'Question',
          'name'  => __("landing.faq.q{$n}"),
          'acceptedAnswer' => ['@type' => 'Answer', 'text' => __("landing.faq.a{$n}", $planVars)],
        ])->all(),
      ],
      // WebSite — drives the site name Google shows above the result. It has
      // to name the home page; pointing it at /am (as it used to) told Google
      // the site root was the Amharic page.
      //
      // HowTo and a one-item BreadcrumbList used to follow here. Google
      // retired HowTo rich results in 2023, and a breadcrumb with only the
      // home page in it says nothing the URL doesn't — both removed.
      [
        '@context' => 'https://schema.org', '@type' => 'WebSite',
        'name' => 'Temhirt', 'alternateName' => ['Temhirt by Easymaz', 'ትምህርት'],
        'url' => $urlEn, 'inLanguage' => ['en', 'am'],
        'publisher' => ['@type' => 'Organization', 'name' => 'Temhirt by Easymaz', 'url' => $urlEn],
      ],
    ];
  @endphp

  @foreach ($schemas as $schema)
    <script type="application/ld+json">{!! json_encode($schema, $jsonOpts) !!}</script>
  @endforeach

  <style>
    /* Subtle dot pattern — purely decorative, low-opacity grid that gives
       the hero a faint editorial-paper feel without being noisy. */
    .dot-grid {
      background-image: radial-gradient(circle, var(--color-border) 1px, transparent 1px);
      background-size: 22px 22px;
      background-position: 0 0;
    }
    /* Editorial big-type for the hero. We ramp Lora to almost-poster sizes. */
    .editorial-h1 { font-family: var(--font-serif); line-height: 1.1; letter-spacing: -0.015em; }
    /* Ge'ez glyphs are taller and carry vowel marks above and below the
       base; Latin's tight display leading makes Amharic lines collide. */
    .editorial-h1:lang(am) { line-height: 1.3; letter-spacing: 0; }
    /* SMS bubble — a faux iMessage-style speech for the product preview. */
    .sms-bubble {
      position: relative;
      border-radius: 18px;
      padding: 0.75rem 1rem;
      max-width: 19rem;
      box-shadow: 0 1px 2px rgba(0,0,0,.04), 0 4px 12px rgba(0,0,0,.04);
    }
    .sms-bubble.from-school {
      background: var(--color-accent-soft);
      color: var(--color-accent-text);
      border-bottom-left-radius: 6px;
    }
    .sms-bubble.from-school::before {
      content: '';
      position: absolute;
      bottom: 0; left: -6px;
      width: 16px; height: 16px;
      background: var(--color-accent-soft);
      border-bottom-right-radius: 14px;
      mask: radial-gradient(circle at 100% 0, transparent 16px, black 16px);
      -webkit-mask: radial-gradient(circle at 100% 0, transparent 16px, black 16px);
    }
    /* Vertical timeline rail for the steps section. */
    .step-rail {
      position: relative;
    }
    .step-rail::before {
      content: '';
      position: absolute;
      left: 1.125rem;
      top: 0.5rem;
      bottom: 0.5rem;
      width: 2px;
      background: linear-gradient(to bottom, var(--color-accent), var(--color-border));
      border-radius: 1px;
    }
  </style>
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">

  {{-- ── Top bar ─────────────────────────────────────────── --}}
  <header class="sticky top-0 z-30 backdrop-blur-md bg-[var(--color-bg)]/85 border-b border-[var(--color-border)]/60">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
      <a href="{{ url('/') }}" class="flex items-center gap-2.5 group">
        <div class="w-8 h-8 rounded-[var(--radius-sm)] flex items-center justify-center
                    font-serif text-lg text-white transition-transform group-hover:scale-105"
             style="background: #000">
          <span class="text-white">ት</span>
        </div>
        {{-- "by Easymaz" drops below sm: at 375px it pushed the nav buttons
             onto two lines. --}}
        <x-brand class="font-serif text-lg text-[var(--color-ink)] whitespace-nowrap [&>span]:hidden sm:[&>span]:inline" />
      </a>
      <nav class="flex items-center gap-1 sm:gap-3 whitespace-nowrap">
        <a href="#features"  class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hidden md:inline px-3 py-2.5">{{ __('landing.nav.features') }}</a>
        <a href="#pricing"   class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hidden md:inline px-3 py-2.5">{{ __('landing.nav.pricing') }}</a>
        <a href="#faq"       class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hidden md:inline px-3 py-2.5">{{ __('landing.nav.faq') }}</a>

        {{-- URL-based language switch — distinct URL per language so each
             gets its own SEO weight. This is a plain link, so it does NOT
             set `tmh_ui_lang`; the auth pages carry their own POST toggle
             (layouts.partials.guest-lang-toggle) for that. --}}
        <a href="{{ $altUrl }}"
           hreflang="{{ $isAm ? 'en' : 'am' }}"
           rel="alternate"
           aria-label="{{ $isAm ? 'Switch to English' : 'ወደ አማርኛ ቀይር' }}"
           class="inline-flex items-center text-sm font-medium text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] px-2.5 sm:px-3 py-2 rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)] border border-[var(--color-border)]/60">
          {{ $isAm ? 'EN' : 'አማ' }}
        </a>

        <a href="{{ route('login') }}"
           class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] px-2.5 sm:px-3.5 py-2.5 rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
          {{ __('btn.signIn') }}
        </a>
        <a href="{{ route('register') }}"
           class="text-sm font-medium px-3 sm:px-4 py-2.5 rounded-[var(--radius-sm)]
                  bg-[var(--color-ink)] text-[var(--color-bg)] hover:opacity-90 transition-opacity">
          {{ __('landing.nav.start') }}
        </a>
      </nav>
    </div>
  </header>

  {{-- ── Hero — bilingual editorial headline + product preview ── --}}
  <section class="relative overflow-hidden">
    <div aria-hidden="true" class="dot-grid absolute inset-0 opacity-30 pointer-events-none"></div>

    <div class="relative max-w-6xl mx-auto px-6 pt-10 pb-16 sm:pt-20 sm:pb-24 grid lg:grid-cols-12 gap-12 items-center">

      {{-- Headline column --}}
      <div class="lg:col-span-7">
        <div class="inline-flex items-center gap-2 text-xs sm:text-sm font-serif uppercase tracking-wider
                    text-[var(--color-ink-subtle)] mb-5">
          <span class="inline-block w-1.5 h-1.5 rounded-full bg-[var(--color-success)]"></span>
          {{ __('landing.hero.eyebrow') }}
        </div>

        {{-- Uppercase, lut.fi style. Ge'ez has no case, so /am is unchanged. --}}
        <h1 class="editorial-h1 uppercase text-4xl sm:text-5xl text-[var(--color-ink)] mb-6 text-balance">
          {{ __('landing.hero.headline.line1') }}
          <span class="text-[var(--color-accent-text)] block">{{ __('landing.hero.headline.line2') }}</span>
        </h1>

        <p class="text-base sm:text-lg text-[var(--color-ink-muted)] max-w-xl leading-relaxed mb-8">
          {{ __('landing.hero.subhead') }}
        </p>

        <div class="flex items-center gap-4 flex-wrap">
          <a href="{{ route('register') }}"
             class="group inline-flex items-center gap-2 px-5 py-3 text-sm font-medium
                    bg-[var(--color-ink)] text-[var(--color-bg)] rounded-[var(--radius-md)]
                    hover:opacity-90 transition-opacity">
            {{ __('landing.hero.cta') }}
            <span class="transition-transform group-hover:translate-x-0.5">→</span>
          </a>
          <a href="#how" class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] underline-offset-4 hover:underline">
            {{ __('landing.hero.secondaryCta') }}
          </a>
        </div>

        <p class="text-sm text-[var(--color-ink-subtle)] mt-5 flex items-start gap-2">
          <span class="text-[var(--color-success)]" aria-hidden="true">✓</span> {{ __('landing.hero.trial') }}
        </p>
      </div>

      {{-- Product-preview column: a faux phone with a real SMS thread --}}
      <div class="lg:col-span-5">
        <div class="relative mx-auto max-w-sm">
          <div class="absolute -inset-4 bg-gradient-to-br from-[var(--color-accent-soft)] to-transparent rounded-[3rem] blur-2xl opacity-60" aria-hidden="true"></div>
          <div class="relative bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[2rem] shadow-[var(--shadow-lg)] p-5 sm:p-6">
            <div class="flex items-center justify-between text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
              <span>{{ __('landing.preview.from', ['name' => 'BOLE PRIMARY']) }}</span>
              <span class="tabular-nums">{{ __('landing.preview.time') }}</span>
            </div>

            <div class="space-y-3">
              <div class="sms-bubble from-school text-sm leading-relaxed">
                {{ __('landing.preview.sms1') }}
              </div>
              <div class="sms-bubble from-school text-sm leading-relaxed">
                {{ __('landing.preview.sms2') }}
              </div>
            </div>

            <div class="mt-5 pt-4 border-t border-[var(--color-border)] flex items-center justify-between text-sm text-[var(--color-ink-subtle)]">
              <span>{{ __('landing.preview.sent') }}</span>
              <span class="flex items-center gap-1.5"><span class="inline-block w-1.5 h-1.5 rounded-full bg-[var(--color-success)]"></span> {{ __('landing.preview.delivered') }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  {{-- ── Trust strip — quiet, single line ───────────────────
       A grid, not flex-wrap. With `justify-around` + `flex-wrap` the
       four items only stayed on one line while their text happened to
       fit: at 1440px the fourth wrapped and `justify-around` centred it
       alone under the other three, which read as a layout bug. A grid
       fixes the column count, so the breakpoints are 2-up then 4-up and
       nothing can orphan regardless of how long a translation runs. --}}
  <section class="border-y border-[var(--color-border)] bg-[var(--color-elevated)]/50">
    <div class="max-w-5xl mx-auto px-6 py-7 grid grid-cols-2 md:grid-cols-4 gap-x-6 gap-y-6 text-center">
      @foreach ([
        ['stat' => __('landing.trust.amharic.stat'),  'desc' => __('landing.trust.amharic.desc')],
        ['stat' => __('landing.trust.noapp.stat'),    'desc' => __('landing.trust.noapp.desc')],
        ['stat' => __('landing.trust.pay.stat'),      'desc' => __('landing.trust.pay.desc')],
        ['stat' => __('landing.trust.ethio.stat'),    'desc' => __('landing.trust.ethio.desc')],
      ] as $t)
        <div>
          <div class="font-serif text-base text-[var(--color-ink)]">{{ $t['stat'] }}</div>
          <div class="text-sm text-[var(--color-ink-muted)] mt-0.5 leading-tight text-balance">{{ $t['desc'] }}</div>
        </div>
      @endforeach
    </div>
  </section>

  {{-- ── Features — three deep-dives, alternating layout ──── --}}
  <section id="features" class="max-w-6xl mx-auto px-6 py-16 sm:py-24">
    <div class="max-w-2xl mb-16">
      <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('landing.features.eyebrow') }}
      </div>
      <h2 class="font-serif text-3xl sm:text-4xl text-[var(--color-ink)] leading-tight">{{ __('landing.features.title') }}</h2>
      <p class="text-[var(--color-ink-muted)] text-lg mt-4 leading-relaxed">{{ __('landing.features.subtitle') }}</p>
      {{-- In-body links to the reference pages. Footer links alone pass
           little weight; a link in the section that is about the topic,
           with the page's own title as anchor, is what tells a crawler
           which page answers which query. --}}
      <a href="{{ $isAm ? route('topic.school-management-system-ethiopia.am') : route('topic.school-management-system-ethiopia') }}"
         class="inline-block mt-4 text-sm text-[var(--color-accent-text)] hover:underline">{{ __('topic.mgmt.h1') }} →</a>
    </div>

    {{-- Block 1: Attendance --}}
    <div class="grid lg:grid-cols-12 gap-10 items-center mb-24">
      <div class="lg:col-span-5">
        <div class="inline-flex w-11 h-11 rounded-[var(--radius-md)] bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] items-center justify-center mb-4">
          <x-icon name="check" class="w-5 h-5" />
        </div>
        <h3 class="font-serif text-2xl text-[var(--color-ink)] mb-3">{{ __('landing.feat.attendance.title') }}</h3>
        <p class="text-[var(--color-ink-muted)] leading-relaxed">{{ __('landing.feat.attendance.desc') }}</p>
        <a href="{{ $isAm ? route('topic.student-attendance-system-ethiopia.am') : route('topic.student-attendance-system-ethiopia') }}"
           class="inline-block mt-3 text-sm text-[var(--color-accent-text)] hover:underline">{{ __('topic.att.h1') }} →</a>
      </div>
      <div class="lg:col-span-7">
        <div class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-5 shadow-sm">
          <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
            {{ __('landing.demo.attendance.heading') }}
          </div>
          @foreach ([
            ['name' => 'አቤል በቀለ', 'present' => true],
            ['name' => 'ሩት አለሙ', 'present' => false],
            ['name' => 'ዳንኤል ከበደ', 'present' => true],
            ['name' => 'ሃና በቀለ', 'present' => true],
          ] as $s)
            <div class="flex items-center justify-between py-2 border-b border-[var(--color-border)]/50 last:border-0">
              <div class="font-serif text-sm text-[var(--color-ink)]">{{ $s['name'] }}</div>
              <div class="flex items-center gap-2">
                <span class="text-sm font-medium {{ $s['present'] ? 'text-[var(--color-success)]' : 'text-[var(--color-danger)]' }}">
                  {{ $s['present'] ? __('att.filter.present') : __('att.filter.absent') }}
                </span>
                <div class="relative inline-flex h-8 w-14 items-center rounded-full {{ $s['present'] ? 'bg-[var(--color-success)]' : 'bg-[var(--color-border)]' }}">
                  <span class="inline-block h-6 w-6 rounded-full bg-white shadow-sm transition-transform {{ $s['present'] ? 'translate-x-7' : 'translate-x-1' }}"></span>
                </div>
              </div>
            </div>
          @endforeach
          <div class="mt-3 pt-3 border-t border-[var(--color-border)] text-sm text-[var(--color-ink-muted)] flex items-center gap-1.5">
            <span class="inline-block w-1.5 h-1.5 rounded-full bg-[var(--color-success)]"></span>
            {{ __('landing.demo.attendance.note') }}
          </div>
        </div>
      </div>
    </div>

    {{-- Block 2: Grades — flipped layout --}}
    <div class="grid lg:grid-cols-12 gap-10 items-center mb-24">
      <div class="lg:col-span-7 lg:order-2">
        <div class="inline-flex w-11 h-11 rounded-[var(--radius-md)] bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] items-center justify-center mb-4">
          <x-icon name="award" class="w-5 h-5" />
        </div>
        <h3 class="font-serif text-2xl text-[var(--color-ink)] mb-3">{{ __('landing.feat.grades.title') }}</h3>
        <p class="text-[var(--color-ink-muted)] leading-relaxed">{{ __('landing.feat.grades.desc') }}</p>
      </div>
      <div class="lg:col-span-5 lg:order-1">
        <div class="space-y-3">
          <div class="sms-bubble from-school text-sm leading-relaxed mx-auto">
            {{ __('landing.demo.gradesSms') }}
          </div>
          <div class="text-sm text-center text-[var(--color-ink-subtle)]">
            {{ __('landing.demo.gradesNote') }}
          </div>
        </div>
      </div>
    </div>

    {{-- Block 3: Announcements --}}
    <div class="grid lg:grid-cols-12 gap-10 items-center">
      <div class="lg:col-span-5">
        <div class="inline-flex w-11 h-11 rounded-[var(--radius-md)] bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] items-center justify-center mb-4">
          <x-icon name="megaphone" class="w-5 h-5" />
        </div>
        <h3 class="font-serif text-2xl text-[var(--color-ink)] mb-3">{{ __('landing.feat.announce.title') }}</h3>
        <p class="text-[var(--color-ink-muted)] leading-relaxed">{{ __('landing.feat.announce.desc') }}</p>
      </div>
      <div class="lg:col-span-7">
        <div class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-5 shadow-sm">
          <div class="grid grid-cols-2 gap-3 mb-4">
            <div class="bg-[var(--color-elevated)] rounded-[var(--radius-md)] p-3">
              <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('landing.demo.announce.date') }}</div>
              <div class="font-serif text-base text-[var(--color-ink)]">{{ __('landing.demo.announce.dateValue') }}</div>
            </div>
            <div class="bg-[var(--color-elevated)] rounded-[var(--radius-md)] p-3">
              <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('landing.demo.announce.audience') }}</div>
              <div class="font-serif text-base text-[var(--color-ink)]">{{ __('landing.demo.announce.audienceValue') }}</div>
            </div>
          </div>
          <div class="grid grid-cols-2 gap-3 text-sm">
            <div class="border border-[var(--color-border)] rounded-[var(--radius-sm)] p-2.5">
              <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">አማርኛ</div>
              <div class="text-[var(--color-ink)] leading-relaxed">{{ __('landing.demo.announce.am') }}</div>
            </div>
            <div class="border border-[var(--color-border)] rounded-[var(--radius-sm)] p-2.5">
              <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">English</div>
              <div class="text-[var(--color-ink)] leading-relaxed">{{ __('landing.demo.announce.en') }}</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  {{-- ── Quiet feature row — secondary capabilities ──────────
       Per-parent language used to be a third item here; the trust strip
       and FAQ already say it, so it was dropped. --}}
  <section class="border-y border-[var(--color-border)] bg-[var(--color-elevated)]/30">
    <div class="max-w-3xl mx-auto px-6 py-14 grid sm:grid-cols-2 gap-8">
      @foreach (['fees', 'roster'] as $key)
        <div>
          <div class="font-serif text-lg text-[var(--color-ink)] mb-2">{{ __("landing.feat.{$key}.title") }}</div>
          <p class="text-sm text-[var(--color-ink-muted)] leading-relaxed">{{ __("landing.feat.{$key}.desc") }}</p>
        </div>
      @endforeach
    </div>
  </section>

  {{-- ── How it works — 5-step day-1 timeline ──────────────────
       Five visible steps because that's the actual onboarding shape:
       signup → verify → roster → invite → first SMS. The vertical
       step-rail (the dotted spine + numbered nodes) is a single CSS
       construct so it scales naturally across viewport widths.
       The steps live inside a surface card (same bg-surface + border
       + shadow-sm as the role and pricing cards) so the section reads
       as a defined panel instead of loose text on the page bg. --}}
  <section id="how" class="max-w-3xl mx-auto px-6 py-16 sm:py-24">
    <div class="text-center mb-12">
      <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('landing.how.eyebrow') }}
      </div>
      <h2 class="font-serif text-3xl sm:text-4xl text-[var(--color-ink)] leading-tight">{{ __('landing.how.title') }}</h2>
      <p class="text-[var(--color-ink-muted)] mt-3">{{ __('landing.how.subtitle') }}</p>
    </div>

    <div class="bg-[var(--color-surface)] border border-[var(--color-border)]
                rounded-[var(--radius-lg)] shadow-sm p-8 sm:p-10">
      <ol class="step-rail space-y-8">
        @foreach ([1, 2, 3, 4, 5] as $n)
          <li class="flex gap-6 items-start">
            <div class="relative z-10 flex-shrink-0 w-9 h-9 rounded-full bg-[var(--color-accent)]
                        text-white flex items-center justify-center font-serif font-medium tabular-nums
                        shadow-sm">
              {{ $n }}
            </div>
            <div class="flex-1 pt-1">
              <h3 class="font-serif text-xl text-[var(--color-ink)] mb-1.5">{{ __("landing.how.step{$n}.title") }}</h3>
              <p class="text-[var(--color-ink-muted)] leading-relaxed">{{ __("landing.how.step{$n}.desc", $planVars) }}</p>
            </div>
          </li>
        @endforeach
      </ol>
    </div>
  </section>

  {{-- ── Who does what — three role cards ────────────────────
       Sits between #how (what happens) and #pricing (what it costs).
       Buyers want to know "what will my staff actually have to do?"
       before they get to the price tag — this answers that.
       Cards use the same accent / ink / success palette as the rest
       of the page; we deliberately did NOT introduce a gold/teal
       palette here to keep the visual identity tight. --}}
  <section id="roles" class="max-w-6xl mx-auto px-6 py-16 sm:py-24">
    <div class="text-center max-w-2xl mx-auto mb-12">
      <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('landing.roles.eyebrow') }}
      </div>
      {{-- No subtitle: it restated the three cadence badges below word
           for word. --}}
      <h2 class="font-serif text-3xl sm:text-4xl text-[var(--color-ink)] leading-tight">{{ __('landing.roles.title') }}</h2>
    </div>

    @php
      // Three role cards in lockstep with the pricing-card design
      // language: same p-8 padding, same border-t divider before the
      // bullet block, same plain ✓ glyph, same shadow-sm, same hover
      // border. The cadence sits as a small role-tinted badge in the
      // header — mirrors the "Free demo at your school" badge that sits
      // alongside SCHOOL PASS. Decorative icon backdrops, doubled
      // separators, and the heavier checkmark bubble have been
      // stripped out to match the school-pass restraint. Bullets are
      // titles only: their descriptions restated the five steps above
      // and the feature blocks, so the card is now a quick scan.
      $roles = [
        ['key' => 'principal', 'badge' => 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]'],
        ['key' => 'teachers',  'badge' => 'bg-[var(--color-elevated)] text-[var(--color-ink-muted)]'],
        ['key' => 'parents',   'badge' => 'bg-[var(--color-success-bg)] text-[var(--color-success)]'],
      ];
    @endphp

    <div class="grid md:grid-cols-3 gap-6">
      @foreach ($roles as $role)
        <article class="min-w-0 bg-[var(--color-surface)] border border-[var(--color-border)]
                        rounded-[var(--radius-lg)] p-6 sm:p-8 shadow-sm
                        hover:border-[var(--color-ink-faint)] transition-colors">
          {{-- Header: eyebrow gloss + cadence pill on one row, big
               serif name underneath — same shape as the pricing card's
               (LABEL · BADGE) → big number layout. --}}
          <div class="flex items-baseline justify-between gap-3">
            <div class="font-serif text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] truncate">
              {{ __("landing.roles.{$role['key']}.am") }}
            </div>
            <div class="text-sm uppercase tracking-wider {{ $role['badge'] }} px-2 py-0.5 rounded-full whitespace-nowrap">
              {{ __("landing.roles.{$role['key']}.cadence") }}
            </div>
          </div>
          <div class="font-serif mt-2 mb-6 text-3xl text-[var(--color-ink)] leading-tight">
            {{ __("landing.roles.{$role['key']}.name") }}
          </div>

          <div class="border-t border-[var(--color-border)] pt-5 space-y-3">
            @for ($i = 1; $i <= 3; $i++)
              <div class="flex items-start gap-2.5 text-sm text-[var(--color-ink)]">
                <span class="text-[var(--color-success)] flex-shrink-0 mt-0.5">✓</span>
                <span class="flex-1 min-w-0 font-medium leading-snug">{{ __("landing.roles.{$role['key']}.b{$i}.title") }}</span>
              </div>
            @endfor
          </div>
        </article>
      @endforeach
    </div>
  </section>

  {{-- ── Pricing — single confident card ───────────────────── --}}
  <section id="pricing" class="bg-[var(--color-elevated)]/30 border-y border-[var(--color-border)]">
    <div class="max-w-3xl mx-auto px-6 py-16 sm:py-24 text-center">
      <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('landing.pricing.eyebrow') }}
      </div>
      <h2 class="font-serif text-3xl sm:text-4xl text-[var(--color-ink)] leading-tight mb-4">{{ __('landing.pricing.title') }}</h2>
      <p class="text-[var(--color-ink-muted)] mb-10 max-w-xl mx-auto">{{ __('landing.pricing.subtitle') }}</p>

      <div class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-8 max-w-md mx-auto text-left shadow-sm">
        {{-- Wraps as a unit: on a phone the badge drops under the label
             instead of both breaking mid-phrase. --}}
        <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
          <div class="font-serif text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] whitespace-nowrap">{{ __('landing.pricing.label') }}</div>
          <div class="text-sm uppercase tracking-wider text-[var(--color-success)] bg-[var(--color-success-bg)] px-2 py-0.5 rounded-full whitespace-nowrap">
            {{ __('landing.pricing.badge') }}
          </div>
        </div>
        <div class="font-serif mt-2 mb-6 flex items-baseline gap-2">
          <span class="text-5xl text-[var(--color-ink)] tabular-nums">{{ __('landing.pricing.amount', $planVars) }}</span>
          <span class="text-base text-[var(--color-ink-muted)]">{{ __('landing.pricing.unit') }}</span>
        </div>

        <div class="border-t border-[var(--color-border)] pt-5 space-y-2.5">
          @foreach (['bullet1', 'bullet2', 'bullet3', 'bullet4'] as $b)
            <div class="flex items-start gap-2.5 text-sm text-[var(--color-ink)]">
              <span class="text-[var(--color-success)] flex-shrink-0 mt-0.5">✓</span>
              <span>{{ __("landing.pricing.{$b}", $planVars) }}</span>
            </div>
          @endforeach
        </div>

        <a href="{{ route('register') }}"
           class="mt-7 block text-center px-4 py-3 text-sm font-medium
                  bg-[var(--color-ink)] text-[var(--color-bg)] rounded-[var(--radius-md)]
                  hover:opacity-90 transition-opacity">
          {{ __('landing.pricing.cta') }}
        </a>
        <p class="text-sm text-center text-[var(--color-ink-subtle)] mt-3">{{ __('landing.pricing.fineprint', $planVars) }}</p>
      </div>
    </div>
  </section>

  {{-- ── FAQ ────────────────────────────────────────────────── --}}
  <section id="faq" class="max-w-3xl mx-auto px-6 py-16 sm:py-24">
    <div class="text-center mb-12">
      <div class="text-sm font-serif uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('landing.faq.eyebrow') }}
      </div>
      <h2 class="font-serif text-3xl sm:text-4xl text-[var(--color-ink)]">{{ __('landing.faq.title') }}</h2>
    </div>

    <div class="space-y-3">
      @foreach (range(1, 11) as $n)
        <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] open:bg-[var(--color-elevated)]/50 transition-colors">
          <summary class="cursor-pointer list-none px-5 py-4 flex items-center justify-between gap-4">
            <span class="font-serif text-base text-[var(--color-ink)]">{{ __("landing.faq.q{$n}") }}</span>
            <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
          </summary>
          <div class="px-5 pb-5 -mt-1 text-sm text-[var(--color-ink-muted)] leading-relaxed">
            {{ __("landing.faq.a{$n}", $planVars) }}
          </div>
        </details>
      @endforeach
    </div>

    <div class="text-center mt-10 text-sm text-[var(--color-ink-muted)]">
      {{ __('landing.faq.more') }}
      @if ($supportEmail)
        <a href="mailto:{{ $supportEmail }}" class="text-[var(--color-accent-text)] hover:underline">{{ $supportEmail }}</a>
      @endif
    </div>
  </section>

  {{-- ── Final CTA — full-bleed, quiet ──────────────────────── --}}
  <section class="relative overflow-hidden bg-[var(--color-ink)] text-[var(--color-bg)]">
    <div aria-hidden="true" class="dot-grid absolute inset-0 opacity-10 pointer-events-none"></div>
    <div class="relative max-w-3xl mx-auto px-6 py-20 text-center">
      <h2 class="font-serif text-3xl sm:text-4xl leading-tight mb-4">{{ __('landing.finalCta.title') }}</h2>
      <p class="text-base opacity-75 mb-8 max-w-xl mx-auto">{{ __('landing.finalCta.subtitle', $planVars) }}</p>
      <a href="{{ route('register') }}"
         class="inline-flex items-center gap-2 px-6 py-3 text-sm font-medium
                bg-[var(--color-bg)] text-[var(--color-ink)] rounded-[var(--radius-md)] hover:opacity-90 transition-opacity">
        {{ __('landing.hero.cta') }} →
      </a>
    </div>
  </section>

  {{-- ── Footer ─────────────────────────────────────────────── --}}
  <footer class="border-t border-[var(--color-border)]">
    <div class="max-w-6xl mx-auto px-6 py-10 grid sm:grid-cols-2 gap-6 items-center">
      <div class="flex items-center gap-2.5">
        <div class="w-7 h-7 rounded-[var(--radius-sm)] flex items-center justify-center
                    font-serif text-base text-white" style="background: #000">
          <span class="text-white">ት</span>
        </div>
        <div>
          <x-brand class="font-serif text-sm text-[var(--color-ink)]" />
          <div class="text-sm text-[var(--color-ink-muted)]">{{ __('landing.footer.tagline') }}</div>
        </div>
      </div>

      <div class="flex items-center gap-5 sm:justify-end text-sm text-[var(--color-ink-muted)] flex-wrap">
        {{-- The guide page was reachable only from the sitemap: no page on the
             site linked to it, so it got no internal link equity and Search
             Console ranked it around position 7 on its own. It targets the
             one query the site actually gets impressions for, so it is linked
             from both landing locales with its own title as anchor text —
             each pointing at the guide in the language the reader is already
             reading, so the link never hands a crawler a language switch. --}}
        <a href="{{ $isAm ? route('guide.schoolSms.am') : route('guide.schoolSms') }}"
           class="hover:text-[var(--color-ink)]">{{ __('guide.h1') }}</a>
        @foreach (\App\Http\Controllers\TopicController::PAGES as $topicSlug => $topic)
          <a href="{{ $isAm ? route("topic.{$topicSlug}.am") : route("topic.{$topicSlug}") }}"
             class="hover:text-[var(--color-ink)]">{{ __("topic.{$topic['key']}.h1") }}</a>
        @endforeach
        <a href="/terms" class="hover:text-[var(--color-ink)]">{{ __('legal.terms.title') }}</a>
        <a href="/privacy" class="hover:text-[var(--color-ink)]">{{ __('legal.privacy.title') }}</a>
        <a href="/dpa" class="hover:text-[var(--color-ink)]">{{ __('legal.dpa.title') }}</a>
        @if ($supportEmail)
          <a href="mailto:{{ $supportEmail }}" class="hover:text-[var(--color-ink)]">{{ $supportEmail }}</a>
        @endif
        @if ($supportPhone)
          <a href="tel:{{ preg_replace('/[^\d+]/', '', $supportPhone) }}" class="hover:text-[var(--color-ink)] tabular-nums">{{ $supportPhone }}</a>
        @endif
        <span>© {{ now()->year }} Easymaz</span>
      </div>
    </div>
  </footer>
</body>
</html>
