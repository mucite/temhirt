@php
  use Carbon\Carbon;

  /** @var App\Models\User                $me */
  /** @var App\Models\SchoolClass         $activeClass */
  /** @var array{
   *    totalStudents:int,
   *    presentToday:int,
   *    absentToday:int,
   *    tuitionOverdue:int,
   *    attendanceRate7d:int,
   *    smsSentToday:int,
   *    announcementsMonth:int,
   *  } $metrics
   */
  /** @var \Illuminate\Support\Collection $announcements */

  $hour = (int) now()->format('G');
  $greetingKey = $hour < 12 ? 'dash.greeting.morning'
                : ($hour < 17 ? 'dash.greeting.afternoon' : 'dash.greeting.evening');
  $firstName = explode(' ', $me->name)[0] ?? '';
@endphp

<x-layouts.app>
<x-slot:title>{{ __('dash.title') }}</x-slot:title>

@if (! $activeClass)
  {{-- No class yet ────────────────────────────────────────────── --}}
  <header class="mb-6">
    <h1 class="font-serif text-2xl text-[var(--color-ink)] mb-2">{{ __('dash.welcome.title') }}</h1>
    <p class="font-sans text-sm text-[var(--color-ink-muted)]">
      {{ in_array($me->role, ['principal', 'admin'])
          ? __('dash.welcome.principalDesc')
          : __('dash.welcome.teacherDesc') }}
    </p>
  </header>

  @if (! empty($checklist ?? []))
    <x-setup-checklist :flavor="$checklist['flavor']" :items="$checklist['items']" />
  @elseif (in_array($me->role, ['principal', 'admin']))
    <x-card padding="lg">
      <x-button :href="route('settings.classes')">{{ __('dash.createClass') }}</x-button>
    </x-card>
  @endif
@else

<header class="mb-8">
  <div class="font-sans text-xs text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">
    {{ ec_date(Carbon::now(), 'long') }}
  </div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)] leading-tight">
    {{ __($greetingKey) }}, {{ $firstName }}.
  </h1>
  <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-2">
    {{ __('dash.subtitle', ['className' => $activeClass->name]) }}
  </p>
</header>

@if (! empty($checklist ?? []))
  <x-setup-checklist :flavor="$checklist['flavor']" :items="$checklist['items']" />
@endif

{{-- Hide the standalone verify-phone banner when the setup checklist is
     showing — the checklist already surfaces the same phone-verify item
     as its first row. Two banners, one CTA, on the same screen reads as
     noise. The banner stays in place once the checklist self-hides
     (i.e. after the principal completes setup but later un-verifies). --}}
@if (! $me->isPhoneVerified() && $me->isPrincipal() && empty($checklist ?? []))
  <div class="bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20 rounded-lg p-4 mb-6 flex items-center justify-between gap-3 flex-wrap">
    <div class="text-sm text-[var(--color-ink)]">{{ __('dash.verifyPhoneBanner') }}</div>
    <a href="{{ route('verify.phone') }}"
       class="text-sm font-medium text-[var(--color-accent)] hover:underline shrink-0">
      {{ __('auth.verify.cta') }} →
    </a>
  </div>
@endif

{{-- Subscription lifecycle banner (principal-only). Six state-dependent
     surfaces: trial-active-soon-ending, trial-expired, paid-grace,
     paid-expired, monthly-high (≥80% used), monthly-exhausted.
     paid_active with low usage gets no banner — silence is success. --}}
