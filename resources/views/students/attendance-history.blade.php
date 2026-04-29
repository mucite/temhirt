<x-layouts.app>
<x-slot:title>{{ $profile->name }} · {{ __('att.title') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('students') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.students') }}</a>
  <span>/</span>
  <a href="{{ route('students.show', $profile->id) }}" class="hover:text-[var(--color-ink)]">{{ $profile->name }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('att.title') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('stu.history.attendanceTitle') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">
    {{ $profile->name }}
    @if ($profile->class_)
      · {{ $profile->class_->name }}
    @endif
    · {{ __('log.showingPage', ['count' => $attendance->count(), 'total' => $totalAttendance]) }}
  </p>
</header>

@if ($attendance->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('stu.show.noAttendance') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('stu.history.noAttendanceDesc') }}</p>
    </div>
  </x-card>
@else
  {{-- Row-per-day list rather than the show-page's compact grid; the
       full-history page is meant for review, so spell out date +
       status + the teacher who marked it. --}}
  <div class="space-y-2">
    @foreach ($attendance as $a)
      <x-card class="flex items-center gap-4">
        <div class="w-10 h-10 rounded-md flex items-center justify-center text-sm font-semibold shrink-0
                    {{ $a->status === 'present' ? 'bg-[var(--color-success-bg)] text-[var(--color-success)]'
                     : ($a->status === 'late' ? 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]'
                     : 'bg-[var(--color-danger-bg)] text-[var(--color-danger)]') }}">
          {{ strtoupper(substr($a->status, 0, 1)) }}
        </div>
        <div class="flex-1 min-w-0">
          <div class="font-serif text-base text-[var(--color-ink)]">{{ ec_date($a->date, 'long') }}</div>
          <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('att.filter.'.$a->status) }}</div>
        </div>
      </x-card>
    @endforeach
  </div>

  @if ($attendance->hasPages())
    <div class="mt-6">{{ $attendance->links() }}</div>
  @endif
@endif
</x-layouts.app>
