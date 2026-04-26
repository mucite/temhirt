@php
  // $editing is the Announcement when this view is shown via /edit, else null.
  // When editing, prefill every Alpine x-data field from the draft so the
  // user keeps what they typed; new-compose falls back to legacy defaults.
  $isEditing  = isset($editing) && $editing !== null;
  $initType   = $isEditing ? $editing->type     : 'general';
  // Holiday-greeting deep-link: Settings → School → Holidays passes the
  // holiday name in ?prefill_title=… so one tap opens the composer with
  // a starter title. Capped at 200 chars defensively.
  $initTitle  = $isEditing
    ? $editing->title
    : mb_substr((string) request()->query('prefill_title', ''), 0, 200);
  $initBody   = $isEditing ? $editing->body     : '';
  $initClass  = $isEditing
    ? ($editing->class_id ?? '')
    : ($canBroadcastSchoolWide ? '' : ($classes->first()->id ?? ''));

  // Time → hour24 + minute
  $initTime   = $editingExtra['time'] ?? null;
  $initHour24 = $initTime ? (int) substr($initTime, 0, 2) : 9;
  $initMinute = $initTime ? (int) substr($initTime, 3, 2) : 0;
  // Clamp to daytime — if a stored time fell outside (legacy), snap to 9am.
  if ($initHour24 < 6 || $initHour24 > 18) { $initHour24 = 9; $initMinute = 0; }

  // EC date pick → today if no draft date
  $initEcY = $editingEc['y'] ?? $ecToday['y'];
  $initEcM = $editingEc['m'] ?? $ecToday['m'];
  $initEcD = $editingEc['d'] ?? $ecToday['d'];
@endphp