@if (! empty($billing))
  @php
    $b = $billing;
    $needsBanner = false; $variant = 'warning'; $msgKey = null;
    $monthlyPct = (isset($b['monthlyUsed'], $b['monthlyCap']) && $b['monthlyCap'] > 0)
        ? (int) round(($b['monthlyUsed'] / $b['monthlyCap']) * 100)
        : 0;

    // Defensive: only fire "ending soon" banners when there's actually
    // an expiry date to count down to. A school whose trial_ends_at is
    // unset (legacy seed data, manual DB edit) used to render
    // "Trial ends in 0 day(s) (—)" on day one — visually identical to
    // an actually-expiring trial, but factually wrong.
    if ($b['state'] === 'trial_active' && ! empty($b['expiresAt']) && ($b['daysLeft'] ?? 99) <= 3) {
      $needsBanner = true; $variant = 'warning';
      $msgKey = 'dash.bill.trialEndingSoon';
    } elseif ($b['state'] === 'trial_expired') {
      $needsBanner = true; $variant = 'danger';
      $msgKey = 'dash.bill.trialExpired';
    } elseif ($b['state'] === 'paid_monthly_exhausted') {
      $needsBanner = true; $variant = 'danger';
      $msgKey = 'dash.bill.monthlyExhausted';
    } elseif ($b['state'] === 'paid_grace') {
      $needsBanner = true; $variant = 'danger';
      $msgKey = 'dash.bill.paidGrace';
    } elseif ($b['state'] === 'paid_expired') {
      $needsBanner = true; $variant = 'danger';
      $msgKey = 'dash.bill.paidExpired';
    } elseif ($b['state'] === 'paid_active' && ! empty($b['expiresAt']) && ($b['daysLeft'] ?? 99) <= 3) {
      $needsBanner = true; $variant = 'warning';
      $msgKey = 'dash.bill.paidEndingSoon';
    } elseif ($b['state'] === 'paid_active' && $monthlyPct >= 80) {
      // 80% threshold = principal still has time + budget options before
      // the wall. Gives them a chance to slow down or buy a top-up before
      // a Friday newsletter blocks at 100%.
      $needsBanner = true; $variant = 'warning';
      $msgKey = 'dash.bill.monthlyHigh';
    }
    $bg = $variant === 'danger' ? 'var(--color-danger-bg)' : 'var(--color-warning-bg)';
    $br = $variant === 'danger' ? 'var(--color-danger)'    : 'var(--color-warning)';
    $tx = $variant === 'danger' ? 'var(--color-danger)'    : 'var(--color-ink)';
  @endphp
  @if ($needsBanner)
    <div class="rounded-lg p-4 mb-6 flex items-center justify-between gap-3 flex-wrap"
         style="background: {{ $bg }}; border: 1px solid {{ $br }}33;">
      <div class="text-sm" style="color: {{ $tx }};">
        {{ __($msgKey, [
          'days'    => $b['daysLeft'] ?? 0,
          'date'    => $b['expiresAt'] ? ec_date($b['expiresAt'], 'short') : '—',
          'used'    => number_format($b['monthlyUsed'] ?? 0),
          'cap'     => number_format($b['monthlyCap'] ?? 0),
          'percent' => $monthlyPct,
        ]) }}
        @if (! empty($queuedSmsCount) && $queuedSmsCount > 0)
          <div class="mt-1 text-xs opacity-90">
            {{ __('dash.bill.queuedSms', ['count' => number_format($queuedSmsCount)]) }}
          </div>
        @endif
      </div>
      <a href="{{ route('settings.billing') }}"
         class="text-sm font-medium text-[var(--color-accent)] hover:underline shrink-0">
        {{ __('dash.bill.cta') }} →
      </a>
    </div>
  @elseif (! empty($queuedSmsCount) && $queuedSmsCount > 0)
    {{-- Plan is healthy but rows are still queued (e.g. a recent storm
         that exceeded daily cap, now waiting for tomorrow's window).
         Smaller, info-tone surface — not blocking, just informing. --}}
    <div class="rounded-lg p-3 mb-6 flex items-center justify-between gap-3 flex-wrap"
         style="background: var(--color-elevated); border: 1px solid var(--color-border);">
      <div class="text-xs text-[var(--color-ink-muted)]">
        {{ __('dash.bill.queuedSmsSolo', ['count' => number_format($queuedSmsCount)]) }}
      </div>
      <a href="{{ route('sms-log', ['status' => 'scheduled']) }}"
         class="text-xs font-medium text-[var(--color-accent)] hover:underline shrink-0">
        {{ __('dash.bill.queuedSmsCta') }} →
      </a>
    </div>
  @endif
@endif

{{-- Principal SMS-usage card — paid plans only. Two bars (today, this
     month), top-up line if any. Always visible when paid so the
     principal sees the cap they're operating against; the dashboard
     banner above only fires at warning/exhausted thresholds. --}}
@if (! empty($billing) && in_array($billing['state'] ?? '', ['paid_active', 'paid_grace', 'paid_monthly_exhausted']))
  @php
    $dailyUsed = (int) ($billing['dailyUsed']   ?? 0);
    $dailyCap  = (int) ($billing['dailyCap']    ?? 0);
    $monthUsed = (int) ($billing['monthlyUsed'] ?? 0);
    $monthCap  = (int) ($billing['monthlyCap']  ?? 0);
    $topup     = (int) ($billing['topupBalance']?? 0);
    $dailyPct  = $dailyCap  > 0 ? min(100, (int) round(($dailyUsed / $dailyCap)  * 100)) : 0;
    $monthPct  = $monthCap  > 0 ? min(100, (int) round(($monthUsed / $monthCap)  * 100)) : 0;
    $barColor  = fn ($pct) => $pct >= 80 ? 'var(--color-danger)'
                            : ($pct >= 60 ? 'var(--color-warning)' : 'var(--color-accent)');
  @endphp
  <x-card padding="lg" class="mb-6">
    <div class="flex items-baseline justify-between gap-3 flex-wrap mb-4">
      <h2 class="font-serif text-lg text-[var(--color-ink)]">{{ __('dash.usage.title') }}</h2>
      @if ($topup > 0)
        <div class="text-xs text-[var(--color-ink-muted)]">
          {{ __('dash.usage.topup') }}:
          <strong class="text-[var(--color-ink)] tabular-nums">{{ number_format($topup) }} {{ __('dash.usage.unit') }}</strong>
        </div>
      @endif
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
      <div>
        <div class="flex items-baseline justify-between text-sm mb-1.5">
          <span class="text-[var(--color-ink-muted)]">{{ __('dash.usage.today') }}</span>
          <span class="tabular-nums text-[var(--color-ink)]">{{ __('dash.usage.ofCap', ['used' => number_format($dailyUsed), 'cap' => number_format($dailyCap)]) }}</span>
        </div>
        <div class="h-1.5 rounded-full bg-[var(--color-elevated)] overflow-hidden">
          <div class="h-full rounded-full transition-all" style="width: {{ $dailyPct }}%; background-color: {{ $barColor($dailyPct) }};"></div>
        </div>
      </div>
      <div>
        <div class="flex items-baseline justify-between text-sm mb-1.5">
          <span class="text-[var(--color-ink-muted)]">{{ __('dash.usage.month') }}</span>
          <span class="tabular-nums text-[var(--color-ink)]">{{ __('dash.usage.ofCap', ['used' => number_format($monthUsed), 'cap' => number_format($monthCap)]) }}</span>
        </div>
        <div class="h-1.5 rounded-full bg-[var(--color-elevated)] overflow-hidden">
          <div class="h-full rounded-full transition-all" style="width: {{ $monthPct }}%; background-color: {{ $barColor($monthPct) }};"></div>
        </div>
      </div>
    </div>

    <div class="text-[11px] text-[var(--color-ink-subtle)] mt-3">{{ __('dash.usage.dailyResets') }}</div>

    {{-- In-meeting demo trigger. Live SMS to the principal's own phone
         so a salesperson can prove "this works" in 5 seconds. Counts
         toward the monthly bucket like any other send. --}}
    @if ($me->phone && $billing['active'])
      <form method="POST" action="{{ route('dashboard.testSms') }}" class="mt-4 pt-4 border-t border-[var(--color-border)]">
        @csrf
        <div class="flex items-center justify-between gap-3 flex-wrap">
          <div class="text-[11px] text-[var(--color-ink-muted)] flex-1 min-w-0">
            {{ __('dash.testSms.hint', ['phone' => $me->phone]) }}
          </div>
          <x-button type="submit" variant="secondary" size="sm">
            {{ __('dash.testSms.cta') }}
          </x-button>
        </div>
      </form>
    @endif
  </x-card>
@endif

{{-- Empty-roster onboarding nudge (principal-only). When a principal
     has created a class but not imported any students yet, the rest of
     the dashboard renders 0/0/0/0 — useless and demoralising. Surface
     the next concrete step instead, with a single CTA. Once any student
     exists in the active class, this card hides and the normal stats
     take over. --}}
@if ($me->isPrincipal() && $metrics['totalStudents'] === 0)
  <div class="bg-[var(--color-accent-soft)] border border-[var(--color-accent)]/30 rounded-lg p-5 mb-6 flex items-center justify-between gap-4 flex-wrap">
    <div>
      <div class="text-[11px] uppercase tracking-wider text-[var(--color-accent-text)] mb-1">
        {{ __('dash.empty.eyebrow') }}
      </div>
      <div class="font-serif text-lg text-[var(--color-ink)]">
        {{ __('dash.empty.title', ['className' => $activeClass->name]) }}
      </div>
      <div class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">
        {{ __('dash.empty.desc') }}
      </div>
    </div>
    <x-button :href="route('students.import')">{{ __('dash.empty.cta') }}</x-button>
  </div>
@endif

@if ($isClassDay && $metrics['absentToday'] > 0)
  <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-lg p-5 mb-6 flex items-center justify-between gap-4 flex-wrap">
    <div>
      <div class="font-serif text-lg text-[var(--color-danger)]">
        {{ __('dash.absentBanner.title', ['count' => $metrics['absentToday']]) }}
      </div>
      <div class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">
        {{ __('dash.absentBanner.desc') }}
      </div>
    </div>
    <x-button variant="danger" :href="route('attendance')">{{ __('dash.absentBanner.cta') }}</x-button>
  </div>
@endif

<section class="mb-8">
  <div class="flex items-baseline gap-2 mb-3">
    <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)]">
      {{ __('dash.section.today') }}
    </div>
    @if (! $isClassDay)
      <div class="text-[11px] text-[var(--color-ink-subtle)]">· {{ __('dash.today.noClass') }}</div>
    @endif
  </div>
  @if ($isClassDay)
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
      <x-stat
        :label="__('dash.stat.students')"
        :value="$metrics['totalStudents']"
        :hint="__('dash.stat.inClass', ['className' => $activeClass->name])"
        icon="users"
      />
      <x-stat
        :label="__('dash.stat.present')"
        :value="$metrics['presentToday']"
        variant="success"
        icon="check"
      />
      <x-stat
        :label="__('dash.stat.absent')"
        :value="$metrics['absentToday']"
        variant="danger"
        icon="alert"
      />
      <x-stat
        :label="__('dash.stat.tuitionOverdue')"
        :value="$metrics['tuitionOverdue']"
        variant="danger"
        icon="alert"
      />
    </div>
  @else
    {{-- Off-day mode: present/absent are meaningless. Show only the
         persistent counts (roster + overdue) plus a clarifying line so
         the principal isn't staring at four zeros wondering what broke. --}}
    <div class="grid grid-cols-2 gap-3 mb-4">
      <x-stat
        :label="__('dash.stat.students')"
        :value="$metrics['totalStudents']"
        :hint="__('dash.stat.inClass', ['className' => $activeClass->name])"
        icon="users"
      />
      <x-stat
        :label="__('dash.stat.tuitionOverdue')"
        :value="$metrics['tuitionOverdue']"
        variant="danger"
        icon="alert"
      />
    </div>
  @endif

  <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3 mt-6">
    {{ __('dash.section.thisPeriod') }}
  </div>
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
    <x-stat
      :label="__('dash.stat.attendanceRate')"
      :value="$metrics['attendanceRate7d'].'%'"
      :hint="__('dash.stat.attendanceHint')"
      icon="check"
    />
    <x-stat
      :label="__('dash.stat.smsToday')"
      :value="$metrics['smsSentToday']"
      :hint="__('dash.stat.smsHint')"
      icon="message"
    />
    <x-stat
      :label="__('dash.stat.announcements')"
      :value="$metrics['announcementsMonth']"
      :hint="__('dash.stat.announcementsHint')"
      icon="megaphone"
    />
  </div>
</section>

<section class="mb-8">
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-4">{{ __('dash.quickActions.title') }}</h2>
  <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
    <x-card class="hover:border-[var(--color-accent)] transition-colors">
      <a href="{{ route('attendance') }}" class="block">
        <div class="flex items-start justify-between gap-3 mb-1">
          <div class="font-serif text-base text-[var(--color-ink)]">{{ __('dash.quick.attendance.title') }}</div>
          @if ($isClassDay && $metrics['absentToday'])
            <x-badge variant="danger">{{ __('dash.stat.absent') }} {{ $metrics['absentToday'] }}</x-badge>
          @endif
        </div>
        <div class="font-sans text-sm text-[var(--color-ink-subtle)]">{{ __('dash.quick.attendance.desc') }}</div>
      </a>
    </x-card>

    <x-card class="hover:border-[var(--color-accent)] transition-colors">
      <a href="{{ route('grades') }}" class="block">
        <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('dash.quick.grades.title') }}</div>
        <div class="font-sans text-sm text-[var(--color-ink-subtle)]">{{ __('dash.quick.grades.desc') }}</div>
      </a>
    </x-card>

    @if ($canCompose)
      <x-card class="hover:border-[var(--color-accent)] transition-colors">
        <a href="{{ route('announcements.create') }}" class="block">
          <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('dash.quick.announce.title') }}</div>
          <div class="font-sans text-sm text-[var(--color-ink-subtle)]">{{ __('dash.quick.announce.desc') }}</div>
        </a>
      </x-card>
    @endif

    <x-card class="hover:border-[var(--color-accent)] transition-colors">
      <a href="{{ route('students') }}?filter=overdue" class="block">
        <div class="flex items-start justify-between gap-3 mb-1">
          <div class="font-serif text-base text-[var(--color-ink)]">{{ __('dash.quick.tuition.title') }}</div>
          @if ($metrics['tuitionOverdue'])
            <x-badge variant="danger">{{ $metrics['tuitionOverdue'] }} {{ __('stu.tuition.overdue') }}</x-badge>
          @endif
        </div>
        <div class="font-sans text-sm text-[var(--color-ink-subtle)]">{{ __('dash.quick.tuition.desc') }}</div>
      </a>
    </x-card>
  </div>
