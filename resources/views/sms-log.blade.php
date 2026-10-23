<x-layouts.app>
<x-slot:title>{{ __('log.title') }}</x-slot:title>

<header class="mb-6">
  <div class="text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.smsLog') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('log.title') }}</h1>
</header>

<x-card padding="lg" class="mb-4">
  <div class="grid grid-cols-2 md:grid-cols-5 gap-6">
    <div>
      <div class="font-serif text-3xl font-medium tabular-nums text-[var(--color-ink)]">{{ array_sum($counts) }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('log.tile.total') }}</div>
    </div>
    <div>
      <div class="font-serif text-3xl font-medium tabular-nums text-[var(--color-success)]">{{ $counts['sent'] + $counts['delivered'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('log.tile.sent') }}</div>
    </div>
    <div>
      <div class="font-serif text-3xl font-medium tabular-nums text-[var(--color-warning)]">{{ $counts['pending'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('log.tile.pending') }}</div>
    </div>
    <div>
      <div class="font-serif text-3xl font-medium tabular-nums text-[var(--color-ink-muted)]">{{ $counts['skipped'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('log.tile.skipped') }}</div>
    </div>
    <div>
      <div class="font-serif text-3xl font-medium tabular-nums text-[var(--color-danger)]">{{ $counts['failed'] }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-1">{{ __('log.tile.failed') }}</div>
    </div>
  </div>
</x-card>

@if ($me->isPrincipal() && ($topSenders->isNotEmpty() || $topRecipients->isNotEmpty()))
  {{-- Audit aggregates this month — visible only to principals so they can
       see at a glance who's sending the most and which parents are getting
       the most. Helps catch a teacher who's misconfigured a flow before
       the SMS bill arrives. --}}
  <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-4">
    <x-card>
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('log.stats.topSenders') }}
      </div>
      @if ($topSenders->isEmpty())
        <div class="text-sm text-[var(--color-ink-subtle)] py-2">{{ __('log.stats.empty') }}</div>
      @else
        <div class="space-y-1.5">
          @foreach ($topSenders as $row)
            <a href="{{ url()->current() }}?sender={{ $row->sent_by }}"
               class="flex items-center justify-between gap-2 px-3 py-2 rounded-[var(--radius-sm)]
                      {{ $senderFilter === $row->sent_by ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]' }}">
              <span class="text-sm text-[var(--color-ink)] truncate">{{ $row->sender->name ?? __('log.sentBySystem') }}</span>
              <span class="font-mono text-sm tabular-nums text-[var(--color-ink-muted)] shrink-0">{{ $row->c }}</span>
            </a>
          @endforeach
        </div>
        @if ($senderFilter)
          <a href="{{ url()->current() }}" class="inline-block mt-3 text-sm text-[var(--color-accent-text)] hover:underline">
            {{ __('log.stats.clearSender') }}
          </a>
        @endif
      @endif
    </x-card>

    <x-card>
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">
        {{ __('log.stats.topRecipients') }}
      </div>
      @if ($topRecipients->isEmpty())
        <div class="text-sm text-[var(--color-ink-subtle)] py-2">{{ __('log.stats.empty') }}</div>
      @else
        <div class="space-y-1.5">
          @foreach ($topRecipients as $row)
            <div class="flex items-center justify-between gap-2 px-2 py-1">
              <div class="min-w-0">
                <div class="text-sm text-[var(--color-ink)] truncate">{{ $row->recipient_name }}</div>
                <div class="font-mono text-sm text-[var(--color-ink-subtle)] truncate">{{ $row->recipient_phone }}</div>
              </div>
              <span class="font-mono text-sm tabular-nums text-[var(--color-ink-muted)] shrink-0">{{ $row->c }}</span>
            </div>
          @endforeach
        </div>
      @endif
    </x-card>
  </div>
@endif

<div class="flex gap-1.5 mb-4 flex-wrap">
  @php
    $chip = function (?string $status, ?string $type, string $label, ?string $reason = null) use ($statusFilter, $typeFilter, $reasonFilter) {
      $params = array_filter([
        'status' => $status,
        'type' => $type,
        'reason' => $reason,
      ]);
      $href = '/sms-log' . ($params ? '?'.http_build_query($params) : '');
      $active = ($status === $statusFilter && $type === $typeFilter && ($reason ?? null) === $reasonFilter);
      return ['href' => $href, 'label' => $label, 'active' => $active];
    };
    $chips = [
      $chip(null, null, __('log.filter.all')),
      $chip('sent', null, __('log.filter.sent')),
      $chip('scheduled', null, __('log.filter.scheduled')),
      $chip('failed', null, __('log.filter.failed')),
      $chip('skipped', null, __('log.filter.skipped')),
      // Freshness-window subset of skipped — distinct UX answer (we
      // held this past its relevance) so it deserves its own chip.
      $chip(null, null, __('log.filter.expired'), 'expired'),
      $chip('cancelled', null, __('log.filter.cancelled')),
      $chip('pending', null, __('log.filter.pending')),
      ['sep' => true],
      $chip(null, 'absent', __('log.filter.absence')),
      $chip(null, 'grade', __('log.filter.grade')),
      $chip(null, 'announce', __('log.filter.announce')),
      $chip(null, 'fee', __('log.filter.fee')),
      $chip(null, 'note', __('log.filter.note')),
      $chip(null, 'welcome', __('log.filter.welcome')),
    ];
  @endphp
  @foreach ($chips as $c)
    @if (isset($c['sep']))
      <span class="px-1 text-[var(--color-ink-faint)]">|</span>
    @else
      <a href="{{ $c['href'] }}"
         class="text-sm px-4 py-2.5 rounded-full border transition-colors
                {{ $c['active']
                  ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]'
                  : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]' }}">
        {{ $c['label'] }}
      </a>
    @endif
  @endforeach
</div>

@if ($studentFilter)
  <div class="mb-3 inline-flex items-center gap-2 text-sm px-4 py-2.5 rounded-full
              bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border border-[var(--color-accent)]">
    {{ __('log.filteredByStudent', ['name' => $studentFilter->name, 'phone' => $studentFilter->parent_phone]) }}
    <a href="{{ route('sms-log') }}" class="font-medium hover:underline">{{ __('btn.clear') }}</a>
  </div>
@elseif ($recipientFilter)
  <div class="mb-3 inline-flex items-center gap-2 text-sm px-4 py-2.5 rounded-full
              bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border border-[var(--color-accent)]">
    {{ __('log.filteredByRecipient', ['phone' => $recipientFilter]) }}
    <a href="{{ route('sms-log') }}" class="font-medium hover:underline">{{ __('btn.clear') }}</a>
  </div>
@endif

@if ($totalMessages > 0)
  {{-- Cursor pagination doesn't expose firstItem/lastItem (those depend
       on knowing the row's index in the full set, which would require
       a COUNT(*) before paginating — defeating the point). Show the
       page size + total instead, which is enough orientation. --}}
  <div class="text-sm text-[var(--color-ink-subtle)] mb-3">
    {{ __('log.showingPage', [
      'count' => $messages->count(),
      'total' => $totalMessages,
    ]) }}
  </div>
@endif

@if ($messages->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      @if (! empty($relatedFilter))
        {{-- Context-aware empty state when drilling from an announcement.
             The announcement exists (relatedFilter is validated against
             this school's announcements) but no per-recipient SMS rows
             reference it yet — almost certainly the queue worker
             hasn't processed the broadcast. Tell the user that, not
             a generic "no SMS yet". --}}
        <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('log.empty.pendingTitle') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)]">{{ __('log.empty.pendingDesc') }}</p>
      @else
        <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('log.empty.title') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)]">{{ __('log.empty.desc') }}</p>
      @endif
    </div>
  </x-card>
