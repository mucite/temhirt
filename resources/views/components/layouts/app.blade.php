{{-- Authenticated app shell: sidebar + main. Matches the Next.js AppShell 1:1.
     Mobile: sidebar slides in from the left when the hamburger is tapped.
     Desktop (md+): sidebar is sticky on the left, main scrolls on the right.
     Alpine handles only the mobile drawer + the user/class/theme menus.
--}}
@props(['inlineErrors' => false])
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#FFFFFF" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0A0A0A" media="(prefers-color-scheme: dark)">
  <title>{{ $title ?? __('common.appName') }} · Temhirt by Easymaz</title>

  <link rel="icon" href="{{ brand_icon('/favicon.svg') }}" type="image/svg+xml">
  <link rel="manifest" href="/manifest.webmanifest">
  {{-- iOS Safari refuses SVG for apple-touch-icon. PNG mandatory for the
       "Add to Home Screen" badge to render at all. --}}
  <link rel="apple-touch-icon" href="{{ brand_icon('/icons/icon-192.png') }}">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="Temhirt">
  <meta name="mobile-web-app-capable" content="yes">
  {{-- Apply dark class before paint to avoid theme flash --}}
  <script>
    (function() {
      var t = localStorage.getItem('tmh-theme') || 'system';
      var dark = t === 'dark' || (t === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
      if (dark) document.documentElement.classList.add('dark');
    })();
  </script>

  @vite(['resources/css/app.css', 'resources/js/app.js'])

  {{-- Register the PWA service worker. Caching is offline-only — see public/sw.js. --}}
  <script>
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function () {
        navigator.serviceWorker.register('/sw.js').catch(function () { /* ignore */ });
      });
    }
  </script>
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <div
    x-data="{ mobileOpen: false }"
    class="min-h-screen flex"
  >

    {{-- ── Desktop sidebar ── --}}
    <aside class="hidden md:flex sticky top-0 left-0 w-72 h-screen shrink-0
                  bg-[var(--color-surface)] border-r border-[var(--color-border)] flex-col">
      @include('layouts.partials.sidebar')
    </aside>

    {{-- ── Mobile sidebar (slide-in) ── --}}
    <aside
      x-show="mobileOpen"
      x-transition:enter="transition ease-out duration-300"
      x-transition:enter-start="-translate-x-full"
      x-transition:enter-end="translate-x-0"
      x-transition:leave="transition ease-in duration-200"
      x-transition:leave-start="translate-x-0"
      x-transition:leave-end="-translate-x-full"
      class="md:hidden fixed top-0 left-0 z-40 w-72 h-screen
             bg-[var(--color-surface)] border-r border-[var(--color-border)] flex flex-col"
      @click.outside="mobileOpen = false"
      style="display: none"
    >
      @include('layouts.partials.sidebar')
    </aside>

    {{-- backdrop --}}
    <div
      x-show="mobileOpen"
      x-transition.opacity
      class="md:hidden fixed inset-0 bg-black/20 backdrop-blur-[1px] z-30"
      @click="mobileOpen = false"
      style="display: none"
    ></div>

    {{-- ── Main ── --}}
    <main class="flex-1 min-w-0">
      <div class="md:hidden flex items-center gap-3 px-4 py-3
                  bg-[var(--color-surface)] border-b border-[var(--color-border)] sticky top-0 z-20">
        <button
          @click="mobileOpen = true"
          aria-label="{{ __('shell.openMenu') }}"
          class="w-11 h-11 rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]
                 flex items-center justify-center transition-colors"
        >
          {{-- hamburger icon --}}
          <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
          </svg>
        </button>
        <div class="font-serif text-lg">{{ __('common.appName') }}</div>
      </div>

      <div class="p-6 md:p-10 max-w-5xl mx-auto animate-[fade-in_0.2s_ease-out]">
        {{ $slot }}
      </div>
    </main>
  </div>

  {{-- PWA install prompt — Android native banner, iOS hint sheet.
       Self-hides if already installed or dismissed within 14 days. --}}
  <x-install-prompt />

  {{-- Toast region (server-set flash messages) --}}
  @if (session('toast'))
    <div
      x-data="{ shown: true }"
      x-show="shown"
      x-init="setTimeout(() => shown = false, 8000)"
      class="fixed top-4 left-1/2 -translate-x-1/2 z-50
             bg-[var(--color-surface)] border border-[var(--color-border)]
             rounded-[var(--radius-md)] px-5 py-3 text-base text-[var(--color-ink)]
             shadow-[var(--shadow-md)]"
      style="display: none"
    >
      {{ session('toast') }}
    </div>
  @endif

  {{-- Error flash. Controllers redirect back with ->with('error', …) from
       dozens of places; without this region those messages were dropped
       and the page just reloaded. Pages that render the error inline in
       context pass inline-errors to avoid showing it twice. --}}
  @if (session('error') && ! $inlineErrors)
    <div
      x-data="{ shown: true }"
      x-show="shown"
      role="alert"
      class="fixed top-4 left-1/2 -translate-x-1/2 z-50 max-w-[calc(100vw-2rem)]
             bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30
             rounded-[var(--radius-md)] px-5 py-3 text-base text-[var(--color-danger)]
             shadow-[var(--shadow-md)] flex items-start gap-3"
    >
      <span>{{ session('error') }}</span>
      <button type="button" @click="shown = false" class="shrink-0 opacity-70 hover:opacity-100" aria-label="{{ __('btn.dismiss') }}">&times;</button>
    </div>
  @endif
</body>
</html>
