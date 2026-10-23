@use('App\Services\BillingGate')
<x-layouts.app>
<x-slot:title>{{ __('admin.schools.debug.title', ['name' => $school->name]) }}</x-slot:title>

{{-- Live debug panel for one school. Auto-refresh every 10s by default —
     pause via the toggle so the operator can read a row without it
     scrolling under them. The 'paused' query string suppresses the
     meta refresh on the next render. --}}
@php
  $paused = request()->query('paused') === '1';
@endphp
@unless ($paused)
  <meta http-equiv="refresh" content="10">
@endunless

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('admin.schools') }}" class="hover:text-[var(--color-ink)]">{{ __('admin.schools.title') }}</a>
  <span>/</span>
  <a href="{{ route('admin.schools.show', $school->id) }}" class="hover:text-[var(--color-ink)]">{{ $school->name }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('admin.schools.debug.crumb') }}</span>
</div>

<header class="mb-6 flex items-start justify-between gap-3 flex-wrap">
  <div>
    <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.schools.debug.title', ['name' => $school->name]) }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2 inline-flex items-center gap-1.5">
      <span class="w-1.5 h-1.5 rounded-full {{ $paused ? 'bg-[var(--color-ink-faint)]' : 'bg-[var(--color-success)] animate-pulse' }}"></span>
      @if ($paused)
        <a href="{{ route('admin.schools.debug', $school->id) }}" class="hover:text-[var(--color-ink)]">{{ __('admin.queue.resume') }}</a>
      @else
        {{ __('admin.queue.live') }}
        <a href="{{ route('admin.schools.debug', ['school' => $school->id, 'paused' => 1]) }}" class="ml-1 hover:text-[var(--color-ink)]">{{ __('admin.queue.pause') }}</a>
      @endif
    </p>
  </div>
</header>

{{-- ── Billing state ─────────────────────────────────────────────── --}}
{{-- Resolves "why is their SMS blocked?" in one glance. The state
     enum mirrors BillingGate constants; reason is the human-readable
     copy already shown on the principal billing card. --}}
@php
  $stateColor = match ($billing['state']) {
    BillingGate::STATE_PAID_ACTIVE,
    BillingGate::STATE_TRIAL_ACTIVE => 'var(--color-success)',
    BillingGate::STATE_PAID_GRACE   => 'var(--color-warning)',
    BillingGate::STATE_SUSPENDED,
    BillingGate::STATE_PAID_EXPIRED,
    BillingGate::STATE_TRIAL_EXPIRED,
    BillingGate::STATE_PAID_MONTHLY_EXHAUSTED => 'var(--color-danger)',
    default => 'var(--color-ink-muted)',
  };
@endphp
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.billing') }}</h2>
  <x-card padding="lg">
    <div class="flex items-baseline gap-3 flex-wrap">
      <span class="font-mono text-sm" style="color: {{ $stateColor }};">{{ $billing['state'] }}</span>
      <span class="text-[var(--color-ink-faint)]">·</span>
      <span class="text-sm text-[var(--color-ink)]">{{ ucfirst($billing['plan']) }}</span>
      @if (! empty($billing['active']))
        <span class="text-xs uppercase tracking-wider px-2 py-1 rounded font-serif"
              style="background: var(--color-success-bg); color: var(--color-success);">{{ __('admin.schools.debug.active') }}</span>
      @else
        <span class="text-xs uppercase tracking-wider px-2 py-1 rounded font-serif"
              style="background: var(--color-danger-bg); color: var(--color-danger);">{{ __('admin.schools.debug.blocked') }}</span>
      @endif
    </div>
    @if (! empty($billing['reason']))
      <div class="text-sm text-[var(--color-ink-muted)] mt-2">{{ $billing['reason'] }}</div>
    @endif
    <dl class="mt-3 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-2 text-xs">
      @if (! empty($billing['expiresAt']))
        <div>
          <dt class="text-[var(--color-ink-subtle)]">{{ __('admin.schools.debug.expiresAt') }}</dt>
          <dd class="font-mono text-[var(--color-ink)]">{{ $billing['expiresAt']->toDateTimeString() }}</dd>
        </div>
      @endif
      @foreach (['daysLeft','smsUsed','smsCap','monthlyUsed','monthlyCap','monthlyRemaining',
                 'dailyUsed','dailyCap','dailyRemaining','topupBalance','effectiveRemaining'] as $k)
        @if (array_key_exists($k, $billing))
          <div>
            <dt class="text-[var(--color-ink-subtle)]">{{ $k }}</dt>
            <dd class="font-mono text-[var(--color-ink)]">{{ number_format((int) $billing[$k]) }}</dd>
          </div>
        @endif
      @endforeach
    </dl>
  </x-card>
