<x-layouts.app>
<x-slot:title>{{ __('admin.dashboard.title') }}</x-slot:title>

<header class="mb-8 flex items-start justify-between gap-3 flex-wrap">
  <div>
    <div class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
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
         class="flex items-center justify-between gap-3 rounded-[var(--radius-lg)] p-4 transition-colors
                bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30
                hover:bg-[var(--color-danger)] hover:text-white">
        <div>
          <div class="text-xs uppercase tracking-wider opacity-80">{{ __('admin.dashboard.urgent') }}</div>
          <div class="font-serif text-lg mt-0.5 text-[var(--color-danger)] group-hover:text-white">
            {{ __('admin.dashboard.pastGraceCall', ['count' => $pastGrace]) }}
          </div>
        </div>
        <span class="text-2xl">→</span>
      </a>
    @endif
    @if ($kycPending > 0)
      <a href="{{ route('admin.schools', ['status' => 'pending']) }}"
         class="flex items-center justify-between gap-3 rounded-[var(--radius-lg)] p-4 transition-colors
                bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/30
                hover:bg-[var(--color-warning)] hover:text-white">
        <div>
          <div class="text-xs uppercase tracking-wider opacity-80">{{ __('admin.dashboard.action') }}</div>
          <div class="font-serif text-lg mt-0.5 text-[var(--color-warning)]">
            {{ __('admin.dashboard.kycPendingCall', ['count' => $kycPending]) }}
          </div>
        </div>
        <span class="text-2xl">→</span>
      </a>
    @endif
  </div>
@endif

{{-- Schools breakdown --}}
<section class="mb-6">
  <h2 class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.schools') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5">
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.total') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($totalSchools) }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.paid') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-success)] leading-none">{{ number_format($paidActive) }}</div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.payingNow') }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.trial') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($trialSchools) }}</div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.tryingNow') }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.pastGrace') }}</div>
        <div class="font-serif text-3xl tabular-nums {{ $pastGrace > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }} leading-none">{{ number_format($pastGrace) }}</div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.blockedNow') }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- Sales — what's coming in --}}
<section class="mb-6">
  <h2 class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.sales') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-5">
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.mrr') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($mrr) }} <span class="text-base text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.mrrHint') }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.revenueMonth') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($revenueMonthNet) }} <span class="text-base text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.netOfVat') }} · {{ __('admin.dashboard.gross', ['amt' => $etb($revenueMonthGross)]) }}
        </div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.revenueQuarter') }}</div>
        <div class="font-serif text-3xl tabular-nums text-[var(--color-ink)] leading-none">{{ $etb($revenueQuarterNet) }} <span class="text-base text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.netOfVat') }} · {{ __('admin.dashboard.gross', ['amt' => $etb($revenueQuarterGross)]) }}
        </div>
      </div>
    </div>
  </x-card>
</section>

