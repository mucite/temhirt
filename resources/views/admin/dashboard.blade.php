<x-layouts.app>
<x-slot:title>{{ __('admin.dashboard.title') }}</x-slot:title>

<header class="mb-8 flex items-start justify-between gap-3 flex-wrap">
  <div>
    <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.dashboard.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ ec_date(now(), 'long') }}</p>
  </div>
  <div class="flex gap-2">
    <x-button variant="secondary" :href="route('admin.schools')">
      {{ __('admin.dashboard.allSchools') }}
    </x-button>
    <x-button :href="route('admin.schools.create')">
      <x-icon name="plus" class="w-4 h-4" /> {{ __('admin.schools.createBtn') }}
    </x-button>
  </div>
</header>

@php
  // Tiny formatter for ETB amounts that adapts when the number is big.
  $etb = fn ($n) => number_format((float) $n, ((int) $n == $n) ? 0 : 2);
@endphp

{{-- Attention strip — only renders if there's something on fire --}}
@if ($pastGrace > 0 || $kycPending > 0)
  <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-6">
    @if ($pastGrace > 0)
      <a href="{{ route('admin.schools', ['view' => 'attention']) }}"
         class="flex items-center justify-between gap-3 rounded-[var(--radius-lg)] p-4 transition-all
                bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30
                hover:border-[var(--color-danger)]/70 hover:shadow-[var(--shadow-sm)]">
        <div>
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-muted)]">{{ __('admin.dashboard.urgent') }}</div>
          <div class="font-serif text-lg mt-0.5 text-[var(--color-danger)]">
            {{ __('admin.dashboard.pastGraceCall', ['count' => $pastGrace]) }}
          </div>
        </div>
        <span class="text-2xl text-[var(--color-danger)]">→</span>
      </a>
    @endif
    @if ($kycPending > 0)
      <a href="{{ route('admin.schools', ['status' => 'pending']) }}"
         class="flex items-center justify-between gap-3 rounded-[var(--radius-lg)] p-4 transition-all
                bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/30
                hover:border-[var(--color-warning)]/70 hover:shadow-[var(--shadow-sm)]">
        <div>
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-muted)]">{{ __('admin.dashboard.action') }}</div>
          <div class="font-serif text-lg mt-0.5 text-[var(--color-warning)]">
            {{ __('admin.dashboard.kycPendingCall', ['count' => $kycPending]) }}
          </div>
        </div>
        <span class="text-2xl text-[var(--color-warning)]">→</span>
      </a>
    @endif
  </div>
@endif

{{-- Schools breakdown --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.schools') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.total') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($totalSchools) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.paid') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-success)] leading-none">{{ number_format($paidActive) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.payingNow') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.trial') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($trialSchools) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.tryingNow') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.pastGrace') }}</div>
        <div class="font-serif text-3xl tabular-nums {{ $pastGrace > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }} leading-none">{{ number_format($pastGrace) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.blockedNow') }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- System health — operational glance. Numbers turn red when they
     warrant attention; quiet when everything's clean. The queue depth /
     failed jobs cells link into the queue dashboard, which is super-
     admin only — sales sees the same numbers but can't drill in. --}}
@php
  $healthAlert = $health['failedJobs'] > 0
              || $health['queueDepth'] > 50
              || $health['suspendedSchools'] > 0
              || ($health['sandboxSchools'] ?? 0) > 0;
  $canOpenQueue = $me->isSuperAdmin();
@endphp
<section class="mb-6">
  <div class="flex items-baseline justify-between gap-3 mb-3">
    <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('admin.dashboard.health.title') }}</h2>
    @if ($canOpenQueue)
      <a href="{{ route('admin.queue') }}" class="text-sm uppercase tracking-wider text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">{{ __('admin.dashboard.health.openQueue') }} →</a>
    @endif
  </div>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-x-6 gap-y-5">
      @if ($canOpenQueue)
        <a href="{{ route('admin.queue') }}" class="block hover:opacity-80 transition-opacity">
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.failedJobs') }}</div>
          <div class="font-serif text-2xl tabular-nums leading-none {{ $health['failedJobs'] > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($health['failedJobs']) }}</div>
        </a>
        <a href="{{ route('admin.queue') }}" class="block hover:opacity-80 transition-opacity">
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.queueDepth') }}</div>
          <div class="font-serif text-2xl tabular-nums leading-none {{ $health['queueDepth'] > 50 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]' }}">{{ number_format($health['queueDepth']) }}</div>
        </a>
      @else
        <div>
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.failedJobs') }}</div>
          <div class="font-serif text-2xl tabular-nums leading-none {{ $health['failedJobs'] > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($health['failedJobs']) }}</div>
        </div>
        <div>
          <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.queueDepth') }}</div>
          <div class="font-serif text-2xl tabular-nums leading-none {{ $health['queueDepth'] > 50 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]' }}">{{ number_format($health['queueDepth']) }}</div>
        </div>
      @endif
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.pendingSubs') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($health['pendingSubs']) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.health.suspendedSchools') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ $health['suspendedSchools'] > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($health['suspendedSchools']) }}</div>
      </div>
      <div title="{{ __('admin.dashboard.sandbox.tooltip', ['n' => $health['sandboxSchools'] ?? 0]) }}">
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.sandbox.label') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ ($health['sandboxSchools'] ?? 0) > 0 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($health['sandboxSchools'] ?? 0) }}</div>
      </div>
    </div>
    @if (! $healthAlert)
      <div class="text-xs text-[var(--color-success)] mt-3">✓ {{ __('admin.dashboard.health.healthy') }}</div>
    @endif
  </x-card>
