@php
  use App\Services\SmsService;
  use Carbon\Carbon;
@endphp

<x-layouts.app>
<x-slot:title>{{ __('att.title') }}</x-slot:title>

@if (! $activeClass)
  <header class="mb-8">
    <div class="text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('att.title') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('att.noClass.title') }}</h1>
  </header>
  <x-card padding="lg">
    <p class="text-sm text-[var(--color-ink-muted)]">
      {{ $me->isPrincipal() ? __('att.noClass.principalDesc') : __('att.noClass.teacherDesc') }}
    </p>
    @if ($me->isPrincipal())
      <div class="mt-4">
        <x-button :href="route('settings.classes')">{{ __('dash.createClass') }}</x-button>
      </div>
    @endif
  </x-card>

@elseif ($students->isEmpty())
  <header class="mb-6">
    <div class="text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('att.title') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">
      {{ ec_date(Carbon::parse($date), 'weekday') }}
    </h1>
  </header>
  <x-card padding="lg">
    <p class="text-sm text-[var(--color-ink-muted)]">
      {{ __('att.empty.noStudents.desc', ['class' => $activeClass->name]) }}
    </p>
    <div class="mt-4">
      <x-button :href="route('students')">{{ __('att.empty.noStudents.cta') }}</x-button>
    </div>
  </x-card>

