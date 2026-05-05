@use('App\Http\Controllers\AuthController')
<x-layouts.app>
<x-slot:title>{{ $school->name }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('admin.schools') }}" class="hover:text-[var(--color-ink)]">{{ __('admin.schools.title') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ $school->name }}</span>
</div>

@if (session('toast'))
  <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
    <div class="text-sm text-[var(--color-success)]">{{ session('toast') }}</div>
  </x-card>
@endif

@if ($school->chapa_sandbox)
  {{-- Prominent top-of-page sandbox warning. The collapsed details section
       further down also shows the badge inline, but a school in sandbox is
       a billing-relevant state operators must see at first glance — easy
       to forget that any "paid" rows in this school's recent history are
       sandbox transactions that did NOT extend the live entitlement. --}}
  <x-card class="mb-4 border-[var(--color-warning)]/40 bg-[var(--color-warning-bg)]">
    <div class="text-sm text-[var(--color-warning)]">
      {{ __('admin.schools.sandbox.banner') }}
    </div>
  </x-card>
@endif

<header class="mb-6">
  <div class="flex items-start justify-between gap-3 flex-wrap">
    <div>
      <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ $school->name }}</h1>
      <div class="mt-2 flex items-center gap-2 flex-wrap">
        @php
          $variant = match ($school->kyc_status) {
            'pending'  => 'warning',
            'verified' => 'success',
            'rejected' => 'danger',
            default    => 'neutral',
          };
        @endphp
        <x-badge :variant="$variant">{{ __('admin.schools.kyc.'.$school->kyc_status) }}</x-badge>
        @if ($school->plan === 'trial')
          <x-badge>{{ __('bill.status.trial') }}</x-badge>
        @else
          <x-badge variant="accent">{{ ucfirst($school->plan) }}</x-badge>
        @endif
      </div>
    </div>
    @if ($me->isSuperAdmin())
      {{-- Live debug panel — single-page diagnostic view of this school's
           billing state, recent SMS, queue, sessions, audit, pending
           checkouts and failed jobs. Auto-refreshes in the browser. --}}
      <a href="{{ route('admin.schools.debug', $school->id) }}"
         class="text-[11px] uppercase tracking-wider text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] inline-flex items-center gap-1.5 self-start">
        <span class="w-1.5 h-1.5 rounded-full bg-[var(--color-success)] animate-pulse"></span>
        {{ __('admin.schools.debug.cta') }} →
      </a>
    @endif
  </div>
</header>

{{-- KYC fields — the basis on which to verify or reject --}}
<x-card padding="lg" class="mb-4">
  <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.schools.kyc.title') }}</div>
  <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4">
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('auth.signup.licenseNumber') }}</div>
      <div class="font-mono text-sm text-[var(--color-ink)]">{{ $school->license_number ?? '—' }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('auth.signup.region') }} · {{ __('auth.signup.city') }}</div>
      <div class="text-sm text-[var(--color-ink)]">{{ __($school->region ?? '—') }} · {{ AuthController::labelForCity($school->city) ?? '—' }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('auth.signup.schoolPhone') }}</div>
      <div class="font-mono tabular-nums text-sm text-[var(--color-ink)]">{{ $school->phone ?? '—' }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('admin.schools.created') }}</div>
      <div class="text-sm text-[var(--color-ink)]">{{ ec_date($school->created_at, 'long') }}</div>
    </div>
  </div>

  @if ($principal)
    <div class="mt-4 pt-4 border-t border-[var(--color-border)]">
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.principal') }}</div>
      <div class="flex flex-wrap items-center gap-3 text-sm">
        <span class="font-serif text-[var(--color-ink)]">{{ $principal->name }}</span>
        <a href="mailto:{{ $principal->email }}" class="text-[var(--color-accent)] hover:underline">{{ $principal->email }}</a>
        @if ($principal->phone)
          <a href="tel:{{ $principal->phone }}" class="font-mono tabular-nums text-[var(--color-accent)] hover:underline">{{ $principal->phone }}</a>
        @endif
        @if ($principal->phone_verified_at)
          <x-badge variant="success">{{ __('admin.schools.phoneVerified') }}</x-badge>
        @else
          <x-badge variant="warning">{{ __('admin.schools.phoneUnverified') }}</x-badge>
        @endif
      </div>
    </div>
  @endif
</x-card>

