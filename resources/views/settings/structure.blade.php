<x-layouts.app>
<x-slot:title>{{ __('set.section.structure') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.structure') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.structure') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.structure.desc') }}</p>
</header>

@if (! $hasCustomGrades && ! $hasCustomSections && $classCount > 0)
  {{-- Derived state — not yet persisted. Tell the user where the values came from. --}}
  <div class="bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              rounded-[var(--radius-md)] p-3 mb-4 text-sm text-[var(--color-ink-muted)]">
    {{ __('set.structure.derivedNote') }}
  </div>
@elseif ($hasCustomGrades || $hasCustomSections)
  <div class="bg-[var(--color-success-bg)]/40 border border-[var(--color-success)]/20
              rounded-[var(--radius-md)] p-3 mb-4 text-sm text-[var(--color-ink-muted)] flex items-center gap-2 flex-wrap">
    <x-icon name="check" class="w-4 h-4 text-[var(--color-success)] shrink-0" />
    <span>{{ __('set.structure.savedNote') }}</span>
  </div>
@endif

<form method="POST" action="{{ route('settings.structure') }}"
      x-data="{
        grades: {{ json_encode(array_values($gradeLevels)) }},
        sections: {{ json_encode(array_values($sections)) }},
        addGrade() { this.grades.push(''); this.$nextTick(() => this.focusLast('grade')); },
        addSection() { this.sections.push(''); this.$nextTick(() => this.focusLast('section')); },
        removeGrade(i) { this.grades.splice(i, 1); },
        removeSection(i) { this.sections.splice(i, 1); },
        focusLast(kind) {
          const els = this.$root.querySelectorAll(`input[data-kind='${kind}']`);
          els[els.length - 1]?.focus();
        },
      }"
      class="space-y-4">
  @csrf

  {{-- ─── Grade levels ───────────────────────────────── --}}
  <x-card padding="lg">
    <div class="flex items-baseline justify-between gap-3 mb-3 flex-wrap">
      <div>
        <div class="font-serif text-base text-[var(--color-ink)]">{{ __('set.structure.grades.title') }}</div>
        <div class="text-sm text-[var(--color-ink-muted)] mt-1">{{ __('set.structure.grades.desc') }}</div>
      </div>
      <x-button type="button" variant="secondary" size="sm" @click="addGrade()">
        <x-icon name="plus" class="w-4 h-4" />
        {{ __('set.structure.grades.add') }}
      </x-button>
    </div>

    <div class="space-y-2">
      <template x-for="(g, i) in grades" :key="i">
        <div class="flex gap-2 items-center">
          <input
            type="text"
            :name="`grade_levels[${i}]`"
            data-kind="grade"
            x-model="grades[i]"
            placeholder="{{ __('set.structure.grades.placeholder') }}"
            maxlength="16"
            class="flex-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                   rounded-[var(--radius-md)] px-3.5 py-3 text-sm tabular-nums
                   placeholder:text-[var(--color-ink-faint)]
                   hover:border-[var(--color-ink-faint)]
                   focus:border-[var(--color-accent)] focus:outline-none"
          >
          <button type="button"
                  @click="removeGrade(i)"
                  class="w-11 h-11 rounded-[var(--radius-md)] flex items-center justify-center shrink-0
                         text-[var(--color-ink-subtle)] hover:text-[var(--color-danger)] hover:bg-[var(--color-elevated)]">
            <x-icon name="trash" class="w-4 h-4" />
          </button>
        </div>
      </template>

      <template x-if="grades.length === 0">
        <div class="text-sm text-[var(--color-ink-subtle)] py-2">{{ __('set.structure.grades.empty') }}</div>
      </template>
    </div>
  </x-card>

  {{-- ─── Sections ────────────────────────────────────── --}}
  <x-card padding="lg">
    <div class="flex items-baseline justify-between gap-3 mb-3 flex-wrap">
      <div>
        <div class="font-serif text-base text-[var(--color-ink)]">{{ __('set.structure.sections.title') }}</div>
        <div class="text-sm text-[var(--color-ink-muted)] mt-1">{{ __('set.structure.sections.desc') }}</div>
      </div>
      <x-button type="button" variant="secondary" size="sm" @click="addSection()">
        <x-icon name="plus" class="w-4 h-4" />
        {{ __('set.structure.sections.add') }}
      </x-button>
    </div>

    <div class="space-y-2">
      <template x-for="(s, i) in sections" :key="i">
        <div class="flex gap-2 items-center">
          <input
            type="text"
            :name="`sections[${i}]`"
            data-kind="section"
            x-model="sections[i]"
            placeholder="{{ __('set.structure.sections.placeholder') }}"
            maxlength="8"
            class="flex-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                   rounded-[var(--radius-md)] px-3.5 py-3 text-sm
                   placeholder:text-[var(--color-ink-faint)]
                   hover:border-[var(--color-ink-faint)]
                   focus:border-[var(--color-accent)] focus:outline-none"
          >
          <button type="button"
                  @click="removeSection(i)"
                  class="w-11 h-11 rounded-[var(--radius-md)] flex items-center justify-center shrink-0
                         text-[var(--color-ink-subtle)] hover:text-[var(--color-danger)] hover:bg-[var(--color-elevated)]">
            <x-icon name="trash" class="w-4 h-4" />
          </button>
        </div>
      </template>

      <template x-if="sections.length === 0">
        <div class="text-sm text-[var(--color-ink-subtle)] py-2">{{ __('set.structure.sections.empty') }}</div>
      </template>
    </div>
  </x-card>

  <div class="flex items-center justify-between gap-3 flex-wrap">
    <p class="text-sm text-[var(--color-ink-subtle)] leading-relaxed flex-1 min-w-0">{{ __('set.structure.hint') }}</p>
    <x-button type="submit">{{ __('btn.save') }}</x-button>
  </div>
</form>
</x-layouts.app>
