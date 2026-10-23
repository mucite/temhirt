{{--
  The class picker, for adding a class and for renaming one.

  Grade is required and starts empty: the first grade used to be pre-selected, so a class could be
  saved in whatever grade happened to be at the top. Section is a school's own list, "none" for a
  grade taught as one class, or "Other" for a label it has not listed. The name is shown as it will
  be saved, and a class that already exists is flagged before the form is sent — the server refuses
  it either way.

  Expects: $action, $method (null or 'PATCH'), $grade, $section, $submitLabel, $submitIcon,
           and from the page: $gradeLevels, $sections, $classes.
--}}
@php
  $exceptKey = $method ? \App\Models\SchoolClass::keyFor($grade, (string) $section) : null;
  $takenKeys = $classes->pluck('normalized_key')->filter()->reject(fn ($k) => $k === $exceptKey)->values();
  $sectionIsListed = $section === '' || in_array($section, $sections, true);
@endphp
<form method="POST" action="{{ $action }}"
      x-data="{
        submitting: false,
        grade: @js($grade),
        section: @js($sectionIsListed ? $section : '__other'),
        other: @js($sectionIsListed ? '' : $section),
        gradeOpen: false,
        sectionOpen: false,
        taken: @js($takenKeys),
        gradeWord: @js(__('set.classes.grade')),
        get chosenSection() { return (this.section === '__other' ? this.other : this.section).trim().toUpperCase(); },
        get className() {
          if (!this.grade) return '';
          const gap = this.chosenSection && !/[0-9]$/.test(String(this.grade).trim()) ? ' ' : '';
          return `Grade ${String(this.grade).trim()}${gap}${this.chosenSection}`;
        },
        get key() { return this.grade ? `${String(this.grade).replace(/\s+/g, '').toUpperCase()}|${this.chosenSection.replace(/\s+/g, '')}` : ''; },
        get exists() { return this.key !== '' && this.taken.includes(this.key); },
        get ready() { return this.grade !== '' && !this.exists && (this.section !== '__other' || /^[A-Za-z0-9]{1,8}$/.test(this.other.trim())); },
      }"
      @submit="if (!ready) { $event.preventDefault(); return; } submitting = true"
      class="space-y-4">
  @csrf
  @if ($method) @method($method) @endif
  <input type="hidden" name="grade_level" :value="grade">
  <input type="hidden" name="section" :value="chosenSection">

  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
    {{-- Grade --}}
    <div class="relative" @click.outside="gradeOpen = false">
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('set.classes.grade') }}</label>
      <button type="button" @click="gradeOpen = !gradeOpen"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span x-text="grade ? `${gradeWord} ${grade}` : @js(__('set.classes.chooseGrade'))"
              :class="grade ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-faint)]'"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="gradeOpen && 'rotate-180'"
             fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      <div x-show="gradeOpen" x-transition.scale.origin.top
           class="absolute z-50 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
           style="display: none">
        @foreach ($gradeLevels as $g)
          <button type="button" @click="grade = @js($g); gradeOpen = false"
                  :class="grade === @js($g) ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                  class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)]">
            {{ __('set.classes.grade') }} {{ $g }}
          </button>
        @endforeach
      </div>
    </div>

    {{-- Section --}}
    <div class="relative" @click.outside="sectionOpen = false">
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('set.classes.section') }}</label>
      <button type="button" @click="sectionOpen = !sectionOpen"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 py-3 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span class="text-[var(--color-ink)]"
              x-text="section === '' ? @js(__('set.classes.section.none')) : (section === '__other' ? @js(__('set.classes.section.other')) : section)"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="sectionOpen && 'rotate-180'"
             fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      <div x-show="sectionOpen" x-transition.scale.origin.top
           class="absolute z-50 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[240px] overflow-y-auto"
           style="display: none">
        @foreach ($sections as $sec)
          <button type="button" @click="section = @js($sec); sectionOpen = false"
                  :class="section === @js($sec) ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                  class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)]">{{ $sec }}</button>
        @endforeach
        <button type="button" @click="section = ''; sectionOpen = false"
                :class="section === '' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)]">{{ __('set.classes.section.none') }}</button>
        <button type="button" @click="section = '__other'; sectionOpen = false; $nextTick(() => $refs.other?.focus())"
                :class="section === '__other' ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]' : 'hover:bg-[var(--color-elevated)]'"
                class="w-full text-left px-3.5 py-3 text-sm rounded-[var(--radius-sm)]">{{ __('set.classes.section.other') }}</button>
      </div>
      <input x-show="section === '__other'" x-ref="other" x-model="other" maxlength="8" autocomplete="off"
             style="display: none"
             :placeholder="@js(__('set.classes.section.otherPlaceholder'))"
             class="mt-2 w-full bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)]
                    px-3.5 py-3 text-sm uppercase focus:border-[var(--color-accent)] focus:outline-none">
    </div>
  </div>

  <div class="flex items-center justify-between gap-3 flex-wrap">
    <div class="text-sm">
      <span class="text-[var(--color-ink-muted)]">{{ __('set.classes.preview') }}:</span>
      <span class="font-serif text-[var(--color-ink)]" x-text="className || '-'"></span>
      <div x-show="exists" style="display: none" class="text-[var(--color-danger)] mt-1">
        {{ __('set.classes.duplicateHint') }}
      </div>
    </div>
    {{-- loading binds disabled to `submitting`; a form that is not ready is stopped in @submit. --}}
    <x-button type="submit" loading x-bind:class="!ready && 'opacity-50'">
      <x-icon :name="$submitIcon" class="w-4 h-4" /> {{ $submitLabel }}
    </x-button>
  </div>
</form>
