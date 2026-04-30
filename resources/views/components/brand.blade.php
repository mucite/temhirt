{{-- Wordmark for "Temhirt by Easymaz". Used in every leading-name slot —
     landing top bar + footer, webapp sidebar, auth-page brand row.

     The "by Easymaz" tail uses font-size: 0.6em so it auto-scales to 60%
     of whatever size the parent is rendering at — text-lg in the sidebar,
     text-2xl on auth pages, text-sm in the footer — without per-call-site
     size logic. font-sans + font-normal break out of the surrounding
     font-serif/bold so the company tag reads as a quieter attribution
     rather than continuation of the wordmark.

     Caller passes any wrapper classes via $attributes; the rendered span
     inherits them (font-serif, text-lg, text colour, etc.). --}}
<span {{ $attributes }}>{{ __('common.appName') }}<span class="ml-1 font-sans font-normal text-[var(--color-ink-muted)]" style="font-size: 0.6em">{{ __('landing.footer.byEasymaz') }}</span></span>