</section>

{{-- ── Queue snapshot ────────────────────────────────────────────── --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.queue') }}</h2>
  <x-card padding="lg">
    <div class="grid grid-cols-3 gap-x-6">
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.debug.scheduled') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ $queue['scheduled'] > 50 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink)]' }}">{{ number_format($queue['scheduled']) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.debug.failedLast24h') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ $queue['failedLast24h'] > 0 ? 'text-[var(--color-danger)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($queue['failedLast24h']) }}</div>
      </div>
      <div>
        <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.debug.pendingSubs') }}</div>
        <div class="font-serif text-2xl tabular-nums leading-none {{ $queue['pendingSubs'] > 0 ? 'text-[var(--color-warning)]' : 'text-[var(--color-ink-faint)]' }}">{{ number_format($queue['pendingSubs']) }}</div>
      </div>
    </div>
  </x-card>
</section>

{{-- ── Recent SMS ─────────────────────────────────────────────────── --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.recentSms') }}</h2>
  <x-card padding="lg">
    @if ($recentSms->isEmpty())
      <div class="text-sm text-[var(--color-ink-faint)]">{{ __('admin.schools.debug.empty') }}</div>
    @else
      <div class="overflow-x-auto -mx-2">
        <table class="w-full text-xs">
          <thead>
            <tr class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)]">
              <th class="text-left px-2 py-1.5 font-medium">{{ __('admin.schools.debug.col.when') }}</th>
              <th class="text-left px-2 py-1.5 font-medium">{{ __('admin.schools.debug.col.recipient') }}</th>
              <th class="text-left px-2 py-1.5 font-medium">{{ __('admin.schools.debug.col.type') }}</th>
              <th class="text-left px-2 py-1.5 font-medium">{{ __('admin.schools.debug.col.status') }}</th>
              <th class="text-left px-2 py-1.5 font-medium">{{ __('admin.schools.debug.col.error') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($recentSms as $sms)
              @php
                $statusColor = match ($sms->status) {
                  'sent', 'delivered' => 'var(--color-success)',
                  'scheduled', 'pending' => 'var(--color-ink-muted)',
                  'failed', 'skipped' => 'var(--color-danger)',
                  default => 'var(--color-ink)',
                };
              @endphp
              <tr class="border-t border-[var(--color-border-soft)]">
                <td class="px-2 py-1.5 text-[var(--color-ink-muted)] whitespace-nowrap">{{ $sms->created_at->diffForHumans() }}</td>
                <td class="px-2 py-1.5 font-mono text-[var(--color-ink)]">{{ $sms->recipient_phone }}</td>
                <td class="px-2 py-1.5 text-[var(--color-ink-faint)]">{{ $sms->type }}</td>
                <td class="px-2 py-1.5 font-mono" style="color: {{ $statusColor }};">{{ $sms->status }}</td>
                <td class="px-2 py-1.5 text-[var(--color-danger)] truncate max-w-[24rem]">
                  {{-- error_message is either a translation key or a literal,
                       same shape as sms-log.blade.php:268 / queue.blade.php. --}}
                  {{ $sms->error_message ? __($sms->error_message) : '' }}
                  {{-- Provider's verbatim rejection text — operator-only,
                       never shown on the principal-side log. --}}
                  @if ($sms->provider_error)
                    <div class="font-mono text-[var(--color-ink-muted)] whitespace-normal break-words">{{ $sms->provider_error }}</div>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-card>
</section>

{{-- ── Recent sessions ───────────────────────────────────────────── --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.sessions') }}</h2>
  <x-card padding="lg">
    @if ($recentSessions->isEmpty())
      <div class="text-sm text-[var(--color-ink-faint)]">{{ __('admin.schools.debug.empty') }}</div>
    @else
      <div class="space-y-1.5">
        @foreach ($recentSessions as $s)
          <div class="flex items-baseline gap-3 text-xs">
            <span class="text-[var(--color-ink)]">{{ $s->user?->name ?? '-' }}</span>
            <span class="text-[var(--color-ink-faint)]">{{ $s->user?->role ?? '-' }}</span>
            <span class="text-[var(--color-ink-faint)] font-mono">{{ $s->user?->phone ?? '-' }}</span>
            <span class="ml-auto text-[var(--color-ink-muted)]">
              @if ($s->last_activity_at)
                {{ __('admin.schools.debug.lastActivity') }} {{ $s->last_activity_at->diffForHumans() }}
              @endif
            </span>
          </div>
        @endforeach
      </div>
    @endif
  </x-card>
</section>

{{-- ── Pending subs ──────────────────────────────────────────────── --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.pendingChapaSubs') }}</h2>
  <x-card padding="lg">
    @if ($pendingSubs->isEmpty())
      <div class="text-sm text-[var(--color-ink-faint)]">{{ __('admin.schools.debug.empty') }}</div>
    @else
      <div class="space-y-1.5">
        @foreach ($pendingSubs as $sub)
          <div class="flex items-baseline gap-3 text-xs">
            <span class="font-mono text-[var(--color-ink)]">{{ $sub->id }}</span>
            <span class="text-[var(--color-ink-faint)]">{{ $sub->plan }}</span>
            <span class="font-mono text-[var(--color-ink-muted)]">{{ number_format((int) $sub->amount) }} ETB</span>
            @if ($sub->is_sandbox)
              <span class="text-xs uppercase tracking-wider px-2 py-1 rounded font-serif"
                    style="background: var(--color-warning-bg); color: var(--color-warning);">sandbox</span>
            @endif
            <span class="ml-auto text-[var(--color-ink-muted)]">{{ $sub->created_at->diffForHumans() }}</span>
          </div>
        @endforeach
      </div>
    @endif
  </x-card>
</section>

{{-- ── Recent admin actions ──────────────────────────────────────── --}}
<section class="mb-6">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.adminActions') }}</h2>
  <x-card padding="lg">
    @if ($adminActions->isEmpty())
      <div class="text-sm text-[var(--color-ink-faint)]">{{ __('admin.schools.debug.empty') }}</div>
    @else
      <div class="space-y-1.5">
        @foreach ($adminActions as $a)
          <div class="flex items-baseline gap-3 text-xs">
            <span class="font-mono text-[var(--color-ink)]">{{ $a->action }}</span>
            <span class="text-[var(--color-ink-faint)]">{{ $a->admin?->name ?? '-' }}</span>
            <span class="ml-auto text-[var(--color-ink-muted)]">{{ $a->created_at->diffForHumans() }}</span>
          </div>
          @if ($a->reason)
            <div class="text-xs text-[var(--color-ink-muted)] pl-2 -mt-1 mb-1">{{ $a->reason }}</div>
          @endif
        @endforeach
      </div>
    @endif
  </x-card>
</section>

{{-- ── Failed jobs (this school) ─────────────────────────────────── --}}
<section class="mb-10">
  <h2 class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.schools.debug.failedJobs') }}</h2>
  <x-card padding="lg">
    @if ($failedJobs->isEmpty())
      <div class="text-sm text-[var(--color-ink-faint)]">{{ __('admin.schools.debug.empty') }}</div>
    @else
      <div class="space-y-2">
        @foreach ($failedJobs as $j)
          <details class="group">
            <summary class="cursor-pointer list-none flex items-baseline gap-3 text-xs">
              <span class="font-mono text-[var(--color-danger)]">{{ $j->queue }}</span>
              <span class="ml-auto text-[var(--color-ink-muted)]">{{ \Illuminate\Support\Carbon::parse($j->failed_at)->diffForHumans() }}</span>
              <span class="text-[var(--color-ink-faint)] text-sm font-mono transition-transform group-open:rotate-45">+</span>
            </summary>
            <pre class="mt-2 p-2 text-xs bg-[var(--color-elevated)] border border-[var(--color-border-soft)] rounded overflow-x-auto whitespace-pre-wrap break-all">{{ \Illuminate\Support\Str::limit($j->exception, 1200) }}</pre>
          </details>
        @endforeach
      </div>
    @endif
  </x-card>
</section>

</x-layouts.app>
