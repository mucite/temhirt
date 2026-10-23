@use('App\Http\Controllers\AuthController')
<x-layouts.app>
<x-slot:title>{{ __('admin.schools.title') }}</x-slot:title>

<header class="mb-6 flex items-start justify-between gap-3 flex-wrap">
  <div>
    <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.schools.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('admin.schools.subtitle') }}</p>
  </div>
  <x-button :href="route('admin.schools.create')">
    <x-icon name="plus" class="w-4 h-4" /> {{ __('admin.schools.createBtn') }}
  </x-button>
</header>

@if (session('toast'))
  <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
    <div class="text-sm text-[var(--color-success)]">{{ session('toast') }}</div>
  </x-card>
@endif

{{-- Toolbar: search + filter chips + sort. Sticky-ish header replaces
     the big stat tiles — those live on /admin now. --}}
<div class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] p-4 mb-4 space-y-3">
  <form method="GET" action="{{ route('admin.schools') }}" class="flex gap-2">
    @if ($status)<input type="hidden" name="status" value="{{ $status }}">@endif
    @if ($attention)<input type="hidden" name="view" value="attention">@endif
    @if ($sort && $sort !== 'urgent')<input type="hidden" name="sort" value="{{ $sort }}">@endif
    <div class="relative flex-1">
      <x-icon name="search" class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-ink-faint)] pointer-events-none" />
      <input type="search" name="q" value="{{ $q }}" placeholder="{{ __('admin.schools.searchPlaceholder') }}"
             class="w-full bg-[var(--color-bg)] border border-[var(--color-border)] rounded-[var(--radius-md)]
                    pl-11 pr-3.5 h-12 text-sm hover:border-[var(--color-ink-faint)] focus:border-[var(--color-accent)] focus:outline-none">
    </div>
    @if ($q)
      <a href="{{ route('admin.schools', array_filter(['status' => $status, 'view' => $attention ? 'attention' : null, 'sort' => $sort !== 'urgent' ? $sort : null])) }}"
         class="inline-flex items-center justify-center px-3.5 h-12 text-sm rounded-[var(--radius-md)] border border-[var(--color-border)] text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)]">
        {{ __('btn.clear') }}
      </a>
    @endif
  </form>

  <div class="flex flex-wrap items-center gap-1.5">
    @php
      $chip = function (?string $value, string $label, ?int $count = null) use ($status, $attention) {
        $params = array_filter([
          'status' => $value,
          'q'      => request()->query('q'),
        ]);
        $href = route('admin.schools', $params);
        $active = $status === $value && ! $attention;
        return ['href' => $href, 'label' => $label, 'count' => $count, 'active' => $active];
      };
      $chips = [
        $chip(null, __('log.filter.all'), array_sum($counts)),
        $chip('pending', __('admin.schools.kyc.pending'), $counts['pending']),
        $chip('verified', __('admin.schools.kyc.verified'), $counts['verified']),
        $chip('rejected', __('admin.schools.kyc.rejected'), $counts['rejected']),
      ];
    @endphp
    @foreach ($chips as $c)
      <a href="{{ $c['href'] }}"
         class="inline-flex items-center gap-1.5 text-sm px-4 py-2.5 rounded-full border transition-colors
                {{ $c['active']
                  ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]'
                  : 'bg-[var(--color-bg)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]' }}">
        <span>{{ $c['label'] }}</span>
        @if ($c['count'] !== null)
          <span class="text-xs tabular-nums {{ $c['active'] ? 'opacity-80' : 'text-[var(--color-ink-faint)]' }}">{{ $c['count'] }}</span>
        @endif
      </a>
    @endforeach

    @if ($attentionCount > 0 || $attention)
      <span class="px-1 text-[var(--color-ink-faint)]">|</span>
      <a href="{{ route('admin.schools', ['view' => 'attention']) }}"
         class="inline-flex items-center gap-1.5 text-sm px-4 py-2.5 rounded-full border transition-colors
                {{ $attention
                  ? 'bg-[var(--color-danger)] text-white border-[var(--color-danger)]'
                  : 'bg-[var(--color-danger-bg)] text-[var(--color-danger)] border-[var(--color-danger)]/40 hover:bg-[var(--color-danger)] hover:text-white' }}">
        <span>{{ __('admin.schools.attention.label') }}</span>
        <span class="text-xs tabular-nums {{ $attention ? 'opacity-90' : 'opacity-100' }}">{{ $attentionCount }}</span>
      </a>
    @endif

    {{-- Sort dropdown — pushed right --}}
    <div x-data="{ open: false }" @click.outside="open = false" class="relative ml-auto">
      <button type="button" @click="open = !open"
              class="inline-flex items-center gap-1.5 text-sm px-4 py-2.5 rounded-md border border-[var(--color-border)]
                     text-[var(--color-ink-muted)] hover:border-[var(--color-ink-faint)] hover:text-[var(--color-ink)]">
        <span>{{ __('admin.schools.sort.'.$sort) }}</span>
        <svg class="w-4 h-4 transition-transform" :class="open && 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      <div x-show="open" x-transition.scale.origin.top-right
           class="absolute right-0 z-30 mt-1 w-44 bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1"
           style="display: none">
        @foreach (['urgent', 'recent', 'oldest', 'name'] as $opt)
          @php
            $params = array_filter([
              'status' => $status,
              'view'   => $attention ? 'attention' : null,
              'q'      => $q ?: null,
              'sort'   => $opt,
            ]);
          @endphp
          <a href="{{ route('admin.schools', $params) }}"
             class="block px-3.5 py-2.5 text-sm rounded-[var(--radius-sm)]
                    {{ $sort === $opt ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'text-[var(--color-ink)] hover:bg-[var(--color-elevated)]' }}">
            {{ __('admin.schools.sort.'.$opt) }}
          </a>
        @endforeach
      </div>
    </div>
  </div>
