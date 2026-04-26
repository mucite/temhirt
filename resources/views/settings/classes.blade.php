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
            hover:text-[var(--color-accent)] hover:underline underline-offset-4">
    <x-icon name="arrow-right" class="w-3.5 h-3.5" />
    {{ __('set.section.structure') }} →
  </a>
</header>

@if ($hasStructure)
  {{-- Structured: grade + section dropdowns. Name auto-built. --}}
  <x-card padding="lg" class="mb-4">
    <form method="POST" action="{{ route('settings.classes') }}"
          x-data="{
            grade: '{{ $gradeLevels[0] ?? '' }}',
            section: '{{ $sections[0] ?? '' }}',
            gradeOpen: false,
            sectionOpen: false,
            get className() { return this.grade && this.section ? `Grade ${this.grade}${this.section}` : ''; },
          }"
          class="space-y-4">
      @csrf
      <input type="hidden" name="name"        :value="className">
      <input type="hidden" name="grade_level" :value="grade">

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        {{-- Grade dropdown --}}
        <div class="relative" @click.outside="gradeOpen = false">
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('set.classes.grade') }}</label>
          <button type="button" @click="gradeOpen = !gradeOpen"
                  class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            <span x-text="grade ? `Grade ${grade}` : '—'" class="text-[var(--color-ink)]"></span>
            <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="gradeOpen && 'rotate-180'"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
            </svg>
          </button>
          <div x-show="gradeOpen" x-transition.scale.origin.top
               class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
               style="display: none">
            @foreach ($gradeLevels as $g)
              <button type="button" @click="grade = '{{ $g }}'; gradeOpen = false"
                      :class="grade === '{{ $g }}' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                      class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between">
                <span>Grade {{ $g }}</span>
                <template x-if="grade === '{{ $g }}'">
                  <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
                </template>
              </button>
            @endforeach
          </div>
        </div>

        {{-- Section dropdown --}}
        <div class="relative" @click.outside="sectionOpen = false">
          <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('set.classes.section') }}</label>
          <button type="button" @click="sectionOpen = !sectionOpen"
                  class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                         rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                         focus:border-[var(--color-accent)] focus:outline-none transition-colors">
            <span x-text="section || '—'" class="text-[var(--color-ink)]"></span>
            <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="sectionOpen && 'rotate-180'"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
            </svg>
          </button>
          <div x-show="sectionOpen" x-transition.scale.origin.top
               class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                      rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[240px] overflow-y-auto"
               style="display: none">
            @foreach ($sections as $sec)
              <button type="button" @click="section = '{{ $sec }}'; sectionOpen = false"
                      :class="section === '{{ $sec }}' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                      class="w-full text-left px-3 py-2 text-sm rounded-[var(--radius-sm)] flex items-center justify-between">
                <span>{{ $sec }}</span>
                <template x-if="section === '{{ $sec }}'">
                  <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0" />
                </template>
              </button>
            @endforeach
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between gap-3 flex-wrap">
        <div class="text-xs text-[var(--color-ink-muted)]">
          {{ __('set.classes.preview') }}:
          <span class="font-serif text-sm text-[var(--color-ink)]" x-text="className || '—'"></span>
        </div>
        <x-button type="submit"><x-icon name="plus" class="w-4 h-4" /> {{ __('btn.add') }}</x-button>
      </div>
    </form>
  </x-card>
@else
  {{-- No structure configured yet. Show free-text fallback + nudge to /settings/structure. --}}
  <div class="bg-[var(--color-accent-soft)]/40 border border-[var(--color-accent)]/20
              rounded-[var(--radius-md)] p-3 mb-4 text-xs text-[var(--color-ink-muted)] flex items-center gap-2 flex-wrap">
    <span>{{ __('set.classes.noStructure') }}</span>
    <a href="{{ route('settings.structure') }}" class="text-[var(--color-accent)] hover:underline">
      {{ __('set.classes.noStructure.cta') }} →
    </a>
  </div>
  <x-card padding="lg" class="mb-4">
    <form method="POST" action="{{ route('settings.classes') }}" class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
      @csrf
      <x-input name="name" :label="__('set.classes.name')" placeholder="Grade 4A" required />
      <x-input name="grade_level" :label="__('set.classes.grade')" placeholder="4" />
      <x-button type="submit"><x-icon name="plus" class="w-4 h-4" /> {{ __('btn.add') }}</x-button>
    </form>
  </x-card>
@endif

<div class="space-y-2">
  @foreach ($classes as $c)
    <x-card class="flex items-center gap-4">
      <div class="flex-1">
        <div class="font-serif text-base text-[var(--color-ink)]">{{ $c->name }}</div>
        <div class="text-xs text-[var(--color-ink-subtle)] mt-0.5">
          @if ($c->grade_level) Grade {{ $c->grade_level }} · @endif
          {{ $c->student_count }} {{ __('nav.students') }}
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