</section>

<section class="mb-8">
  <div class="flex items-baseline justify-between mb-4">
    <h2 class="font-serif text-xl text-[var(--color-ink)]">{{ __('dash.recent.title') }}</h2>
    <a href="{{ route('announcements') }}" class="font-sans text-sm text-[var(--color-accent)] hover:underline">
      {{ __('btn.viewAll') }} →
    </a>
  </div>
  @if ($announcements->isEmpty())
    <x-card>
      <div class="font-sans text-sm text-[var(--color-ink-subtle)] text-center py-6">
        {{ __('dash.recent.empty') }}
        @if ($canCompose)
          <a href="{{ route('announcements.create') }}" class="text-[var(--color-accent)] hover:underline">
            {{ __('dash.recent.createOne') }}
          </a>.
        @endif
      </div>
    </x-card>
  @else
    <div class="space-y-3">
      @foreach ($announcements as $a)
        {{-- Two-row card: header (title + sent-count badge) on one
             aligned row, body underneath. No flex-wrap, no items
             colliding — the badge always sits to the right of the
             title regardless of viewport width. --}}
        <x-card>
          <div class="flex items-center justify-between gap-3">
            <div class="font-serif text-base text-[var(--color-ink)] truncate flex-1 min-w-0">
              {{ $a->title }}
            </div>
            <x-badge variant="success" class="shrink-0 whitespace-nowrap">
              {{ __('dash.recent.sentCount', ['count' => $a->sent_count]) }}
            </x-badge>
          </div>
          <div class="font-sans text-sm text-[var(--color-ink-muted)] mt-1.5 line-clamp-2 break-words">
            {{ $a->body }}
          </div>
        </x-card>
      @endforeach
    </div>
  @endif