</div>

{{-- Platform-default sender form. Standalone POST (NOT inside the bulk
     form below) so the two paths submit independently. Persists onto the
     internal platform-admin row's sms_sender column; School::platformDefaultSender()
     reads it back ahead of services.sms.sender, re-routing every school
     whose own column is NULL. Super-admin only — sales doesn't touch
     platform-wide sender config. --}}
@if ($me->isSuperAdmin())
<form method="POST" action="{{ route('admin.schools.setPlatformSender') }}">
  @csrf
  <details class="group bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] mb-3">
    <summary class="cursor-pointer px-4 py-3 flex items-center justify-between gap-3 select-none">
      <div class="flex items-center gap-3 min-w-0">
        <span class="text-sm font-medium text-[var(--color-ink)]">{{ __('admin.schools.platformDefault.title') }}</span>
        <span class="text-xs font-mono px-2 py-0.5 rounded-[var(--radius-sm)] bg-[var(--color-elevated)] text-[var(--color-ink-muted)] truncate">
          {{ $platformDefaultSender }}
          @if (! $platformDefaultIsCustom)
            <span class="text-[var(--color-ink-faint)]">({{ __('admin.schools.platformDefault.fromEnv') }})</span>
          @endif
        </span>
      </div>
      <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
    </summary>
    <div class="px-4 pb-4 pt-1 space-y-2">
      <p class="text-xs text-[var(--color-ink-muted)]">{{ __('admin.schools.platformDefault.desc') }}</p>
      <div class="flex flex-wrap gap-2 items-end">
        <div>
          <label class="block text-xs text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.tools.sender.label') }}</label>
          <input type="text" name="sender" maxlength="11" pattern="[A-Za-z0-9]{3,11}"
                 value="{{ $platformDefaultIsCustom ? $platformDefaultSender : '' }}"
                 placeholder="{{ __('admin.schools.tools.sender.placeholder') }}"
                 class="w-40 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-bg)]
                        px-3.5 py-3 text-sm font-serif uppercase focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
        </div>
      </div>
      <div class="text-xs text-[var(--color-ink-faint)]">{{ __('admin.schools.platformDefault.hint') }}</div>
      <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-bg)]
                       px-3.5 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
      <div class="flex items-center justify-end gap-3">
        <x-button type="submit">
          {{ __('admin.schools.platformDefault.applyCta') }}
        </x-button>
      </div>
    </div>
  </details>
</form>
@endif {{-- /isSuperAdmin platform-default sender form --}}