{{-- Activity snapshot — gives a sense of whether they're actually using --}}
<x-card padding="lg" class="mb-4">
  <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.schools.activity') }}</div>
  <div class="grid grid-cols-2 sm:grid-cols-4 gap-x-6 gap-y-4">
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('admin.schools.studentCount') }}</div>
      <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)]">{{ number_format($studentCount) }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('admin.schools.smsTotal') }}</div>
      <div class="font-serif text-2xl tabular-nums text-[var(--color-ink)]">{{ number_format($smsTotals->total ?? 0) }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('admin.schools.smsOk') }}</div>
      <div class="font-serif text-2xl tabular-nums text-[var(--color-success)]">{{ number_format($smsTotals->ok ?? 0) }}</div>
    </div>
    <div>
      <div class="text-[11px] text-[var(--color-ink-subtle)] mb-0.5">{{ __('admin.schools.smsFailed') }}</div>
      <div class="font-serif text-2xl tabular-nums text-[var(--color-danger)]">{{ number_format($smsTotals->failed ?? 0) }}</div>
    </div>
  </div>
</x-card>

{{-- Recent subscriptions --}}
@if ($subs->isNotEmpty())
  <x-card padding="lg" class="mb-4">
    <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('bill.history') }}</div>
    @foreach ($subs as $s)
      <div class="flex items-center justify-between gap-3 py-2 border-b border-[var(--color-border)]/50 last:border-0 text-sm">
        <div>
          <div class="text-[var(--color-ink)] tabular-nums">{{ number_format($s->amount) }} {{ $s->currency }}</div>
          <div class="text-xs text-[var(--color-ink-subtle)]">{{ ec_date($s->created_at, 'short') }}</div>
        </div>
        @php
          $vmap = ['paid'=>'success','pending'=>'neutral','failed'=>'danger','cancelled'=>'neutral'];
        @endphp
        <x-badge :variant="$vmap[$s->status] ?? 'neutral'">{{ ucfirst($s->status) }}</x-badge>
      </div>
    @endforeach
  </x-card>
@endif

{{-- Audit notes (append-only history of verify/reject actions) --}}
@if ($school->kyc_notes)
  <x-card padding="lg" class="mb-4">
    <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.auditTrail') }}</div>
    <pre class="font-mono text-xs text-[var(--color-ink-muted)] whitespace-pre-wrap leading-relaxed">{{ $school->kyc_notes }}</pre>
  </x-card>
@endif

{{-- Action panel --}}
@if ($school->kyc_status !== 'verified')
  <x-card padding="lg" class="mb-4">
    <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.schools.verifyTitle') }}</div>
    <p class="text-sm text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.verifyDesc') }}</p>
    {{-- Verify also fires a school_verified_notice SMS — synchronous,
         so the page is unresponsive for ~3-5s during the AfroMessage
         round-trip. Loader covers that wait. --}}
    <form method="POST" action="{{ route('admin.schools.verify', $school->id) }}" class="space-y-3"
          x-data="{ submitting: false }" @submit="submitting = true">
      @csrf
      <textarea name="note" rows="2" maxlength="500" placeholder="{{ __('admin.schools.notePlaceholder.verify') }}"
                class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                       px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
      <div class="flex justify-end">
        <x-button type="submit" loading :loadingLabel="__('admin.schools.verify.submitting')">
          <x-icon name="check" class="w-4 h-4" />
          {{ __('admin.schools.verifyBtn') }}
        </x-button>
      </div>
    </form>
  </x-card>
@endif

@if ($school->kyc_status !== 'rejected')
  <x-card padding="lg">
    <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.schools.rejectTitle') }}</div>
    <p class="text-sm text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.rejectDesc') }}</p>
    {{-- Reject also fires a school_rejected_notice SMS — same wait as verify. --}}
    <form method="POST" action="{{ route('admin.schools.reject', $school->id) }}" class="space-y-3"
          x-data="{ submitting: false }" @submit="submitting = true">
      @csrf
      <textarea name="note" rows="2" maxlength="500" required
                placeholder="{{ __('admin.schools.notePlaceholder.reject') }}"
                class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                       px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30"></textarea>
      <div class="flex justify-end">
        <x-button type="submit" variant="danger" loading :loadingLabel="__('admin.schools.reject.submitting')">
          {{ __('admin.schools.rejectBtn') }}
        </x-button>
      </div>
    </form>
  </x-card>
@endif

