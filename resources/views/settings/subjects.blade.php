<x-layouts.app>
<x-slot:title>{{ __('set.section.subjects') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.subjects') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.subjects') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.subjects.desc') }}</p>
</header>

@if (empty($gradeLevels))
  {{-- No classes (or no grade_level set) yet — point them at /settings/classes first. --}}
  <x-card padding="lg">
    <div class="text-center py-6">
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('set.subjects.noGrades.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)] mb-4">{{ __('set.subjects.noGrades.desc') }}</p>
      <x-button :href="route('settings.classes')">{{ __('set.subjects.noGrades.cta') }}</x-button>
    </div>
  </x-card>
@else
  <form method="POST" action="{{ route('settings.subjects') }}"
        x-data="{
          grades: {{ json_encode((object) $subjectsByGrade) }},
          add(grade) {
            this.grades[grade].push('');
            this.$nextTick(() => {
              const els = this.$root.querySelectorAll(`input[data-grade='${grade}']`);
              els[els.length - 1]?.focus();
            });
          },
          remove(grade, i) {
            this.grades[grade].splice(i, 1);
            if (!this.grades[grade].length) this.grades[grade].push('');
          },
        }"
        class="space-y-4">
    @csrf

    @foreach ($gradeLevels as $g)
      <x-card padding="lg">
        <div class="flex items-baseline justify-between gap-3 mb-3 flex-wrap">
          <div>
            <div class="font-serif text-base text-[var(--color-ink)]">
              {{ __('set.subjects.gradeHeading', ['grade' => $g]) }}
            </div>
            @if (empty($savedRaw[$g] ?? null))
              <div class="text-[11px] text-[var(--color-ink-subtle)] mt-1">{{ __('set.subjects.usingDefaultsForGrade') }}</div>
            @endif
          </div>
          <x-button type="button" variant="secondary" size="sm" @click="add('{{ $g }}')">
            <x-icon name="plus" class="w-4 h-4" />
            {{ __('set.subjects.add') }}
          </x-button>
        </div>

        <div class="space-y-2">
          <template x-for="(s, i) in grades['{{ $g }}']" :key="i">
            <div class="flex gap-2 items-center">
              <input
                type="text"
                :name="`subjects[{{ $g }}][${i}]`"
                data-grade="{{ $g }}"
                x-model="grades['{{ $g }}'][i]"
                placeholder="{{ __('set.subjects.placeholder') }}"
                maxlength="60"
                class="flex-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                       rounded-[var(--radius-md)] px-3 py-2 text-sm
                       placeholder:text-[var(--color-ink-faint)]
                       hover:border-[var(--color-ink-faint)]
                       focus:border-[var(--color-accent)] focus:outline-none"
              >
              <button type="button"
                      @click="remove('{{ $g }}', i)"
                      :disabled="grades['{{ $g }}'].length === 1"
                      class="w-9 h-9 rounded-[var(--radius-md)] flex items-center justify-center shrink-0
                             text-[var(--color-ink-subtle)] hover:text-[var(--color-danger)]
                             hover:bg-[var(--color-elevated)] disabled:opacity-30 disabled:cursor-not-allowed"
                      aria-label="{{ __('common.remove') }}">
                <x-icon name="trash" class="w-4 h-4" />
              </button>
            </div>
          </template>
        </div>
      </x-card>
    @endforeach

    <div class="flex justify-end">
      <x-button type="submit">{{ __('btn.save') }}</x-button>
    </div>

    <p class="text-xs text-[var(--color-ink-subtle)] leading-relaxed">{{ __('set.subjects.hint') }}</p>
  </form>
@endif
</x-layouts.app>
