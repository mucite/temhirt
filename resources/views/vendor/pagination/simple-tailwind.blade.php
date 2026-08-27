{{--
  Simple paginator (Previous / Next only) — used by ->cursorPaginate()
  and ->simplePaginate(). The shipped Laravel template hard-codes
  Tailwind colour classes (`bg-white dark:bg-gray-800`) that don't
  read this app's design tokens, so the buttons rendered as white-on-
  white in light mode and the wrong slate in dark. This view uses
  the same `--color-surface / --color-border / --color-ink-muted`
  variables every other component (x-button, x-badge, x-card) does,
  so it tracks the user's theme correctly without `dark:` variants.
--}}
@if ($paginator->hasPages())
  @php
    $btn = 'inline-flex items-center justify-center gap-2 h-11 px-5 text-sm font-medium '
        . 'rounded-[var(--radius-md)] transition-colors';
    $active = 'bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-ink)] '
        . 'hover:bg-[var(--color-elevated)] hover:border-[var(--color-ink-faint)]';
    $disabled = 'bg-[var(--color-elevated)] border border-[var(--color-border)] text-[var(--color-ink-faint)] cursor-not-allowed';
  @endphp
  <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}"
       class="flex items-center justify-between gap-2">
    @if ($paginator->onFirstPage())
      <span class="{{ $btn }} {{ $disabled }}">
        ← {!! __('pagination.previous') !!}
      </span>
    @else
      <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $btn }} {{ $active }}">
        ← {!! __('pagination.previous') !!}
      </a>
    @endif

    @if ($paginator->hasMorePages())
      <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $btn }} {{ $active }}">
        {!! __('pagination.next') !!} →
      </a>
    @else
      <span class="{{ $btn }} {{ $disabled }}">
        {!! __('pagination.next') !!} →
      </span>
    @endif
  </nav>
@endif