{{-- Suspended banner — when set, the school can't send SMS regardless
     of plan/cap. Keep this loud so the founder doesn't forget. --}}
@if ($school->suspended_at)
  <x-card padding="lg" class="mt-4 border-[var(--color-danger)]/40 bg-[var(--color-danger-bg)]">
    <div class="flex items-start justify-between gap-4 flex-wrap">
      <div>
        <div class="text-[10px] uppercase tracking-wider text-[var(--color-danger)] mb-1">SUSPENDED</div>
        <div class="text-sm text-[var(--color-ink)]">
          {{ __('admin.schools.suspended.banner', ['reason' => $school->suspended_reason]) }}
        </div>
        <div class="text-[11px] text-[var(--color-ink-muted)] mt-1">
          {{ ec_date($school->suspended_at, 'long') }}
        </div>
      </div>
    </div>
  </x-card>
@endif

{{-- Operational tools — comp top-ups, trial/period extensions, suspend.
     Each form is collapsible to keep the page tidy; the actions are
     deliberate, not idle clicks. --}}
<x-card padding="lg" class="mt-6">
  <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.tools.title') }}</div>
  <p class="text-sm text-[var(--color-ink-muted)] mb-4">{{ __('admin.schools.tools.subtitle') }}</p>

  <div class="space-y-3">
    {{-- Super-admin-only operational levers. Sales sees only the
         sandbox toggle below; everything in this block is locked to
         the founder. The whole bucket renders only for super-admin so
         the page is visibly leaner for sales. --}}
    @if ($me->isSuperAdmin())
    {{-- Comp top-up SMS --}}
    <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]">
      <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
        <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.tools.compTopup.title') }}</span>
        <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
      </summary>
      <div class="px-4 pb-4 pt-1">
        <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.compTopup.desc') }}</p>
        <form method="POST" action="{{ route('admin.schools.compTopup', $school->id) }}" class="space-y-2">
          @csrf
          <label class="block text-xs text-[var(--color-ink-subtle)]">{{ __('admin.schools.tools.compTopup.credits') }}</label>
          <input type="number" name="credits" min="1" max="10000" required value="500"
                 class="w-32 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                        px-3 py-2 text-sm tabular-nums focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
          <textarea name="reason" rows="2" maxlength="500"
                    placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                    class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                           px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
          <div class="flex justify-end">
            <x-button type="submit">{{ __('admin.schools.tools.compTopup.cta') }}</x-button>
          </div>
        </form>
      </div>
    </details>

    {{-- Extend trial (only meaningful while plan=trial) --}}
    @if ($school->plan === 'trial')
      <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]">
        <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
          <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.tools.extendTrial.title') }}</span>
          <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
        </summary>
        <div class="px-4 pb-4 pt-1">
          <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.extendTrial.desc') }}</p>
          <form method="POST" action="{{ route('admin.schools.extendTrial', $school->id) }}" class="space-y-2">
            @csrf
            <label class="block text-xs text-[var(--color-ink-subtle)]">{{ __('admin.schools.tools.extendTrial.days') }}</label>
            <input type="number" name="days" min="1" max="90" required value="7"
                   class="w-24 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                          px-3 py-2 text-sm tabular-nums focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
            <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                      placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                             px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
            <div class="flex justify-end">
              <x-button type="submit">{{ __('admin.schools.tools.extendTrial.cta') }}</x-button>
            </div>
          </form>
        </div>
      </details>
    @endif

    {{-- Extend / comp paid period --}}
    <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]">
      <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
        <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.tools.extendPeriod.title') }}</span>
        <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
      </summary>
      <div class="px-4 pb-4 pt-1">
        <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.extendPeriod.desc') }}</p>
        <form method="POST" action="{{ route('admin.schools.extendPeriod', $school->id) }}" class="space-y-2">
          @csrf
          <label class="block text-xs text-[var(--color-ink-subtle)]">{{ __('admin.schools.tools.extendPeriod.days') }}</label>
          <input type="number" name="days" min="1" max="730" required value="90"
                 class="w-24 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                        px-3 py-2 text-sm tabular-nums focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
          <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                    placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                    class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                           px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
          <div class="flex justify-end">
            <x-button type="submit">{{ __('admin.schools.tools.extendPeriod.cta') }}</x-button>
          </div>
        </form>
      </div>
    </details>

    {{-- SMS sender ID — per-school override of the platform default. --}}
    <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]">
      <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
        <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.tools.sender.title') }}</span>
        <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
      </summary>
      <div class="px-4 pb-4 pt-1">
        <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.sender.desc') }}</p>
        <div class="text-xs text-[var(--color-ink-subtle)] mb-3">
          {{ __('admin.schools.tools.sender.current') }}:
          <span class="font-mono text-[var(--color-ink)]">
            @if ($school->effectiveSmsSender())
              {{ $school->effectiveSmsSender() }}
            @else
              {{ __('admin.schools.sender.platformDefault') }}
            @endif
          </span>
        </div>
        <form method="POST" action="{{ route('admin.schools.setSender', $school->id) }}" class="space-y-2">
          @csrf
          <label class="block text-xs text-[var(--color-ink-subtle)]">{{ __('admin.schools.tools.sender.label') }}</label>
          <input type="text" name="sender" maxlength="11" pattern="[A-Za-z0-9]{3,11}"
                 placeholder="{{ __('admin.schools.tools.sender.placeholder') }}"
                 value="{{ $school->effectiveSmsSender() ?? '' }}"
                 class="w-40 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                        px-3 py-2 text-sm font-mono uppercase focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
          <div class="text-[10px] text-[var(--color-ink-faint)]">{{ __('admin.schools.tools.sender.hint') }}</div>
          <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                    placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                    class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                           px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
          <div class="flex justify-end">
            <x-button type="submit">{{ __('admin.schools.tools.sender.cta') }}</x-button>
          </div>
        </form>
      </div>
    </details>

    {{-- Chapa sandbox — per-school flag that routes checkouts through
         test keys. Super-admin only: even though sandbox transactions
         no longer extend live entitlement (ChapaService::activate
         short-circuits on is_sandbox), flipping the flag is an ops
         lever, not a sales action. Sales sees the current state via
         the top-of-page banner, but cannot toggle. --}}
    <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]">
      <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
        <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.tools.chapaSandbox.title') }}</span>
        <span class="flex items-center gap-2 shrink-0">
          @if ($school->chapa_sandbox)
            <span class="text-[10px] uppercase tracking-wider px-1.5 py-0.5 rounded font-mono"
                  style="background: var(--color-warning-bg); color: var(--color-warning); border: 1px solid var(--color-warning)/40;">
              {{ __('admin.schools.tools.chapaSandbox.badge.on') }}
            </span>
          @else
            <span class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] font-mono">
              {{ __('admin.schools.tools.chapaSandbox.badge.off') }}
            </span>
          @endif
          <span class="text-[var(--color-ink-faint)] text-sm font-mono transition-transform group-open:rotate-45">+</span>
        </span>
      </summary>
      <div class="px-4 pb-4 pt-1">
        <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.chapaSandbox.desc') }}</p>
        <form method="POST" action="{{ route('admin.schools.setChapaSandbox', $school->id) }}" class="space-y-2">
          @csrf
          <input type="hidden" name="sandbox" value="{{ $school->chapa_sandbox ? '0' : '1' }}">
          <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                    placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                    class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                           px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
          <div class="flex justify-end">
            <x-button type="submit"
                      :variant="$school->chapa_sandbox ? 'secondary' : 'primary'">
              {{ $school->chapa_sandbox
                  ? __('admin.schools.tools.chapaSandbox.cta.off')
                  : __('admin.schools.tools.chapaSandbox.cta.on') }}
            </x-button>
          </div>
        </form>
      </div>
    </details>

    @endif {{-- end super-admin-only block --}}

    {{-- Suspend / Unsuspend / Delete — super-admin only. --}}
    @if ($me->isSuperAdmin())
    {{-- Suspend / Unsuspend (mutually exclusive) --}}
    @if ($school->suspended_at === null)
      <details class="group bg-[var(--color-surface)] border border-[var(--color-danger)]/30 rounded-[var(--radius-md)]">
        <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
          <span class="text-sm font-medium text-[var(--color-danger)]">{{ __('admin.schools.tools.suspend.title') }}</span>
          <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
        </summary>
        <div class="px-4 pb-4 pt-1">
          <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.suspend.desc') }}</p>
          <form method="POST" action="{{ route('admin.schools.suspend', $school->id) }}" class="space-y-2">
            @csrf
            <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                      placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                             px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30"></textarea>
            <div class="flex justify-end">
              {{-- Same x-confirm modal used everywhere else in the codebase
                   for destructive actions. Replaces the alert()-style
                   onsubmit confirm — consistent UX, no browser-native
                   dialog flavour. --}}
              <x-confirm
                :title="__('admin.schools.tools.suspend.title')"
                :message="__('admin.schools.tools.confirmDestructive')"
                :confirmText="__('admin.schools.tools.suspend.cta')"
                :cancelText="__('btn.cancel')"
                size="sm"
                variant="danger"
                icon="alert"
              >{{ __('admin.schools.tools.suspend.cta') }}</x-confirm>
            </div>
          </form>
        </div>
      </details>
    @else
      <details class="group bg-[var(--color-surface)] border border-[var(--color-success)]/30 rounded-[var(--radius-md)]">
        <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
          <span class="text-sm font-medium text-[var(--color-success)]">{{ __('admin.schools.tools.unsuspend.title') }}</span>
          <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
        </summary>
        <div class="px-4 pb-4 pt-1">
          <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.unsuspend.desc') }}</p>
          <form method="POST" action="{{ route('admin.schools.unsuspend', $school->id) }}" class="space-y-2">
            @csrf
            <textarea name="reason" rows="2" maxlength="500"
                      placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                             px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-success)]/30"></textarea>
            <div class="flex justify-end">
              <x-button type="submit">{{ __('admin.schools.tools.unsuspend.cta') }}</x-button>
            </div>
          </form>
        </div>
      </details>
    @endif

    {{-- Delete (super-destructive) — wipes the school and every tenant
         row tied to it through the cascade graph. Hidden for the
         platform-admin row, since deleting that would tear out the
         super-admin's own home tenant. Confirmation requires typing
         the school name to match exactly. --}}
    @if ($school->id !== 'platform-admin')
      <details class="group bg-[var(--color-surface)] border border-[var(--color-danger)]/30 rounded-[var(--radius-md)]">
        <summary class="cursor-pointer list-none px-4 py-3 flex items-center justify-between gap-3">
          <span class="text-sm font-medium text-[var(--color-danger)]">{{ __('admin.schools.tools.delete.title') }}</span>
          <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
        </summary>
        <div class="px-4 pb-4 pt-1">
          <p class="text-xs text-[var(--color-ink-muted)] mb-3">{{ __('admin.schools.tools.delete.desc') }}</p>
          <form method="POST" action="{{ route('admin.schools.destroy', $school->id) }}" class="space-y-2">
            @csrf
            @method('DELETE')
            <label class="block text-xs font-medium text-[var(--color-ink-muted)]">
              {{ __('admin.schools.tools.delete.reason.label') }}
            </label>
            <textarea name="reason" rows="2" maxlength="500" required minlength="5"
                      placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                      class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                             px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30"></textarea>
            <label class="block text-xs font-medium text-[var(--color-ink-muted)] mt-2">
              {{ __('admin.schools.tools.delete.confirm.label', ['name' => $school->name]) }}
            </label>
            <input type="text" name="confirm_name" required autocomplete="off"
                   class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                          px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30">
            <div class="flex justify-end">
              <x-confirm
                :title="__('admin.schools.tools.delete.title')"
                :message="__('admin.schools.tools.delete.confirmMessage', ['name' => $school->name])"
                :confirmText="__('admin.schools.tools.delete.cta')"
                :cancelText="__('btn.cancel')"
                size="sm"
                variant="danger"
                icon="alert"
              >{{ __('admin.schools.tools.delete.cta') }}</x-confirm>
            </div>
          </form>
        </div>
      </details>
    @endif
    @endif {{-- end super-admin-only suspend/delete block --}}
  </div>
