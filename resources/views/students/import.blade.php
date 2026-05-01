<x-layouts.app>
<x-slot:title>{{ __('stu.import') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('students') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.students') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('stu.import') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('stu.import') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('stu.import.desc') }}</p>
</header>

{{-- Post-import result banner. Shown only after a real import attempt
     went through (controller flashes importResult). Pre-validation
     errors (read fail, missing headers, db error) still go through the
     normal toast — those have no created/skipped numbers to show. The
     banner has three flavours: pure-success (green), partial (green
     with a sub-line pointing at the skipped table), all-skipped (warn). --}}
@if (session('importResult'))
  @php
    $r = session('importResult');
    $created = (int) $r['created'];
    $skippedCount = (int) $r['skipped'];
    $clsName = $r['class_name'] ?? '—';
    $clsId = $r['class_id'] ?? null;
    $allSkipped = $created === 0 && $skippedCount > 0;
  @endphp
  <x-card padding="lg" class="mb-4 border
                              {{ $allSkipped
                                 ? 'border-[var(--color-warning)]/40 bg-[var(--color-warning-bg)]/40'
                                 : 'border-[var(--color-success)]/30 bg-[var(--color-success-bg)]/40' }}">
    <div class="flex items-start gap-4">
      <div class="w-12 h-12 rounded-full flex items-center justify-center shrink-0
                  {{ $allSkipped
                     ? 'bg-[var(--color-warning-bg)] text-[var(--color-warning)]'
                     : 'bg-[var(--color-success)] text-white' }}">
        @if ($allSkipped)
          <x-icon name="alert" class="w-6 h-6" />
        @else
          <x-icon name="check" class="w-6 h-6" />
        @endif
      </div>

      <div class="flex-1 min-w-0">
        <div class="font-serif text-xl text-[var(--color-ink)]">
          @if ($allSkipped)
            {{ __('stu.import.result.allSkipped.title') }}
          @else
            {{ __('stu.import.result.title', ['count' => $created]) }}
          @endif
        </div>
        <div class="text-sm text-[var(--color-ink-muted)] mt-1">
          @if ($allSkipped)
            {{ __('stu.import.result.allSkipped.body', ['count' => $skippedCount]) }}
          @else
            {{ __('stu.import.result.into', ['class' => $clsName]) }}
            @if ($skippedCount > 0)
              · <a href="#skipped" class="text-[var(--color-warning)] font-medium hover:underline">{{ __('stu.import.result.partial', ['count' => $skippedCount]) }}</a>
            @endif
          @endif
        </div>

        @if (! $allSkipped)
          <div class="flex flex-wrap gap-2 mt-4">
            <x-button :href="route('students')">
              <x-icon name="users" class="w-4 h-4" />
              {{ __('stu.import.result.viewStudents') }}
            </x-button>
            <x-button variant="secondary" href="#import-form">
              <x-icon name="plus" class="w-4 h-4" />
              {{ __('stu.import.result.importAnother') }}
            </x-button>
          </div>
        @endif
      </div>
    </div>
  </x-card>
@endif

{{-- Format guide --}}
<x-card padding="lg" class="mb-4 bg-[var(--color-elevated)]">
  <div class="flex items-start gap-3">
    <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-accent-soft)] text-[var(--color-accent)] flex items-center justify-center shrink-0">
      <x-icon name="message" class="w-4 h-4" />
    </div>
    <div class="flex-1 min-w-0">
      <div class="font-medium text-sm text-[var(--color-ink)] mb-2">{{ __('stu.import.format.title') }}</div>
      <ul class="text-xs text-[var(--color-ink-muted)] space-y-1.5">
        <li><code class="font-mono px-1.5 py-0.5 rounded bg-[var(--color-surface)] border border-[var(--color-border)]">name</code> — {{ __('stu.import.col.name') }} <span class="text-[var(--color-danger)]">*</span></li>
        <li><code class="font-mono px-1.5 py-0.5 rounded bg-[var(--color-surface)] border border-[var(--color-border)]">parent_name</code> — {{ __('stu.import.col.parentName') }} <span class="text-[var(--color-danger)]">*</span></li>
        <li><code class="font-mono px-1.5 py-0.5 rounded bg-[var(--color-surface)] border border-[var(--color-border)]">parent_phone</code> — {{ __('stu.import.col.parentPhone') }} <span class="text-[var(--color-danger)]">*</span></li>
        <li><code class="font-mono px-1.5 py-0.5 rounded bg-[var(--color-surface)] border border-[var(--color-border)]">parent_language</code> — {{ __('stu.import.col.parentLanguage') }}</li>
      </ul>
      <a href="{{ route('students.import.template') }}"
         class="inline-flex items-center gap-1.5 mt-3 text-xs text-[var(--color-accent)] hover:underline">
        <x-icon name="arrow-right" class="w-3 h-3" />
        {{ __('stu.import.downloadTemplate') }}
      </a>
    </div>
  </div>
