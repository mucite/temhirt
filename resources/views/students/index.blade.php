<x-layouts.app>
<x-slot:title>{{ __('stu.title') }}</x-slot:title>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <div class="text-xs text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.students') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('stu.title') }}</h1>
  </div>
  @if ($isPrincipal)
    <div class="flex items-center gap-4">
      <a href="{{ route('students.import') }}"
         class="inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)] hover:text-[var(--color-accent)] hover:underline underline-offset-4 transition-colors">
        <x-icon name="arrow-right" class="w-3.5 h-3.5" />
        {{ __('stu.import.cta') }}
      </a>
      <x-button x-on:click="$dispatch('open-add-student')" :disabled="$classes->isEmpty()">
        <x-icon name="plus" class="w-4 h-4" /> {{ __('stu.add') }}
      </x-button>
    </div>
  @endif
</header>

@php
  $overdueCount = $students->where('tuition_overdue', true)->count();
  // Falls back to $overdueCount on legacy controller calls that don't pass
  // the cooldown-aware decoration. New flow always populates it.
  $remindable = $remindableOverdueCount ?? $overdueCount;
  $allCooldowned = $overdueCount > 0 && $remindable === 0;
@endphp

<div x-data="{
       search: '',
       overdueOnly: {{ $initialFilter === 'overdue' ? 'true' : 'false' }},
       cleared: [],
       isChecked(id) { return this.cleared.includes(id); },
       toggle(id) {
         this.cleared = this.isChecked(id)
           ? this.cleared.filter(x => x !== id)
           : [...this.cleared, id];
       },
     }">
  <div class="flex gap-3 mb-4 items-center flex-wrap">
    <div class="flex-1 min-w-[220px] relative">
      <x-icon name="search" class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[var(--color-ink-subtle)] pointer-events-none" />
      <input x-model="search" placeholder="{{ __('common.search') }}"
             class="w-full bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-md)] pl-9 pr-3 py-2 text-sm
                    placeholder:text-[var(--color-ink-faint)] hover:border-[var(--color-ink-faint)] focus:border-[var(--color-accent)] focus:outline-none">
    </div>
    <button @click="overdueOnly = !overdueOnly"
            :class="overdueOnly ? 'bg-[var(--color-danger-bg)] border-[var(--color-danger)]/40 text-[var(--color-danger)]' : 'bg-[var(--color-surface)] border-[var(--color-border)] text-[var(--color-ink-muted)]'"
            class="text-xs px-3 py-1.5 rounded-[var(--radius-md)] border whitespace-nowrap">
      {{ __('stu.tuition.filter.overdueOnly') }}
      @if ($overdueCount > 0)
        <span class="ml-1.5 inline-flex items-center justify-center min-w-[18px] h-4 px-1 rounded-full
                     bg-[var(--color-danger)] text-white text-[10px] font-medium tabular-nums">{{ $overdueCount }}</span>
      @endif
    </button>
  </div>

  {{-- Bulk-clear bar — appears when at least one overdue checkbox is
       ticked. Posts the collected student_ids to /students/tuition/clear-bulk
       which marks them paid in one UPDATE. Sticky so it stays visible
       as the principal scrolls a long roster. --}}
  @if ($isPrincipal && $overdueCount > 0)
    <form method="POST" action="{{ route('students.tuition.clearBulk') }}"
          x-show="cleared.length > 0"
          x-cloak
          class="sticky top-2 z-20 mb-3">
      @csrf
      <template x-for="id in cleared" :key="id">
        <input type="hidden" name="student_ids[]" :value="id">
      </template>
      <x-card class="border-[var(--color-success)]/40 bg-[var(--color-success-bg)] shadow-md">
        <div class="flex items-center justify-between gap-3 flex-wrap">
          <div class="text-sm text-[var(--color-ink)]">
            <span x-text="cleared.length"></span>
            <span>{{ __('stu.tuition.bulkClear.summary') }}</span>
          </div>
          <div class="flex gap-2 shrink-0">
            <button type="button" @click="cleared = []"
                    class="text-xs px-3 py-1.5 rounded-[var(--radius-md)] border border-[var(--color-border)] text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)]">
              {{ __('btn.cancel') }}
            </button>
            {{-- Same x-confirm modal pattern used everywhere else in the
                 codebase. Count lives in the action-bar label above
                 ("3 selected — mark tuition cleared") so the modal
                 message stays static; the principal already sees the
                 number when they decide to click the button. --}}
            <x-confirm
              :title="__('stu.tuition.bulkClear.confirmTitle')"
              :message="__('stu.tuition.bulkClear.confirmMessage')"
              :confirmText="__('stu.tuition.bulkClear.cta')"
              :cancelText="__('btn.cancel')"
              size="sm"
              variant="accent"
              icon="check"
            >{{ __('stu.tuition.bulkClear.cta') }}</x-confirm>
          </div>
        </div>
      </x-card>
    </form>
  @endif

  {{-- Single consolidated tuition panel. Replaces the trio of separate
       cards (bulk-reminder, bulk-add details, all-reminded chip) that
       were stacking up red/green/yellow color noise. Renders only when
       there's something to act on for this view: any overdue students,
       OR the principal is inside a class that has an active roster
       (where bulk-add for a new period is the realistic operation).
       Sticky bulk-clear bar above stays separate because it's
       transient (only when checkboxes are ticked). --}}
  @php
    $activeClass = request()->attributes->get('activeClass');
    $activeRoster = ($isPrincipal && $activeClass) ? $students->where('is_active', true) : collect();
    $showTuitionPanel = $isPrincipal && ($overdueCount > 0 || $activeRoster->isNotEmpty());
  @endphp
  @if ($showTuitionPanel)
    <x-card class="mb-4">
      <div class="flex items-center justify-between gap-3 flex-wrap mb-3">
        <div>
          <div class="font-medium text-sm text-[var(--color-ink)]">{{ __('stu.tuition.panel.title') }}</div>
          <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">
            @if ($overdueCount > 0)
              {{ __('stu.tuition.panel.overdueSummary', ['overdue' => $overdueCount, 'total' => $students->count()]) }}
            @else
              {{ __('stu.tuition.panel.allPaid') }}
            @endif
          </div>
        </div>

        {{-- Primary action: send reminders. Hidden when there's nothing
             to remind, or everyone is in the 24h cooldown. --}}
        @if ($overdueCount > 0 && ! $allCooldowned)
          <form method="POST" action="{{ route('students.tuition.reminders') }}" class="shrink-0">
            @csrf
            @if ($activeClass)
              <input type="hidden" name="class_id" value="{{ $activeClass->id }}">
            @endif
            <x-confirm
              :title="__('stu.tuition.bulk.confirm.title')"
              :message="__('stu.tuition.bulk.confirm.message', ['count' => $remindable])"
              :confirmText="__('stu.tuition.sendAllReminders')"
              size="sm"
              icon="message"
              variant="accent"
            >
              <x-icon name="message" class="w-4 h-4" />
              {{ __('stu.tuition.panel.remindCta', ['count' => $remindable]) }}
            </x-confirm>
          </form>
        @endif
      </div>

      {{-- Cooldown footnote when relevant — always quiet, never a
           full red banner. --}}
      @if ($overdueCount > 0 && $allCooldowned)
        <div class="text-xs text-[var(--color-ink-muted)] flex items-center gap-1.5 mb-3">
          <x-icon name="check" class="w-3.5 h-3.5 text-[var(--color-success)]" />
          {{ __('stu.tuition.bulk.allReminded', ['count' => $overdueCount]) }}
        </div>
      @elseif ($overdueCount > 0 && $remindable < $overdueCount)
        <div class="text-xs text-[var(--color-ink-muted)] mb-3">
          {{ __('stu.tuition.bulk.someCooldowned', ['count' => $overdueCount - $remindable]) }}
        </div>
      @endif

      {{-- Secondary action: bulk-add a new period for the active class.
           Quiet expander — only shown when a class is active and has
           students. Closed by default; the principal opens it once a
           month at billing time. --}}
      @if ($activeClass && $activeRoster->isNotEmpty())
        <details class="group border-t border-[var(--color-border)] -mx-4 px-4 pt-3 -mb-2 pb-2">
          <summary class="cursor-pointer list-none flex items-center justify-between gap-2 text-xs text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
            <span>{{ __('stu.tuition.panel.bulkAddTrigger', ['count' => $activeRoster->count(), 'class' => $activeClass->name]) }}</span>
            <span class="text-[var(--color-ink-faint)] font-mono shrink-0 transition-transform group-open:rotate-45">+</span>
          </summary>
          <form method="POST" action="{{ route('students.tuition.addPeriodBulk') }}" class="mt-3 space-y-2">
            @csrf
            @foreach ($activeRoster as $rs)
              <input type="hidden" name="student_ids[]" value="{{ $rs->id }}">
            @endforeach
            <input type="text" name="period_label" maxlength="64" required minlength="1"
                   placeholder="{{ __('stu.tuition.bulkAdd.labelPlaceholder') }}"
                   class="w-full rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-bg)]
                          px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30">
            <div class="flex justify-end">
              <x-confirm
                :title="__('stu.tuition.bulkAdd.confirmTitle')"
                :message="__('stu.tuition.bulkAdd.confirmMessage')"
                :confirmText="__('stu.tuition.bulkAdd.cta')"
                :cancelText="__('btn.cancel')"
                size="sm"
                variant="warning"
                icon="alert"
              >{{ __('stu.tuition.bulkAdd.cta') }}</x-confirm>
            </div>
          </form>
        </details>
      @endif
    </x-card>
  @endif

  @if ($students->isEmpty())
    <x-card padding="lg">
      <div class="text-center py-6">
        <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('stu.empty.title') }}</div>
        <p class="text-sm text-[var(--color-ink-muted)] mb-4">
          {{ $classes->isEmpty() ? __('stu.empty.descNoClass') : __('stu.empty.descAdd') }}
        </p>
        @if ($classes->isEmpty())
          <x-button :href="route('settings.classes')">{{ __('stu.empty.createClass') }}</x-button>
        @endif
      </div>
    </x-card>
  @else
    <div class="space-y-2">
      @foreach ($students as $i => $s)
        <x-card class="flex items-center gap-4"
                x-show="(!search || `{{ strtolower($s->name) }} {{ strtolower($s->parent_name) }}`.includes(search.toLowerCase())) && (!overdueOnly || {{ $s->tuition_overdue ? 'true' : 'false' }})">
          <x-avatar :name="$s->name" :size="40" :idx="$i" />
          <div class="flex-1 min-w-0">
            <a href="{{ route('students.show', $s->id) }}" class="font-serif text-base text-[var(--color-ink)] hover:underline block truncate">{{ $s->name }}</a>
            <div class="text-xs text-[var(--color-ink-subtle)] truncate">
              {{ $s->parent_name }} · {{ $s->parent_phone }}
            </div>
          </div>
          <div class="hidden sm:flex items-center gap-2 shrink-0">
            <x-badge>{{ $s->class_->name ?? '' }}</x-badge>
            @if ($s->tuition_overdue)
              {{-- Period-count badge: "Overdue · 2 periods" when more
                   than one period is outstanding, plain "Overdue" when
                   it's a single period (or legacy data without rows).
                   Tells the principal at a glance whether this is a
                   one-month vs accumulating-debt situation. --}}
              <x-badge variant="danger">
                {{ ($s->overdue_period_count ?? 0) > 1
                  ? __('stu.tuition.overdueWithCount', ['count' => $s->overdue_period_count])
                  : __('stu.tuition.overdue') }}
              </x-badge>
              @if (! empty($s->fee_reminded_at))
                {{-- Cooldown-active marker. The actual SMS layer will
                     skip a re-send within 24h; surface that here so
                     the principal doesn't wonder why nothing happens. --}}
                <span class="text-[10px] text-[var(--color-ink-subtle)] tabular-nums">
                  {{ __('stu.tuition.remindedAgo', [
                    'time' => \Carbon\CarbonImmutable::parse($s->fee_reminded_at)->diffForHumans(['short' => true]),
                  ]) }}
                </span>
              @endif
              @if ($isPrincipal)
                {{-- Bulk-clear checkbox. Lives outside the per-student
                     toggle form (which is a separate route + flow).
                     Selected ids are tracked in Alpine state and
                     submitted by the floating bar above. --}}
                <label class="inline-flex items-center gap-1.5 text-xs text-[var(--color-ink-muted)] cursor-pointer ml-1"
                       title="{{ __('stu.tuition.bulkClear.checkboxLabel') }}">
                  <input type="checkbox"
                         :checked="isChecked('{{ $s->id }}')"
                         @change="toggle('{{ $s->id }}')"
                         class="w-3.5 h-3.5 rounded border-[var(--color-border)] text-[var(--color-success)] focus:ring-[var(--color-success)]/30">
                  <span>{{ __('stu.tuition.bulkClear.paid') }}</span>
                </label>
              @endif
            @endif
          </div>

          {{-- Quick "Message parent" entry — deep-links to the student page,
               scrolling to the note form. Visible to anyone who can open
               the student detail page (principal + assigned teachers). --}}
          <a href="{{ route('students.show', $s->id) }}#note"
             class="shrink-0 inline-flex items-center justify-center w-8 h-8 rounded-md
                    text-[var(--color-ink-muted)] hover:text-[var(--color-ink)] hover:bg-[var(--color-elevated)]"
             title="{{ __('stu.note.send') }}"
             aria-label="{{ __('stu.note.send') }}">
            <x-icon name="message" class="w-4 h-4" />
          </a>

          @if ($isPrincipal)
            <form method="POST" action="{{ route('students.show', $s->id) }}" class="shrink-0">
              @csrf @method('DELETE')
              <x-confirm
                :title="__('confirm.deleteStudent.title')"
                :message="__('confirm.deleteStudent.message', ['name' => $s->name])"
                :confirmText="__('btn.remove')"
                size="sm"
                icon="trash"
              >
                <x-icon name="trash" class="w-4 h-4" />
              </x-confirm>
            </form>
          @endif
        </x-card>
      @endforeach
    </div>
  @endif
</div>

{{-- Add student dialog (Alpine modal). Only rendered when principal can add. --}}
@if ($isPrincipal && $classes->isNotEmpty())
  @php
    // If the form just failed validation OR returned a flash error, auto-open
    // the modal on page load — otherwise the user sees a closed modal and no
    // feedback, which feels like nothing happened.
    $autoOpen = $errors->any() || session()->has('error');
  @endphp
  <div x-data="{ open: {{ $autoOpen ? 'true' : 'false' }} }" @open-add-student.window="open = true">
    <div x-show="open" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/30 backdrop-blur-[2px]"
         x-transition.opacity style="display:none">
      <div @click.outside="open = false"
           class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] shadow-[var(--shadow-lg)] w-full max-w-md p-6 max-h-[90vh] overflow-y-auto"
           x-transition.scale.origin.center>
        <h2 class="font-serif text-xl text-[var(--color-ink)] mb-1">{{ __('stu.dialog.addTitle') }}</h2>
        <p class="text-sm text-[var(--color-ink-muted)] mb-5">{{ __('stu.dialog.addDesc') }}</p>

        @if (session('error'))
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-[var(--radius-md)] px-3 py-2 text-sm mb-4">
            {{ session('error') }}
          </div>
        @elseif ($errors->any())
          <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                      rounded-[var(--radius-md)] px-3 py-2 text-sm mb-4">
            <ul class="space-y-0.5">
              @foreach ($errors->all() as $e)<li>· {{ $e }}</li>@endforeach
            </ul>
          </div>
        @endif

        <form method="POST" action="{{ route('students') }}" class="space-y-4">
          @csrf
          <x-input
            name="name"
            :label="__('stu.field.studentName')"
            :placeholder="__('stu.field.studentName.placeholder')"
            :hint="__('stu.field.nameScript.hint')"
            required
          />
          <x-input
            name="parent_name"
            :label="__('stu.field.parentName')"
            :placeholder="__('stu.field.parentName.placeholder')"
            required
          />
          <x-input name="parent_phone" :label="__('stu.field.parentPhone')" :hint="__('stu.field.parentPhone.hint')" placeholder="0911234567"
                   inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national" required />

          @php
            $defaultClass = $activeClass ?: $classes->first();
          @endphp
          <div class="relative"
               x-data="{ classId: '{{ $defaultClass?->id }}', className: @js($defaultClass?->name ?? '—'), classOpen: false }"
               @click.outside="classOpen = false">
            <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('stu.field.class') }}</label>
            <input type="hidden" name="class_id" :value="classId">
            <button type="button" @click="classOpen = !classOpen"
                    class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                           rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                           focus:border-[var(--color-accent)] focus:outline-none transition-colors">
              <span class="text-[var(--color-ink)] truncate" x-text="className"></span>
              <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="classOpen && 'rotate-180'"
                   fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
              </svg>
            </button>
            <div x-show="classOpen"
                 x-transition.scale.origin.top
                 class="absolute z-30 left-0 right-0 mt-1
                        bg-[var(--color-surface)] border border-[var(--color-border)]
                        rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
                 style="display: none">
              @foreach ($classes as $c)
                <button type="button"
                        @click="classId = '{{ $c->id }}'; className = @js($c->name); classOpen = false"
                        :class="classId === '{{ $c->id }}' ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                        class="w-full flex items-start gap-2 py-2 px-2.5 rounded-[var(--radius-sm)] text-left">
                  <div class="min-w-0 flex-1">
                    <div class="font-serif text-sm leading-tight truncate"
                         :class="classId === '{{ $c->id }}' ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">
                      {{ $c->name }}
                    </div>
                    @if ($c->grade_level)
                      <div class="text-[11px] text-[var(--color-ink-subtle)] mt-0.5">{{ __('common.gradeLabel', ['grade' => $c->grade_level]) }} · {{ __('stu.list.studentsCount', ['count' => $c->student_count ?? 0]) }}</div>
                    @endif
                  </div>
                  <template x-if="classId === '{{ $c->id }}'">
                    <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0 mt-0.5" />
                  </template>
                </button>
              @endforeach
            </div>
          </div>

          <div class="flex justify-end gap-2 pt-2">
            <x-button type="button" variant="ghost" @click="open = false">{{ __('btn.cancel') }}</x-button>
            <x-button type="submit">{{ __('btn.add') }}</x-button>
          </div>
        </form>
      </div>
    </div>
  </div>
@endif
</x-layouts.app>
