@php
  // $editing is the Announcement when this view is shown via /edit, else null.
  // When editing, prefill every Alpine x-data field from the draft so the
  // user keeps what they typed; new-compose falls back to legacy defaults.
  $isEditing  = isset($editing) && $editing !== null;
  $initType   = $isEditing ? $editing->type     : 'general';
  // Holiday-greeting deep-link: Settings → School → Holidays passes the
  // holiday name in ?prefill_title=… so one tap opens the composer with
  // a starter title. Capped at 200 chars defensively.
  $initTitle  = $isEditing
    ? $editing->title
    : mb_substr((string) request()->query('prefill_title', ''), 0, 200);
  $initBody   = $isEditing ? $editing->body     : '';
  $initClass  = $isEditing
    ? ($editing->class_id ?? '')
    : ($canBroadcastSchoolWide ? '' : ($classes->first()->id ?? ''));

  // Time → hour24 + minute
  $initTime   = $editingExtra['time'] ?? null;
  $initHour24 = $initTime ? (int) substr($initTime, 0, 2) : 9;
  $initMinute = $initTime ? (int) substr($initTime, 3, 2) : 0;
  // Clamp to daytime — if a stored time fell outside (legacy), snap to 9am.
  if ($initHour24 < 6 || $initHour24 > 18) { $initHour24 = 9; $initMinute = 0; }

  // EC date pick → today if no draft date
  $initEcY = $editingEc['y'] ?? $ecToday['y'];
  $initEcM = $editingEc['m'] ?? $ecToday['m'];
  $initEcD = $editingEc['d'] ?? $ecToday['d'];
@endphp

