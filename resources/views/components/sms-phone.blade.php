@props([
  // Sender ID as the parent's phone shows it. Alphanumeric sender IDs
  // are at most 11 characters, so keep it short ("BolePrimary").
  'sender' => 'BolePrimary',
  // [['chip' => 'Today · 8:32 AM', 'messages' => ['…', '…']], …]
  // Each group is a date/time chip followed by consecutive incoming SMS.
  'groups' => [],
  // Status-bar clock; match it to the last chip.
  'clock' => '8:32',
])

{{-- Parent's-eye view of an SMS thread, drawn after the Google Messages
     app (the default SMS app on most Android phones in Ethiopia), so the
     preview reads as "this is what lands on the parent's phone" rather
     than as a product mock-up. The colours are the app's, not the site's
     tokens: Material 3 incoming bubble on a white thread, with its dark
     variant. Decorative: the message text is real content, the chrome is
     aria-hidden. --}}
<div {{ $attributes->class('sms-phone mx-auto w-full max-w-[20rem]') }}>
  <div class="sms-phone__frame">
    {{-- Status bar --}}
    <div class="sms-phone__status" aria-hidden="true">
      <span class="tabular-nums">{{ $clock }}</span>
      <span class="flex items-center gap-1">
        <svg viewBox="0 0 16 12" class="w-3.5 h-3"><path fill="currentColor" d="M0 11h2v1H0zm4-3h2v4H4zm4-3h2v7H8zm4-4h2v11h-2z"/></svg>
        <svg viewBox="0 0 24 12" class="w-5 h-3"><rect x="0.5" y="0.5" width="20" height="11" rx="2.5" fill="none" stroke="currentColor"/><rect x="2" y="2" width="13" height="8" rx="1.2" fill="currentColor"/><rect x="21.5" y="4" width="2" height="4" rx="1" fill="currentColor"/></svg>
      </span>
    </div>

    {{-- App bar: back, avatar, sender, actions --}}
    <div class="sms-phone__bar" aria-hidden="true">
      <svg viewBox="0 0 24 24" class="w-5 h-5"><path fill="currentColor" d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20z"/></svg>
      <span class="sms-phone__avatar">{{ mb_substr($sender, 0, 1) }}</span>
      <span class="sms-phone__name">{{ $sender }}</span>
      <svg viewBox="0 0 24 24" class="w-5 h-5 ml-auto"><path fill="currentColor" d="M6.62 10.79a15.05 15.05 0 0 0 6.59 6.59l2.2-2.2a1 1 0 0 1 1.01-.24 11.36 11.36 0 0 0 3.58.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1.02z"/></svg>
      <svg viewBox="0 0 24 24" class="w-5 h-5"><path fill="currentColor" d="M12 8a2 2 0 1 0 0-4 2 2 0 0 0 0 4zm0 2a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm0 6a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/></svg>
    </div>

    {{-- Thread --}}
    <div class="sms-phone__thread">
      @foreach ($groups as $group)
        <div class="sms-phone__chip">{{ $group['chip'] }}</div>
        <div class="sms-phone__group">
          @foreach ($group['messages'] as $i => $text)
            <div class="sms-phone__row">
              {{-- Google Messages shows the avatar beside the last bubble
                   of a run only; earlier bubbles keep its space. --}}
              <span class="sms-phone__avatar sms-phone__avatar--sm {{ $loop->last ? '' : 'invisible' }}" aria-hidden="true">{{ mb_substr($sender, 0, 1) }}</span>
              <p class="sms-phone__bubble {{ $loop->first ? 'is-first' : '' }} {{ $loop->last ? 'is-last' : '' }}">{{ $text }}</p>
            </div>
          @endforeach
        </div>
      @endforeach
    </div>

    {{-- Compose bar: alphanumeric senders can't be replied to, which the
         real app shows the same way, so this stays decorative. --}}
    <div class="sms-phone__compose" aria-hidden="true">
      <span class="sms-phone__plus">+</span>
      <span class="sms-phone__input">Text message</span>
    </div>
  </div>
</div>
