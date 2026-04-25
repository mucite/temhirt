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
      <div class="text-sm text-[var(--color-ink)]">{{ __($school->region ?? '—') }} · {{ $school->city ?? '—' }}</div>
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
    <form method="POST" action="{{ route('admin.schools.verify', $school->id) }}" class="space-y-3">
      @csrf
      <textarea name="note" rows="2" maxlength="500" placeholder="{{ __('admin.schools.notePlaceholder.verify') }}"
                class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                       px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
      <div class="flex justify-end">
        <x-button type="submit">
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
    <form method="POST" action="{{ route('admin.schools.reject', $school->id) }}" class="space-y-3">
      @csrf
      <textarea name="note" rows="2" maxlength="500" required
                placeholder="{{ __('admin.schools.notePlaceholder.reject') }}"
                class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                       px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-danger)]/30"></textarea>
      <div class="flex justify-end">
        <x-button type="submit" variant="danger">{{ __('admin.schools.rejectBtn') }}</x-button>
      </div>
    </form>
  </x-card>
@endif
</x-layouts.app>
