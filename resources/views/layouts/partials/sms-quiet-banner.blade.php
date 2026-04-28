@use(App\Services\SmsService)

@if (SmsService::isQuietNow())
  <div class="bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/30
              rounded-[var(--radius-md)] px-4 py-2.5 mb-4 flex items-start gap-2.5 text-sm">
    <x-icon name="alert" class="w-4 h-4 text-[var(--color-warning)] shrink-0 mt-0.5" />
    <div class="text-[var(--color-ink-muted)]">
      <span class="font-medium text-[var(--color-ink)]">{{ __('sms.quiet.title') }}</span>
      — {{ SmsService::quietBannerBody() }}
    </div>
  </div>
@endif
