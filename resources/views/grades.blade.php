<x-layouts.app>
<x-slot:title>{{ __('grades.title') }}</x-slot:title>

<header class="mb-6">
  <div class="text-xs text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.grades') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('grades.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('grades.subtitle') }}</p>
</header>

  <x-delivery-window-hint />

@if ($students->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('grades.empty.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)]">{{ __('grades.empty.desc') }}</p>
    </div>
  </x-card>
@else
  @php
    // Subjects are per-grade-level. The controller hands us a map keyed by
    // class id; when the teacher picks a student we look up that class's
    // subject list (Alpine reads `subjectsByClass[picked.classId]`).
    $alpineState = [
      'students' => $students->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'className' => $s->class_->name ?? '', 'classId' => $s->class_id, 'gradeLevel' => $s->class_->grade_level ?? null])->all(),
      'picked'   => null,
      'search'   => '',
      'rows'     => [['subject' => '', 'score' => '', 'max' => '100']],
      'term'     => '',
      'openSubjectIdx' => null,
      'subjectsByClass' => (object) $subjectsByClass,
    ];
  @endphp

  {{-- Principal-only: subject configuration is admin work, and the link
       targets a route teachers can't open (403). For teachers the school's
       defaults already drive their grade form correctly, so the nudge
       isn't actionable. --}}
  @if (! $hasCustomSubjects && $me->isPrincipal())
    <x-card class="mb-4 bg-[var(--color-accent-soft)]/40 border-[var(--color-accent)]/20">
      <div class="flex items-start gap-3">
        <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-accent-soft)] text-[var(--color-accent)] flex items-center justify-center shrink-0">
          <x-icon name="award" class="w-4 h-4" />
        </div>
        <div class="flex-1 min-w-0">
          <div class="text-sm font-medium text-[var(--color-ink)]">{{ __('grades.subjects.usingDefaults') }}</div>
          <a href="{{ route('settings.subjects') }}"
             class="inline-flex items-center gap-1.5 mt-1.5 text-xs text-[var(--color-accent)] hover:underline">
            <x-icon name="arrow-right" class="w-3 h-3" />
            {{ __('grades.subjects.manageLink') }}
          </a>
        </div>
      </div>
    </x-card>
  @endif
  {{-- Server-side validation errors. Pre-fix, a submission that didn't
       satisfy `grades: required|array|min:1` (e.g. user mashed submit
       between rows being filled, or score>max tripped the cross-row
       check) returned with the form re-rendered and Alpine's x-data
       reinitialized — so the principal saw a "silently reset" form
       and had no idea what they did wrong. Surface the error inline. --}}
  @if ($errors->any())
    <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
      <div class="flex items-start gap-2">
        <x-icon name="alert" class="w-4 h-4 mt-0.5 text-[var(--color-danger)] shrink-0" />
        <div class="text-sm text-[var(--color-ink)]">
          @if ($errors->has('grades') && ! $errors->hasAny(['grades.0.score', 'grades.0.subject']))
            {{ __('grades.error.atLeastOne') }}
          @else
            {{ $errors->first() }}
          @endif
        </div>
      </div>
    </x-card>
  @endif

  <div
    x-data='@json($alpineState)'
  >
    {{-- Step 1 --}}
    <x-card padding="lg" class="mb-4">
      <div class="font-serif text-base text-[var(--color-ink)] mb-3">{{ __('grades.step1.title') }}</div>

      <template x-if="picked">
        <div class="flex items-center gap-3 p-3 bg-[var(--color-accent-soft)] border border-[var(--color-accent)] rounded-[var(--radius-md)]">
          <div class="w-9 h-9 rounded-full bg-white text-[var(--color-accent)] flex items-center justify-center font-semibold"
               x-text="picked.name.split(' ').map(w => w[0]).join('').slice(0,2).toUpperCase()"></div>
          <div class="flex-1">
            <div class="font-serif text-base text-[var(--color-ink)]" x-text="picked.name"></div>
            <div class="text-xs text-[var(--color-ink-muted)]" x-text="picked.className"></div>
          </div>
          <button type="button" @click="picked = null" class="text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
            {{ __('grades.change') }}
          </button>
        </div>
      </template>

      <template x-if="!picked">
        <div>
          <div class="relative mb-3">
            <input x-model="search" placeholder="{{ __('att.searchPlaceholder') }}"
                   class="w-full bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] pl-9 pr-3 py-2 text-sm
                          placeholder:text-[var(--color-ink-faint)] hover:border-[var(--color-ink-faint)] focus:border-[var(--color-accent)] focus:outline-none">
            <x-icon name="search" class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[var(--color-ink-subtle)] pointer-events-none" />
          </div>
          <div class="max-h-[280px] overflow-y-auto space-y-1 border border-[var(--color-border)] rounded-md p-1">
            <template x-for="s in students.filter(x => !search || x.name.toLowerCase().includes(search.toLowerCase()))" :key="s.id">
              <button type="button" @click="picked = s; rows = [{ subject: (subjectsByClass[s.classId] || [''])[0] || '', score: '', max: '100' }]"
                      class="w-full flex items-center gap-3 px-2 py-1.5 rounded-md text-left hover:bg-[var(--color-elevated)]">
                <div class="w-8 h-8 rounded-full flex items-center justify-center text-xs font-semibold bg-[#E0EAFB] text-[#1F3F73]"
                     x-text="s.name.split(' ').map(w => w[0]).join('').slice(0,2).toUpperCase()"></div>
                <div class="flex-1 min-w-0">
                  <div class="text-sm text-[var(--color-ink)] truncate" x-text="s.name"></div>
                  <div class="text-xs text-[var(--color-ink-subtle)]" x-text="s.className"></div>
                </div>
              </button>
            </template>
          </div>
        </div>
      </template>
    </x-card>

    {{-- Step 2 — visible only when student picked --}}
    <template x-if="picked">
      <form method="POST" action="{{ route('grades') }}"
            @submit="
              const valid = rows.filter(r => r.subject && r.score !== '' && Number(r.max) > 0)
                                .map(r => ({ subject: r.subject, score: Number(r.score), max_score: Number(r.max) }));
              $refs.gradesField.value = JSON.stringify(valid);
              $refs.studentId.value   = picked.id;
              $refs.classId.value     = picked.classId;
              $refs.termField.value   = term;
            ">
        @csrf
        <input type="hidden" name="student_id" x-ref="studentId">
        <input type="hidden" name="class_id"   x-ref="classId">
        <input type="hidden" name="term"       x-ref="termField">
        <input type="hidden" name="grades"     x-ref="gradesField">

        <x-card padding="lg" class="mb-4">
          <div class="flex items-baseline justify-between mb-3 flex-wrap gap-2">
            <div class="font-serif text-base text-[var(--color-ink)]">{{ __('grades.step2.title') }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('grades.step2.hint') }}</div>
          </div>

          <div class="space-y-2">
            <template x-for="(r, i) in rows" :key="i">
              <div class="flex gap-2 items-end flex-wrap sm:flex-nowrap">
                <div class="flex-1 min-w-[140px] relative" @click.outside="openSubjectIdx === i && (openSubjectIdx = null)">
                  <label x-show="i === 0" class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('grades.field.subject') }}</label>

                  {{-- Strict subject picker (no free typing) --}}
                  <button type="button"
                          @click="openSubjectIdx = openSubjectIdx === i ? null : i"
                          class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                                 rounded-[var(--radius-md)] px-3 py-2 text-sm hover:border-[var(--color-ink-faint)]
                                 focus:border-[var(--color-accent)] focus:outline-none transition-colors">
                    <span class="truncate text-left"
                          :class="r.subject ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-faint)]'"
                          x-text="r.subject || '{{ __('grades.field.subjectPlaceholder') }}'"></span>
                    <x-icon name="chevron-down" class="w-4 h-4 text-[var(--color-ink-subtle)] shrink-0 transition-transform"
                            ::class="openSubjectIdx === i ? 'rotate-180' : ''" />
                  </button>

                  {{-- Dropdown — pulls the subject list for the picked student's class --}}
                  <div x-show="openSubjectIdx === i"
                       x-transition.opacity.duration.150ms
                       class="absolute top-full left-0 right-0 z-30 mt-1 max-h-60 overflow-y-auto
                              bg-[var(--color-surface)] border border-[var(--color-border)]
                              rounded-[var(--radius-md)] shadow-[var(--shadow-md)] py-1"
                       style="display: none">
                    <template x-for="s in (subjectsByClass[picked?.classId] || [])" :key="s">
                      <button type="button"
                              @click="r.subject = s; openSubjectIdx = null"
                              :class="r.subject === s ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent)]' : 'text-[var(--color-ink)] hover:bg-[var(--color-elevated)]'"
                              class="w-full text-left px-3 py-2 text-sm flex items-center justify-between gap-2 transition-colors">
                        <span x-text="s"></span>
                        <x-icon name="check" class="w-4 h-4 shrink-0" x-show="r.subject === s" />
                      </button>
                    </template>
                  </div>
                </div>
                <div class="w-20">
                  <label x-show="i === 0" class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('grades.field.score') }}</label>
                  {{-- Score must not exceed Out-of. Bound `:max` to the
                       row's `max` field so HTML5 validation kicks in
                       when the principal types e.g. 150 with Out-of=100;
                       the server-side check in GradesController::save
                       is the actual gate, this is just visible feedback
                       at type time. The :class flag highlights the
                       offending row in red so the principal sees it
                       before submitting. --}}
                  <input type="number" x-model="r.score" placeholder="82"
                         min="0" :max="r.max" step="0.01"
                         :class="(r.score !== '' && Number(r.score) > Number(r.max))
                           ? 'border-[var(--color-danger)] bg-[var(--color-danger-bg)]'
                           : 'border-[var(--color-border)] bg-[var(--color-surface)]'"
                         class="w-full rounded-[var(--radius-md)] px-3 py-2 text-sm border focus:border-[var(--color-accent)] focus:outline-none">
                </div>
                <div class="w-20">
                  <label x-show="i === 0" class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('grades.field.outOf') }}</label>
                  <input type="number" x-model="r.max" min="1" step="1"
                         class="w-full bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] px-3 py-2 text-sm focus:border-[var(--color-accent)] focus:outline-none">
                </div>
                <button type="button" @click="rows.length > 1 && rows.splice(i, 1)" :disabled="rows.length === 1"
                        class="w-9 h-9 rounded-md flex items-center justify-center text-[var(--color-ink-subtle)] hover:text-[var(--color-danger)] hover:bg-[var(--color-elevated)] disabled:opacity-30 mb-0.5"
                        aria-label="{{ __('common.remove') }}">
                  <x-icon name="trash" class="w-4 h-4" />
                </button>
              </div>
            </template>
          </div>

          <div class="flex items-center justify-between mt-3 flex-wrap gap-2">
            <x-button type="button" variant="secondary" size="sm" @click="rows.push({subject: '', score: '', max: '100'})">
              <x-icon name="plus" class="w-4 h-4" />
              {{ __('grades.addSubject') }}
            </x-button>
          </div>

          <div class="mt-4">
            <x-input x-model="term" :label="__('grades.field.term')" placeholder="Term 1" />
          </div>
        </x-card>

        {{-- Disable submit when there's nothing valid to send. "valid"
             means: subject + score filled AND score is within the
             out-of range. Pre-fix, clicking the button with 0 valid
             rows or a 150/100 row submitted silently and either
             reset the form (0 rows) or sent inflated grades (over-max).
             Server still re-validates as the source of truth. --}}
        @php $validJs = "rows.filter(r => r.subject && r.score !== '' && Number(r.score) >= 0 && Number(r.score) <= Number(r.max) && Number(r.max) > 0).length"; @endphp
        <div class="flex items-center justify-end gap-3 flex-wrap">
          <span x-show="rows.some(r => r.score !== '' && Number(r.score) > Number(r.max))"
                class="text-xs text-[var(--color-danger)]">
            {{ __('grades.error.scoreOverMaxInline') }}
          </span>
          <x-button type="submit" size="lg" x-bind:disabled="{{ $validJs }} === 0">
            <span x-text="{{ $validJs }} === 1 ? '{{ __('grades.cta.single') }}' : `{{ __('grades.cta.bundled', ['count' => '__N__']) }}`.replace('__N__', {{ $validJs }})"></span>
          </x-button>
        </div>
      </form>
    </template>
  </div>
