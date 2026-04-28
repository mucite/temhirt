<x-layouts.app>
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
          <span class="text-xs text-[var(--color-ink-subtle)]">· {{ $profile->tuition_note }}</span>
        @endif
      @endif
    </div>
  </div>
  {{-- Quick-action: jump to this student's class attendance for today.
       Removes the "view profile → click sidebar → switch class →
       attendance" backtrack that comes up daily when a teacher or
       principal lands on a profile from the SMS log or a search. --}}
  <div class="shrink-0">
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
           x-data="{ tab: 'note', msg: '' }">
    <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('stu.compose.title') }}</h2>

    {{-- Tells the user up-front when we're outside the daily SMS send
         window so a 200-char note doesn't get composed only to bounce
         back with a quiet-hour skip toast. Same partial used by grades,
         attendance, announcements. --}}
    @include('layouts.partials.sms-quiet-banner')

    <x-card>
      @if (session('error'))
        <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                    rounded-[var(--radius-md)] px-3 py-2 text-sm mb-3">{{ session('error') }}</div>
      @endif
      <p class="text-sm text-[var(--color-ink-muted)] mb-3">
        {{ __('stu.compose.desc', ['parent' => $profile->parent_name, 'phone' => $profile->parent_phone]) }}
      </p>

      {{-- Reason chips --}}
      <div class="flex gap-1.5 mb-4 flex-wrap">
        <button type="button" @click="tab='note'"
                :class="tab === 'note' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)] font-medium' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                class="text-xs px-3 py-1.5 rounded-full border transition-colors inline-flex items-center gap-1.5">
          <x-icon name="message" class="w-3.5 h-3.5" /> {{ __('stu.compose.chip.note') }}
        </button>
        @if ($me->isPrincipal())
          <button type="button" @click="tab='tuition'"
                  :class="tab === 'tuition' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)] font-medium' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                  class="text-xs px-3 py-1.5 rounded-full border transition-colors inline-flex items-center gap-1.5">
            💰 {{ __('stu.compose.chip.tuition') }}
            @if ($profile->tuition_overdue)
              <span class="w-1.5 h-1.5 rounded-full bg-[var(--color-danger)]"></span>
            @endif
          </button>
        @endif
      </div>

      {{-- Note: free-text. Open to anyone with canSendNote. --}}
      <form x-show="tab==='note'" method="POST" action="{{ route('students.note', $profile->id) }}" class="space-y-3" style="display:none">
        @csrf
        <textarea name="message" x-model="msg" rows="3" maxlength="200" required minlength="3"
                  placeholder="{{ __('stu.note.placeholder') }}"
                  class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                         px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
        <div class="flex justify-between text-[11px] text-[var(--color-ink-subtle)]">
          <span>{{ __('stu.note.hint') }}</span>
          <span x-text="`${msg.length} / 200`"></span>
        </div>
        <div class="flex justify-end">
          <x-button type="submit" size="sm" x-bind:disabled="msg.trim().length < 3">
            <x-icon name="message" class="w-4 h-4" /> {{ __('stu.note.send') }}
          </x-button>
        </div>
      </form>

      {{-- Tuition reminder: principal-only. Owns BOTH the state edit
           (toggle + note) and the actual send action — folded into one
           tab so there's exactly one place to manage tuition. --}}
      @if ($me->isPrincipal())
        <div x-show="tab==='tuition'" class="space-y-4" style="display:none">
          <form method="POST" action="{{ route('students.tuition', $profile->id) }}" class="space-y-3"
                x-data="{ overdue: {{ $profile->tuition_overdue ? 'true' : 'false' }} }">
            @csrf
            {{-- Hidden 0 wins when the checkbox is unchecked: HTML omits
                 unchecked checkboxes from the POST entirely, which would
                 otherwise fail the `overdue: required|boolean` validation
                 and silently leave the row stuck at the previous value. --}}
            <input type="hidden" name="overdue" value="0">
            <label class="flex items-center gap-3 cursor-pointer">
              <input type="checkbox" name="overdue" value="1" x-model="overdue"
                     class="w-4 h-4 rounded border-[var(--color-border)] text-[var(--color-accent)] focus:ring-[var(--color-accent)]/30">
              <span class="text-sm text-[var(--color-ink)]">{{ __('stu.tuition.markOverdue') }}</span>
            </label>
            <div x-show="overdue" x-collapse>
              <textarea name="note" rows="2" maxlength="200"
                        placeholder="{{ __('stu.tuition.note.placeholder') }}"
                        class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                               px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">{{ $profile->tuition_note }}</textarea>
            </div>
            <div class="flex justify-end">
              <x-button type="submit" size="sm" variant="secondary">{{ __('btn.save') }}</x-button>
            </div>
          </form>

          @if ($profile->tuition_overdue)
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
          @else
            <div class="border-t border-[var(--color-border)] pt-4">
              <p class="text-xs text-[var(--color-ink-subtle)]">{{ __('stu.tuition.reminder.lockedHint') }}</p>
            </div>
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
            <div class="text-xs text-[var(--color-ink-subtle)]">
              @if ($g->term){{ $g->term }} · @endif {{ ec_date($g->created_at, 'short') }}
            </div>
          </div>
          <div class="text-right">
            <div class="font-serif text-lg text-[var(--color-ink)] tabular-nums">{{ $g->score }}<span class="text-[var(--color-ink-subtle)]">/{{ $g->max_score }}</span></div>
            <x-badge :variant="$pct >= 90 ? 'success' : ($pct >= 50 ? 'neutral' : 'danger')">{{ $pct }}%</x-badge>
          </div>
        </x-card>
      @endforeach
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
          <div title="{{ ec_date($a->date, 'short') }} — {{ $a->status }}"
               class="w-8 h-8 rounded-md flex items-center justify-center text-xs font-medium
                      {{ $a->status === 'present' ? 'bg-[var(--color-success-bg)] text-[var(--color-success)]'
                       : ($a->status === 'late' ? 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]'
                       : 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]') }}">
            {{ strtoupper(substr($a->status, 0, 1)) }}
          </div>
        @endforeach
      </div>
    </x-card>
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
            <span class="text-xs text-[var(--color-ink-subtle)]">{{ ec_date($m->created_at, 'date_time') }}</span>
          </div>
          <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-2.5">{{ $m->body }}</div>
          <div class="flex gap-2 mt-2 text-xs items-center flex-wrap">
            <x-badge :variant="in_array($m->status, ['sent','delivered']) ? 'success' : ($m->status === 'failed' ? 'danger' : 'warning')">{{ $m->status }}</x-badge>
            <span class="text-[var(--color-ink-subtle)]">·</span>
            <span class="text-[var(--color-ink-subtle)]">
              @if ($m->sender)
                {{ __('stu.note.sentBy', ['name' => $m->sender->name]) }}
              @else
                {{ __('stu.note.sentBy', ['name' => __('stu.note.sentBySystem')]) }}
              @endif
            </span>
            @if ($m->error_message)
              <span class="text-[var(--color-danger)]">· {{ $m->error_message }}</span>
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
</x-layouts.app>