@else
  <div class="space-y-2">
    @foreach ($messages as $m)
      <x-card>
        <div class="flex items-start justify-between gap-3 flex-wrap">
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 flex-wrap mb-1">
              <span class="font-serif text-base text-[var(--color-ink)]">{{ $m->recipient_name }}</span>
              <span class="font-mono text-sm text-[var(--color-ink-subtle)]">{{ $m->recipient_phone }}</span>
              <x-badge>{{ __("ann.type.{$m->type}") }}</x-badge>
              @php
                // Status badge: each status reads as a different signal,
                // not just "did the gateway return success".
                //   sent / delivered → handed to / confirmed by gateway
                //   scheduled        → held for the next send window;
                //                      the row carries scheduled_for and
                //                      the deliver-scheduled-sms task
                //                      will fire it
                //   skipped          → policy refusal (anti-spam, cap,
                //                      cross-day stale absentee)
                //   failed           → real gateway / billing error
                $badgeVariant = match (true) {
                    in_array($m->status, ['sent', 'delivered'], true) => 'success',
                    $m->status === 'scheduled' => 'accent',
                    in_array($m->status, ['skipped', 'cancelled'], true) => 'neutral',
                    $m->status === 'failed' => 'danger',
                    default => 'warning',
                };
                // Authorization for the cancel button: principal in this
                // school can cancel any scheduled row; teacher can cancel
                // only rows they themselves originated. Server enforces
                // the same check, this just hides the button when it
                // would 403.
                $canCancel = $m->status === 'scheduled'
                    && ($me->isPrincipal() || $m->sent_by === $me->id);
              @endphp
              {{-- Translated label; the raw DB value used to show here
                   ("skipped") even on the Amharic UI. Unknown statuses
                   fall back to the raw value. --}}
              @php
                $statusKey = $m->status === 'delivered' ? 'log.status.delivered' : "log.filter.{$m->status}";
                $statusLabel = \Illuminate\Support\Facades\Lang::has($statusKey) ? __($statusKey) : $m->status;
              @endphp
              <x-badge :variant="$badgeVariant">{{ $statusLabel }}</x-badge>
            </div>
            <div class="font-mono text-sm text-[var(--color-ink-muted)] bg-[var(--color-elevated)] rounded-md p-2.5 mt-2">{{ $m->body }}</div>
            @if ($m->status === 'scheduled' && $m->scheduled_for)
              {{-- Forward-looking note + cancel trigger for held rows. The
                   error_message column on a scheduled row is the
                   quiet-hour reason that triggered the deferral
                   ("Outside the daily SMS window (06:00–21:00)") —
                   not useful to the principal once we've already told
                   them when delivery happens, so suppress it. --}}
              <div class="text-sm text-[var(--color-accent-text)] mt-1.5 flex items-center gap-1.5 flex-wrap">
                <x-icon name="clock" class="w-4 h-4" />
                <span>{{ __('log.scheduledFor', ['date' => ec_date($m->scheduled_for, 'date_time')]) }}</span>
                @if ($canCancel)
                  <form method="POST" action="{{ route('sms-log.cancel', $m->id) }}" class="inline">
                    @csrf
                    <x-confirm
                      :title="__('log.cancel.title')"
                      :message="__('log.cancel.message')"
                      :confirmText="__('log.cancel.confirm')"
                      :cancelText="__('log.cancel.keep')"
                      size="sm"
                      variant="warning"
                      icon="alert"
                    >{{ __('log.cancel.trigger') }}</x-confirm>
                  </form>
                @endif
              </div>
            @elseif ($m->status === 'cancelled' && $m->scheduled_for)
              {{-- Cancelled rows: same suppression of the quiet-hour
                   error_message; show the original schedule slot for
                   audit context ("would have delivered Wed 06:00"). --}}
              <div class="text-sm text-[var(--color-ink-subtle)] mt-1.5 flex items-center gap-1.5">
                <x-icon name="clock" class="w-4 h-4" />
                <span>{{ __('log.cancelledWasFor', ['date' => ec_date($m->scheduled_for, 'date_time')]) }}</span>
              </div>
            @elseif ($m->error_message && in_array($m->status, ['failed', 'skipped'], true))
              {{-- Render error_message in red ONLY for failure-shaped
                   statuses. Pre-fix, the view rendered the column for
                   any non-empty value — meaning a sent row that still
                   carried a stale deferral reason ("Held until 17:00…")
                   from when it was scheduled looked like a partial
                   failure. The deliverDue / broadcast / sendPerRecipient
                   sent-paths now clear the column on success going
                   forward, but legacy rows still carry the old text;
                   guarding by status hides that residue safely.

                   error_message holds either a translation key (e.g.
                   sms.error.senderNotApproved) or a literal string;
                   __() translates the former and passes the latter
                   through unchanged. --}}
              <div class="text-sm text-[var(--color-danger)] mt-1.5">{{ __($m->error_message) }}</div>
              @php
                // "Resend" is offered ONLY for the freshness-window subset
                // of skipped rows (the platform held them past relevance
                // and gave up). Other skip reasons — cooldown, daily cap,
                // anti-spam — are policy refusals where re-sending the
                // exact same row makes no sense and a fresh compose is
                // the right answer.
                $isExpired = $m->status === 'skipped'
                  && str_contains((string) $m->error_message, 'expired before delivery');
                $canResend = $isExpired
                  && ($me->isPrincipal() || $m->sent_by === $me->id);
              @endphp
              @if ($canResend)
                <form method="POST" action="{{ route('sms-log.resend', $m->id) }}" class="inline mt-1.5">
                  @csrf
                  <button type="submit"
                          class="text-sm text-[var(--color-accent-text)] hover:underline">
                    {{ __('log.resend.trigger') }} →
                  </button>
                </form>
              @endif
            @endif
          </div>
          <div class="text-sm text-[var(--color-ink-subtle)] shrink-0 text-right">
            <div>{{ ec_date($m->created_at, 'date_time') }}</div>
            @if ($me->isPrincipal())
              <div class="mt-0.5 text-sm">
                @if ($m->sender)
                  {{ __('log.sentBy', ['name' => $m->sender->name]) }}
                @else
                  <span class="italic">{{ __('log.sentBySystem') }}</span>
                @endif
              </div>
            @endif
          </div>
        </div>
      </x-card>
    @endforeach
  </div>

  @if ($messages->hasPages())
    <div class="mt-6">
      {{ $messages->links() }}
    </div>
  @endif
@endif
</x-layouts.app>
