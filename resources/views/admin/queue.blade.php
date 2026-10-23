<x-layouts.app>
<x-slot:title>{{ __('admin.queue.title') }}</x-slot:title>

{{-- Auto-refresh every 5s. Server-rendered counters refresh in place
     so a stuck queue or rising failure count is visible without
     leaving the dashboard. Pause by clicking the toggle below — the
     'paused' query string suppresses the meta refresh on reload. --}}
@php
  $paused = request()->query('paused') === '1';
@endphp
@unless ($paused)
  <meta http-equiv="refresh" content="5">
@endunless

@php
  // Friendly age formatter: 4s, 12s, 3m, 1h.
  $age = function (?int $sec): string {
    if ($sec === null) return '-';
    if ($sec < 60)   return $sec.'s';
    if ($sec < 3600) return floor($sec / 60).'m';
    return floor($sec / 3600).'h';
  };
@endphp

<header class="mb-8 flex items-start justify-between gap-3 flex-wrap">
  <div>
    <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.queue.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">
      {{ __('admin.queue.subtitle') }}
      <span class="ml-2 text-[var(--color-ink-faint)]">·</span>
      <span class="ml-2 inline-flex items-center gap-1.5">
        <span class="w-1.5 h-1.5 rounded-full {{ $paused ? 'bg-[var(--color-ink-faint)]' : 'bg-[var(--color-success)] animate-pulse' }}"></span>
        @if ($paused)
          <a href="{{ route('admin.queue') }}" class="hover:text-[var(--color-ink)]">{{ __('admin.queue.resume') }}</a>
        @else
          {{ __('admin.queue.live') }}
          <a href="{{ route('admin.queue', ['paused' => 1]) }}" class="ml-1 hover:text-[var(--color-ink)]">{{ __('admin.queue.pause') }}</a>
        @endif
      </span>
    </p>
  </div>
  <div class="flex gap-2">
    <x-button variant="secondary" :href="route('admin.dashboard')">
      {{ __('admin.queue.backToDashboard') }}
    </x-button>
  </div>
</header>

