<x-layouts.app>
<x-slot:title>{{ __('set.section.school') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.school') }}</span>
</div>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.school') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.school.desc') }}</p>
  </div>
  <a href="{{ route('settings.subjects') }}"
     class="inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)]
            hover:text-[var(--color-accent)] hover:underline underline-offset-4">
    <x-icon name="arrow-right" class="w-3.5 h-3.5" />
    {{ __('set.section.subjects') }} →
  </a>
</header>

<x-card padding="lg">
  <form method="POST" action="{{ route('settings.school') }}" class="space-y-4">
    @csrf
    <x-input name="name"    :label="__('auth.signup.schoolName')"  :value="$me->school->name" required />
    <x-input name="phone"   :label="__('auth.signup.schoolPhone')" :value="$me->school->phone"
             inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
             :hint="__('common.phoneHint')" required />
    <x-input name="address" :label="__('set.school.address')"      :value="$me->school->address" />

    {{-- Saturday-class toggle. Mon-Fri is the default for ~99% of
         Ethiopian schools; Sunday is universally off (already enforced by
         SMS quiet hours). The single switch covers the only remaining
         knob: does this school run on Saturday? Off by default. The DB
         still stores the full class_days array so isClassDay() / holidays /
         attendance gating all keep their existing semantics. --}}
    @php
      $saturdayClass = in_array(6, $me->school->effectiveClassDays(), true);
    @endphp
    <div id="class-days">
      <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">
        {{ __('set.school.classDays.label') }}
      </label>
      <label class="flex items-center gap-3 cursor-pointer py-1">
        <input type="checkbox" name="saturday_class" value="1" @checked($saturdayClass)
               class="w-4 h-4 rounded border-[var(--color-border)] text-[var(--color-accent)] focus:ring-[var(--color-accent)]/30">
        <span class="text-sm text-[var(--color-ink)]">{{ __('set.school.classDays.saturday') }}</span>
      </label>
      <p class="text-xs text-[var(--color-ink-subtle)] mt-1.5">{{ __('set.school.classDays.hint') }}</p>
    </div>

    <div class="flex justify-end">
      <x-button type="submit">{{ __('btn.save') }}</x-button>
    </div>
  </form>
</x-card>

{{-- ── Holidays ─────────────────────────────────────────────
     Per-school list of off-dates. Composes with class_days above:
     a date is a class day only if the weekday is in class_days AND
     the date is NOT in this list. Drives attendance (no roster, no
     absent-default) and SMS gating (no absent-alert blast on Easter).
     Greetings (Happy Easter, Eid Mubarak) come from /announcements;
     each upcoming holiday shows a one-tap link that pre-fills the
     announcement composer with a starter line. --}}
