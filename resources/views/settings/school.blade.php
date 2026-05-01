@use('App\Models\School')
@use('App\Http\Controllers\AuthController')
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
    {{ __('set.section.subjects') }} →
  </a>
</header>

{{-- Pending-review notice: shown when the dashboard checklist sends a
     principal here from the "Add your school details" row while their
     KYC is still in 'pending'. Without this they'd land on the regular
     edit form with no signal that the actionable item is "wait for us".
     'rejected' has its own KYC card further down; 'verified' sees nothing. --}}
@if ($me->school->kyc_status === 'pending')
  <div class="mb-4 flex items-start gap-3 rounded-[var(--radius-md)]
              bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              px-4 py-3">
    <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-accent-soft)]
                text-[var(--color-accent)] flex items-center justify-center shrink-0">
      <x-icon name="clock" class="w-4 h-4" />
    </div>
    <div class="min-w-0 flex-1">
      <div class="text-sm font-medium text-[var(--color-ink)]">{{ __('set.school.kyc.pending.title') }}</div>
      <div class="text-xs text-[var(--color-ink-muted)] mt-0.5 leading-relaxed">{{ __('set.school.kyc.pending.body') }}</div>
    </div>
  </div>
@endif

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

{{-- ── KYC resubmit ─────────────────────────────────────────
     Only rendered when the school is currently rejected. Lets the
     principal correct the fields the verifier flagged (license_number,
     region, city, name) and put the school back into the queue without
     having to email support. Pending and verified schools never see
     this card. --}}
@if ($me->school->kyc_status === 'rejected')
  @php
    // Pull the most recent reason from the append-only kyc_notes trail.
    // Anchor past the [YYYY-MM-DD HH:MM] bracket so the HH:MM colon
    // can't be mistaken for the reason separator.
    $rejectReason = null;
    if ($me->school->kyc_notes) {
      $lines = array_filter(array_map('trim', explode("\n", $me->school->kyc_notes)));
      $last = end($lines);
      if ($last && preg_match('/^\[[^\]]+\][^:]*:\s*(.+)$/', $last, $m)) {
        $rejectReason = $m[1];
      }
    }
  @endphp
  <x-card padding="lg" class="mt-4" id="kyc">
    <div class="font-serif text-xl text-[var(--color-ink)] mb-1">{{ __('set.school.kyc.title') }}</div>
    <p class="text-sm text-[var(--color-ink-muted)] mb-3">{{ __('set.school.kyc.desc') }}</p>

    <div class="text-sm text-[var(--color-danger)] bg-[var(--color-danger-bg)]
                border border-[var(--color-danger)]/20 rounded-md px-3 py-2 mb-4">
      <div class="font-medium mb-0.5">{{ __('set.school.kyc.rejectedTitle') }}</div>
      <div>{{ $rejectReason ?? __('set.school.kyc.noReason') }}</div>
    </div>

    <form method="POST" action="{{ route('settings.school.resubmitKyc') }}" class="space-y-4"
          x-data="{ region: @js(old('region', $me->school->region ?? '')), submitting: false }"
          @submit="submitting = true">
      @csrf
      <x-input name="name" :label="__('auth.signup.schoolName')"
               :value="old('name', $me->school->name)" required />
      <x-input name="license_number" :label="__('auth.signup.licenseNumber')"
               :hint="__('auth.signup.licenseNumber.hint')"
               :value="old('license_number', $me->school->license_number)" required />

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5"
                 for="kyc_region">{{ __('auth.signup.region') }}</label>
          {{-- Native <select> bound to Alpine `region` so x-city-field can
               react when the principal switches region (e.g. Addis Ababa
               → Oromia clears the sub-city dropdown into a free-text town). --}}
          <select id="kyc_region" name="region" required x-model="region"
                  class="w-full bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 h-9 text-sm
                         hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            @foreach (AuthController::REGIONS as $r)
              <option value="{{ $r }}">{{ __($r) }}</option>
            @endforeach
          </select>
        </div>
        <x-city-field :value="old('city', $me->school->city ?? '')" />
      </div>

      {{-- Street-level: kebele / building / landmark. Region + city
           narrow the verifier to a town; this is what tells them which
           specific compound to show up at. --}}
      <x-input name="address" :label="__('set.school.address')"
               :hint="__('set.school.kyc.address.hint')"
               :value="old('address', $me->school->address ?? '')" />

      <x-input name="note" :label="__('set.school.kyc.note.label')"
               :hint="__('set.school.kyc.note.hint')" :value="old('note')" />

      <div class="flex justify-end">
        <x-button type="submit" loading :loadingLabel="__('set.school.kyc.submitting')">
          {{ __('set.school.kyc.cta') }}
        </x-button>
      </div>
    </form>
  </x-card>