@else
  @php
    $alpineState = [
      'records'  => $students->mapWithKeys(fn ($s) => [$s->id => $s->attendance_status === 'absent' ? 'absent' : 'present'])->all(),
      'search'   => '',
      'filter'   => 'all',
      'students' => $students->map(fn ($s) => [
        'id' => $s->id,
        'name' => $s->name,
        'parent_name' => $s->parent_name,
        'parent_phone' => $s->parent_phone,
      ])->all(),
    ];
  @endphp
  {{-- No <x-delivery-window-hint /> here on purpose. Attendance saves
       are window-locked to 06:00–11:59 Addis (AttendanceSaveRequest),
       which is always inside the SMS send window — so the hint's
       "anything you save will be sent at :time" promise is never true
       for this page. Outside the save window the form is disabled and
       the header shows an inline "Attendance opens at 06:00" message
       instead. --}}
  {{-- Interactive attendance form: Alpine handles toggles, submit posts to /attendance --}}
  <div
    x-data='@json($alpineState)'
    x-init="
      $watch('records', () => $refs.dirty.value = '1', { deep: true })
    "
  >
    @php
      $prevDate = Carbon::parse($date)->subDay()->toDateString();
      $today    = now()->toDateString();
    @endphp
    <header class="mb-6">
      <div class="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <div class="text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('att.title') }}</div>
          <h1 class="font-serif text-3xl text-[var(--color-ink)] leading-tight">
            {{ ec_date(Carbon::parse($date), 'weekday') }}
          </h1>
          {{-- Date navigation: only prev / today. No future days. --}}
          <div class="flex items-center gap-1 mt-2">
            <a href="{{ url()->current() }}?date={{ $prevDate }}@if($activeClass)&class={{ $activeClass->id }}@endif"
               class="inline-flex items-center justify-center w-11 h-11 rounded-[var(--radius-sm)]
                      text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]"
               aria-label="{{ __('att.date.prev') }}">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            </a>
            @if (! $isToday)
              <a href="{{ url()->current() }}?date={{ $today }}@if($activeClass)&class={{ $activeClass->id }}@endif"
                 class="px-3 py-2.5 text-sm rounded-[var(--radius-sm)] text-[var(--color-accent)] hover:bg-[var(--color-elevated)]">
                {{ __('att.date.today') }}
              </a>
            @endif
          </div>
          <p class="text-sm text-[var(--color-ink-muted)] mt-2"
             x-text="`${Object.values(records).filter(v => v === 'present').length} {{ __('att.filter.present') }} · ${Object.values(records).filter(v => v === 'absent').length} {{ __('att.filter.absent') }}`">
          </p>
          @if (! $isClassDay)
            <div class="mt-2 inline-flex items-center gap-2 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-3 py-2">
              <x-icon name="alert" class="w-4 h-4" />
              {{ __('att.readonly.notClassDay') }}
              @if ($me->isPrincipal())
                <a href="{{ route('settings.school') }}#class-days" class="underline ml-1">{{ __('att.readonly.notClassDay.cta') }}</a>
              @endif
            </div>
          @elseif ($isPast)
            <div class="mt-2 inline-flex items-center gap-2 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-3 py-2">
              <x-icon name="alert" class="w-4 h-4" />
              {{ __('att.readonly.past') }}
            </div>
          @elseif ($isAfterNoonToday)
            {{-- Window state notices (after-noon lock / before-school
                 wait) come BEFORE the role-mismatch notice so subject
                 teachers also see WHY the page is read-only — pre-fix
                 they only saw "you're not the attendance taker" and
                 had no way to know whether attendance was already
                 marked or simply hadn't happened yet. The locked
                 banner is informational; everyone benefits from it. --}}
            <div class="mt-2 inline-flex items-center gap-2 text-sm text-[var(--color-warning)]
                        bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20
                        rounded-[var(--radius-sm)] px-3 py-2">
              <x-icon name="alert" class="w-4 h-4" />
              {{ __('att.readonly.afterNoon') }}
            </div>
          @elseif ($isBeforeSchoolDay)
            <div class="mt-2 inline-flex items-center gap-2 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-3 py-2">
              <x-icon name="clock" class="w-4 h-4" />
              {{ __('att.readonly.beforeSchoolDay', ['time' => \App\Support\EthiopianTime::format($smsWindowStart)]) }}
            </div>
          @elseif (! $isPrimaryTeacher)
            {{-- Teacher viewing this class isn't the assigned attendance
                 taker. Falls below the window-state branches so the
                 locked / before-school notices win when both apply —
                 a subject teacher who opens the page at 3pm should
                 read "today's attendance is locked", not "you're not
                 the taker" (the latter is true but not the headline). --}}
            <div class="mt-2 inline-flex items-center gap-2 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-3 py-2">
              <x-icon name="alert" class="w-4 h-4" />
              {{ __('att.readonly.notPrimary') }}
            </div>
          @endif
        </div>

        @if ($isToday && $isPrimaryTeacher && $isClassDay && ! $isAfterNoonToday && ! $isBeforeSchoolDay)
          @php
            // Reflect what the click will actually do — the label must
            // never promise more than the system delivers:
            //   - 0 absent              → nothing to send, label stays "save"
            //   - N>0, send window open → "Save & notify N parents"
            //   - N>0, after-hours      → SmsService defers each row to
            //     the next window; label becomes "Save · delivers at :time"
            //     so the teacher knows the SMS is on autopilot, not lost.
            $isQuietNow = SmsService::isQuietNow();
            $nextWindowLabel = $isQuietNow ? SmsService::nextWindowOpenLabel() : null;
          @endphp
          <form
            method="POST" action="{{ route('attendance') }}"
            @submit="$refs.recordsField.value = JSON.stringify(Object.entries(records).map(([id, status]) => ({ id, status })))"
          >
            @csrf
            <input type="hidden" name="class_id" value="{{ $activeClass->id }}">
            <input type="hidden" name="date"     value="{{ $date }}">
            <input type="hidden" name="records"  x-ref="recordsField">
            <input type="hidden" x-ref="dirty" value="0">
            <x-button type="submit" size="lg" :variant="$isQuietNow ? 'secondary' : 'primary'">
              <span x-text="
                (() => {
                  const absent = Object.values(records).filter(v => v === 'absent').length;
                  if (absent === 0) return @js(__('att.cta.allPresent'));
                  if (@js($isQuietNow)) return @js(__('att.cta.savePaused', ['count' => '__N__', 'time' => $nextWindowLabel ?? ''])).replace('__N__', absent);
                  return @js(__('att.cta.notify', ['count' => '__N__'])).replace('__N__', absent);
                })()
              "></span>
            </x-button>
          </form>
        @endif
      </div>
    </header>

    {{-- Search + filter --}}
    <div class="flex gap-3 mb-4 items-center flex-wrap">
      <div class="flex-1 min-w-[200px] relative">
        <x-icon name="search" class="absolute left-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-[var(--color-ink-subtle)] pointer-events-none" />
        <input
          x-model="search"
          placeholder="{{ __('att.searchPlaceholder') }}"
          class="w-full bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] pl-11 pr-3.5 py-3 text-sm
                 placeholder:text-[var(--color-ink-faint)] hover:border-[var(--color-ink-faint)]
                 focus:border-[var(--color-accent)] focus:outline-none"
        >
      </div>
      <div class="flex gap-0.5 bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] p-1">
        <button type="button" @click="filter = 'all'"
                :class="filter === 'all' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] font-medium' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'"
                class="text-sm px-4 py-2.5 rounded-[var(--radius-sm)] transition-colors">{{ __('att.filter.all') }}</button>
        <button type="button" @click="filter = 'present'"
                :class="filter === 'present' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] font-medium' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'"
                class="text-sm px-4 py-2.5 rounded-[var(--radius-sm)] transition-colors">{{ __('att.filter.present') }}</button>
        <button type="button" @click="filter = 'absent'"
                :class="filter === 'absent' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] font-medium' : 'text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'"
                class="text-sm px-4 py-2.5 rounded-[var(--radius-sm)] transition-colors">{{ __('att.filter.absent') }}</button>
      </div>
    </div>

    {{-- Student list --}}
    <div class="space-y-2">
      <template x-for="s in students" :key="s.id">
        <div
          x-show="(!search || s.name.toLowerCase().includes(search.toLowerCase()) || s.parent_name.toLowerCase().includes(search.toLowerCase())) &&
                  (filter === 'all' || records[s.id] === filter)"
          :class="records[s.id] !== 'present' ? 'bg-[var(--color-danger-bg)]/30 border-[var(--color-danger)]/30' : ''"
          class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-4 flex items-center gap-4 transition-all"
        >
          <div class="w-11 h-11 rounded-full flex items-center justify-center font-semibold shrink-0 bg-[#E0EAFB] text-[#1F3F73]"
               x-text="s.name.split(' ').map(w => w[0]).join('').slice(0,2).toUpperCase()"></div>
          <div class="flex-1 min-w-0">
            <div class="font-serif text-lg text-[var(--color-ink)] truncate" x-text="s.name"></div>
            <div class="text-sm text-[var(--color-ink-subtle)] truncate"
                 x-text="`${s.parent_name} · ${s.parent_phone}`"></div>
          </div>
          <div class="flex items-center gap-2">
            <span class="text-sm font-medium" :class="records[s.id] === 'present' ? 'text-[var(--color-success)]' : 'text-[var(--color-danger)]'"
                  x-text="records[s.id] === 'present' ? '{{ __('att.filter.present') }}' : '{{ __('att.filter.absent') }}'"></span>
            <button type="button"
                    @click="records[s.id] = records[s.id] === 'present' ? 'absent' : 'present'"
                    @if (! $isToday || ! $isPrimaryTeacher || ! $isClassDay || $isAfterNoonToday || $isBeforeSchoolDay) disabled @endif
                    :class="records[s.id] === 'present' ? 'bg-[var(--color-success)]' : 'bg-[var(--color-border)]'"
                    @class([
                      'relative inline-flex h-8 w-14 items-center rounded-full transition-colors',
                      'opacity-50 cursor-not-allowed' => ! $isToday || ! $isPrimaryTeacher || ! $isClassDay || $isAfterNoonToday || $isBeforeSchoolDay,
                    ])>
              <span :class="records[s.id] === 'present' ? 'translate-x-7' : 'translate-x-1'"
                    class="inline-block h-6 w-6 rounded-full bg-white shadow-sm transition-transform"></span>
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
@endif
</x-layouts.app>
