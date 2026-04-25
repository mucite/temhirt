@php $current = $uiLang ?? app()->getLocale(); @endphp
<form action="{{ route('lang.set') }}" method="POST" class="fixed top-4 right-4 z-10">
  @csrf
  <input type="hidden" name="lang" value="{{ $current === 'am' ? 'en' : 'am' }}">
  <button type="submit" class="text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] underline-offset-4 hover:underline">
    {{ $current === 'am' ? 'English' : 'አማርኛ' }}
  </button>
</form>