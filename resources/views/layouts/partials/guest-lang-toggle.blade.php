@php $current = $uiLang ?? app()->getLocale(); @endphp
{{-- Absolute (not fixed) so it scrolls with the page on long auth forms
     instead of floating over inputs on mobile. Pill styling makes it
     readable against any backdrop. --}}
<form action="{{ route('lang.set') }}" method="POST" class="absolute top-4 right-4 z-10">
  @csrf
  <input type="hidden" name="lang" value="{{ $current === 'am' ? 'en' : 'am' }}">
  <button type="submit"
          class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-[var(--radius-sm)]
                 bg-[var(--color-surface)] border border-[var(--color-border)]
                 text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]
                 hover:bg-[var(--color-elevated)] shadow-sm transition-colors">
    <x-icon name="languages" class="w-3.5 h-3.5" />
    {{ $current === 'am' ? 'English' : 'አማርኛ' }}
  </button>
</form>