<x-card padding="lg" class="mt-4">
  <div class="font-serif text-xl text-[var(--color-ink)] mb-1">{{ __('set.school.holidays.title') }}</div>
  <p class="text-sm text-[var(--color-ink-muted)] mb-4">{{ __('set.school.holidays.desc') }}</p>

  {{-- Ethiopian-calendar date picker — same fancy Alpine dropdown the
       announcements composer uses, so the date UX is consistent
       everywhere principals enter dates. The controller converts to
       Gregorian via Andegna before storing. --}}
  <form method="POST" action="{{ route('settings.school.holidays.add') }}"
        class="space-y-3 mb-4"
        x-data="{
          todayY: {{ $ecY }}, todayM: {{ $ecM }}, todayD: {{ $ecD }},
          ecYear: {{ $ecY }},
          ecMonth: {{ $ecM }},
          ecDay: {{ $ecD }},
          months: {{ Js::from($ecMonths) }},
          years: {{ Js::from(array_values($ecYears)) }},
          open: null,
          // Future-only floors. We can't add a holiday for a date that's
          // already passed — there's no school day to spare. Year is
          // always current or future (the years[] array already starts at
          // today's year). Month floor is today's month when we're still
          // on the current year, otherwise 1. Day floor follows the same
          // logic for the current month.
          get minMonth() { return this.ecYear === this.todayY ? this.todayM : 1; },
          get minDay() {
            return (this.ecYear === this.todayY && this.ecMonth === this.todayM)
              ? this.todayD : 1;
          },
          get monthOptions() { return Object.entries(this.months).filter(([n]) => +n >= this.minMonth); },
          // Pagumē (13) has 5 days normal, 6 in EC-leap years (the year
          // before a Gregorian leap). All other EC months are 30 days.
          get daysInMonth() {
            if (this.ecMonth !== 13) return 30;
            return ((this.ecYear + 1) % 4 === 0) ? 6 : 5;
          },
          get dayOptions() {
            const start = this.minDay;
            const end = this.daysInMonth;
            const out = [];
            for (let i = start; i <= end; i++) out.push(i);
            return out;
          },
          monthName(n) { return this.months[n] || ''; },
        }"
        x-effect="
          if (ecMonth < minMonth) ecMonth = minMonth;
          if (ecDay < minDay) ecDay = minDay;
          if (ecDay > daysInMonth) ecDay = daysInMonth;
        "
        @click.outside="open = null">
    @csrf

    <div class="grid grid-cols-3 gap-2">
      {{-- Year --}}
      <div class="relative">
        <input type="hidden" name="ec_year" :value="ecYear">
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

      {{-- Month --}}
      <div class="relative">
        <input type="hidden" name="ec_month" :value="ecMonth">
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
          <template x-for="entry in monthOptions" :key="entry[0]">
            <button type="button" @click="ecMonth = +entry[0]; open = null"
                    :class="ecMonth === +entry[0] ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)] text-[var(--color-ink)]'"
                    class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between gap-2">
              <span class="truncate" x-text="entry[1]"></span>
              <template x-if="ecMonth === +entry[0]">
                <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
              </template>
            </button>
          </template>
        </div>
      </div>

      {{-- Day --}}
      <div class="relative">
        <input type="hidden" name="ec_day" :value="ecDay">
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
    </div>

    {{-- Server-side backstop: even if a crafted POST sneaks a past date
         past the dropdowns, the controller refuses dates older than today. --}}

    <div class="flex flex-col sm:flex-row gap-2">
      <input type="text" name="name" maxlength="100"
             placeholder="{{ __('set.school.holidays.namePlaceholder') }}"
             class="flex-1 min-w-0 bg-[var(--color-surface)] border border-[var(--color-border)]
                    rounded-[var(--radius-md)] px-3 py-2 text-sm text-[var(--color-ink)]
                    placeholder:text-[var(--color-ink-faint)] focus:border-[var(--color-accent)] focus:outline-none">
      <x-button type="submit" size="sm">{{ __('set.school.holidays.add') }}</x-button>
    </div>
  </form>

  @if ($holidays->isEmpty())
    <div class="text-sm text-[var(--color-ink-subtle)] py-3 border-t border-[var(--color-border)]">
      {{ __('set.school.holidays.empty') }}
    </div>
  @else
    <div class="border-t border-[var(--color-border)]">
      @foreach ($holidays as $h)
        @php
          $hDate = \Carbon\Carbon::parse($h->date);
          $isPast = $hDate->isPast() && ! $hDate->isToday();
          // Pre-fill an announcement composer for greeting one-taps.
          // We don't pre-pick a template; just seed the title with the
          // holiday name (or "Holiday greeting" when the principal didn't
          // bother naming the date) so the principal still picks the
          // template that matches the audience.
          $greetingTitle = $h->name ?: __('set.school.holidays.defaultGreetingTitle');
        @endphp
        <div class="flex items-center justify-between gap-3 py-3 border-b border-[var(--color-border)]/50 last:border-0 flex-wrap">
          <div class="min-w-0">
            <div class="font-mono text-sm tabular-nums {{ $isPast ? 'text-[var(--color-ink-subtle)]' : 'text-[var(--color-ink)]' }}">
              {{ ec_date($hDate, 'short') }}
              <span class="text-[var(--color-ink-subtle)] text-xs">· {{ $hDate->isoFormat('dddd') }}</span>
            </div>
            @if ($h->name)
              <div class="text-sm {{ $isPast ? 'text-[var(--color-ink-subtle)]' : 'text-[var(--color-ink-muted)]' }}">{{ $h->name }}</div>
            @endif
          </div>
          <div class="flex items-center gap-1">
            @if (! $isPast)
              <a href="{{ route('announcements.create') }}?prefill_title={{ urlencode($greetingTitle) }}"
                 title="{{ __('set.school.holidays.sendGreeting') }}"
                 class="inline-flex items-center gap-1 text-xs px-2.5 py-1.5 rounded-[var(--radius-sm)]
                        text-[var(--color-accent)] hover:bg-[var(--color-elevated)]">
                <x-icon name="message" class="w-3.5 h-3.5" />
                {{ __('set.school.holidays.sendGreeting') }}
              </a>
            @endif
            <form method="POST" action="{{ route('settings.school.holidays.remove', $h->id) }}">
              @csrf @method('DELETE')
              <button type="submit"
                      class="inline-flex items-center justify-center w-8 h-8 rounded-[var(--radius-sm)]
                             text-[var(--color-ink-subtle)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-danger)]"
                      aria-label="{{ __('btn.remove') }}">
                <x-icon name="trash" class="w-4 h-4" />
              </button>
            </form>
          </div>
        </div>
      @endforeach
    </div>
  @endif