</section>

{{-- Sales — what's coming in. Splits subscription (recurring) vs top-up
     (one-time) so MRR isn't muddled with one-shots. --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.sales') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-x-6 gap-y-5">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.mrr') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($mrr) }} <span class="text-base text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.mrrHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.subRevenue') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($subRevenueMonthNet) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.subRevenueHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.topupRevenue') }}</div>
        <div class="font-serif text-2xl tabular-nums {{ $topupRevenueMonthNet > 0 ? 'text-[var(--color-success)]' : 'text-[var(--color-ink-faint)]' }} leading-none">{{ $etb($topupRevenueMonthNet) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.topupRevenueHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.revenueMonth') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($revenueMonthNet) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.netOfVat') }}
        </div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.revenueQuarter') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($revenueQuarterNet) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.netOfVat') }}
        </div>
      </div>
    </div>
  </x-card>
</section>

{{-- SMS economics --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.smsEconomics') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-x-6 gap-y-5">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.smsSent') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($smsThisMonthAll) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.thisMonth') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.afroSpend') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-danger)] leading-none">{{ $etb($afroSpendMonth + $planFeeWithVat) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.afroSpendHint', ['plan' => $etb($planFeeWithVat), 'sms' => $etb($afroSpendMonth)]) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.trialBurn') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-warning)] leading-none">{{ $etb($trialBurnMonth) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.trialBurnHint', ['count' => number_format($smsThisMonthTrial)]) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.topupSmsSold') }}</div>
        <div class="font-serif text-2xl tabular-nums {{ $topupSmsSoldMonth > 0 ? 'text-[var(--color-success)]' : 'text-[var(--color-ink-faint)]' }} leading-none">{{ number_format($topupSmsSoldMonth) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.topupSmsSoldHint') }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.netMargin') }}</div>
        @php
          // Pre-launch state — no revenue, no SMS sent. Showing
          // "−2,298 ETB net margin" looks like a loss but you literally
          // haven't started yet. Surface a friendlier label instead.
          $preLaunch = $revenueMonthGross == 0 && $smsThisMonthAll == 0;
        @endphp
        @if ($preLaunch)
          <div class="font-serif text-2xl tabular-nums leading-none text-[var(--color-ink-faint)]">—</div>
          <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.netMargin.preLaunch') }}</div>
        @else
          <div class="font-serif text-2xl tabular-nums leading-none {{ $netMarginMonth >= 0 ? 'text-[var(--color-success)]' : 'text-[var(--color-danger)]' }}">{{ $etb($netMarginMonth) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
          <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.netMarginHint') }}</div>
        @endif
      </div>
    </div>
  </x-card>
</section>

{{-- SMS caps & top-ups. Per-school view of who's pressing the daily and
     monthly SMS-*segment* limits (BillingGate::DAILY_SEGMENT_CAP /
     MONTHLY_SEGMENT_CAP — segments, because that is the unit AfroMessage
     bills). Sorted worst-first; rows with ≥ 80% monthly are tinted red so
     the founder spots them at a glance. --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.caps.title') }}</h2>

  {{-- Top-up summary tiles --}}
  <x-card padding="lg" class="mb-3">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.caps.dailyHitsToday') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ $dailyHitsToday > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink)]' }}">{{ number_format($dailyHitsToday) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.caps.topupCount') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none text-[var(--color-ink)]">{{ number_format($topupCountMonth) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.caps.topupRevenue') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none text-[var(--color-success)]">{{ $etb($topupRevenueNet) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.caps.topupBalanceTotal') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none text-[var(--color-ink)]">{{ number_format($topupBalanceTotal) }} <span class="text-sm text-[var(--color-ink-muted)]">SMS</span></div>
      </div>
    </div>
  </x-card>

  {{-- Per-school cap pressure table --}}
  <x-card>
    <div class="px-5 pt-4 pb-2 text-xs text-[var(--color-ink-muted)]">
      {{ __('admin.dashboard.caps.subtitle', [
        'daily'   => number_format(\App\Services\BillingGate::DAILY_SEGMENT_CAP),
        'monthly' => number_format(\App\Services\BillingGate::MONTHLY_SEGMENT_CAP),
      ]) }}
    </div>
    @if ($capPressure->isEmpty())
      <div class="px-5 py-8 text-sm text-[var(--color-ink-subtle)] text-center">
        {{ __('admin.dashboard.caps.empty') }}
      </div>
    @else
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] border-b border-[var(--color-border)]">
              <th class="text-left  font-normal px-5 py-2.5">{{ __('admin.dashboard.caps.colSchool') }}</th>
              <th class="text-right font-normal px-5 py-2.5">{{ __('admin.dashboard.caps.colDaily') }}</th>
              <th class="text-right font-normal px-5 py-2.5">{{ __('admin.dashboard.caps.colMonthly') }}</th>
              <th class="text-right font-normal px-5 py-2.5">{{ __('admin.dashboard.caps.colTopup') }}</th>
              <th class="text-right font-normal px-5 py-2.5">{{ __('admin.dashboard.caps.colLastTopup') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($capPressure->take(10) as $row)
              @php
                $rowTint = $row['monthlyExhausted'] || $row['dailyExhausted']
                    ? 'bg-[var(--color-danger-bg)]/40'
                    : ($row['monthlyPct'] >= 80 ? 'bg-[var(--color-warning-bg)]/30' : '');
                $monthlyColor = $row['monthlyPct'] >= 100 ? 'text-[var(--color-danger)]'
                              : ($row['monthlyPct'] >= 80 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]');
                $dailyColor   = $row['dailyExhausted'] ? 'text-[var(--color-danger)]'
                              : ($row['dailyPct'] >= 80 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]');
              @endphp
              <tr class="border-b border-[var(--color-border)]/60 last:border-0 {{ $rowTint }}">
                <td class="px-5 py-3 text-[var(--color-ink)]">
                  <a href="{{ route('admin.schools.show', $row['id']) }}" class="hover:underline">{{ $row['name'] }}</a>
                </td>
                <td class="px-5 py-3 text-right tabular-nums {{ $dailyColor }}">
                  {{ number_format($row['dailyUsed']) }}/{{ number_format($row['dailyCap']) }}
                  @if ($row['dailyExhausted'])
                    <span class="ml-1 text-sm uppercase tracking-wider">{{ __('admin.dashboard.caps.dailyExhausted') }}</span>
                  @endif
                </td>
                <td class="px-5 py-3 text-right tabular-nums {{ $monthlyColor }}">
                  {{ number_format($row['monthlyUsed']) }}/{{ number_format($row['monthlyCap']) }}
                  <span class="text-[var(--color-ink-muted)]">({{ $row['monthlyPct'] }}%)</span>
                </td>
                <td class="px-5 py-3 text-right tabular-nums text-[var(--color-ink)]">
                  {{ number_format($row['topupBalance']) }}
                </td>
                <td class="px-5 py-3 text-right text-xs text-[var(--color-ink-muted)]">
                  {{ $row['topupAt'] ? ec_date($row['topupAt'], 'short') : __('admin.dashboard.caps.never') }}
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-card>
</section>

{{-- Profit curve: last 6 months. Chart.js line chart with hover
     tooltips. Three series: revenue (green), total cost (red), net
     (accent — the line the founder watches; filled green above zero,
     red below). --}}
<section class="mb-6">
  <x-card padding="lg">
    <div class="flex items-start justify-between gap-3 mb-4 flex-wrap">
      <div>
        <h2 class="font-serif text-lg text-[var(--color-ink)]">{{ __('admin.dashboard.curve.title') }}</h2>
        <p class="text-sm text-[var(--color-ink-muted)] mt-1">
          {{ __('admin.dashboard.curve.subtitle', ['count' => $breakEvenSchools]) }}
        </p>
      </div>
      <div class="flex gap-4 text-xs flex-wrap">
        <div class="flex items-center gap-1.5">
          <span class="w-3 h-0.5 bg-[var(--color-success)]"></span>
          <span class="text-[var(--color-ink-muted)]">{{ __('admin.dashboard.curve.revenue') }}</span>
        </div>
        <div class="flex items-center gap-1.5">
          <span class="w-3 h-0.5 bg-[var(--color-danger)]"></span>
          <span class="text-[var(--color-ink-muted)]">{{ __('admin.dashboard.curve.cost') }}</span>
        </div>
        <div class="flex items-center gap-1.5">
          <span class="w-3 h-0.5 bg-[var(--color-accent)]"></span>
          <span class="text-[var(--color-ink-muted)]">{{ __('admin.dashboard.curve.net') }}</span>
        </div>
      </div>
    </div>

    <div class="relative h-64">
      <canvas id="tmh-profit-curve"></canvas>
    </div>
    <script>
      // Defer until app.js (and its Chart.js import) finishes registering.
      // tmhRenderProfitChart is set on window inside resources/js/app.js.
      window.addEventListener('DOMContentLoaded', () => {
        if (typeof window.tmhRenderProfitChart !== 'function') return;
        window.tmhRenderProfitChart('tmh-profit-curve', {
          labels:    @json(array_column($curve, 'label')),
          revenue:   @json(array_column($curve, 'revenue')),
          totalCost: @json(array_column($curve, 'totalCost')),
          net:       @json(array_column($curve, 'net')),
        });
      });
    </script>

    {{-- Break-even tile --}}
    <div class="grid grid-cols-2 md:grid-cols-3 gap-4 mt-5 pt-5 border-t border-[var(--color-border)]">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.breakEven') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">
          {{ $breakEvenSchools }} <span class="text-base text-[var(--color-ink-muted)]">{{ __('admin.dashboard.curve.schools') }}</span>
        </div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.curve.breakEvenHint', [
            'have'   => $paidActive,
            'need'   => max(0, $breakEvenSchools - $paidActive),
          ]) }}
        </div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.fixedCost') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-danger)] leading-none">
          {{ $etb($planFeeWithVat + $hostingFee) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span>
        </div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.curve.fixedHint', ['plan' => $etb($planFeeWithVat), 'host' => $etb($hostingFee)]) }}
        </div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.contribution') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-success)] leading-none">
          {{ $etb($contributionPerSchool) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span>
        </div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.curve.contributionHint') }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- Recent activity — two columns --}}
<div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
  <section>
    <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.recentSignups') }}</h2>
    @if ($recentSignups->isEmpty())
      <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-6">{{ __('admin.dashboard.empty.signups') }}</div></x-card>
    @else
      <div class="space-y-2">
        @foreach ($recentSignups as $s)
          @php
            $variant = match ($s->kyc_status) {
              'pending'  => 'warning',
              'verified' => 'success',
              'rejected' => 'danger',
              default    => 'neutral',
            };
          @endphp
          <a href="{{ route('admin.schools.show', $s->id) }}"
             class="block bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-3
                    hover:border-[var(--color-ink-faint)] transition-colors">
            <div class="flex items-center justify-between gap-2">
              <div class="min-w-0 flex-1">
                <div class="font-serif text-sm text-[var(--color-ink)] truncate">{{ $s->name }}</div>
                <div class="text-xs text-[var(--color-ink-subtle)]">{{ ec_date($s->created_at, 'short') }} · {{ __($s->region ?? '—') }}</div>
              </div>
              <x-badge :variant="$variant" class="shrink-0">{{ __('admin.schools.kyc.'.$s->kyc_status) }}</x-badge>
            </div>
          </a>
        @endforeach
      </div>
    @endif
  </section>

  <section>
    <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.recentPaid') }}</h2>
    @if ($recentPaid->isEmpty())
      <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-6">{{ __('admin.dashboard.empty.paid') }}</div></x-card>
    @else
      <div class="space-y-2">
        @foreach ($recentPaid as $p)
          <a href="{{ route('admin.schools.show', $p->school_id) }}"
             class="block bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-3
                    hover:border-[var(--color-ink-faint)] transition-colors">
            <div class="flex items-center justify-between gap-2">
              <div class="min-w-0 flex-1">
                <div class="font-serif text-sm text-[var(--color-ink)] truncate">{{ $p->school->name ?? '—' }}</div>
                <div class="text-xs text-[var(--color-ink-subtle)]">{{ ec_date($p->paid_at ?? $p->created_at, 'short') }}</div>
              </div>
              <div class="font-serif text-sm tabular-nums text-[var(--color-success)] shrink-0">{{ number_format($p->amount) }} {{ $p->currency }}</div>
            </div>
          </a>
        @endforeach
      </div>
    @endif
  </section>
</div>
</x-layouts.app>
