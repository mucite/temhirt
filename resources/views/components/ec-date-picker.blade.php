@props([
  /**
   * Hidden-field name prefix. Default 'ec' yields ec_year / ec_month /
   * ec_day so server-side validation rules in controllers stay consistent.
   */
  'name'           => 'ec',

  /** Show the time picker (hour + minute). Hidden field is `timeFieldName` (HH:MM). */
  'withTime'       => false,

  /** Form field name for the combined HH:MM time. Default 'time' matches
   *  the existing AnnouncementsController convention. Override only if a
   *  page mounts two pickers and needs distinct time fields. */
  'timeFieldName'  => 'time',

  /**
   * Future-only mode: hide past months/days when on the current year/month.
   * Default true — most use-cases (holidays, events) are about scheduling
   * forward. Pass :future-only="false" for retrospective date entry.
   */
  'futureOnly'     => true,

  /**
   * Show prop carries through as an Alpine expression so the parent can
   * conditionally hide the whole picker without wrapping it. null = always
   * shown. Pass a string like "needsDate" and the parent's x-data scope
   * supplies the variable.
   */
  'show'           => null,
  'showTime'       => null,

  /** EC defaults — typically computed server-side via EthiopianDate::nowEc(). */
  'initialY'       => null,
  'initialM'       => null,
  'initialD'       => null,
  'initialHour'    => 9,
  'initialMinute'  => 0,

  /** EC year list + month-name map. Computed server-side; passed in. */
  'ecYears'        => [],
  'ecMonths'       => [],
])

@php
  // Server-side defaults for "today in EC" when caller didn't pass them.
  // Lets call sites be terse: <x-ec-date-picker /> just works.
  if ($initialY === null || $initialM === null || $initialD === null) {
      [$ty, $tm, $td] = \App\Support\EthiopianDate::nowEc();
      $initialY ??= $ty;
      $initialM ??= $tm;
      $initialD ??= $td;
  }
  if (empty($ecYears))  $ecYears  = range($initialY, $initialY + 2);
  if (empty($ecMonths)) $ecMonths = \App\Support\EthiopianDate::monthNames(app()->getLocale());

  $todayY = $initialY; $todayM = $initialM; $todayD = $initialD;
  // When the caller passes a specific initial date that's earlier than
  // today, we still need today's values to anchor the future-only floor.
  // EthiopianDate::nowEc gives the actual today.
  [$todayY, $todayM, $todayD] = \App\Support\EthiopianDate::nowEc();

  // A hidden picker must not submit: x-show only hides, so without this a
  // "General" announcement posted today's date + 09:00 and the review
  // page showed a date the user never picked. Disabled inputs are left
  // out of the form post.
  $dateOff = $show !== null ? ':disabled="!('.e($show).')"' : '';
  $timeCond = collect([$show, $showTime])->filter()->map(fn ($c) => "($c)")->implode(' && ');
  $timeOff = $timeCond !== '' ? ':disabled="!('.e($timeCond).')"' : '';
@endphp