</x-card>

{{-- SMS sender: read-only. Set by platform staff after operator approval. --}}
@php
  $customSender   = $me->school->effectiveSmsSender();
  $platformSender = config('services.afro.sender', 'Temhirt');
  $supportEmail   = config('services.support.email');
  $supportPhone   = config('services.support.phone');
  // Strip everything but digits and the leading + for the tel: link.
  $supportPhoneTel = preg_replace('/[^\d+]/', '', $supportPhone ?? '');
@endphp
<x-card padding="lg" class="mt-4">
  <div class="flex items-start justify-between gap-3 mb-3 flex-wrap">
    <div>
      <div class="font-serif text-base text-[var(--color-ink)]">{{ __('set.school.sms.title') }}</div>
      <div class="text-xs text-[var(--color-ink-muted)] mt-1">{{ __('set.school.sms.desc') }}</div>
    </div>
    @if ($customSender)
      <x-badge variant="success">{{ __('set.school.sms.badge.custom') }}</x-badge>
    @else
      <x-badge>{{ __('set.school.sms.badge.platform') }}</x-badge>
    @endif
  </div>

  <div class="bg-[var(--color-elevated)] border border-[var(--color-border)] rounded-[var(--radius-md)] px-4 py-3 flex items-center justify-between gap-3">
    <div class="min-w-0">
      <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">
        {{ __('set.school.sms.activeLabel') }}
      </div>
      <div class="font-mono text-base text-[var(--color-ink)] tabular-nums truncate">
        {{ $customSender ?? $platformSender }}
      </div>
    </div>
    <x-icon name="message" class="w-5 h-5 text-[var(--color-ink-subtle)] shrink-0" />
  </div>

  <p class="text-xs text-[var(--color-ink-muted)] mt-3 leading-relaxed">
    @if ($customSender)
      {{ __('set.school.sms.help.custom', ['sender' => $customSender]) }}
    @else
      {{ __('set.school.sms.help.platform') }}
    @endif
  </p>

  {{-- Contact support — visible call-to-action, two channels --}}
  <div class="mt-4 bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              rounded-[var(--radius-md)] p-4">
    <div class="flex items-start gap-3">
      <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-accent-soft)] text-[var(--color-accent)]
                  flex items-center justify-center shrink-0">
        <x-icon name="message" class="w-4 h-4" />
      </div>
      <div class="min-w-0 flex-1">
        <div class="text-sm font-medium text-[var(--color-ink)]">{{ __('support.contactTitle') }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">{{ __('support.contactDesc') }}</div>

        <div class="flex flex-col sm:flex-row gap-2 mt-3">
          @if ($supportEmail)
            <a href="mailto:{{ $supportEmail }}?subject={{ rawurlencode(__('support.smsSubject')) }}"
               class="inline-flex items-center gap-2 px-3 py-2 rounded-[var(--radius-sm)]
                      bg-[var(--color-surface)] border border-[var(--color-border)]
                      hover:border-[var(--color-accent)] hover:bg-[var(--color-elevated)]
                      text-sm text-[var(--color-ink)] transition-colors">
              <x-icon name="message" class="w-4 h-4 text-[var(--color-accent)]" />
              <span class="font-medium">{{ __('support.email') }}</span>
              <span class="text-[var(--color-ink-muted)] truncate">{{ $supportEmail }}</span>
            </a>
          @endif
          @if ($supportPhone)
            <a href="tel:{{ $supportPhoneTel }}"
               class="inline-flex items-center gap-2 px-3 py-2 rounded-[var(--radius-sm)]
                      bg-[var(--color-surface)] border border-[var(--color-border)]
                      hover:border-[var(--color-accent)] hover:bg-[var(--color-elevated)]
                      text-sm text-[var(--color-ink)] transition-colors">
              <x-icon name="user" class="w-4 h-4 text-[var(--color-accent)]" />
              <span class="font-medium">{{ __('support.phone') }}</span>
              <span class="text-[var(--color-ink-muted)] tabular-nums">{{ $supportPhone }}</span>
            </a>
          @endif
        </div>
      </div>
    </div>
  </div>
</x-card>
</x-layouts.app>
