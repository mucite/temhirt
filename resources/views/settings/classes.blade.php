<x-layouts.app>
<x-slot:title>{{ __('set.section.classes') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.classes') }}</span>
</div>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.classes') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.classes.desc') }}</p>
  </div>
  <a href="{{ route('settings.structure') }}"
     class="inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)]
            hover:text-[var(--color-accent-text)] hover:underline underline-offset-4">
    {{ __('set.section.structure') }} →
  </a>
</header>

@if ($usingDefaultGrades)
  {{-- Grades come from a default 1–12 until the school saves its own; say where to change them. --}}
  <div class="bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              rounded-[var(--radius-md)] p-3 mb-4 text-sm text-[var(--color-ink-muted)] flex items-center gap-2 flex-wrap">
    <span>{{ __('set.classes.defaultGrades') }}</span>
    <a href="{{ route('settings.structure') }}" class="text-[var(--color-accent-text)] hover:underline">
      {{ __('set.classes.noStructure.cta') }} →
    </a>
  </div>
@endif

{{-- One guided form for every school: grade and section are picked, the name is built from them on
     the server, and a class that already exists is refused. The free-text form that used to show
     until a school saved its structure is how "Grade 4a" came to be stored with grade 12. --}}
<x-card padding="lg" class="mb-4">
  @include('settings.partials.class-form', [
    'action' => route('settings.classes'),
    'method' => null,
    'grade' => old('grade_level', ''),
    'section' => old('section', ''),
    'submitLabel' => __('btn.add'),
    'submitIcon' => 'plus',
  ])
</x-card>

<div class="space-y-2">
  @foreach ($classes as $c)
    <x-card class="flex items-center gap-4">
      <div class="flex-1">
        <div class="font-serif text-base text-[var(--color-ink)]">{{ $c->name }}</div>
        <div class="text-sm text-[var(--color-ink-subtle)] mt-0.5">
          @if ($c->grade_level) {{ __('set.classes.grade') }} {{ $c->grade_level }} · @endif
          {{ $c->student_count }} {{ __('nav.students') }}
        </div>
      </div>
      <div x-data="{ editing: false }" class="contents">
        <x-button variant="ghost" size="sm" @click="editing = true">{{ __('set.classes.rename') }}</x-button>
        <div x-show="editing" x-transition.opacity style="display: none"
             class="fixed inset-0 z-40 flex items-center justify-center bg-black/40 p-4"
             @keydown.escape.window="editing = false">
          <div class="w-full max-w-md bg-[var(--color-surface)] rounded-[var(--radius-lg)] shadow-[var(--shadow-md)] p-5"
               @click.outside="editing = false">
            <div class="font-serif text-lg text-[var(--color-ink)] mb-4">{{ __('set.classes.rename') }} · {{ $c->name }}</div>
            @include('settings.partials.class-form', [
              'action' => url('/settings/classes/'.$c->id),
              'method' => 'PATCH',
              'grade' => (string) $c->grade_level,
              'section' => (string) $c->section,
              'submitLabel' => __('btn.save'),
              'submitIcon' => 'check',
            ])
          </div>
        </div>
      </div>
      <form method="POST" action="{{ url('/settings/classes/'.$c->id) }}">
        @csrf @method('DELETE')
        <x-confirm
          :title="__('confirm.deleteClass.title')"
          :message="__('confirm.deleteClass.message', ['name' => $c->name])"
          :confirmText="__('btn.delete')"
        />
      </form>
    </x-card>
  @endforeach
</div>
</x-layouts.app>
