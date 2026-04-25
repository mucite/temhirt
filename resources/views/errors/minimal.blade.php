{{--
  Shared shell for branded error pages. Each error file (404, 419, 500, 503)
  pushes its own copy via slots: title, code, headline, body, cta.
--}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
  <title>{{ $title ?? __('errors.generic.title') }} · Temhirt</title>
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Lora:wght@500;600&display=swap" rel="stylesheet">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[var(--color-bg)] text-[var(--color-ink)] antialiased">
  <div class="min-h-screen flex items-center justify-center p-6">
    <div class="w-full max-w-md text-center">
      <div class="font-mono text-xs text-[var(--color-ink-subtle)] mb-3">{{ $code ?? '' }}</div>
      <h1 class="font-serif text-3xl text-[var(--color-ink)] leading-tight">
        {{ $headline ?? __('errors.generic.headline') }}
      </h1>
      @isset($body)
        <p class="text-sm text-[var(--color-ink-muted)] mt-3">{{ $body }}</p>
      @endisset
      <div class="mt-6 flex justify-center gap-3 flex-wrap">
        <a href="{{ url('/') }}"
           class="inline-flex items-center gap-1.5 text-sm px-4 py-2
                  bg-[var(--color-accent)] text-white rounded-[var(--radius-md)] hover:opacity-90 transition-opacity">
          {{ __('errors.cta.home') }}
        </a>
      </div>
    </div>
  </div>
</body>
</html>