</section>

@isset ($smsUsage)
  {{-- Platform SMS-volume readout (principal-only). Lives at the bottom of
       the dashboard because it's a founder-billing view, not a daily-use
       tool — Quick Actions and Announcements are what principals come
       here for. Hidden from teachers entirely. --}}
  <section class="mt-8">
    @php
      $usage  = $smsUsage;
      $tierLabel = strtoupper($usage['tier']);
      $barColor = $usage['capPct'] >= 75 ? 'var(--color-danger)'
                : ($usage['capPct'] >= 50 ? 'var(--color-warning)' : 'var(--color-accent)');
    @endphp
    <x-card padding="lg">
      <div class="flex items-start justify-between gap-3 flex-wrap mb-4">
        <div>
          <div class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('dash.sms.title') }}</div>
          <h2 class="font-serif text-xl text-[var(--color-ink)] mt-1">{{ __('dash.sms.subtitle') }}</h2>
        </div>
        <x-badge>{{ __('dash.sms.tierLabel', ['tier' => $tierLabel]) }}</x-badge>
      </div>

      <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5 mb-5">
        <div>
          <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('dash.sms.today') }}</div>
          <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($usage['today']) }}</div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5 tabular-nums">~{{ number_format($usage['todayCostEtb'], 2) }} ETB</div>
        </div>
        <div>
          <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('dash.sms.mtd') }}</div>
          <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($usage['mtd']) }}</div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5 tabular-nums">~{{ number_format($usage['mtdCostEtb'], 2) }} ETB</div>
        </div>
        <div>
          <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('dash.sms.projected') }}</div>
          <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($usage['projectedMonth']) }}</div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5 tabular-nums">~{{ number_format($usage['projMonthCostEtb'] + $usage['planFeeEtb'], 2) }} ETB</div>
        </div>
        <div>
          <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('dash.sms.dailyCap') }}</div>
          <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($usage['cap']) }}</div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5 tabular-nums">{{ __('dash.sms.capPct', ['pct' => $usage['capPct']]) }}</div>
        </div>
      </div>

      <div class="h-1.5 rounded-full bg-[var(--color-elevated)] overflow-hidden">
        <div class="h-full rounded-full transition-all" style="width: {{ $usage['capPct'] }}%; background-color: {{ $barColor }};"></div>
      </div>

      @if ($usage['capPct'] >= 75)
        <div class="mt-3 text-xs text-[var(--color-danger)]">{{ __('dash.sms.warnNearCap') }}</div>
      @elseif ($usage['tier'] === 'small' && $usage['projectedMonth'] >= 25000)
        <div class="mt-3 text-xs text-[var(--color-warning)]">{{ __('dash.sms.warnUpgradeMedium') }}</div>
      @elseif ($usage['tier'] === 'medium' && $usage['projectedMonth'] >= 450000)
        <div class="mt-3 text-xs text-[var(--color-warning)]">{{ __('dash.sms.warnUpgradeEnterprise') }}</div>
      @endif
    </x-card>
  </section>
@endisset

@endif
</x-layouts.app>
