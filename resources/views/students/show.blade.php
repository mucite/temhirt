<x-layouts.app inline-errors>
<x-slot:title>{{ $profile->name }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('students') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.students') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ $profile->name }}</span>
</div>

<header class="mb-6 flex items-start gap-4 flex-wrap">
  <x-avatar :name="$profile->name" :size="64" />
  <div class="flex-1 min-w-0">
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ $profile->name }}</h1>
    <div class="mt-2 text-sm text-[var(--color-ink-muted)]">
      {{ $profile->parent_name }} · {{ $profile->parent_phone }}
    </div>
    <div class="flex gap-1.5 mt-3 flex-wrap items-center">
      <x-badge>{{ $profile->class_->name ?? '' }}</x-badge>
      @if ($profile->tuition_overdue)
        <x-badge variant="danger">{{ __('stu.tuition.overdue') }}</x-badge>
        @if ($profile->tuition_note)
          <span class="text-sm text-[var(--color-ink-subtle)]">· {{ $profile->tuition_note }}</span>
        @endif
      @endif
    </div>
  </div>
  {{-- Quick-action row: jump-to-attendance for everyone, edit-student
       for principals only. The edit modal lives below so it can reuse
       the page's $availableClasses for the class-move dropdown. --}}
  <div class="shrink-0 flex items-center gap-2">
    @if ($me->isPrincipal())
      <x-button type="button" variant="secondary" size="sm"
                @click="$dispatch('open-edit-student')">
        {{ __('btn.edit') }}
      </x-button>
    @endif
    <x-button variant="secondary" size="sm"
              :href="route('attendance').'?class='.urlencode($profile->class_id)">
      {{ __('stu.show.markAttendance', ['className' => $profile->class_->name ?? '']) }}
    </x-button>
  </div>
</header>

@if ($canSendNote)
  {{-- Unified parent-SMS composer. One section, one card, chips pick the
       reason. We deliberately don't show two separate "Tuition" + "Note"
       sections any more — they had identical shape and confused the
       principal about which one fired which template. The tuition tab is
       the only place tuition state lives now (toggle + note + the actual
       SMS). Anti-spam (cooldown + daily cap) lives in SmsService — see
       its dedupeMinutesFor() / RECIPIENT_DAILY_CAP. --}}
  <section id="note" class="mb-8 scroll-mt-20"
           x-data="{
             // Sync the active tab to a ?tab=… query param so it
             // survives the form-submit → back() round trip. Without
             // this, every clearPeriod / addPeriod redirect lands on
             // the default 'note' tab and the principal loses their
             // place mid-task. Reads the param on init; writes it
             // back via replaceState whenever the user switches tabs
             // so the back() Referer carries the right value.
             tab: (() => {
               const t = new URLSearchParams(location.search).get('tab');
               return ['tuition', 'urgent'].includes(t) ? t : 'note';
             })(),
             msg: '',
             urgentMsg: '',
             submitting: false,
             init() {
               this.$watch('tab', (v) => {
                 const u = new URL(location.href);
                 u.searchParams.set('tab', v);
                 window.history.replaceState({}, '', u);
               });
             }
           }">
    <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('stu.compose.title') }}</h2>

    {{-- Tells the user up-front when we're outside the daily SMS send
         window so a 200-char note doesn't get composed only to bounce
         back with a quiet-hour skip toast. Same partial used by grades,
         attendance, announcements. --}}
    <x-delivery-window-hint />

    <x-card>
      @if (session('error'))
        <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                    rounded-[var(--radius-md)] px-3.5 py-3 text-sm mb-3">{{ session('error') }}</div>
      @endif
      <p class="text-sm text-[var(--color-ink-muted)] mb-3">
        {{ __('stu.compose.desc', ['parent' => $profile->parent_name, 'phone' => $profile->parent_phone]) }}
      </p>

      {{-- Reason chips --}}
      <div class="flex gap-1.5 mb-4 flex-wrap">
        <button type="button" @click="tab='note'"
                :class="tab === 'note' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)] font-medium' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                class="text-sm px-4 py-2.5 rounded-full border transition-colors inline-flex items-center gap-1.5">
          <x-icon name="message" class="w-4 h-4" /> {{ __('stu.compose.chip.note') }}
        </button>
        {{-- Urgent chip — open to anyone who can already send a regular
             note (principal + assigned teachers). The bypass is
             rate-limited per school in the controller; if today's
             cooldown is already burned the form panel says so. --}}
        <button type="button" @click="tab='urgent'"
                :class="tab === 'urgent' ? 'bg-[var(--color-danger-bg)] text-[var(--color-danger)] border-[var(--color-danger)] font-medium' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                class="text-sm px-4 py-2.5 rounded-full border transition-colors inline-flex items-center gap-1.5">
          <x-icon name="megaphone" class="w-4 h-4" /> {{ __('stu.compose.chip.urgent') }}
        </button>
        @if ($me->isPrincipal())
          <button type="button" @click="tab='tuition'"
                  :class="tab === 'tuition' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)] font-medium' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                  class="text-sm px-4 py-2.5 rounded-full border transition-colors inline-flex items-center gap-1.5">
            💰 {{ __('stu.compose.chip.tuition') }}
            @if ($profile->tuition_overdue)
              <span class="w-1.5 h-1.5 rounded-full bg-[var(--color-danger)]"></span>
            @endif
          </button>
        @endif
      </div>

      {{-- Note: free-text. Open to anyone with canSendNote. Sends one
           SMS through the gateway, so the submit waits on AfroMessage. --}}
      <form x-show="tab==='note'" method="POST" action="{{ route('students.note', $profile->id) }}" class="space-y-3" style="display:none"
            @submit="submitting = true">
        @csrf
        <textarea name="message" x-model="msg" rows="3" maxlength="200" required minlength="3"
                  placeholder="{{ __('stu.note.placeholder') }}"
                  class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                         px-3.5 py-3 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
        <div class="flex justify-between text-sm text-[var(--color-ink-subtle)]">
          <span>{{ __('stu.note.hint') }}</span>
          <span x-text="`${msg.length} / 200`"></span>
        </div>
        <div class="flex justify-end">
          <x-button type="submit" size="sm" loading
                    :loadingLabel="__('stu.note.submitting')"
                    x-bind:disabled="submitting || msg.trim().length < 3">
            <x-icon name="message" class="w-4 h-4" /> {{ __('stu.note.send') }}
          </x-button>
        </div>
      </form>

      {{-- Urgent: free-text, bypasses the 06:00–21:00 quiet window via
           the urgent_student_note template. Rate-limited per school in
           the controller — if cooldown is active, the form is replaced
           with the cooldown notice and the user is steered toward the
           regular note path or a phone call. --}}
      @php
        $urgentInterval = (int) config('services.sms.urgent_min_interval_minutes', 10);
        $urgentWaitSeconds = \App\Http\Controllers\StudentsController::urgentRateLimitWaitSeconds($me->school);
        $urgentCooldown = $urgentWaitSeconds > 0;
        $urgentWaitMinutes = $urgentCooldown ? max(1, (int) ceil($urgentWaitSeconds / 60)) : 0;
      @endphp
      <div x-show="tab==='urgent'" class="space-y-3" style="display:none">
        <p class="text-sm text-[var(--color-ink-muted)]">
          {{ __('stu.urgent.desc', ['parent' => $profile->parent_name]) }}
        </p>

        @if ($urgentCooldown)
          <div class="rounded-[var(--radius-md)] px-3.5 py-3 text-sm"
               style="background: var(--color-warning-bg); border: 1px solid var(--color-warning); color: var(--color-warning);">
            {{ __('stu.urgent.cooldown', ['minutes' => $urgentWaitMinutes]) }}
          </div>
        @else
          <div class="rounded-[var(--radius-md)] px-3.5 py-3 text-sm"
               style="background: var(--color-danger-bg); border: 1px solid var(--color-danger); color: var(--color-danger);">
            {{ __('stu.urgent.banner') }}
          </div>

          <form method="POST" action="{{ route('students.urgentNote', $profile->id) }}" class="space-y-3"
                @submit="submitting = true">
            @csrf
            <textarea name="message" x-model="urgentMsg" rows="3" maxlength="200" required minlength="3"
                      placeholder="{{ __('stu.urgent.placeholder') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-danger)]/40 bg-[var(--color-surface)]
                             px-3.5 py-3 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30"></textarea>
            <div class="flex justify-between text-sm text-[var(--color-ink-subtle)]">
              <span>{{ __('stu.urgent.hint') }}</span>
              <span x-text="`${urgentMsg.length} / 200`"></span>
            </div>
            <div class="text-sm text-[var(--color-ink-subtle)]">
              {{ __('stu.urgent.intervalHint', ['minutes' => $urgentInterval]) }}
            </div>
            <div class="flex justify-end">
              <x-confirm
                :title="__('stu.urgent.confirmTitle')"
                :message="__('stu.urgent.confirmMessage', ['parent' => $profile->parent_name])"
                :confirmText="__('stu.urgent.confirmCta')"
                :cancelText="__('btn.cancel')"
                size="sm"
                variant="danger"
                icon="megaphone"
                x-bind:disabled="submitting || urgentMsg.trim().length < 3"
              >{{ __('stu.urgent.send') }}</x-confirm>
            </div>
          </form>
        @endif
      </div>

      {{-- Tuition: principal-only, period-aware. Replaces the old
           binary toggle with a list of unpaid periods (each clearable
           individually), an "Add overdue period" form to add new ones,
           a short paid-history tail, and the reminder-send action.
           Manages everything in one place. --}}
      @if ($me->isPrincipal())
        <div x-show="tab==='tuition'" class="space-y-5" style="display:none">

          {{-- Unpaid periods list. Each period is a separate row with
               its own "Mark paid" form so partial payments work
               cleanly: parent paid April but not May → close April,
               leave May. --}}
          @if ($unpaidPeriods->isEmpty())
            <div class="text-sm text-[var(--color-ink-muted)] italic">
              {{ __('stu.tuition.noUnpaidPeriods') }}
            </div>
          @else
            <div>
              <div class="text-sm font-mono uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">
                {{ __('stu.tuition.unpaidHeading', ['count' => $unpaidPeriods->count()]) }}
                {{-- The total only when every period has an amount: a sum
                     over some of them would understate what is owed --}}
                @if ($unpaidPeriods->every(fn ($p) => $p->amount !== null))
                  · {{ __('stu.tuition.totalOwed', ['amount' => number_format($unpaidPeriods->sum('amount'))]) }}
                @endif
              </div>
              <div class="space-y-2">
                @foreach ($unpaidPeriods as $p)
                  <div class="flex items-center justify-between gap-3 bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 rounded-[var(--radius-md)] px-3 py-2">
                    <div class="min-w-0 flex-1">
                      <div class="text-sm text-[var(--color-ink)] font-medium truncate">
                        {{ $p->period_label }}
                        @if ($p->amount !== null)
                          · {{ __('stu.tuition.amountBirr', ['amount' => number_format($p->amount)]) }}
                        @endif
                      </div>
                      <div class="text-sm text-[var(--color-ink-muted)]">
                        {{ __('stu.tuition.markedAt', ['date' => ec_date($p->marked_at, 'long')]) }}
                        @if ($p->note)
                          · <span class="text-[var(--color-ink-subtle)]">{{ $p->note }}</span>
                        @endif
                      </div>
                    </div>
                    <form method="POST" action="{{ route('students.tuition.clearPeriod', $p->id) }}" class="shrink-0">
                      @csrf
                      <x-confirm
                        :title="__('stu.tuition.period.confirmClearTitle')"
                        :message="__('stu.tuition.period.confirmClearMessage', ['period' => $p->period_label])"
                        :confirmText="__('stu.tuition.period.markPaid')"
                        :cancelText="__('btn.cancel')"
                        size="sm"
                        variant="accent"
                        icon="check"
                      >{{ __('stu.tuition.period.markPaid') }}</x-confirm>
                    </form>
                  </div>
                @endforeach
              </div>
            </div>
          @endif

          {{-- Add a new overdue period. Free-form label so EC ("ሚያዝያ
               2018"), GC ("April 2026"), and term-style ("Term 1") all
               work. Optional note for context the SMS won't carry but
               the audit will. --}}
          <form method="POST" action="{{ route('students.tuition.addPeriod', $profile->id) }}" class="space-y-2">
            @csrf
            <div class="text-sm font-mono uppercase tracking-wider text-[var(--color-ink-subtle)]">
              {{ __('stu.tuition.addPeriod.heading') }}
            </div>
            <input type="text" name="period_label" maxlength="64" required minlength="1"
                   placeholder="{{ __('stu.tuition.addPeriod.labelPlaceholder') }}"
                   class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                          px-3.5 py-3 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
            {{-- Optional: with an amount on every owed period the reminder
                 SMS tells the parent the total --}}
            <input type="number" name="amount" min="1" max="10000000" step="1" inputmode="numeric"
                   placeholder="{{ __('stu.tuition.addPeriod.amountPlaceholder') }}"
                   class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                          px-3.5 py-3 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
            <textarea name="note" rows="2" maxlength="200"
                      placeholder="{{ __('stu.tuition.addPeriod.notePlaceholder') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                             px-3.5 py-3 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
            <div class="flex justify-end">
              <x-button type="submit" size="sm" variant="secondary">
                {{ __('stu.tuition.addPeriod.cta') }}
              </x-button>
            </div>
          </form>

          {{-- Send reminder action — only when there's something owed. --}}
          @if ($unpaidPeriods->isNotEmpty())
            <div class="border-t border-[var(--color-border)] pt-4">
              <form method="POST" action="{{ route('students.tuition.reminder', $profile->id) }}">
                @csrf
                <div class="flex items-center justify-between gap-3 flex-wrap">
                  <div class="text-sm text-[var(--color-ink-muted)]">
                    {{ __('stu.tuition.reminder.desc', ['parent' => $profile->parent_name]) }}
                  </div>
                  <x-button type="submit" size="sm">
                    <x-icon name="message" class="w-4 h-4" /> {{ __('stu.tuition.sendReminder') }}
                  </x-button>
                </div>
              </form>
            </div>
          @endif

          {{-- Paid history. Quiet, foldable, last 10 — proves to the
               principal at a glance "yes, May 2026 was cleared on
               2026-06-03." Helpful at parent meetings. --}}
          @if ($paidPeriods->isNotEmpty())
            <details class="text-sm">
              <summary class="cursor-pointer text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
                {{ __('stu.tuition.paidHistoryHeading', ['count' => $paidPeriods->count()]) }}
              </summary>
              <div class="mt-2 space-y-1">
                @foreach ($paidPeriods as $p)
                  <div class="text-sm text-[var(--color-ink-subtle)] pl-3 border-l border-[var(--color-border)]">
                    <span class="text-[var(--color-success)]">✓</span>
                    {{ $p->period_label }}
                    @if ($p->amount !== null)
                      · {{ __('stu.tuition.amountBirr', ['amount' => number_format($p->amount)]) }}
                    @endif
                    · {{ __('stu.tuition.paidOn', ['date' => ec_date($p->cleared_at, 'long')]) }}
                  </div>
                @endforeach
              </div>
            </details>
          @endif
        </div>
      @endif
    </x-card>
  </section>
@endif

<section class="mb-8">
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('grades.recent') }}</h2>
  @if ($grades->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('stu.show.noGrades') }}</div></x-card>
  @else
    <div class="space-y-2">
      @foreach ($grades as $g)
        @php $pct = (int) round(($g->score / $g->max_score) * 100); @endphp
        <x-card class="flex items-center gap-4">
          <div class="flex-1 min-w-0">
            <div class="font-serif text-base text-[var(--color-ink)]">{{ $g->subject }}</div>
            <div class="text-sm text-[var(--color-ink-subtle)]">
              @if ($g->term){{ $g->term }} · @endif {{ ec_date($g->created_at, 'short') }}
            </div>
          </div>
          <div class="text-right">
            <div class="font-serif text-lg text-[var(--color-ink)] tabular-nums">{{ $g->score }}<span class="text-[var(--color-ink-subtle)]">/{{ $g->max_score }}</span></div>
            {{-- > 100% lights up amber to flag a data-entry mismatch
                 (e.g. score 75 entered against max 50) the same way
                 grades.blade.php and grade-history.blade.php do —
                 keep this rule in lockstep across all three views. --}}
            <x-badge :variant="$pct > 100 ? 'warning' : ($pct >= 90 ? 'success' : ($pct >= 50 ? 'neutral' : 'danger'))">{{ $pct }}%</x-badge>
          </div>
        </x-card>
      @endforeach
    </div>
    {{-- The profile only shows the 50 most recent grades for quick scan
         — for parent-conference scenarios needing the full archive,
         deep-link to the cursor-paginated history page. --}}
    <div class="mt-3 text-right">
      <a href="{{ route('students.grades', $profile->id) }}"
         class="text-sm text-[var(--color-accent)] hover:underline">
        {{ __('stu.show.viewAllGrades') }} →
      </a>
    </div>
  @endif
</section>

<section class="mb-8">
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('stu.show.attendanceTitle', ['title' => __('att.title')]) }}</h2>
  @if ($attendance->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('stu.show.noAttendance') }}</div></x-card>
  @else
    <x-card>
      <div class="flex flex-wrap gap-1.5">
        @foreach ($attendance as $a)
          <div title="{{ ec_date($a->date, 'short') }} · {{ $a->status }}"
               class="w-8 h-8 rounded-md flex items-center justify-center text-sm font-medium
                      {{ $a->status === 'present' ? 'bg-[var(--color-success-bg)] text-[var(--color-success)]'
                       : ($a->status === 'late' ? 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]'
                       : 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]') }}">
            {{ strtoupper(substr($a->status, 0, 1)) }}
          </div>
        @endforeach
      </div>
    </x-card>
    {{-- Profile shows the 60 most recent class days as a compact heatmap
         — rows only exist for days attendance was taken, so this spans
         roughly a term rather than 60 calendar days;
         the dedicated history page lays each day out row-per-day with
         the full date and status name, paginated. --}}
    <div class="mt-3 text-right">
      <a href="{{ route('students.attendance', $profile->id) }}"
         class="text-sm text-[var(--color-accent)] hover:underline">
        {{ __('stu.show.viewAllAttendance') }} →
      </a>
    </div>
  @endif
</section>

<section x-data="{ open: false }">
  {{-- Recent SMS — collapsed by default. The composer up top is what the
       teacher's actually here for; this is just the audit context. --}}
  <button type="button" @click="open = !open"
          class="w-full flex items-center justify-between gap-3 mb-3 group">
    <h2 class="font-serif text-xl text-[var(--color-ink)]">
      {{ __('log.title') }}
      @if (! $sms->isEmpty())
        <span class="text-sm text-[var(--color-ink-subtle)] font-normal">({{ $sms->count() }})</span>
      @endif
    </h2>
    <svg class="w-5 h-5 text-[var(--color-ink-subtle)] transition-transform" :class="open && 'rotate-180'"
         fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
      <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
    </svg>
  </button>

  <div x-show="open" x-collapse style="display:none">
  @if ($sms->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('log.empty.title') }}</div></x-card>
  @else
    <div class="space-y-2">
      @foreach ($sms as $m)
        <x-card>
          <div class="flex items-start justify-between gap-3 mb-1 flex-wrap">
            <x-badge>{{ __("ann.type.{$m->type}") }}</x-badge>
            <span class="text-sm text-[var(--color-ink-subtle)]">{{ ec_date($m->created_at, 'date_time') }}</span>
          </div>
          <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-2.5">{{ $m->body }}</div>
          @php
            // Mirror the SMS log's status palette so a row reads
            // consistently across both surfaces. scheduled / cancelled
            // get neutral-or-accent treatment and an extra "Will deliver"
            // / "Was scheduled for" line — the raw quiet-hour reason in
            // error_message is suppressed for those two states because
            // we already explain WHY in the dedicated line.
            $stuBadgeVariant = match (true) {
                in_array($m->status, ['sent', 'delivered'], true) => 'success',
                $m->status === 'scheduled' => 'accent',
                in_array($m->status, ['skipped', 'cancelled'], true) => 'neutral',
                $m->status === 'failed' => 'danger',
                default => 'warning',
            };
          @endphp
          <div class="flex gap-2 mt-2 text-sm items-center flex-wrap">
            <x-badge :variant="$stuBadgeVariant">{{ $m->status }}</x-badge>
            <span class="text-[var(--color-ink-subtle)]">·</span>
            <span class="text-[var(--color-ink-subtle)]">
              @if ($m->sender)
                {{ __('stu.note.sentBy', ['name' => $m->sender->name]) }}
              @else
                {{ __('stu.note.sentBy', ['name' => __('stu.note.sentBySystem')]) }}
              @endif
            </span>
            @if ($m->status === 'scheduled' && $m->scheduled_for)
              <span class="text-[var(--color-ink-subtle)]">·</span>
              <span class="text-[var(--color-accent-text)] inline-flex items-center gap-1">
                <x-icon name="clock" class="w-4 h-4" />
                {{ __('log.scheduledFor', ['date' => ec_date($m->scheduled_for, 'date_time')]) }}
              </span>
            @elseif ($m->status === 'cancelled' && $m->scheduled_for)
              <span class="text-[var(--color-ink-subtle)]">·</span>
              <span class="text-[var(--color-ink-subtle)] inline-flex items-center gap-1">
                <x-icon name="clock" class="w-4 h-4" />
                {{ __('log.cancelledWasFor', ['date' => ec_date($m->scheduled_for, 'date_time')]) }}
              </span>
            @elseif ($m->error_message)
              {{-- error_message holds a translation key (sms.error.refused…) or a literal; __()
                   resolves the first and passes the second through, as sms-log.blade.php does. --}}
              <span class="text-[var(--color-danger)]">· {{ __($m->error_message) }}</span>
            @endif
          </div>
        </x-card>
      @endforeach
    </div>
    {{-- Escape hatch: the controller caps this list at 20 rows so it
         doesn't bloat the profile page. Parents with two kids over a
         school year easily pass 100 messages — link to the full audit
         scoped to this phone number for the rest. --}}
    <div class="mt-3 text-right">
      <a href="{{ route('sms-log') }}?student={{ urlencode($profile->id) }}"
         class="text-sm text-[var(--color-accent)] hover:underline">
        {{ __('stu.show.viewAllSms') }} →
      </a>
    </div>
  @endif
  </div>
</section>

{{-- Edit-student dialog. Principal-only — the controller's update()
     also abort(403)s for non-principals so this isn't a UI-only gate.
     Auto-opens on a validation error from a previous PATCH so the
     principal sees the field complaint instead of a closed modal. --}}
@if ($me->isPrincipal())
  @php
    // Edit and note-send share this page; both can flash errors. The
    // note form's only field is `message`, so any error on a non-message
    // field came from the edit PATCH and the modal should re-open.
    $editAutoOpen = $errors->hasAny(['name', 'parent_name', 'parent_phone', 'class_id', 'parent_language']);
  @endphp
  <div x-data="{
         open: {{ $editAutoOpen ? 'true' : 'false' }},
         lang: '{{ old('parent_language', $profile->parent_language ?? 'am') }}',
         classId: '{{ old('class_id', $profile->class_id) }}',
         className: @js($availableClasses->firstWhere('id', $profile->class_id)?->name ?? ($profile->class_->name ?? '—')),
         classOpen: false,
       }"
       {{-- $nextTick + double rAF: the open transition runs for ~150ms,
            during which the input element is in the DOM but not yet
            stable (focus during a transform animation drops keystrokes
            on Safari and on slow Android). Wait one frame past the end
            of the next microtask before grabbing focus — eliminates
            the "click Edit, start typing, lose first 1-2 chars" race
            without slowing the visual transition.

            Re-bind the form action to the CURRENT URL on every open.
            UAT-discovered bug: navigating from /students/{A} to
            /students/{B} via the browser's back-forward cache restored
            student A's HTML (with action='/students/{A}') under what
            visually looked like B's profile, so the first PATCH after
            BFCache restore mutated the wrong student. The server-
            rendered route() is correct on first paint; this guards
            BFCache + any future SPA-like navigation. --}}
       @open-edit-student.window="
         open = true;
         if ($refs.editForm) $refs.editForm.action = window.location.pathname;
         $nextTick(() => requestAnimationFrame(() => $refs.firstInput?.focus()))
       ">
    <div x-show="open"
         class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/30 backdrop-blur-[2px]"
         x-transition.opacity style="display:none">
      <div @click.outside="open = false"
           class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)]
                  shadow-[var(--shadow-lg)] w-full max-w-md p-6 max-h-[90vh] overflow-y-auto"
           x-transition.scale.origin.center>
        <h2 class="font-serif text-xl text-[var(--color-ink)] mb-1">{{ __('stu.dialog.editTitle') }}</h2>
        <p class="text-sm text-[var(--color-ink-muted)] mb-5">{{ __('stu.dialog.editDesc') }}</p>

        @if ($errors->any())
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-[var(--radius-md)] px-3.5 py-3 text-sm mb-4">
            <ul class="space-y-0.5">
              @foreach ($errors->all() as $e)<li>· {{ $e }}</li>@endforeach
            </ul>
          </div>
        @endif

        <form method="POST" action="{{ route('students.show', $profile->id) }}" class="space-y-4">
          @csrf @method('PATCH')

          <x-input name="name" :label="__('stu.field.studentName')"
                   :value="old('name', $profile->name)" x-ref="firstInput" required />
          <x-input name="parent_name" :label="__('stu.field.parentName')"
                   :value="old('parent_name', $profile->parent_name)" required />
          {{-- Lenient phone pattern (mirrors students/index.blade.php's
               add modal): accepts local + 251/+251 international forms;
               StudentUpdateRequest normalizes before validation. --}}
          <x-input name="parent_phone" :label="__('stu.field.parentPhone')"
                   :value="old('parent_phone', $profile->parent_phone)"
                   :hint="__('stu.field.parentPhone.hint')"
                   inputmode="tel" pattern="0\d{9}|9\d{8}|\+?251\d{9}" maxlength="13" autocomplete="tel-national" required />

          {{-- Parent SMS language. Two options → side-by-side radio cards
               in their native script. Reads at a glance, no decoding the
               'am'/'en' codes a dropdown would force. --}}
          <div>
            <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">
              {{ __('stu.field.parentLang') }}
            </label>
            <div class="grid grid-cols-2 gap-2">
              <label class="flex items-center gap-2 p-2.5 rounded-[var(--radius-md)] border cursor-pointer transition-colors"
                     :class="lang === 'am' ? 'border-[var(--color-accent)] bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'">
                <input type="radio" name="parent_language" value="am" x-model="lang"
                       class="accent-[var(--color-accent)]">
                <span class="text-sm font-medium">አማርኛ</span>
              </label>
              <label class="flex items-center gap-2 p-2.5 rounded-[var(--radius-md)] border cursor-pointer transition-colors"
                     :class="lang === 'en' ? 'border-[var(--color-accent)] bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'">
                <input type="radio" name="parent_language" value="en" x-model="lang"
                       class="accent-[var(--color-accent)]">
                <span class="text-sm font-medium">English</span>
              </label>
            </div>
          </div>

          {{-- Class reassignment. Same dropdown pattern as the add-student
               modal — keeps move + create visually identical. --}}
          <div class="relative" @click.outside="classOpen = false">
            <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('stu.field.class') }}</label>
            <input type="hidden" name="class_id" :value="classId">
            <button type="button" @click="classOpen = !classOpen"
                    class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                           rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                           focus:border-[var(--color-accent)] focus:outline-none transition-colors">
              <span class="text-[var(--color-ink)] truncate" x-text="className"></span>
              <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0"
                   :class="classOpen && 'rotate-180'"
                   fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
              </svg>
            </button>
            <div x-show="classOpen" x-transition.scale.origin.top
                 class="absolute z-30 left-0 right-0 mt-1
                        bg-[var(--color-surface)] border border-[var(--color-border)]
                        rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
                 style="display: none">
              @foreach ($availableClasses as $c)
                <button type="button"
                        @click="classId = '{{ $c->id }}'; className = @js($c->name); classOpen = false"
                        :class="classId === '{{ $c->id }}' ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                        class="w-full flex items-start gap-2 py-3 px-3 rounded-[var(--radius-sm)] text-left">
                  <div class="min-w-0 flex-1">
                    <div class="font-serif text-sm leading-tight truncate"
                         :class="classId === '{{ $c->id }}' ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">
                      {{ $c->name }}
                    </div>
                    @if ($c->grade_level)
                      <div class="text-sm text-[var(--color-ink-subtle)] mt-0.5">{{ __('common.gradeLabel', ['grade' => $c->grade_level]) }}</div>
                    @endif
                  </div>
                  <template x-if="classId === '{{ $c->id }}'">
                    <x-icon name="check" class="w-5 h-5 text-[var(--color-accent)] shrink-0 mt-0.5" />
                  </template>
                </button>
              @endforeach
            </div>
          </div>

          <div class="flex justify-end gap-2 pt-2">
            <x-button type="button" variant="ghost" @click="open = false">{{ __('btn.cancel') }}</x-button>
            <x-button type="submit">{{ __('btn.save') }}</x-button>
          </div>
        </form>
      </div>
    </div>
  </div>
@endif
</x-layouts.app>
