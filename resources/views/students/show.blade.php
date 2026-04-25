<x-layouts.app>
<x-slot:title>{{ $profile->name }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('students') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.students') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ $profile->name }}</span>
</div>

<header class="mb-6 flex items-start gap-4">
  <x-avatar :name="$profile->name" :size="64" />
  <div class="flex-1 min-w-0">
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ $profile->name }}</h1>
    <div class="mt-2 text-sm text-[var(--color-ink-muted)]">
      {{ $profile->parent_name }} · {{ $profile->parent_phone }}
    </div>
    <div class="flex gap-1.5 mt-3 flex-wrap">
      <x-badge>{{ $profile->class_->name ?? '' }}</x-badge>
      <x-badge :variant="match($profile->fee_status){'paid'=>'success','partial'=>'warning',default=>'danger'}">
        {{ __("stu.fee.{$profile->fee_status}") }}
      </x-badge>
    </div>
  </div>
</header>

@if ($canSendNote)
  <section id="note" class="mb-8 scroll-mt-20" x-data="{ msg: '' }">
    <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('stu.note.title') }}</h2>
    <x-card>
      @if (session('error'))
        <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                    rounded-[var(--radius-md)] px-3 py-2 text-sm mb-3">{{ session('error') }}</div>
      @endif
      <p class="text-sm text-[var(--color-ink-muted)] mb-3">
        {{ __('stu.note.desc', ['parent' => $profile->parent_name, 'phone' => $profile->parent_phone]) }}
      </p>
      <form method="POST" action="{{ route('students.note', $profile->id) }}" class="space-y-3">
        @csrf
        <div>
          <textarea
            name="message"
            x-model="msg"
            rows="3"
            maxlength="200"
            required
            minlength="3"
            placeholder="{{ __('stu.note.placeholder') }}"
            class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface)]
                   px-3 py-2 text-sm text-[var(--color-ink)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30"></textarea>
          <div class="flex justify-between text-[11px] text-[var(--color-ink-subtle)] mt-1">
            <span>{{ __('stu.note.hint') }}</span>
            <span x-text="`${msg.length} / 200`"></span>
          </div>
        </div>
        <div class="flex justify-end">
          <x-button type="submit" size="sm" x-bind:disabled="msg.trim().length < 3">{{ __('stu.note.send') }}</x-button>
        </div>
      </form>
    </x-card>
  </section>
@endif

<section class="mb-8">
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('grades.recent') }}</h2>
  @if ($grades->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('stu.show.noGrades') }}</div></x-card>
  @else
    <div class="space-y-2">
      @foreach ($grades as $g)
        @php $pct = (int) round(($g->score / $g->max_score) * 100); @endphp
        <x-card class="flex items-center gap-4">
          <div class="flex-1 min-w-0">
            <div class="font-serif text-base text-[var(--color-ink)]">{{ $g->subject }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">
              @if ($g->term){{ $g->term }} · @endif {{ ec_date($g->created_at, 'short') }}
            </div>
          </div>
          <div class="text-right">
            <div class="font-serif text-lg text-[var(--color-ink)] tabular-nums">{{ $g->score }}<span class="text-[var(--color-ink-subtle)]">/{{ $g->max_score }}</span></div>
            <x-badge :variant="$pct >= 90 ? 'success' : ($pct >= 50 ? 'neutral' : 'danger')">{{ $pct }}%</x-badge>
          </div>
        </x-card>
      @endforeach
    </div>
  @endif
</section>

<section class="mb-8">
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('stu.show.attendanceTitle', ['title' => __('att.title')]) }}</h2>
  @if ($attendance->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('stu.show.noAttendance') }}</div></x-card>
  @else
    <x-card>
      <div class="flex flex-wrap gap-1.5">
        @foreach ($attendance as $a)
          <div title="{{ ec_date($a->date, 'short') }} — {{ $a->status }}"
               class="w-8 h-8 rounded-md flex items-center justify-center text-xs font-medium
                      {{ $a->status === 'present' ? 'bg-[var(--color-success-bg)] text-[var(--color-success)]'
                       : ($a->status === 'late' ? 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]'
                       : 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]') }}">
            {{ strtoupper(substr($a->status, 0, 1)) }}
          </div>
        @endforeach
      </div>
    </x-card>
  @endif
</section>

<section>
  <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('log.title') }}</h2>
  @if ($sms->isEmpty())
    <x-card><div class="text-sm text-[var(--color-ink-subtle)] text-center py-4">{{ __('log.empty.title') }}</div></x-card>
  @else
    <div class="space-y-2">
      @foreach ($sms as $m)
        <x-card>
          <div class="flex items-start justify-between gap-3 mb-1">
            <x-badge>{{ __("ann.type.{$m->type}") }}</x-badge>
            <span class="text-xs text-[var(--color-ink-subtle)]">{{ ec_date($m->created_at, 'date_time') }}</span>
          </div>
          <div class="font-mono text-sm text-[var(--color-ink)] bg-[var(--color-elevated)] rounded-md p-2.5">{{ $m->body }}</div>
          <div class="flex gap-2 mt-2 text-xs">
            <x-badge :variant="in_array($m->status, ['sent','delivered']) ? 'success' : ($m->status === 'failed' ? 'danger' : 'warning')">{{ $m->status }}</x-badge>
            @if ($m->error_message)<span class="text-[var(--color-danger)]">{{ $m->error_message }}</span>@endif
          </div>
        </x-card>
      @endforeach
    </div>
  @endif
</section>
</x-layouts.app>