{{-- SMS economics --}}
<section class="mb-6">
  <h2 class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.smsEconomics') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-x-6 gap-y-5">
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.smsSent') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">{{ number_format($smsThisMonthAll) }}</div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.thisMonth') }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.afroSpend') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-danger)] leading-none">{{ $etb($afroSpendMonth + $planFeeWithVat) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.afroSpendHint', ['plan' => $etb($planFeeWithVat), 'sms' => $etb($afroSpendMonth)]) }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.trialBurn') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-warning)] leading-none">{{ $etb($trialBurnMonth) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.trialBurnHint', ['count' => number_format($smsThisMonthTrial)]) }}</div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.netMargin') }}</div>
        @php
          // Pre-launch state — no revenue, no SMS sent. Showing
          // "−2,298 ETB net margin" looks like a loss but you literally
          // haven't started yet. Surface a friendlier label instead.
          $preLaunch = $revenueMonthGross == 0 && $smsThisMonthAll == 0;
        @endphp
        @if ($preLaunch)
          <div class="font-serif text-2xl tabular-nums leading-none text-[var(--color-ink-faint)]">—</div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.netMargin.preLaunch') }}</div>
        @else
          <div class="font-serif text-2xl tabular-nums leading-none {{ $netMarginMonth >= 0 ? 'text-[var(--color-success)]' : 'text-[var(--color-danger)]' }}">{{ $etb($netMarginMonth) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span></div>
          <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.netMarginHint') }}</div>
        @endif
      </div>
    </div>
  </x-card>
</section>

{{-- Profit curve: last 6 months. Inline SVG line chart, no JS deps.
     Three lines: revenue (green), total cost (red), net (blue). The
     zero line is dashed — when the blue line crosses above it, you
     started being profitable that month. --}}
<section class="mb-6">
  @php
    // Build SVG geometry. Width is a viewBox unit (the chart fluidly
    // scales). Compute scale from the max of revenue/cost over the
    // whole window, so all three series use the same y-axis.
    $W = 600; $H = 200; $padX = 40; $padY = 24;
    $innerW = $W - 2 * $padX; $innerH = $H - 2 * $padY;

    $maxVal = max(1, ...array_merge(
        array_column($curve, 'revenue'),
        array_column($curve, 'totalCost'),
        array_column($curve, 'net'),
        [0]
    ));
    $minVal = min(0, ...array_column($curve, 'net'));
    $range  = max(1, $maxVal - $minVal);
    $count  = max(1, count($curve) - 1);

    $xAt = fn ($i) => $padX + ($i * $innerW / $count);
    $yAt = fn ($v) => $padY + $innerH - (($v - $minVal) / $range) * $innerH;
    $zeroY = $yAt(0);

    $linePath = function (array $values) use ($curve, $xAt, $yAt) {
        $pts = [];
        foreach ($values as $i => $v) $pts[] = $xAt($i) . ',' . $yAt($v);
        return 'M ' . implode(' L ', $pts);
    };
  @endphp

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

    <svg viewBox="0 0 {{ $W }} {{ $H }}" class="w-full h-auto" preserveAspectRatio="none">
      {{-- Zero line (break-even) --}}
      <line x1="{{ $padX }}" y1="{{ $zeroY }}" x2="{{ $W - $padX }}" y2="{{ $zeroY }}"
            stroke="var(--color-border)" stroke-width="1" stroke-dasharray="4 4" />

      {{-- Total cost (red, behind) --}}
      <path d="{{ $linePath(array_column($curve, 'totalCost')) }}"
            fill="none" stroke="var(--color-danger)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />

      {{-- Revenue (green) --}}
      <path d="{{ $linePath(array_column($curve, 'revenue')) }}"
            fill="none" stroke="var(--color-success)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />

      {{-- Net (accent, on top — what the founder watches) --}}
      <path d="{{ $linePath(array_column($curve, 'net')) }}"
            fill="none" stroke="var(--color-accent)" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />

      {{-- Month labels along the bottom --}}
      @foreach ($curve as $i => $row)
        <text x="{{ $xAt($i) }}" y="{{ $H - 4 }}" font-size="10" fill="var(--color-ink-subtle)"
              text-anchor="middle" font-family="ui-monospace, monospace">{{ $row['label'] }}</text>
        @if ($row['net'] !== 0.0)
          <circle cx="{{ $xAt($i) }}" cy="{{ $yAt($row['net']) }}" r="3"
                  fill="var(--color-accent)" />
        @endif
      @endforeach
    </svg>

    {{-- Break-even tile --}}
    <div class="grid grid-cols-2 md:grid-cols-3 gap-4 mt-5 pt-5 border-t border-[var(--color-border)]">
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.breakEven') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)] leading-none">
          {{ $breakEvenSchools }} <span class="text-base text-[var(--color-ink-muted)]">{{ __('admin.dashboard.curve.schools') }}</span>
        </div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.curve.breakEvenHint', [
            'have'   => $paidActive,
            'need'   => max(0, $breakEvenSchools - $paidActive),
          ]) }}
        </div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.fixedCost') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-danger)] leading-none">
          {{ $etb($planFeeWithVat + $hostingFee) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span>
        </div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">
          {{ __('admin.dashboard.curve.fixedHint', ['plan' => $etb($planFeeWithVat), 'host' => $etb($hostingFee)]) }}
        </div>
      </div>
      <div>
        <div class="text-[11px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.dashboard.curve.contribution') }}</div>
        <div class="font-serif text-2xl tabular-nums text-[var(--color-success)] leading-none">
          {{ $etb($contributionPerSchool) }} <span class="text-sm text-[var(--color-ink-muted)]">ETB</span>
        </div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1.5">{{ __('admin.dashboard.curve.contributionHint') }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- Recent activity — two columns --}}
<div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
  <section>
    <h2 class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.recentSignups') }}</h2>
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
                <div class="text-[11px] text-[var(--color-ink-subtle)]">{{ ec_date($s->created_at, 'short') }} · {{ __($s->region ?? '—') }}</div>
              </div>
              <x-badge :variant="$variant" class="shrink-0">{{ __('admin.schools.kyc.'.$s->kyc_status) }}</x-badge>
            </div>
          </a>
        @endforeach
      </div>
    @endif
  </section>

  <section>
    <h2 class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.dashboard.recentPaid') }}</h2>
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
                <div class="text-[11px] text-[var(--color-ink-subtle)]">{{ ec_date($p->paid_at ?? $p->created_at, 'short') }}</div>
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
