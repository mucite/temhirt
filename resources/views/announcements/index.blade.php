<x-layouts.app>
<x-slot:title>{{ __('ann.list.title') }}</x-slot:title>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <div class="text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.announcements') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.list.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">
      {{ __('ann.list.count', ['count' => $totalItems]) }}
    </p>
  </div>
  {{-- Compose CTA only for users who can actually compose (principals
       + attendance takers). Hiding it here avoids the previous dead-
       click path where a non-attendance-taker clicked through and
       hit a "you can't do this" gate. --}}
  @if ($canCompose ?? true)
    <x-button :href="route('announcements.create')">
      <x-icon name="plus" class="w-4 h-4" /> {{ __('ann.new') }}
    </x-button>
  @endif
</header>

@if ($items->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      <x-icon name="megaphone" class="w-8 h-8 mx-auto text-[var(--color-ink-faint)] mb-3" />
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('ann.list.empty.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)] mb-4">
        {{ ($canCompose ?? true) ? __('ann.list.empty.desc') : __('ann.list.empty.descNoCompose') }}
      </p>
      @if ($canCompose ?? true)
        <x-button :href="route('announcements.create')">{{ __('ann.new') }}</x-button>
      @endif
    </div>
  </x-card>
@else
  <div class="space-y-2">
    @foreach ($items as $a)
      @php
        // Per-status counts for this announcement's per-recipient SMS rows.
        // Empty for very old announcements that pre-date scheduled-status,
        // OR brand-new ones whose worker hasn't claimed yet — handle both
        // gracefully with ?? 0 fallbacks.
        $stats = $deliveryStats[$a->id] ?? collect();
        $byStatus = $stats->mapWithKeys(fn ($r) => [$r->status => (int) $r->c]);
        $delivered = ($byStatus['delivered'] ?? 0) + ($byStatus['sent'] ?? 0);
        $scheduled = $byStatus['scheduled'] ?? 0;
        $cancelled = $byStatus['cancelled'] ?? 0;
        // 'pending' = row inserted but the gateway transition hasn't
        // landed yet. Pre-fix it wasn't bucketed at all, so an
        // announcement mid-flight (rows inserted, gateway round-trip
        // in progress) read as "no rows" and rendered the legacy
        // "Pending delivery" badge — confusing in the rare case
        // where the worker process crashed mid-send and rows really
        // were stuck pending. Now it gets its own count so the
        // principal can tell "queued + worker hasn't started" apart
        // from "worker started, gateway in flight".
        $pending = $byStatus['pending'] ?? 0;
        // Expired = the freshness-window subset of skipped. Pull it out
        // of the broader skipped bucket so the principal sees it as a
        // distinct outcome (the platform held the SMS past relevance
        // and gave up) — different decision from cooldown / cap skips.
        $expired = (int) ($expiredCounts[$a->id] ?? 0);
        $otherSkipped = max(0, ($byStatus['skipped'] ?? 0) - $expired);
        $failed = ($byStatus['failed'] ?? 0) + $otherSkipped;
        $canCancelBulk = $scheduled > 0 && ($me->isPrincipal() || $a->created_by === $me->id);
        $canFollowUp = $expired > 0 && ($me->isPrincipal() || $a->created_by === $me->id);
        // Delivery record download: same people as cancel, and only once
        // there are SMS rows to put in it (they are pruned after the
        // retention window, so an old announcement has nothing to export).
        $canDownloadRecord = ($me->isPrincipal() || $a->created_by === $me->id)
            && $delivered + $scheduled + $cancelled + $expired + $failed + $pending > 0;
      @endphp
      <x-card>
        <div class="flex items-start justify-between gap-3 mb-1">
          <div class="font-serif text-base text-[var(--color-ink)]">{{ $a->title }}</div>
          <x-badge>{{ __("ann.type.{$a->type}") }}</x-badge>
        </div>
        <div class="text-sm text-[var(--color-ink-muted)] whitespace-pre-line">{{ $a->body }}</div>

        {{-- Honest delivery breakdown — replaces the old single
             "notified :count parents" badge that read off the
             compose-time sent_count regardless of what actually
             happened to each recipient SMS. Only render counts that
             are non-zero so a fully-delivered announcement reads
             clean: just "✓ 30 delivered".  --}}
        <div class="flex items-center gap-2 mt-3 text-sm flex-wrap">
          @if ($delivered > 0)
            <x-badge variant="success">{{ __('ann.list.delivered', ['count' => $delivered]) }}</x-badge>
          @endif
          @if ($scheduled > 0)
            <x-badge variant="accent">{{ __('ann.list.scheduled', ['count' => $scheduled]) }}</x-badge>
          @endif
          @if ($cancelled > 0)
            <x-badge variant="neutral">{{ __('ann.list.cancelled', ['count' => $cancelled]) }}</x-badge>
          @endif
          @if ($expired > 0)
            <a href="{{ route('sms-log') }}?related={{ $a->id }}&reason=expired"
               class="inline-flex items-center"
               title="{{ __('ann.list.expiredHelp') }}">
              <x-badge variant="warning">{{ __('ann.list.expired', ['count' => $expired]) }}</x-badge>
            </a>
          @endif
          @if ($failed > 0)
            <x-badge variant="danger">{{ __('ann.list.failed', ['count' => $failed]) }}</x-badge>
          @endif
          @if ($pending > 0)
            {{-- Worker has inserted rows but the gateway round-trip
                 hasn't completed yet — typical lifetime is seconds.
                 If this badge sticks for >1 min the worker is wedged
                 (queue restart needed); the principal can click into
                 the SMS log to confirm. --}}
            <a href="{{ route('sms-log') }}?type=announce&related={{ $a->id }}"
               class="inline-flex items-center">
              <x-badge variant="warning">{{ __('ann.list.sendingNow', ['count' => $pending]) }}</x-badge>
            </a>
          @endif
          @if ($delivered + $scheduled + $cancelled + $expired + $failed + $pending === 0)
            {{-- No SmsMessage rows at all. Two real cases:
                   - The broadcast job hasn't been processed yet (queue
                     worker / schedule:work not draining). Common in
                     local dev without cron, AND a real production
                     symptom if the host's cron breaks.
                   - Legacy announcements created before the per-recipient
                     SmsMessage rows were tracked.
                 Either way, "X parents notified" lies — sent_count is
                 the compose-time intent, not the delivery outcome.
                 Show "Pending delivery" instead, with the warning
                 variant to nudge the principal to investigate. --}}
            <a href="{{ route('sms-log') }}?type=announce&related={{ $a->id }}"
               class="inline-flex items-center"
               title="{{ __('ann.list.pendingDeliveryHelp') }}">
              <x-badge variant="warning">{{ __('ann.list.pendingDelivery', ['count' => $a->sent_count]) }}</x-badge>
            </a>
          @endif
          <span class="text-[var(--color-ink-subtle)]">·</span>
          <span class="text-[var(--color-ink-subtle)]">{{ ec_date($a->sent_at ?? $a->created_at, 'date_time') }}</span>
          @if ($canCancelBulk)
            <span class="text-[var(--color-ink-subtle)]">·</span>
            <form method="POST" action="{{ route('announcements.cancelScheduled', $a->id) }}" class="inline">
              @csrf
              <x-confirm
                :title="__('ann.cancelScheduled.title')"
                :message="__('ann.cancelScheduled.message', ['count' => $scheduled])"
                :confirmText="__('ann.cancelScheduled.confirm')"
                :cancelText="__('log.cancel.keep')"
                size="sm"
                variant="warning"
                icon="alert"
              >{{ __('ann.cancelScheduled.trigger', ['count' => $scheduled]) }}</x-confirm>
            </form>
          @endif
          @if ($canFollowUp)
            <span class="text-[var(--color-ink-subtle)]">·</span>
            <a href="{{ route('announcements.create') }}?follow_up={{ $a->id }}"
               class="text-[var(--color-accent-text)] hover:underline">
              {{ __('ann.list.followUpCta', ['count' => $expired]) }} →
            </a>
          @endif
          <a href="{{ route('sms-log') }}?type=announce&related={{ $a->id }}"
             class="ml-auto text-[var(--color-accent-text)] hover:underline">
            {{ __('ann.list.viewLog') }} →
          </a>
        </div>
        @if ($canDownloadRecord)
          <div class="mt-3 pt-3 border-t border-[var(--color-border-soft)] flex items-center gap-3 flex-wrap">
            <x-button variant="secondary" size="sm" :href="route('announcements.deliveryRecord', $a->id)">
              <x-icon name="download" class="w-4 h-4" />
              {{ __('ann.record.download') }}
            </x-button>
            <span class="text-xs text-[var(--color-ink-subtle)]">
              {{ __('ann.record.keepUntil', ['date' => ec_date(($a->sent_at ?? $a->created_at)->copy()->addDays((int) config('services.sms.retention_days', 90)), 'long')]) }}
            </span>
          </div>
        @endif
      </x-card>
    @endforeach
  </div>

  @if ($items->hasPages())
    <div class="mt-6">
      {{ $items->links() }}
    </div>
  @endif
@endif
</x-layouts.app>
