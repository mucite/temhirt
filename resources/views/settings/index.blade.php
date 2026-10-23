<x-layouts.app>
<x-slot:title>{{ __('set.title') }}</x-slot:title>

<header class="mb-8">
  <div class="font-sans text-sm text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.settings') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.title') }}</h1>
  <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-2">
    {{ __('common.signedInAs') }}
    <span class="font-medium text-[var(--color-ink)]">{{ $me->name }}</span> · {{ __('role.'.($me->role ?? 'teacher')) }}
  </p>
</header>

@php
  // Settings index consolidated from 7 → 5 sections. Structure (grade
  // levels + sections) is now reachable from inside the Classes page;
  // Subjects from inside the School page. Their routes still resolve so
  // bookmarks and deep-links continue to work.
  $sections = [
    ['title' => __('set.section.teachers'),'desc' => __('set.section.teachers.desc'),'href' => 'settings.teachers','principalOnly' => true],
    ['title' => __('set.section.classes'), 'desc' => __('set.section.classes.desc'), 'href' => 'settings.classes', 'principalOnly' => true],
    ['title' => __('set.section.school'),  'desc' => __('set.section.school.desc'),  'href' => 'settings.school',  'principalOnly' => true],
    ['title' => __('set.section.billing'), 'desc' => __('set.section.billing.desc'), 'href' => 'settings.billing', 'principalOnly' => true],
    ['title' => __('set.section.account'), 'desc' => __('set.section.account.desc'), 'href' => 'settings.account', 'principalOnly' => false],
  ];
  $isPrincipal = $me->isPrincipal();
@endphp

@if ($isPrincipal && ! empty($billing))
  {{-- Billing-state-at-a-glance card. Same data principals already see
       on the dashboard, surfaced again here so a principal who lands
       directly on /settings (e.g. from a "configure your school" link
       in onboarding) sees the trial countdown / SMS-cap urgency
       without having to drill into /settings/billing. --}}
  @php
    $b = $billing;
    $state = $b['state'] ?? 'missing';
    $isTrial = str_starts_with($state, 'trial_');
    $monthlyPct = (isset($b['monthlyUsed'], $b['monthlyCap']) && $b['monthlyCap'] > 0)
        ? min(100, (int) round(($b['monthlyUsed'] / $b['monthlyCap']) * 100))
        : null;
    $accent = match (true) {
      in_array($state, ['trial_expired', 'paid_grace', 'paid_expired', 'paid_monthly_exhausted'], true) => 'danger',
      ($b['daysLeft'] ?? 99) <= 3                                                                       => 'warning',
      ($monthlyPct ?? 0) >= 80                                                                          => 'warning',
      default                                                                                          => 'accent',
    };
    $bg = $accent === 'danger'  ? 'var(--color-danger-bg)'
        : ($accent === 'warning' ? 'var(--color-warning-bg)' : 'var(--color-accent-soft)');
    $br = $accent === 'danger'  ? 'var(--color-danger)'
        : ($accent === 'warning' ? 'var(--color-warning)'    : 'var(--color-accent)');
  @endphp
  <a href="{{ route('settings.billing') }}"
     class="block mb-3 rounded-lg p-4 transition-colors hover:brightness-95"
     style="background: {{ $bg }}; border: 1px solid {{ $br }}33;">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <div class="text-sm text-[var(--color-ink)]">
        <span class="font-medium">{{ __('set.billing.statusLabel.'.$state) }}</span>
        @if ($isTrial && isset($b['daysLeft']))
          · {{ __('set.billing.daysLeft', ['days' => $b['daysLeft']]) }}
        @elseif (! $isTrial && isset($b['expiresAt']) && $b['expiresAt'])
          · {{ __('set.billing.paidUntil', ['date' => ec_date($b['expiresAt'], 'short')]) }}
        @endif
        @if ($monthlyPct !== null)
          · {{ __('set.billing.smsThisMonth', [
              'used' => number_format($b['monthlyUsed']),
              'cap'  => number_format($b['monthlyCap']),
              'pct'  => $monthlyPct,
          ]) }}
        @endif
      </div>
      <span class="text-sm font-medium text-[var(--color-accent-text)] shrink-0">{{ __('btn.viewDetails') }} →</span>
    </div>
  </a>
@endif

<div class="space-y-3">
  @foreach ($sections as $s)
    @continue ($s['principalOnly'] && ! $isPrincipal)
    <a href="{{ route($s['href']) }}" class="block">
      <x-card class="hover:border-[var(--color-accent)] transition-colors cursor-pointer">
        <div class="flex items-center justify-between">
          <div>
            <div class="font-serif text-base text-[var(--color-ink)]">{{ $s['title'] }}</div>
            <div class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">{{ $s['desc'] }}</div>
          </div>
          <span class="font-mono text-[var(--color-ink-subtle)]">→</span>
        </div>
      </x-card>
    </a>
  @endforeach
</div>
</x-layouts.app>