{{-- Self-contained Alpine scope so the component composes cleanly inside
     other forms (the parent's x-data still works — Alpine nests). --}}
<div
  @if($show !== null) x-show="{{ $show }}" @endif
  x-data="{
    todayY: {{ $todayY }}, todayM: {{ $todayM }}, todayD: {{ $todayD }},
    ecYear:  {{ (int) $initialY }},
    ecMonth: {{ (int) $initialM }},
    ecDay:   {{ (int) $initialD }},
    hour24:  {{ (int) $initialHour }},
    minute:  {{ (int) $initialMinute }},
    months:  {{ Js::from($ecMonths) }},
    years:   {{ Js::from(array_values($ecYears)) }},
    open: null,
    futureOnly: {{ $futureOnly ? 'true' : 'false' }},

    // Pagumē (13) has 5 days normal, 6 in EC-leap years (year before a
    // Gregorian leap). Other months are always 30 days.
    get daysInMonth() {
      if (this.ecMonth !== 13) return 30;
      return ((this.ecYear + 1) % 4 === 0) ? 6 : 5;
    },

    // Future-only floors. When the picked year+month matches today's
    // year+month, hide months/days before today's. Picking a future year
    // releases the floor.
    get minMonth() {
      return (this.futureOnly && this.ecYear === this.todayY) ? this.todayM : 1;
    },
    get minDay() {
      return (this.futureOnly && this.ecYear === this.todayY && this.ecMonth === this.todayM)
        ? this.todayD : 1;
    },
    get monthOptions() {
      return Object.entries(this.months).filter(([n]) => +n >= this.minMonth);
    },
    get dayOptions() {
      const out = [];
      for (let i = this.minDay; i <= this.daysInMonth; i++) out.push(i);
      return out;
    },

    // Time helpers — daytime only (6am–6pm). Stored 24h, displayed with
    // both Western 12h and Ethiopian-clock labels for clarity.
    get hour12() { const h = this.hour24 % 12; return h === 0 ? 12 : h; },
    get period() { return this.hour24 < 12 ? 'AM' : 'PM'; },
    get timeAt() {
      return String(this.hour24).padStart(2,'0') + ':' + String(this.minute).padStart(2,'0');
    },
    ethTime(h) {
      // Ethiopian clock, same rules as App\Support\EthiopianTime so the
      // picker label matches the time the parent's SMS will state:
      // 6am = ጠዋት 12, 9am = ጠዋት 3, 12pm = ከቀኑ 6, 5pm = ከቀኑ 11,
      // 6pm = ምሽት 12, 9pm = ማታ 3.
      const hour = ((h + 5) % 12) + 1;
      const period = h >= 6 && h < 12 ? 'ጠዋት'
        : h >= 12 && h < 18 ? 'ከቀኑ'
        : h >= 18 && h < 21 ? 'ምሽት'
        : h >= 21 ? 'ማታ' : 'ሌሊት';
      return period + ' ' + hour;
    },
    monthName(n) { return this.months[n] || ''; },
  }"
  x-effect="
    if (ecMonth < minMonth) ecMonth = minMonth;
    if (ecDay < minDay) ecDay = minDay;
    if (ecDay > daysInMonth) ecDay = daysInMonth;
  "
  @click.outside="open = null"
>
  {{-- Date row (year / month / day) ────────────────────────── --}}
  <div class="grid grid-cols-3 gap-2">

    {{-- Year --}}
    <div class="relative">
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('ec.year') }}</label>
      <input type="hidden" name="{{ $name }}_year" :value="ecYear" {!! $dateOff !!}>
      <button type="button" @click="open = open === 'year' ? null : 'year'"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span class="text-[var(--color-ink)] tabular-nums" x-text="ecYear"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'year' && 'rotate-180'"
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
                  class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)] flex items-center justify-between tabular-nums">
            <span x-text="y"></span>
            <template x-if="ecYear === y">
              <x-icon name="check" class="w-5 h-5 text-[var(--color-accent-text)] shrink-0" />
            </template>
          </button>
        </template>
      </div>
    </div>

    {{-- Month --}}
    <div class="relative">
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('ec.month') }}</label>
      <input type="hidden" name="{{ $name }}_month" :value="ecMonth" {!! $dateOff !!}>
      <button type="button" @click="open = open === 'month' ? null : 'month'"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span class="text-[var(--color-ink)] truncate" x-text="monthName(ecMonth)"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'month' && 'rotate-180'"
             fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      <div x-show="open === 'month'" x-transition.scale.origin.top
           class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
           style="display: none">
        <template x-for="entry in monthOptions" :key="entry[0]">
          <button type="button" @click="ecMonth = +entry[0]; open = null"
                  :class="ecMonth === +entry[0] ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                  class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)] flex items-center justify-between gap-2">
            <span class="truncate" x-text="entry[1]"></span>
            <template x-if="ecMonth === +entry[0]">
              <x-icon name="check" class="w-5 h-5 text-[var(--color-accent-text)] shrink-0" />
            </template>
          </button>
        </template>
      </div>
    </div>

    {{-- Day --}}
    <div class="relative">
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('ec.day') }}</label>
      <input type="hidden" name="{{ $name }}_day" :value="ecDay" {!! $dateOff !!}>
      <button type="button" @click="open = open === 'day' ? null : 'day'"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span class="text-[var(--color-ink)] tabular-nums" x-text="ecDay"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'day' && 'rotate-180'"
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
                  class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)] flex items-center justify-between tabular-nums">
            <span x-text="d"></span>
            <template x-if="ecDay === d">
              <x-icon name="check" class="w-5 h-5 text-[var(--color-accent-text)] shrink-0" />
            </template>
          </button>
        </template>
      </div>
    </div>
  </div>

  @if ($withTime)
    {{-- Time row (hour / minute) ──────────────────────────── --}}
    <div
      @if($showTime !== null) x-show="{{ $showTime }}" @endif
      class="mt-3 flex items-end gap-2 flex-wrap">
      <input type="hidden" name="{{ $timeFieldName }}" :value="timeAt" {!! $timeOff !!}>

      <div class="relative">
        <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('ec.time.hour') }}</label>
        <button type="button" @click="open = open === 'h' ? null : 'h'"
                class="min-w-[7rem] flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                       rounded-[var(--radius-md)] px-2.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                       focus:border-[var(--color-accent)] focus:outline-none transition-colors">
          <span class="text-[var(--color-ink)] tabular-nums">
            <span x-text="String(hour12).padStart(2,'0')"></span>:<span x-text="String(minute).padStart(2,'0')"></span>
            <span class="text-sm text-[var(--color-ink-subtle)] ml-0.5" x-text="period"></span>
          </span>
          <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'h' && 'rotate-180'"
               fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
          </svg>
        </button>
        <div x-show="open === 'h'" x-transition.scale.origin.top
             class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                    rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[260px] overflow-y-auto min-w-[12rem]"
             style="display: none">
          <template x-for="h in [6,7,8,9,10,11,12,13,14,15,16,17,18]" :key="h">
            <button type="button" @click="hour24 = h; open = null"
                    :class="hour24 === h ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                    class="w-full flex items-center justify-between gap-3 py-3 px-3 rounded-[var(--radius-sm)] text-sm">
              <span class="tabular-nums"
                    :class="hour24 === h ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">
                <span x-text="String(h % 12 === 0 ? 12 : h % 12).padStart(2,'0')"></span>:00
                <span class="text-sm text-[var(--color-ink-subtle)] ml-0.5" x-text="h < 12 ? 'AM' : 'PM'"></span>
              </span>
              <span class="text-sm text-[var(--color-ink-subtle)]" x-text="ethTime(h)"></span>
            </button>
          </template>
        </div>
      </div>

      <div class="relative">
        <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('ec.time.minute') }}</label>
        <button type="button" @click="open = open === 'm' ? null : 'm'"
                class="w-16 flex items-center justify-between gap-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                       rounded-[var(--radius-md)] px-2 py-3 text-sm hover:border-[var(--color-ink-faint)]
                       focus:border-[var(--color-accent)] focus:outline-none transition-colors">
          <span class="tabular-nums text-[var(--color-ink)]" x-text="String(minute).padStart(2,'0')"></span>
          <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open === 'm' && 'rotate-180'"
               fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
          </svg>
        </button>
        <div x-show="open === 'm'" x-transition.scale.origin.top
             class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                    rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1"
             style="display: none">
          <template x-for="mm in [0, 15, 30, 45]" :key="mm">
            <button type="button" @click="minute = mm; open = null"
                    :class="minute === mm ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                    class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)] tabular-nums">
              <span x-text="String(mm).padStart(2,'0')"></span>
            </button>
          </template>
        </div>
      </div>
    </div>
  @endif
</div>
