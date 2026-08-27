{{--
  Numbered paginator — used by ->paginate(). Same theming concern as
  simple-tailwind.blade.php: the shipped template hard-codes colours
  that don't follow this app's CSS variables, so buttons rendered
  invisible against the surface background. Token-based here.

  Numbered pages use the accent-soft for the current page and a
  ghost-style hover for others, matching x-button's `secondary` /
  `accent` variant pair.
--}}
@if ($paginator->hasPages())
  @php
    $btn = 'inline-flex items-center justify-center h-11 min-w-11 px-3.5 text-sm font-medium '
        . 'rounded-[var(--radius-md)] transition-colors';
    $idle = 'bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-ink)] '
        . 'hover:bg-[var(--color-elevated)] hover:border-[var(--color-ink-faint)]';
    $current = 'bg-[var(--color-accent-soft)] border border-[var(--color-accent)] text-[var(--color-accent-text)]';
    $disabled = 'bg-[var(--color-elevated)] border border-[var(--color-border)] text-[var(--color-ink-faint)] cursor-not-allowed';
  @endphp
  <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}"
       class="flex items-center justify-between gap-2 flex-wrap">
    {{-- Mobile: prev / next pill --}}
    <div class="flex sm:hidden items-center gap-2 w-full justify-between">
      @if ($paginator->onFirstPage())
        <span class="{{ $btn }} {{ $disabled }}">← {!! __('pagination.previous') !!}</span>
      @else
        <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $btn }} {{ $idle }}">← {!! __('pagination.previous') !!}</a>
      @endif
      @if ($paginator->hasMorePages())
        <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $btn }} {{ $idle }}">{!! __('pagination.next') !!} →</a>
      @else
        <span class="{{ $btn }} {{ $disabled }}">{!! __('pagination.next') !!} →</span>
      @endif
    </div>

    {{-- Desktop: numbered with prev / next --}}
    <div class="hidden sm:flex items-center gap-1 flex-wrap">
      @if ($paginator->onFirstPage())
        <span class="{{ $btn }} {{ $disabled }}" aria-hidden="true">←</span>
      @else
        <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $btn }} {{ $idle }}" aria-label="{!! __('pagination.previous') !!}">←</a>
      @endif

      @foreach ($elements as $element)
        @if (is_string($element))
          <span class="{{ $btn }} {{ $disabled }}">{{ $element }}</span>
        @endif
        @if (is_array($element))
          @foreach ($element as $page => $url)
            @if ($page == $paginator->currentPage())
              <span aria-current="page" class="{{ $btn }} {{ $current }}">{{ $page }}</span>
            @else
              <a href="{{ $url }}" class="{{ $btn }} {{ $idle }}">{{ $page }}</a>
            @endif
          @endforeach
        @endif
      @endforeach

      @if ($paginator->hasMorePages())
        <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $btn }} {{ $idle }}" aria-label="{!! __('pagination.next') !!}">→</a>
      @else
        <span class="{{ $btn }} {{ $disabled }}" aria-hidden="true">→</span>
      @endif
    </div>
  </nav>
@endif
