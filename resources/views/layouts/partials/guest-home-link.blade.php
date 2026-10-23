{{-- The wordmark on the standalone auth pages doubles as the way back to
     the landing page: they have no nav of their own. Logo mark plus a
     back arrow so it reads as a link, not decoration. --}}
<a href="{{ url('/') }}"
   class="inline-flex items-center gap-2.5 px-2 py-2 text-[var(--color-ink)] hover:opacity-80 transition-opacity">
  <span aria-hidden="true" class="text-base text-[var(--color-ink-subtle)]">←</span>
  <span class="w-8 h-8 flex items-center justify-center font-serif text-lg text-white" style="background: #000">ት</span>
  <x-brand class="font-serif text-2xl" />
</a>