@if ($schools->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-10">
      <x-icon name="users" class="w-8 h-8 mx-auto text-[var(--color-ink-faint)] mb-3" />
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('admin.schools.empty.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('admin.schools.empty.desc') }}</p>
    </div>
  </x-card>
@else
  {{-- Bulk-sender form: the sticky action bar at the top + the per-row
       checkboxes both live in this single form so a single POST submits
       all selected school IDs along with the sender + reason. The
       search/filter toolbar above stays in its own GET form. --}}
  <form method="POST" action="{{ route('admin.schools.setSenderBulk') }}"
        x-data="{ count: 0, recount() { this.count = this.$el.querySelectorAll('input[name=\'school_ids[]\']:checked').length } }"
        @change="recount">
    @csrf

    {{-- Bulk action bar — only renders once at least one school checkbox
         is selected. Pre-fix this card was always visible with a disabled
         submit, which read as a dead-end form to platform admins who
         hadn't yet realized the per-row checkboxes existed. With x-show,
         the affordance only appears AFTER the user demonstrates intent
         (selecting a row), making the action contextual. Auto-opens
         the <details> via :open binding so the form is immediately
         usable without a second click. --}}
    <details x-show="count > 0"
             :open="count > 0"
             style="display: none"
             class="group bg-[var(--color-surface)] border border-[var(--color-accent)]/30 rounded-[var(--radius-lg)] mb-3">
      <summary class="cursor-pointer px-4 py-3 flex items-center justify-between gap-3 select-none">
        <span class="text-sm font-medium text-[var(--color-ink)]">
          {{ __('admin.schools.bulk.senderTitle') }}
          <span class="text-[var(--color-ink-muted)]"
                x-text="' · ' + count + ' ' + (count === 1 ? '{{ __('admin.schools.bulk.selectedOne') }}' : '{{ __('admin.schools.bulk.selectedN') }}')"></span>
        </span>
        <span class="text-[var(--color-ink-faint)] text-sm font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
      </summary>
      <div class="px-4 pb-4 pt-1 space-y-2">
        <p class="text-xs text-[var(--color-ink-muted)]">{{ __('admin.schools.bulk.senderDesc') }}</p>
        <div class="flex flex-wrap gap-2 items-end">
          <div>
            <label class="block text-xs text-[var(--color-ink-subtle)] mb-1">{{ __('admin.schools.tools.sender.label') }}</label>
            <input type="text" name="sender" maxlength="11" pattern="[A-Za-z0-9]{3,11}"
                   placeholder="{{ __('admin.schools.tools.sender.placeholder') }}"
                   class="w-40 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-bg)]
                          px-3.5 py-3 text-sm font-serif uppercase focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
          </div>
        </div>
        <div class="text-xs text-[var(--color-ink-faint)]">{{ __('admin.schools.tools.sender.hint') }}</div>
        <textarea name="reason" rows="2" maxlength="500" required minlength="3"
                  placeholder="{{ __('admin.schools.tools.reasonPh') }}"
                  class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-bg)]
                         px-3.5 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
        <div class="flex items-center justify-end gap-3 flex-wrap">
          <x-button type="submit">
            {{ __('admin.schools.bulk.applyCta') }}
          </x-button>
        </div>
      </div>
    </details>

  <div class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] overflow-hidden">
    @foreach ($schools as $s)
      @php
        // Status border on the LEFT — at-a-glance urgency. Past-grace
        // is red, KYC pending is amber, anything else (paid, trial,
        // verified) is the neutral green/border.
        $lc = $s->lifecycle ?? ['label' => 'paid', 'urgent' => false, 'days' => 0];
        $borderColor = match (true) {
          $lc['urgent']                       => 'var(--color-danger)',
          $s->kyc_status === 'pending'        => 'var(--color-warning)',
          $s->kyc_status === 'rejected'       => 'var(--color-danger)',
          $lc['label'] === 'trial' && $lc['days'] <= 3 => 'var(--color-warning)',
          $lc['label'] === 'paid'  && $lc['days'] <= 3 => 'var(--color-warning)',
          default                             => 'var(--color-border)',
        };

        // Lifecycle pill: human-readable plan state.
        [$lifecycleLabel, $lifecycleVariant] = match ($lc['label']) {
          'trial'         => [__('admin.schools.lc.trialDays', ['days' => $lc['days']]), 'neutral'],
          'trial_expired' => [__('admin.schools.lc.trialExpired'), 'danger'],
          'paid'          => [__('admin.schools.lc.paidDays', ['days' => $lc['days']]), 'success'],
          'paid_grace'    => [__('admin.schools.lc.grace'),  'danger'],
          'paid_expired'  => [__('admin.schools.lc.expired'),'danger'],
          default         => [ucfirst($lc['label']), 'neutral'],
        };

        $kycVariant = match ($s->kyc_status) {
          'pending'  => 'warning',
          'verified' => 'success',
          'rejected' => 'danger',
          default    => 'neutral',
        };
      @endphp

      <div class="flex border-b border-[var(--color-border)] last:border-b-0
                  hover:bg-[var(--color-elevated)]/40 transition-colors">
        {{-- Status border --}}
        <div class="w-1 shrink-0" style="background: {{ $borderColor }}"></div>

        {{-- Bulk-select checkbox. Lives outside the row's <a> so toggling
             it doesn't navigate away. Hidden for sales — bulk-sender
             writes are super-admin only, so the checkboxes have nothing
             to submit. --}}
        @if ($me->isSuperAdmin())
        <label class="shrink-0 flex items-center pl-3 pr-1 cursor-pointer"
               onclick="event.stopPropagation()">
          <input type="checkbox" name="school_ids[]" value="{{ $s->id }}"
                 class="h-4 w-4 rounded border-[var(--color-border)] text-[var(--color-accent-text)] focus:ring-[var(--color-accent)]/30">
        </label>
        @endif

        <a href="{{ route('admin.schools.show', $s->id) }}"
           class="flex-1 min-w-0 flex flex-col sm:flex-row sm:items-center gap-3 px-4 py-3.5">
          {{-- Primary: name + status pills --}}
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 flex-wrap mb-1">
              <span class="font-serif text-base text-[var(--color-ink)] truncate">{{ $s->name }}</span>
              <x-badge :variant="$kycVariant">{{ __('admin.schools.kyc.'.$s->kyc_status) }}</x-badge>
              <x-badge :variant="$lifecycleVariant">{{ $lifecycleLabel }}</x-badge>
            </div>
            <div class="flex items-center gap-x-3 gap-y-1 text-xs text-[var(--color-ink-muted)] flex-wrap">
              @if ($s->license_number)
                <span class="font-mono">{{ $s->license_number }}</span>
                <span class="text-[var(--color-ink-faint)]">·</span>
              @endif
              <span>{{ __($s->region ?? '-') }}{{ $s->city ? ' · '.AuthController::labelForCity($s->city) : '' }}</span>
              <span class="text-[var(--color-ink-faint)]">·</span>
              <span class="tabular-nums">{{ __('admin.schools.list.studentCount', ['count' => number_format($s->student_count)]) }}</span>
              @if ($s->monthly_sms_used !== null)
                <span class="text-[var(--color-ink-faint)]">·</span>
                @php
                  $smsColor = $s->monthly_sms_pct >= 100 ? 'text-[var(--color-danger)]'
                            : ($s->monthly_sms_pct >= 80  ? 'text-[var(--color-warning)]' : '');
                @endphp
                <span class="tabular-nums {{ $smsColor }}">
                  {{ number_format($s->monthly_sms_used) }}/{{ number_format(\App\Services\BillingGate::MONTHLY_SEGMENT_CAP) }} seg
                  @if (($s->sms_topup_balance ?? 0) > 0)
                    <span class="text-[var(--color-ink-faint)]">+ {{ number_format($s->sms_topup_balance) }} seg top-up</span>
                  @endif
                </span>
              @endif
            </div>
          </div>

          {{-- Secondary: principal phone — clickable for quick call --}}
          <div class="hidden sm:flex flex-col items-end shrink-0 min-w-[120px]">
            @if ($s->principal_name)
              <div class="text-xs text-[var(--color-ink)] truncate max-w-[160px]">{{ $s->principal_name }}</div>
            @endif
            @if ($s->principal_phone)
              <a href="tel:{{ $s->principal_phone }}"
                 onclick="event.stopPropagation()"
                 class="font-mono text-xs tabular-nums text-[var(--color-accent-text)] hover:underline mt-0.5">
                {{ $s->principal_phone }}
              </a>
            @endif
          </div>

          {{-- Created date + chevron --}}
          <div class="hidden lg:flex items-center gap-3 shrink-0 text-[var(--color-ink-faint)]">
            <span class="text-xs tabular-nums">{{ ec_date($s->created_at, 'short') }}</span>
            <x-icon name="arrow-right" class="w-4 h-4" />
          </div>
        </a>
      </div>
    @endforeach
  </div>

  {{-- Footer: total + paginator --}}
  <div class="flex items-center justify-between gap-3 mt-4 flex-wrap text-xs text-[var(--color-ink-subtle)]">
    <div>{{ __('log.showingRange', ['from' => $schools->firstItem(), 'to' => $schools->lastItem(), 'total' => $schools->total()]) }}</div>
    @if ($schools->hasPages())
      <div>{{ $schools->links() }}</div>
    @endif
  </div>
  </form>
@endif
</x-layouts.app>
