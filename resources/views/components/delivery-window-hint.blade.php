@use(App\Services\SmsService)

{{--
  Inline hint that tells the user when SMS will deliver if they save right
  now. Replaces the old yellow "SMS pause today" banner — same information,
  friendlier voice and a non-alarming visual.

  Renders nothing inside the daily send window (06:00–21:00, non-Sunday)
  so on-time saves see a clean form. Outside the window it shows once per
  page, near the form's submit button:

      [🕒]  SMS delivers tomorrow at 06:00 — save now, parents wake up to it.

  Use anywhere a form triggers parent SMS:
      <x-delivery-window-hint />

  No props. The component reads SmsService internally so call sites stay
  one line.
--}}
@if (SmsService::isQuietNow())
  <div class="rounded-[var(--radius-md)] px-3 py-2.5 mb-4 flex items-center gap-2.5 text-sm
              bg-[var(--color-accent-soft)] border border-[var(--color-accent)]/20">
    <x-icon name="clock" class="w-5 h-5 text-[var(--color-accent-text)] shrink-0" />
    <span class="text-[var(--color-ink)]">
      {{ __('sms.delivery.label', ['time' => SmsService::nextWindowOpenLabel()]) }}
    </span>
  </div>
@endif
