<x-layouts.app>
<x-slot:title>{{ $profile->name }} · {{ __('grades.recent') }}</x-slot:title>

{{-- Breadcrumb back to the profile + roster, mirroring show.blade.php --}}
<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('students') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.students') }}</a>
  <span>/</span>
  <a href="{{ route('students.show', $profile->id) }}" class="hover:text-[var(--color-ink)]">{{ $profile->name }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('grades.recent') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('stu.history.gradesTitle') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">
    {{ $profile->name }}
    @if ($profile->class_)
      · {{ $profile->class_->name }}
    @endif
    · {{ __('log.showingPage', ['count' => $grades->count(), 'total' => $totalGrades]) }}
  </p>
</header>

@if ($grades->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('stu.show.noGrades') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('stu.history.noGradesDesc') }}</p>
    </div>
  </x-card>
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
          <div class="font-serif text-lg text-[var(--color-ink)] tabular-nums">
            {{ $g->score }}<span class="text-[var(--color-ink-subtle)]">/{{ $g->max_score }}</span>
          </div>
          {{-- > 100% → amber (data-entry mismatch flag); same rule as
               students/show.blade.php and grades.blade.php. --}}
          <x-badge :variant="$pct > 100 ? 'warning' : ($pct >= 90 ? 'success' : ($pct >= 50 ? 'neutral' : 'danger'))">{{ $pct }}%</x-badge>
        </div>
      </x-card>
    @endforeach
  </div>

  @if ($grades->hasPages())
    <div class="mt-6">{{ $grades->links() }}</div>
  @endif
@endif
</x-layouts.app>