@endif

@if ($recentGrades->isNotEmpty())
  <section class="mt-10">
    <h2 class="font-serif text-xl text-[var(--color-ink)] mb-3">{{ __('grades.recent') }}</h2>
    <div class="space-y-2">
      @foreach ($recentGrades as $g)
        @php $pct = (int) round(($g->score / $g->max_score) * 100); @endphp
        <x-card class="flex items-center gap-4">
          <div class="flex-1 min-w-0">
            <div class="font-serif text-base text-[var(--color-ink)] truncate">{{ $g->student->name ?? '' }}</div>
            <div class="text-xs text-[var(--color-ink-subtle)]">
              {{ $g->subject }}{{ $g->term ? ' · '.$g->term : '' }} · {{ ec_date($g->created_at, 'short') }}
            </div>
          </div>
          <div class="text-right">
            <div class="font-serif text-base text-[var(--color-ink)] tabular-nums">
              {{ $g->score }}<span class="text-[var(--color-ink-subtle)]">/{{ $g->max_score }}</span>
            </div>
            {{-- Over 100% means a legacy / pre-validation row: the
                 server-side validator now rejects score > max, but
                 historical rows can still exist. Render those in
                 warning so the principal sees them as suspect rather
                 than as the green "above 90% = excellent" colour. --}}
            <x-badge :variant="$pct > 100 ? 'warning' : ($pct >= 90 ? 'success' : ($pct >= 50 ? 'neutral' : 'danger'))">{{ $pct }}%</x-badge>
          </div>
        </x-card>
      @endforeach
    </div>
  </section>
@endif
</x-layouts.app>