{{-- Top-line totals --}}
<section class="mb-6">
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.totals.pending') }}</div>
        <div class="font-serif text-3xl tabular-nums leading-none {{ $totalPending > 50 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]' }}">{{ number_format($totalPending) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.totals.pendingHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.totals.reserved') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($totalReserved) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.totals.reservedHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.totals.failed') }}</div>
        <div class="font-serif text-3xl tabular-nums leading-none {{ $failedTotal > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($failedTotal) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.totals.failedHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.totals.smsScheduled') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($smsCounts['scheduled'] ?? 0) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.totals.smsScheduledHint') }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- Per-queue breakdown --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.queue.perQueue.title') }}</h2>
  <x-card padding="none">
    @if ($perQueue->isEmpty())
      <div class="p-6 text-center text-sm text-[var(--color-ink-muted)]">
        ✓ {{ __('admin.queue.perQueue.empty') }}
      </div>
    @else
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">
            <tr class="border-b border-[var(--color-border)]">
              <th class="text-left px-5 py-3 font-normal">{{ __('admin.queue.perQueue.queue') }}</th>
              <th class="text-right px-5 py-3 font-normal">{{ __('admin.queue.perQueue.pending') }}</th>
              <th class="text-right px-5 py-3 font-normal">{{ __('admin.queue.perQueue.reserved') }}</th>
              <th class="text-right px-5 py-3 font-normal">{{ __('admin.queue.perQueue.oldest') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($perQueue as $row)
              @php
                $stuck = $row['oldestWaitSec'] !== null && $row['oldestWaitSec'] > 120;
              @endphp
              <tr class="border-b border-[var(--color-border)] last:border-0">
                <td class="px-5 py-3 font-mono text-xs text-[var(--color-ink)]">{{ $row['queue'] }}</td>
                <td class="px-5 py-3 text-right tabular-nums">{{ number_format($row['pending']) }}</td>
                <td class="px-5 py-3 text-right tabular-nums text-[var(--color-ink-muted)]">{{ number_format($row['reserved']) }}</td>
                <td class="px-5 py-3 text-right tabular-nums {{ $stuck ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink-muted)]' }}">{{ $age($row['oldestWaitSec']) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-card>
</section>

{{-- Failed jobs --}}
<section class="mb-6">
  <div class="flex items-center justify-between gap-3 mb-3">
    <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('admin.queue.failed.title') }}</h2>
    @if ($failedTotal > 0)
      <form method="POST" action="{{ route('admin.queue.retry') }}">
        @csrf
        {{-- Retrying replays SMS jobs as of now: a weeks-old absence alert
             would tell a parent their child "did not arrive today". --}}
        <x-confirm
          :message="__('admin.queue.failed.retryAllConfirm')"
          :confirmText="__('admin.queue.failed.retryAll')"
          variant="warning"
        >{{ __('admin.queue.failed.retryAll') }}</x-confirm>
      </form>
    @endif
  </div>
  <x-card padding="none">
    @if ($failedRecent->isEmpty())
      <div class="p-6 text-center text-sm text-[var(--color-ink-muted)]">
        ✓ {{ __('admin.queue.failed.empty') }}
      </div>
    @else
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">
            <tr class="border-b border-[var(--color-border)]">
              <th class="text-left px-5 py-3 font-normal">{{ __('admin.queue.failed.job') }}</th>
              <th class="text-left px-5 py-3 font-normal">{{ __('admin.queue.failed.queue') }}</th>
              <th class="text-left px-5 py-3 font-normal">{{ __('admin.queue.failed.exception') }}</th>
              <th class="text-left px-5 py-3 font-normal">{{ __('admin.queue.failed.when') }}</th>
              <th class="text-right px-5 py-3 font-normal"></th>
            </tr>
          </thead>
          <tbody>
            @foreach ($failedRecent as $row)
              <tr class="border-b border-[var(--color-border)] last:border-0 align-top">
                <td class="px-5 py-3 font-mono text-xs text-[var(--color-ink)] whitespace-nowrap">{{ class_basename($row['job']) }}</td>
                <td class="px-5 py-3 font-mono text-xs text-[var(--color-ink-muted)] whitespace-nowrap">{{ $row['queue'] }}</td>
                <td class="px-5 py-3 text-xs text-[var(--color-danger)] max-w-md break-words">{{ $row['excerpt'] }}</td>
                <td class="px-5 py-3 text-xs text-[var(--color-ink-muted)] whitespace-nowrap">{{ \Carbon\Carbon::parse($row['failedAt'])->diffForHumans() }}</td>
                <td class="px-5 py-3 text-right whitespace-nowrap">
                  <div class="inline-flex gap-1">
                    <form method="POST" action="{{ route('admin.queue.retry') }}" class="inline">
                      @csrf
                      <input type="hidden" name="uuid" value="{{ $row['uuid'] }}">
                      <button type="submit" class="text-xs text-[var(--color-accent-text)] hover:underline">{{ __('admin.queue.failed.retry') }}</button>
                    </form>
                    <span class="text-[var(--color-ink-faint)]">·</span>
                    <form method="POST" action="{{ route('admin.queue.forget') }}" class="inline"
                          onsubmit="return confirm(@js(__('admin.queue.failed.forgetConfirm')));">
                      @csrf
                      <input type="hidden" name="uuid" value="{{ $row['uuid'] }}">
                      <button type="submit" class="text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-danger)] hover:underline">{{ __('admin.queue.failed.forget') }}</button>
                    </form>
                  </div>
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-card>
</section>

{{-- SMS pipeline (separate from job queue) --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.queue.sms.title') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-3 gap-x-6 gap-y-4 mb-4">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.sms.scheduled') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($smsCounts['scheduled'] ?? 0) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.sms.scheduledHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.sms.pending') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($smsCounts['pending'] ?? 0) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.sms.pendingHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.queue.sms.failed') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ ($smsCounts['failed'] ?? 0) > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($smsCounts['failed'] ?? 0) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.queue.sms.failedHint') }}</div>
      </div>
    </div>

    @if ($smsRecentFailed->isNotEmpty())
      <div class="border-t border-[var(--color-border)] pt-3 mt-2">
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.queue.sms.recentFailed') }}</div>
        <div class="space-y-1.5">
          @foreach ($smsRecentFailed as $sms)
            <div class="flex items-baseline gap-3 text-xs">
              <span class="font-mono text-[var(--color-ink)]">{{ $sms->recipient_phone }}</span>
              <span class="text-[var(--color-ink-faint)]">{{ $sms->type }}</span>
              {{-- error_message holds either a translation key (e.g.
                   sms.error.refused, sms.error.invalidPhone) or a literal
                   string. Wrap in __() so keys resolve and literals pass
                   through unchanged. Mirrors sms-log.blade.php:268. --}}
              <span class="text-[var(--color-danger)] truncate" @if ($sms->provider_error) title="{{ $sms->provider_error }}" @endif>{{ $sms->error_message ? __($sms->error_message) : '-' }}</span>
              @if ($sms->provider_error)
                <span class="font-mono text-[var(--color-ink-muted)] truncate">{{ $sms->provider_error }}</span>
              @endif
              <span class="ml-auto text-[var(--color-ink-muted)] whitespace-nowrap">{{ $sms->created_at->diffForHumans() }}</span>
            </div>
          @endforeach
        </div>
      </div>
    @endif
  </x-card>
</section>

</x-layouts.app>