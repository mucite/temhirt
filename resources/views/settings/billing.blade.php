@php use App\Services\ChapaService; @endphp
<x-layouts.app inline-errors>
  <x-slot:title>{{ __('bill.title') }}</x-slot:title>

  <div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
    <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
    <span>/</span>
    <span class="text-[var(--color-ink)]">{{ __('set.section.billing') }}</span>
  </div>

  <header class="mb-6">
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('bill.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('bill.subtitle') }}</p>
  </header>

  @if (session('error'))
    <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
      <div class="text-sm text-[var(--color-danger)]">{{ session('error') }}</div>
    </x-card>
  @endif

  {{-- One sandbox banner. The page is mode-isolated upstream — sandbox
       schools see only sandbox subs/receipts, live schools see only live
       ones — so this banner is the only sandbox cue needed; per-row markers
       would be redundant repetition of the same fact. --}}
  @if ($schoolInSandbox ?? false)
    <x-card class="mb-4 border-[var(--color-warning)]/30 bg-[var(--color-warning-bg)]">
      <div class="text-sm text-[var(--color-warning)]">
        {{ __('bill.sandbox.banner') }}
      </div>
    </x-card>
  @elseif ($justPaid && $justPaid->status === 'paid' && $justPaid->plan === 'topup_1k')
    {{-- Top-up specifically — period_end is null for these (they don't
         extend the subscription), so we show the credited count instead
         of a date. --}}
    <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
      <div class="text-sm text-[var(--color-success)]">
        ✓ {{ __('bill.topup.justCredited', [
        'credits' => number_format(\App\Services\BillingGate::segmentsToMessages((int) (ChapaService::plans()['topup_1k']['smsCredits'] ?? 0))),
      ]) }}
      </div>
    </x-card>
  @elseif ($justPaid && $justPaid->status === 'paid')
    <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
      <div class="text-sm text-[var(--color-success)]">
        ✓ @if ($justPaid->period_end)
          {{ __('bill.justPaid', ['date' => ec_date($justPaid->period_end, 'long')]) }}
        @else
          {{ __('bill.justPaid.received') }}
        @endif
      </div>
    </x-card>
  @elseif ($justPaid && $justPaid->status === 'pending')
    <x-card class="mb-4">
      <div class="text-sm text-[var(--color-ink-muted)]">{{ __('bill.processing') }}</div>
    </x-card>
  @endif

  {{-- There is no free trial any more (BILLING_TRIAL_DAYS defaults to 0),
       so a school that has never paid reads as "School Pass · Not
       subscribed" with no trial wording or trial-ended date. The trial
       title and end date only show while a trial is actually running. --}}
  @php $trialRunning = $status['state'] === 'trial_active'; @endphp
  <x-card padding="lg" class="mb-4">
    <div>
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('bill.status') }}</div>
      <div class="flex items-center gap-2 mt-1 flex-wrap">
      <span class="font-serif text-2xl text-[var(--color-ink)]">
        {{ $trialRunning ? __('bill.status.trial') : __('bill.status.schoolPass') }}
      </span>
        @if ($status['state'] === 'trial_active')
          <x-badge variant="success">{{ __('bill.badge.trial', ['days' => $status['daysLeft']]) }}</x-badge>
        @elseif ($status['state'] === 'trial_expired')
          <x-badge variant="danger">{{ __('bill.badge.trialEnded') }}</x-badge>
        @elseif ($status['state'] === 'paid_active')
          <x-badge variant="accent">{{ __('bill.badge.active') }}</x-badge>
        @elseif ($status['state'] === 'paid_expired')
          <x-badge variant="danger">{{ __('bill.badge.expired') }}</x-badge>
        @endif
      </div>
      @if ($status['expiresAt'] && ($trialRunning || ($status['plan'] ?? null) !== 'trial'))
        <div class="text-sm text-[var(--color-ink-muted)] mt-1">
          @php
            // Trials end (one-shot, no auto-renew). Paid subs renew (school
            // pays again at period_end). Wrong verb on a trial reads as if
            // a card on file will auto-charge.
            $key = $trialRunning ? 'bill.trialEndsOn'
                 : ($status['active'] ? 'bill.renewsOn' : 'bill.endedOn');
          @endphp
          {{ __($key, ['date' => ec_date($status['expiresAt'], 'long')]) }}
        </div>
      @endif
    </div>

    {{-- Only a lapsed paid plan gets the red notice; a school that never
         subscribed already reads "Not subscribed" and the Pay button below. --}}
    @if ($status['state'] === 'paid_expired')
      <div class="mt-4 text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3 py-2">
        {{ __('bill.paused') }}
      </div>
    @endif
  </x-card>

  @php
    // Hoisted above both cards because the top-up card now needs $checkoutOk
    // too. Same KYC + Chapa-key gates apply to subscription and top-up paths.
    $chapaConfigured = (bool) config('services.chapa.secret_key');
    $kycVerified     = $me->school?->isKycVerified() ?? false;
    $checkoutOk      = $chapaConfigured && $kycVerified;
  @endphp

  {{-- SMS top-up card. Visible only on paid plans (trial schools have a
       hard cap on purpose). Pulled out as its own card so the CTA stands
       on its own — buying SMS is a different mental model from renewing
       the subscription, and bundling them confuses principals. --}}
  @if (! empty($topupPlan) && in_array($status['state'] ?? '', ['paid_active', 'paid_monthly_exhausted', 'paid_grace']))
    @php
      // The gate budgets billed segments; a principal thinks in
      // messages. Show the message-equivalent everywhere on this card
      // and keep the percentage on the raw segment figures so the bar
      // matches what actually gets enforced.
      $usedSegments = (int) ($status['monthlyUsed'] ?? 0);
      $capSegments  = (int) ($status['monthlyCap'] ?? 0);
      $balSegments  = (int) ($status['topupBalance'] ?? 0);
      $monthlyUsed = \App\Services\BillingGate::segmentsToMessages($usedSegments);
      $monthlyCap  = \App\Services\BillingGate::segmentsToMessages($capSegments);
      $balance     = \App\Services\BillingGate::segmentsToMessages($balSegments);
      $usagePct    = $capSegments > 0 ? (int) round(($usedSegments / $capSegments) * 100) : 0;
      $highUsage   = $usagePct >= 80 || $status['state'] === 'paid_monthly_exhausted';
    @endphp
    <x-card padding="lg" class="mb-4 {{ $highUsage ? 'border-[var(--color-warning)]/30' : '' }}">
      <div class="flex items-baseline justify-between gap-3 flex-wrap">
        <div class="font-serif text-xl text-[var(--color-ink)]">{{ __('bill.topup.title') }}</div>
        <div class="text-sm text-[var(--color-ink-muted)]">
          {{ __('bill.topup.balance') }}:
          <strong class="text-[var(--color-ink)] tabular-nums">{{ __('bill.topup.balanceUnit', ['n' => number_format($balance)]) }}</strong>
        </div>
      </div>
      <div class="text-sm text-[var(--color-ink-muted)] mt-1">{{ __('bill.topup.subtitle') }}</div>

      <div class="text-sm text-[var(--color-ink-subtle)] mt-3 tabular-nums">
        {{ __('bill.topup.usage', [
          'used'    => number_format($monthlyUsed),
          'cap'     => number_format($monthlyCap),
          'percent' => $usagePct,
          'balance' => number_format($balance),
        ]) }}
      </div>

      <form method="POST" action="{{ route('settings.billing.topup') }}" class="mt-4">
        @csrf
        <x-button type="submit" full size="md"
                  :variant="$highUsage ? 'primary' : 'secondary'"
                  :disabled="! $checkoutOk">
          {{ __('bill.topup.cta', [
            'credits' => number_format(\App\Services\BillingGate::segmentsToMessages((int) ($topupPlan['smsCredits'] ?? 0))),
            'amount'  => number_format($topupPlan['price']),
          ]) }}
        </x-button>
      </form>
    </x-card>
  @endif

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-xl text-[var(--color-ink)]">{{ $plan['name'] }}</div>
    <div class="flex items-baseline gap-2 mt-1">
      <span class="font-serif text-4xl text-[var(--color-ink)] tabular-nums">{{ number_format($plan['price']) }}</span>
      <span class="text-sm text-[var(--color-ink-muted)]">{{ __('bill.priceSuffix', ['months' => $plan['cadenceMonths']]) }}</span>
    </div>

    <ul class="mt-5 space-y-2">
      <li class="flex items-start gap-2 text-sm"><span
                class="text-[var(--color-success)]">✓</span> {{ __('landing.pricing.bullet1', \App\Support\PlanCopy::vars()) }}</li>
      <li class="flex items-start gap-2 text-sm"><span
                class="text-[var(--color-success)]">✓</span> {{ __('landing.pricing.bullet2', \App\Support\PlanCopy::vars()) }}</li>
      <li class="flex items-start gap-2 text-sm"><span
                class="text-[var(--color-success)]">✓</span> {{ __('landing.pricing.bullet3', \App\Support\PlanCopy::vars()) }}</li>
      <li class="flex items-start gap-2 text-sm"><span
                class="text-[var(--color-success)]">✓</span> {{ __('landing.pricing.bullet4', \App\Support\PlanCopy::vars()) }}</li>
    </ul>

    @php
      // Pull the latest rejection reason from kyc_notes (last line of the
      // append-only audit trail) so the principal sees exactly what to fix.
      $kycStatus    = $me->school->kyc_status ?? 'pending';
      $rejectReason = null;
      if ($kycStatus === 'rejected' && $me->school->kyc_notes) {
        $lines = array_filter(array_map('trim', explode("\n", $me->school->kyc_notes)));
        $last  = end($lines);
        // Format is "[YYYY-MM-DD HH:MM] rejected by Name: reason text".
        // Anchor past the timestamp bracket so the HH:MM colon doesn't
        // get matched as the reason separator (otherwise the displayed
        // "reason" reads "07] rejected by Name: real reason").
        if ($last && preg_match('/^\[[^\]]+\][^:]*:\s*(.+)$/', $last, $m)) {
          $rejectReason = $m[1];
        }
      }
    @endphp

    @if ($kycStatus === 'rejected')
      <div class="mt-5 text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3 py-2">
        <div class="font-medium mb-0.5">{{ __('bill.kycRejected.title') }}</div>
        <div>{{ __('bill.kycRejected.body', ['reason' => $rejectReason ?? __('bill.kycRejected.noReason')]) }}</div>
        <a href="{{ route('settings.school') }}#kyc"
           class="inline-block mt-2 font-medium text-[var(--color-danger)] hover:underline">
          {{ __('bill.kycRejected.cta') }} →
        </a>
      </div>
    @elseif (! $kycVerified)
      <div class="mt-5 text-sm text-[var(--color-warning)] bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20 rounded-md px-3 py-2">
        {{ __('bill.kycPending') }}
      </div>
    @elseif (! $chapaConfigured)
      <div class="mt-5 text-sm text-[var(--color-warning)] bg-[var(--color-warning-bg)] border border-[var(--color-warning)]/20 rounded-md px-3 py-2">
        {{ __('bill.notConfigured') }}
      </div>
    @endif

    @if (! empty($resumable) && (! $justPaid || $justPaid->status !== 'paid'))
      {{-- Resume-or-cancel: a payment is mid-flight. We do NOT show "Subscribe"
           while a Chapa session is still open — that would silently start a
           second charge. The principal must finish or explicitly cancel
           this attempt before opening a new one. --}}
      <div class="mt-6 rounded-[var(--radius-md)] border border-[var(--color-accent)]/30
                bg-[var(--color-accent)]/5 p-4">
        <div class="text-sm text-[var(--color-ink)]">
          {{ __('bill.resume.body', ['amount' => number_format($resumable->amount)]) }}
        </div>
        <a href="{{ $resumable->checkout_url }}"
           class="mt-4 w-full inline-flex items-center justify-center gap-2
                px-4 py-2.5 rounded-[var(--radius-sm)] text-sm font-medium
                bg-[var(--color-accent)] text-white hover:opacity-90 transition-opacity">
          {{ __('bill.resume.continue') }} →
        </a>
        <form method="POST" action="{{ route('settings.billing.cancel-pending') }}" class="mt-2">
          @csrf
          <button type="submit"
                  class="w-full text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-danger)]
                       py-2.5 underline-offset-2 hover:underline transition-colors">
            {{ __('bill.resume.cancel') }}
          </button>
        </form>
      </div>
    @else
      {{-- Checkout opens a Chapa session — synchronous third-party
           leg, principals on Ethiopian mobile networks see this hang
           for several seconds before the redirect lands. --}}
      <form method="POST" action="{{ url('/settings/billing/checkout') }}" class="mt-6"
            x-data="{ submitting: false }" @submit="submitting = true">
        @csrf
        @php
          $cta = $status['state'] === 'paid_active'  ? __('bill.cta.extend')
               : ($status['state'] === 'paid_expired' ? __('bill.cta.renew') : __('bill.cta.subscribe'));
        @endphp
        <x-button type="submit" full size="lg"
                  :variant="$status['state'] === 'paid_active' ? 'secondary' : 'primary'"
                  :disabled="! $checkoutOk"
                  loading :loadingLabel="__('bill.checkout.submitting')">
          {{ $cta }} · {{ number_format($plan['price']) }} ETB
        </x-button>
      </form>
    @endif
  </x-card>

  @if ($recentSubs->isNotEmpty())
    <x-card padding="lg">
      <div class="font-serif text-lg text-[var(--color-ink)] mb-3">{{ __('bill.history') }}</div>
      @foreach ($recentSubs as $s)
        @php
          // History is mode-isolated upstream (BillingController filters by
          // is_sandbox=$schoolInSandbox), so every row here is in the same
          // mode as the page banner. No per-row sandbox marker needed.
          $vmap = ['paid'=>'success','pending'=>'neutral','failed'=>'danger','cancelled'=>'neutral'];
          // Receipts are Chapa-hosted (no PDF / API). Link any paid row
          // that has a Chapa reference. Sandbox refs aren't served by
          // chapa.link, so receiptUrlFor() swaps in a known-working
          // sample receipt for is_sandbox rows — the demo still ends on
          // a real-looking page. Opens in a new tab so the principal
          // returns to the paid UI here.
          $receiptUrl = $s->status === 'paid'
              ? ChapaService::receiptUrlFor($s->provider_ref, (bool) $s->is_sandbox)
              : null;
        @endphp
        <div class="flex items-center justify-between gap-3 py-3 border-b border-[var(--color-border)]/50 last:border-0 text-sm">
          <div class="min-w-0 flex-1">
            <div class="text-[var(--color-ink)] tabular-nums">{{ number_format($s->amount) }} {{ $s->currency }}</div>
            <div class="text-sm text-[var(--color-ink-subtle)] mt-0.5">
              {{ ec_date($s->created_at, 'short') ?: '-' }}
              @if ($s->period_end)
                · {{ __('bill.coverage', ['date' => ec_date($s->period_end, 'short')]) }}
              @endif
            </div>
            @if ($receiptUrl)
              <a href="{{ $receiptUrl }}" target="_blank" rel="noopener noreferrer"
                 class="inline-block mt-1 text-sm font-medium text-[var(--color-accent-text)] hover:underline">
                {{ __('bill.history.viewReceipt') }} →
              </a>
            @endif
          </div>
          <x-badge :variant="$vmap[$s->status]">{{ __('bill.'.$s->status) }}</x-badge>
        </div>
      @endforeach
    </x-card>
  @endif
</x-layouts.app>