@endif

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
        class="space-y-3 mb-4">
    @csrf

    <x-ec-date-picker
      name="ec"
      :initial-y="$ecY"
      :initial-m="$ecM"
      :initial-d="$ecD"
      :ec-months="$ecMonths"
      :ec-years="$ecYears"
    />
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

{{-- SMS sender: read-only. Sender ID is set by platform staff once
     the operator approves it. The CTA below opens an email pre-filled
     with the school name + phone + current sender so the principal
     just hits send — no form to fill out, no thinking required. --}}
@php
  $customSender   = $me->school->effectiveSmsSender();
  // Resolves the active platform default — admin-set value first
  // (the platform-admin row's sms_sender), env SMS_SENDER second.
  // The previous lookup `config('services.afro.sender')` referenced a
  // key that never existed, so this card always rendered the literal
  // fallback 'Temhirt' regardless of what schools actually sent from.
  $platformSender = School::platformDefaultSender();
  $supportEmail   = config('services.support.email');
  $supportPhone   = config('services.support.phone');
  // Strip everything but digits and the leading + for the tel: link.
  $supportPhoneTel = preg_replace('/[^\d+]/', '', $supportPhone ?? '');

  $smsReqHref = null;
  if ($supportEmail) {
    $smsReqSubject = __('set.school.sms.requestSubject', ['name' => $me->school->name]);
    $smsReqBody    = __('set.school.sms.requestBody', [
      'name'           => $me->school->name,
      'phone'          => $me->school->phone,
      'currentSender'  => $customSender ?? $platformSender,
      'desiredSender'  => $me->school->name,
    ]);
    $smsReqHref = 'mailto:'.$supportEmail
      .'?subject='.rawurlencode($smsReqSubject)
      .'&body='.rawurlencode($smsReqBody);
  }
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

  @if ($customSender)
    <p class="text-xs text-[var(--color-ink-muted)] mt-3 leading-relaxed">
      {{ __('set.school.sms.help.custom', ['sender' => $customSender]) }}
    </p>
    @if ($smsReqHref)
      <a href="{{ $smsReqHref }}"
         class="inline-flex items-center gap-1.5 text-xs text-[var(--color-accent)]
                hover:underline underline-offset-4 mt-3">
        <x-icon name="message" class="w-3.5 h-3.5" />
        {{ __('set.school.sms.changeRequest') }}
      </a>
    @endif
  @else
    <p class="text-sm text-[var(--color-ink-muted)] mt-3 leading-relaxed">
      {{ __('set.school.sms.help.platform', ['current' => $platformSender, 'name' => $me->school->name]) }}
    </p>

    @if ($smsReqHref)
      <div class="mt-4">
        <x-button :href="$smsReqHref" variant="primary" full>
          <x-icon name="message" class="w-4 h-4" />
          {{ __('set.school.sms.requestCta', ['name' => $me->school->name]) }}
        </x-button>
        <p class="text-xs text-[var(--color-ink-subtle)] mt-2 leading-relaxed">
          {{ __('set.school.sms.requestHint') }}
        </p>
      </div>
    @endif

    @if ($supportPhone)
      <div class="text-xs text-[var(--color-ink-muted)] mt-3">
        {{ __('set.school.sms.callHint') }}
        <a href="tel:{{ $supportPhoneTel }}"
           class="text-[var(--color-accent)] hover:underline tabular-nums">{{ $supportPhone }}</a>
      </div>
    @endif
  @endif
</x-card>
</x-layouts.app>