<x-layouts.app>
<x-slot:title>{{ $isEditing ? __('ann.edit.title') : __('ann.compose.title') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('announcements') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.announcements') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ $isEditing ? __('ann.edit.title') : __('ann.new') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.compose.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('ann.compose.subtitle') }}</p>
</header>

  @include('layouts.partials.sms-quiet-banner')

@if (! $canBroadcastSchoolWide && $classes->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-8 max-w-md mx-auto">
      <div class="font-serif text-xl text-[var(--color-ink)] mb-2">{{ __('ann.compose.noPrimaryClass.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('ann.compose.noPrimaryClass.desc') }}</p>
      <div class="mt-5">
        <x-button variant="secondary" :href="route('announcements')">{{ __('btn.cancel') }}</x-button>
      </div>
    </div>
  </x-card>
@else

<form method="POST"
      action="{{ $isEditing ? route('announcements.update', $editing->id) : route('announcements') }}"
      x-data="{
        type: '{{ $initType }}',
        title: @js($initTitle),
        body: @js($initBody),
        classId: '{{ $initClass }}',
        // Daytime-only event time picker. School activities happen between
        // sunrise (~6am) and sunset (~6pm) — so the hour list is restricted
        // to 6–18 (24h). Stored internally as 24h; submitted as H:i.
        hour24: {{ $initHour24 }}, minute: {{ $initMinute }},
        get timeAt() {
          return String(this.hour24).padStart(2, '0') + ':' + String(this.minute).padStart(2, '0');
        },
        get hour12() { const h = this.hour24 % 12; return h === 0 ? 12 : h; },
        get period()  { return this.hour24 < 12 ? 'AM' : 'PM'; },
        // Ethiopian time labels (12-hour day starting at sunrise).
        // Mapping: 6am=12 ሌሊት, 7-11am=1-5 ጠዋት, 12pm=6 ቀን,
        //          1-5pm=7-11 ቀን, 6pm=12 ምሽት.
        ethTime(h) {
          if (h === 6)  return '12 ሌሊት';
          if (h <= 11)  return (h - 6) + ' ጠዋት';
          if (h === 12) return '6 ቀን';
          if (h <= 17)  return (h - 6) + ' ቀን';
          return '12 ምሽት';
        },
        get needsDate() { return this.type === 'event' || this.type === 'exam' || this.type === 'holiday'; },
        get needsTime() { return this.type === 'event'; },
      }">
  @csrf
  @if ($isEditing) @method('PATCH') @endif

  <input type="hidden" name="type"     :value="type">
  <input type="hidden" name="class_id" :value="classId">

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-3">{{ __('ann.compose.type') }}</div>
    <div class="flex gap-1.5 flex-wrap">
      @foreach ([
        ['general', __('ann.type.general')],
        ['event',   __('ann.type.event')],
        ['exam',    __('ann.type.exam')],
        ['holiday', __('ann.type.holiday')],
      ] as [$id, $label])
        <button type="button" @click="type = '{{ $id }}'"
                :class="type === '{{ $id }}'
                  ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]'
                  : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                class="text-sm font-medium text-left px-3 py-2 rounded-[var(--radius-md)] border transition-colors min-w-[120px]">
          {{ $label }}
        </button>
      @endforeach
    </div>
  </x-card>

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-3">{{ __('ann.compose.message') }}</div>
    <div class="space-y-4">
      <x-input name="title" :label="__('ann.compose.fieldTitle')" x-model="title" required />
      <x-textarea name="body" :label="__('ann.compose.fieldBody')" x-model="body" :maxlength="500" required />

      {{-- EC date picker: 3 selects (year / month / day) in the Ethiopian
           calendar. Server converts to Gregorian via Andegna before storage.
           Time stays a native input — there's no calendar quirk on hours. --}}
      <div x-show="needsDate"
           x-data="{
             ecYear: {{ $initEcY }},
             ecMonth: {{ $initEcM }},
             ecDay: {{ $initEcD }},
             months: {{ Js::from($ecMonths) }},
             years: {{ Js::from(array_values($ecYears)) }},
             open: null,           // 'year' | 'month' | 'day' | null
             // Pagumē (month 13) has only 5 days in normal years and 6 in
             // EC leap years (the year before a Gregorian leap). Other
             // months are always 30 days.
             get daysInMonth() {
               if (this.ecMonth !== 13) return 30;
               return ((this.ecYear + 1) % 4 === 0) ? 6 : 5;
             },
             get dayOptions() { return Array.from({ length: this.daysInMonth }, (_, i) => i + 1); },
             monthName(n) { return this.months[n] || ''; },
           }"
           x-effect="if (ecDay > daysInMonth) ecDay = daysInMonth"
           @click.outside="open = null"
           class="grid grid-cols-1 sm:grid-cols-3 gap-3">

        {{-- ── Year picker ────────────────────────────── --}}
        <div class="relative">
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('ec.year') }}</label>
          <input type="hidden" name="ec_year" :value="ecYear" :required="needsDate">
          <button type="button" @click="open = open === 'year' ? null : 'year'"
                  class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            <span class="text-[var(--color-ink)] tabular-nums" x-text="ecYear"></span>
            <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'year' && 'rotate-180'"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
            </svg>
          </button>
          <div x-show="open === 'year'" x-transition.scale.origin.top
               class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[260px] overflow-y-auto"
               style="display: none">
            <template x-for="y in years" :key="y">
              <button type="button" @click="ecYear = y; open = null"
                      :class="ecYear === y ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                      class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between tabular-nums">
                <span x-text="y"></span>
                <template x-if="ecYear === y">
                  <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
                </template>
              </button>
            </template>
          </div>
        </div>

        {{-- ── Month picker ───────────────────────────── --}}
        <div class="relative">
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('ec.month') }}</label>
          <input type="hidden" name="ec_month" :value="ecMonth" :required="needsDate">
          <button type="button" @click="open = open === 'month' ? null : 'month'"
                  class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            <span class="text-[var(--color-ink)] truncate" x-text="monthName(ecMonth)"></span>
            <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'month' && 'rotate-180'"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
            </svg>
          </button>
          <div x-show="open === 'month'" x-transition.scale.origin.top
               class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
               style="display: none">
            @foreach ($ecMonths as $n => $name)
              <button type="button" @click="ecMonth = {{ $n }}; open = null"
                      :class="ecMonth === {{ $n }} ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                      class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between gap-2">
                <span class="truncate">{{ $name }}</span>
                <template x-if="ecMonth === {{ $n }}">
                  <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
                </template>
              </button>
            @endforeach
          </div>
        </div>

        {{-- ── Day picker ─────────────────────────────── --}}
        <div class="relative">
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('ec.day') }}</label>
          <input type="hidden" name="ec_day" :value="ecDay" :required="needsDate">
          <button type="button" @click="open = open === 'day' ? null : 'day'"
                  class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            <span class="text-[var(--color-ink)] tabular-nums" x-text="ecDay"></span>
            <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'day' && 'rotate-180'"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
            </svg>
          </button>
          <div x-show="open === 'day'" x-transition.scale.origin.top
               class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[260px] overflow-y-auto"
               style="display: none">
            <template x-for="d in dayOptions" :key="d">
              <button type="button" @click="ecDay = d; open = null"
                      :class="ecDay === d ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                      class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between tabular-nums">
                <span x-text="d"></span>
                <template x-if="ecDay === d">
                  <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
                </template>
              </button>
            </template>
          </div>
        </div>

        {{-- ── Live preview + time picker ─────────────── --}}
        <div class="sm:col-span-3 flex items-center gap-3 flex-wrap">
          <div class="text-xs text-[var(--color-ink-muted)] flex-1 min-w-0">
            <span class="uppercase tracking-wider text-[10px] text-[var(--color-ink-subtle)] mr-1.5">{{ __('ec.preview') }}</span>
            <span class="font-serif text-sm text-[var(--color-ink)]" x-text="`${monthName(ecMonth)} ${ecDay}, ${ecYear}`"></span>
          </div>
          {{-- Daytime-only time picker. School activities happen between
               sunrise (~6am) and sunset (~6pm), so the hour list is fixed
               to 6–18 (Gregorian) with the Ethiopian-clock equivalent
               shown next to each — 6am = "12 ሌሊት", 7am = "1 ጠዋት", etc.
               Hidden `time` field still carries 24h H:i for the controller. --}}
          <div x-show="needsTime"
               x-data="{ tOpen: null }"
               @click.outside="tOpen = null"
               class="flex items-end gap-2 shrink-0">
            <input type="hidden" name="time" :value="timeAt" :required="needsTime">

            {{-- Hour (6am–6pm, with Ethiopian-clock label) --}}
            <div class="relative">
              <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('ec.time.hour') }}</label>
              <button type="button" @click="tOpen = tOpen === 'h' ? null : 'h'"
                      class="min-w-[7rem] flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                             rounded-[var(--radius-md)] px-2.5 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                             focus:border-[var(--color-accent)] focus:outline-none transition-colors">
                <span class="text-[var(--color-ink)] tabular-nums">
                  <span x-text="String(hour12).padStart(2,'0')"></span>:<span x-text="String(minute).padStart(2,'0')"></span>
                  <span class="text-[10px] text-[var(--color-ink-subtle)] ml-0.5" x-text="period"></span>
                </span>
                <svg class="w-3.5 h-3.5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="tOpen === 'h' && 'rotate-180'"
                     fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
                </svg>
              </button>
              <div x-show="tOpen === 'h'" x-transition.scale.origin.top
                   class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                          rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[260px] overflow-y-auto min-w-[12rem]"
                   style="display: none">
                <template x-for="h in [6,7,8,9,10,11,12,13,14,15,16,17,18]" :key="h">
                  <button type="button" @click="hour24 = h; tOpen = null"
                          :class="hour24 === h ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                          class="w-full flex items-center justify-between gap-3 py-1.5 px-2.5 rounded-[var(--radius-sm)] text-sm">
                    <span class="tabular-nums"
                          :class="hour24 === h ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">
                      <span x-text="String(h % 12 === 0 ? 12 : h % 12).padStart(2,'0')"></span>:00
                      <span class="text-[10px] text-[var(--color-ink-subtle)] ml-0.5" x-text="h < 12 ? 'AM' : 'PM'"></span>
                    </span>
                    <span class="text-[11px] text-[var(--color-ink-subtle)]" x-text="ethTime(h)"></span>
                  </button>
                </template>
              </div>
            </div>

            {{-- Minute --}}
            <div class="relative">
              <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('ec.time.minute') }}</label>
              <button type="button" @click="tOpen = tOpen === 'm' ? null : 'm'"
                      class="w-16 flex items-center justify-between gap-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                             rounded-[var(--radius-md)] px-2 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                             focus:border-[var(--color-accent)] focus:outline-none transition-colors">
                <span class="tabular-nums text-[var(--color-ink)]" x-text="String(minute).padStart(2,'0')"></span>
                <svg class="w-3.5 h-3.5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="tOpen === 'm' && 'rotate-180'"
                     fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
                </svg>
              </button>
              <div x-show="tOpen === 'm'" x-transition.scale.origin.top
                   class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                          rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1"
                   style="display: none">
                <template x-for="m in [0, 15, 30, 45]" :key="m">
                  <button type="button" @click="minute = m; tOpen = null"
                          :class="minute === m ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                          class="w-full text-left px-3 py-1.5 text-sm rounded-[var(--radius-sm)] tabular-nums">
                    <span x-text="String(m).padStart(2,'0')"></span>
                  </button>
                </template>
              </div>
            </div>
          </div>
        </div>

        {{-- Ethiopian-time hint under the time picker --}}
        <div x-show="needsTime" class="sm:col-span-3 text-[11px] text-[var(--color-ink-subtle)] mt-1">
          <span x-text="ethTime(hour24) + ' (' + String(hour12).padStart(2,'0') + ':' + String(minute).padStart(2,'0') + ' ' + period + ')'"></span>
        </div>

        <div class="sm:col-span-3 text-[11px] text-[var(--color-ink-subtle)]">
          {{ __('ann.compose.dateHint') }}
        </div>
      </div>
    </div>
  </x-card>

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('ann.compose.audience') }}</div>
    @if (! $canBroadcastSchoolWide)
      <p class="text-xs text-[var(--color-ink-subtle)] mb-3">{{ __('ann.compose.teacherNote') }}</p>
    @endif
    <div class="space-y-2 mt-3">
      @if ($canBroadcastSchoolWide)
        <label class="flex items-center gap-3 p-3 rounded-md border border-[var(--color-border)] hover:border-[var(--color-ink-faint)] cursor-pointer">
          <input type="radio" name="audience_choice" value="" x-model="classId" :checked="classId === ''">
          <div class="flex-1">
            <div class="text-sm text-[var(--color-ink)]">{{ __('ann.compose.allParents') }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('ann.compose.familyCount', ['count' => $totalStudents]) }}</div>
          </div>
        </label>
      @endif
      @foreach ($classes as $c)
        <label class="flex items-center gap-3 p-3 rounded-md border border-[var(--color-border)] hover:border-[var(--color-ink-faint)] cursor-pointer">
          <input type="radio" name="audience_choice" value="{{ $c->id }}" x-model="classId">
          <div class="flex-1">
            <div class="text-sm text-[var(--color-ink)]">{{ __('ann.compose.classOnly', ['class' => $c->name]) }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('ann.compose.parentCount', ['count' => $c->student_count ?? 0]) }}</div>
          </div>
        </label>
      @endforeach
    </div>
  </x-card>

  <div class="flex justify-end gap-2">
    <x-button variant="secondary"
              :href="$isEditing ? route('announcements.confirm', $editing->id) : route('announcements')">
      {{ __('btn.cancel') }}
    </x-button>
    <x-button type="submit" size="lg">
      <x-icon name="{{ $isEditing ? 'check' : 'megaphone' }}" class="w-4 h-4" />
      {{ $isEditing ? __('ann.edit.review') : __('ann.compose.review') }}
    </x-button>
  </div>
</form>
@endif
</x-layouts.app>