</x-card>

{{-- Recent admin actions on this school. Last 10. --}}
<x-card padding="lg" class="mt-4">
  <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('admin.schools.actionLog.title') }}</div>
  @if ($adminActions->isEmpty())
    <div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('admin.schools.actionLog.empty') }}</div>
  @else
    <ul class="space-y-3">
      @foreach ($adminActions as $a)
        <li class="text-sm">
          <div class="flex items-baseline justify-between gap-3 flex-wrap">
            <div>
              <span class="font-medium text-[var(--color-ink)]">{{ __('admin.schools.actionLog.action.'.$a->action) }}</span>
              @if (! empty($a->payload['credits']))
                <span class="text-[var(--color-ink-muted)] tabular-nums">· +{{ number_format($a->payload['credits']) }} SMS</span>
              @endif
              @if (! empty($a->payload['days']))
                <span class="text-[var(--color-ink-muted)] tabular-nums">· +{{ $a->payload['days'] }} days</span>
              @endif
              @if ($a->reason)
                <div class="text-[11px] text-[var(--color-ink-muted)] mt-0.5">{{ $a->reason }}</div>
              @endif
            </div>
            <div class="text-[11px] text-[var(--color-ink-subtle)] shrink-0 tabular-nums">
              {{ optional($a->admin)->name ?? '—' }} · {{ ec_date($a->created_at, 'short') }} {{ $a->created_at->format('H:i') }}
            </div>
          </div>
        </li>
      @endforeach
    </ul>
  @endif
</x-card>
</x-layouts.app>