</x-card>

@php
  $defaultClassId   = $activeClass?->id ?? optional($classes->first())->id;
  $defaultClassName = $activeClass?->name ?? optional($classes->first())->name ?? '—';
@endphp

<form id="import-form" method="POST" action="{{ route('students.import') }}" enctype="multipart/form-data" class="space-y-4"
      x-data="{ classId: '{{ $defaultClassId }}', className: @js($defaultClassName), open: false }">
  @csrf
  <x-card padding="lg">
    <div class="space-y-4">
      {{-- Unified class dropdown — same Alpine pattern as the sidebar class switcher --}}
      <div class="relative" @click.outside="open = false">
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('stu.field.class') }}</label>
        <input type="hidden" name="class_id" :value="classId">
        <button type="button" @click="open = !open"
                class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                       rounded-[var(--radius-md)] px-3 py-2.5 text-sm hover:border-[var(--color-ink-faint)]
                       focus:border-[var(--color-accent)] focus:outline-none transition-colors">
          <span class="text-[var(--color-ink)] truncate" x-text="className"></span>
          <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="open && 'rotate-180'"
               fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
          </svg>
        </button>
        <div x-show="open"
             x-transition.scale.origin.top
             class="absolute z-30 left-0 right-0 mt-1
                    bg-[var(--color-surface)] border border-[var(--color-border)]
                    rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
             style="display: none">
          @foreach ($classes as $c)
            <button type="button"
                    @click="classId = '{{ $c->id }}'; className = @js($c->name); open = false"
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

      <div>
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('stu.import.fileLabel') }}</label>
        <input type="file" name="csv_file" accept=".csv,text/csv" required
               class="w-full text-sm text-[var(--color-ink-muted)] file:mr-3 file:py-2 file:px-3 file:rounded-md file:border-0 file:text-sm file:bg-[var(--color-accent-soft)] file:text-[var(--color-accent-text)] hover:file:brightness-95 cursor-pointer">
        <div class="text-[11px] text-[var(--color-ink-subtle)] mt-1.5">{{ __('stu.import.fileHint') }}</div>
      </div>
    </div>
  </x-card>

  <div class="flex justify-end gap-2">
    <x-button variant="secondary" :href="route('students')">{{ __('btn.cancel') }}</x-button>
    <x-button type="submit"><x-icon name="arrow-right" class="w-4 h-4" /> {{ __('stu.import.submit') }}</x-button>
  </div>
</form>

{{-- Skipped-row diagnostics from the previous import attempt --}}
@if (session('importSkipped') && count(session('importSkipped')))
  <x-card id="skipped" padding="lg" class="mt-4 border-[var(--color-warning)]/30 bg-[var(--color-warning-bg)]/30">
    <div class="flex items-start gap-3 mb-3">
      <div class="w-8 h-8 rounded-[var(--radius-sm)] bg-[var(--color-warning-bg)] text-[var(--color-warning)] flex items-center justify-center shrink-0">
        <x-icon name="alert" class="w-4 h-4" />
      </div>
      <div class="flex-1 min-w-0">
        <div class="font-medium text-sm text-[var(--color-ink)]">{{ __('stu.import.skipped.title', ['count' => count(session('importSkipped'))]) }}</div>
        <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">{{ __('stu.import.skipped.desc') }}</div>
      </div>
    </div>
    <div class="overflow-x-auto -mx-2">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-left text-[var(--color-ink-subtle)] uppercase tracking-wider text-[10px]">
            <th class="px-2 py-1.5 font-medium">{{ __('stu.import.skipped.line') }}</th>
            <th class="px-2 py-1.5 font-medium">{{ __('stu.import.skipped.name') }}</th>
            <th class="px-2 py-1.5 font-medium">{{ __('stu.import.skipped.reason') }}</th>
          </tr>
        </thead>
        <tbody>
          @foreach (session('importSkipped') as $row)
            <tr class="border-t border-[var(--color-border)]/40">
              <td class="px-2 py-1.5 tabular-nums text-[var(--color-ink-muted)]">{{ $row['line'] }}</td>
              <td class="px-2 py-1.5 text-[var(--color-ink)]">{{ $row['name'] }}</td>
              <td class="px-2 py-1.5 text-[var(--color-danger)]">{{ $row['reason'] }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-card>
@endif
</x-layouts.app>