<x-layouts.app>
<x-slot:title>{{ $isEditing ? __('ann.edit.title') : __('ann.compose.title') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('announcements') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.announcements') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ $isEditing ? __('ann.edit.title') : __('ann.new') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.compose.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('ann.compose.subtitle') }}</p>
</header>

@if (isset($followUpSource) && $followUpSource)
  {{-- Compose-mode notice when this form was opened via the
       "Send follow-up" link on a stale broadcast. The form is
       pre-filled with the source's body / title / audience; the
       principal can edit before shipping a fresh announcement.
       The original's expired audit rows are intentionally NOT
       touched — that's the whole point. --}}
  <div class="rounded-[var(--radius-md)] p-4 mb-6 flex items-start justify-between gap-3 flex-wrap"
       style="background: var(--color-elevated); border: 1px solid var(--color-border);">
    <div class="text-sm text-[var(--color-ink-muted)]">
      <div class="font-medium text-[var(--color-ink)] mb-1">
        {{ __('ann.compose.followUp.title', ['title' => $followUpSource->title]) }}
      </div>
      <div class="text-xs">
        {{ __('ann.compose.followUp.desc', [
          'date' => ec_date($followUpSource->sent_at ?? $followUpSource->created_at, 'date_time'),
        ]) }}
      </div>
    </div>
    <a href="{{ route('sms-log') }}?related={{ $followUpSource->id }}&reason=expired"
       class="text-xs text-[var(--color-accent)] hover:underline shrink-0">
      {{ __('ann.compose.followUp.viewExpired') }} →
    </a>
  </div>
@endif

  <x-delivery-window-hint />

@if (! $canBroadcastSchoolWide && $classes->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-8 max-w-md mx-auto">
      <div class="font-serif text-xl text-[var(--color-ink)] mb-2">{{ __('ann.compose.noPrimaryClass.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('ann.compose.noPrimaryClass.desc') }}</p>
      <div class="mt-5">
        <x-button variant="secondary" :href="route('announcements')">{{ __('btn.cancel') }}</x-button>
      </div>
    </div>
  </x-card>
@else

<form method="POST"
      action="{{ $isEditing ? route('announcements.update', $editing->id) : route('announcements') }}"
      x-data="{
        type: '{{ $initType }}',
        title: @js($initTitle),
        body: @js($initBody),
        classId: '{{ $initClass }}',
        // The shared ec-date-picker component owns date/time state
        // internally. We just expose two booleans here so it can be
        // conditionally shown and the time picker can flip on for events.
        get needsDate() { return this.type === 'event' || this.type === 'exam' || this.type === 'holiday'; },
        get needsTime() { return this.type === 'event'; },
      }">
  @csrf
  @if ($isEditing) @method('PATCH') @endif

  <input type="hidden" name="type"     :value="type">
  <input type="hidden" name="class_id" :value="classId">

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-3">{{ __('ann.compose.type') }}</div>
    <div class="flex gap-1.5 flex-wrap">
      @foreach ([
        ['general', __('ann.type.general')],
        ['event',   __('ann.type.event')],
        ['exam',    __('ann.type.exam')],
        ['holiday', __('ann.type.holiday')],
      ] as [$id, $label])
        <button type="button" @click="type = '{{ $id }}'"
                :class="type === '{{ $id }}'
                  ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]'
                  : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)] border-[var(--color-border)] hover:border-[var(--color-ink-faint)]'"
                class="text-sm font-medium text-left px-3 py-2 rounded-[var(--radius-md)] border transition-colors min-w-[120px]">
          {{ $label }}
        </button>
      @endforeach
    </div>
  </x-card>

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-3">{{ __('ann.compose.message') }}</div>
    <div class="space-y-4">
      <x-input name="title" :label="__('ann.compose.fieldTitle')" x-model="title" required />
      <x-textarea name="body" :label="__('ann.compose.fieldBody')" x-model="body" :maxlength="500" required />

      {{-- EC date + time picker — shared ec-date-picker component.
           Future-only mode hides past months/days. The component handles
           year/month/day plus optional hour/minute (when type='event').
           Server converts to Gregorian via Andegna before storage. --}}
      <x-ec-date-picker
        show="needsDate"
        show-time="needsTime"
        with-time
        name="ec"
        :initial-y="$initEcY"
        :initial-m="$initEcM"
        :initial-d="$initEcD"
        :initial-hour="$initHour24"
        :initial-minute="$initMinute"
        :ec-months="$ecMonths"
        :ec-years="$ecYears"
      />
      <div x-show="needsDate" class="text-[11px] text-[var(--color-ink-subtle)]">
        {{ __('ann.compose.dateHint') }}
      </div>
    </div>
  </x-card>

  <x-card padding="lg" class="mb-4">
    <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ __('ann.compose.audience') }}</div>
    @if (! $canBroadcastSchoolWide)
      <p class="text-xs text-[var(--color-ink-subtle)] mb-3">{{ __('ann.compose.teacherNote') }}</p>
    @endif
    <div class="space-y-2 mt-3">
      @if ($canBroadcastSchoolWide)
        <label class="flex items-center gap-3 p-3 rounded-md border border-[var(--color-border)] hover:border-[var(--color-ink-faint)] cursor-pointer">
          <input type="radio" name="audience_choice" value="" x-model="classId" :checked="classId === ''">
          <div class="flex-1">
            <div class="text-sm text-[var(--color-ink)]">{{ __('ann.compose.allParents') }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('ann.compose.familyCount', ['count' => $totalStudents]) }}</div>
          </div>
        </label>
      @endif
      @foreach ($classes as $c)
        <label class="flex items-center gap-3 p-3 rounded-md border border-[var(--color-border)] hover:border-[var(--color-ink-faint)] cursor-pointer">
          <input type="radio" name="audience_choice" value="{{ $c->id }}" x-model="classId">
          <div class="flex-1">
            <div class="text-sm text-[var(--color-ink)]">{{ __('ann.compose.classOnly', ['class' => $c->name]) }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('ann.compose.parentCount', ['count' => $c->student_count ?? 0]) }}</div>
          </div>
        </label>
      @endforeach
    </div>
  </x-card>

  <div class="flex justify-end gap-2">
    <x-button variant="secondary"
              :href="$isEditing ? route('announcements.confirm', $editing->id) : route('announcements')">
      {{ __('btn.cancel') }}
    </x-button>
    <x-button type="submit" size="lg">
      <x-icon name="{{ $isEditing ? 'check' : 'megaphone' }}" class="w-4 h-4" />
      {{ $isEditing ? __('ann.edit.review') : __('ann.compose.review') }}
    </x-button>
  </div>
</form>
@endif
</x-layouts.app>
