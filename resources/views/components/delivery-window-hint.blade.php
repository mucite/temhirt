@use(App\Services\SmsService)

{{--
  Inline hint that tells the user when SMS will deliver if they save right
  now. Replaces the old yellow "SMS pause today" banner — same information,
  friendlier voice and a non-alarming visual.

  Renders nothing inside the daily send window (06:00–17:30, non-Sunday)
  so on-time saves see a clean form. Outside the window it shows once per
  page, near the form's submit button:

      [🕒]  SMS delivers tomorrow at 06:00 — save now, parents wake up to it.

  Use anywhere a form triggers parent SMS:
      <x-delivery-window-hint />

  No props. The component reads SmsService internally so call sites stay
  one line.
--}}
@if (SmsService::isQuietNow())
  <div class="rounded-[var(--radius-md)] px-3 py-2.5 mb-4 flex items-start gap-2.5 text-sm
              bg-[var(--color-accent-soft)] border border-[var(--color-accent)]/20">
    <x-icon name="clock" class="w-4 h-4 text-[var(--color-accent)] shrink-0 mt-0.5" />
    <div class="flex-1 leading-relaxed">
      <span class="text-[var(--color-ink)] font-medium">{{ __('sms.delivery.label', ['time' => SmsService::nextWindowOpenLabel()]) }}</span>
      <span class="text-[var(--color-ink-muted)]"> — {{ __('sms.delivery.help') }}</span>
    </div>
  </div>
@endif
