<x-layouts.app>
<x-slot:title>{{ __('set.section.teachers') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.teachers') }}</span>
</div>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.teachers') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('set.section.teachers.desc') }}</p>
  </div>
  <x-button x-on:click="$dispatch('open-invite')">{{ __('tch.invite') ?? 'Invite teacher' }}</x-button>
</header>

@if (session('inviteUrl'))
  <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
    <div class="text-sm text-[var(--color-success)] mb-2">{{ __('tch.invite.shareTitle') }}</div>
    <code class="font-mono text-sm break-all bg-[var(--color-surface)] border border-[var(--color-border)] rounded p-2 block">{{ session('inviteUrl') }}</code>
  </x-card>
@endif

<section class="mb-8">
  <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">Teachers</div>
  <div class="space-y-2">
    @foreach ($teachers as $i => $t)
      @php
        // Build the editor's initial state: every school class, pre-checked
        // if the teacher is assigned to it, with their currently-saved subjects.
        $assignedById = collect($t->classes)->keyBy('id');
        $editorState = [];
        foreach ($classes as $c) {
          $a = $assignedById->get($c->id);
          $editorState[$c->id] = [
            'assigned'    => (bool) $a,
            'isPrimary'   => $a['isPrimary'] ?? false,
            'subjects'    => $a['subjects'] ?? [],
            'allSubjects' => $schoolSubjectsByGrade[$c->grade_level ?? ''] ?? [],
          ];
        }
      @endphp

      @php $isDeactivated = $t->deactivated_at !== null; @endphp
      <x-card x-data="{ open: false }" :class="$isDeactivated ? 'opacity-60' : ''">
        <div class="flex items-start gap-4">
          <x-avatar :name="$t->name" :size="44" :idx="$i" />
          <div class="flex-1 min-w-0">
            @php
              // Surface the two distinct teacher tiers the platform actually
              // uses so principals can tell at a glance who runs attendance
              // for which class. "Homeroom" = is_primary=1 on at least one
              // class (owns daily attendance); "Subject" = pivot rows but
              // none primary (can grade + send notes, can't take attendance).
              // The pre-fix UI conflated both as "Teacher" with only a tiny
              // star on the class badge as the signal.
              $tierLabel = null;
              if ($t->role === 'teacher') {
                $hasHomeroom = collect($t->classes)->contains(fn ($c) => $c['isPrimary'] ?? false);
                $tierLabel = $hasHomeroom ? __('tch.tier.homeroom') : __('tch.tier.subject');
              }
            @endphp
            <div class="flex items-center gap-2 flex-wrap">
              <span class="font-serif text-base text-[var(--color-ink)]">{{ $t->name }}</span>
              @if ($t->id === $me->id)<x-badge variant="accent">You</x-badge>@endif
              @if ($t->role === 'principal')<x-badge variant="accent">{{ __('tch.role.principal') }}</x-badge>@endif
              @if ($tierLabel)<x-badge variant="neutral">{{ $tierLabel }}</x-badge>@endif
              @if ($isDeactivated)<x-badge variant="danger">{{ __('tch.revoked') }}</x-badge>@endif
            </div>
            <div class="text-sm text-[var(--color-ink-muted)] mt-0.5">{{ $t->email }}</div>
            <div class="flex flex-wrap gap-1.5 mt-2">
              @forelse ($t->classes as $c)
                <x-badge :variant="$c['isPrimary'] ? 'accent' : 'neutral'">
                  {{ $c['name'] }}@if ($c['isPrimary']) ★ @endif
                  @if (! empty($c['subjects']))
                    <span class="ml-1 text-sm opacity-80">· {{ count($c['subjects']) }} {{ __('tch.subjects.short') }}</span>
                  @endif
                </x-badge>
              @empty
                <span class="text-sm text-[var(--color-ink-subtle)]">{{ __('tch.noAssignments') }}</span>
              @endforelse
            </div>
          </div>

          @if ($me->isPrincipal() && ! $isDeactivated && $t->role !== 'principal')
            <x-button type="button" variant="ghost" size="sm" @click="open = !open"
                      x-text="open ? '{{ __('btn.cancel') }}' : '{{ __('tch.editAssignments') }}'">
              {{ __('tch.editAssignments') }}
            </x-button>
          @endif
        </div>

        @if ($me->isPrincipal() && $t->id !== $me->id)
          <div class="mt-3 pt-3 border-t border-[var(--color-border)] flex flex-wrap gap-2">
            @if ($isDeactivated)
              <form method="POST" action="{{ route('settings.teachers.restore', $t->id) }}">
                @csrf
                <x-button type="submit" variant="ghost" size="sm">{{ __('tch.restore') }}</x-button>
              </form>
            @else
              {{-- Role toggle (teacher ↔ principal) --}}
              <form method="POST" action="{{ route('settings.teachers.role', $t->id) }}">
                @csrf @method('PATCH')
                <input type="hidden" name="role" value="{{ $t->role === 'principal' ? 'teacher' : 'principal' }}">
                <x-button type="submit" variant="ghost" size="sm">
                  {{ $t->role === 'principal' ? __('tch.role.demote') : __('tch.role.promote') }}
                </x-button>
              </form>

              {{-- Revoke (soft) --}}
              <form method="POST" action="{{ route('settings.teachers.revoke', $t->id) }}">
                @csrf @method('DELETE')
                <x-confirm
                  variant="danger"
                  :title="__('confirm.revoke.title')"
                  :message="__('confirm.revoke.message', ['name' => $t->name])"
                  :confirmText="__('tch.revoke')"
                  size="sm"
                />
              </form>
            @endif
          </div>
        @endif

        @if ($me->isPrincipal() && ! $isDeactivated && $t->role !== 'principal')
          <div x-show="open" x-collapse style="display: none">
            <form method="POST"
                  action="{{ route('settings.teachers.assignments', $t->id) }}"
                  class="mt-4 pt-4 border-t border-[var(--color-border)]"
                  x-data='{ rows: @json($editorState) }'>
              @csrf @method('PATCH')

              <div class="space-y-3">
                @foreach ($classes as $c)
                  <div class="border border-[var(--color-border)] rounded-[var(--radius-md)] p-3">
                    <div class="flex items-center justify-between gap-3 flex-wrap mb-2">
                      <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" x-model="rows['{{ $c->id }}'].assigned" class="accent-[var(--color-accent)]">
                        <span class="font-serif text-sm text-[var(--color-ink)]">{{ $c->name }}</span>
                        @if ($c->grade_level)
                          <span class="text-sm text-[var(--color-ink-subtle)]">{{ __('common.gradeLabel', ['grade' => $c->grade_level]) }}</span>
                        @endif
                      </label>
                      <label class="inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)] cursor-pointer"
                             x-show="rows['{{ $c->id }}'].assigned">
                        <input type="checkbox"
                               value="1"
                               :name="`assignments[{{ $c->id }}][is_primary]`"
                               :disabled="!rows['{{ $c->id }}'].assigned"
                               x-model="rows['{{ $c->id }}'].isPrimary"
                               class="accent-[var(--color-accent)]">
                        {{ __('tch.primaryClass') }}
                      </label>
                    </div>

                    {{-- Subject chips, only when class is checked --}}
                    <div x-show="rows['{{ $c->id }}'].assigned"
                         class="flex flex-wrap gap-1.5 mt-2">
                      <template x-if="rows['{{ $c->id }}'].allSubjects.length === 0">
                        <span class="text-sm text-[var(--color-ink-subtle)]">{{ __('tch.subjects.noneForGrade') }}</span>
                      </template>
                      <template x-for="s in rows['{{ $c->id }}'].allSubjects" :key="s">
                        <label class="inline-flex items-center gap-1.5 text-sm border border-[var(--color-border)]
                                      rounded-full px-3 py-2 cursor-pointer transition-colors"
                               :class="rows['{{ $c->id }}'].subjects.includes(s)
                                         ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]/40'
                                         : 'hover:bg-[var(--color-elevated)]'">
                          <input type="checkbox"
                                 :value="s"
                                 :name="`assignments[{{ $c->id }}][subjects][]`"
                                 :disabled="!rows['{{ $c->id }}'].assigned"
                                 :checked="rows['{{ $c->id }}'].subjects.includes(s)"
                                 @change="
                                   if ($event.target.checked) rows['{{ $c->id }}'].subjects.push(s);
                                   else rows['{{ $c->id }}'].subjects = rows['{{ $c->id }}'].subjects.filter(x => x !== s);
                                 "
                                 class="accent-[var(--color-accent)]">
                          <span x-text="s"></span>
                        </label>
                      </template>
                      <span class="text-sm text-[var(--color-ink-subtle)] basis-full mt-1">{{ __('tch.subjects.allByDefault') }}</span>
                    </div>

                  </div>
                @endforeach
              </div>

              <div class="flex justify-end gap-2 mt-4">
                <x-button type="button" variant="ghost" size="sm" @click="open = false">{{ __('btn.cancel') }}</x-button>
                <x-button type="submit" size="sm">{{ __('btn.save') }}</x-button>
              </div>
            </form>
          </div>
        @endif
      </x-card>
    @endforeach
  </div>
</section>

@if ($invites->isNotEmpty())
  @php
    // Map class id → name for resolving on each invite.
    $classNamesById = $classes->pluck('name', 'id');
  @endphp
  <section>
    <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('tch.invite.pending') }}</div>
    <div class="space-y-2">
      @foreach ($invites as $i)
        @php
          $raw = $i->assigned_classes ? json_decode($i->assigned_classes, true) : [];
          $entries = [];
          foreach ((array) $raw as $idx => $entry) {
            if (is_array($entry) && isset($entry['class_id'])) {
              $entries[] = [
                'name' => $classNamesById[$entry['class_id']] ?? '?',
                'subjects' => $entry['subjects'] ?? [],
                'isPrimary' => ! empty($entry['is_primary']),
              ];
            } elseif (is_string($entry)) {
              $entries[] = [
                'name' => $classNamesById[$entry] ?? '?',
                'subjects' => [],
                'isPrimary' => $idx === 0,
              ];
            }
          }
        @endphp
        @php $joinUrl = url('/join/'.$i->id); @endphp
        <x-card>
          <div class="flex items-start justify-between gap-3 flex-wrap">
            <div class="min-w-0 flex-1">
              <div class="font-serif text-sm text-[var(--color-ink)]">
                {{ $i->name }} <span class="text-[var(--color-ink-muted)]">{{ $i->email }}</span>
              </div>
              {{-- date_time, not short: the window is 48 hours, so a
                   bare date can't tell a principal whether the link has
                   minutes or a day left on it. --}}
              <div class="text-sm text-[var(--color-ink-subtle)] mt-0.5">
                {{ __('tch.invite.expires', ['date' => ec_date($i->expires_at, 'date_time')]) }}
              </div>
            </div>
            @if ($me->isPrincipal())
              <div class="shrink-0 flex items-center gap-2"
                   x-data="{
                     copied: false,
                     async copy() {
                       try {
                         await navigator.clipboard.writeText(@js($joinUrl));
                       } catch (e) {
                         // Clipboard API unavailable (insecure context, old
                         // browser, permissions). Surface the URL so the
                         // principal can long-press / select-all manually.
                         window.prompt(@js(__('tch.invite.copyFallbackPrompt')), @js($joinUrl));
                         return;
                       }
                       this.copied = true;
                       setTimeout(() => this.copied = false, 1800);
                     },
                   }">
                <button type="button" @click="copy()"
                        class="inline-flex items-center gap-1.5 text-sm font-medium px-2.5 py-1.5
                               rounded-[var(--radius-sm)]
                               text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]
                               transition-colors"
                        :class="copied && 'text-[var(--color-success)]'"
                        :aria-label="copied ? @js(__('tch.invite.copied')) : @js(__('tch.invite.copy'))">
                  <template x-if="! copied"><x-icon name="copy" class="w-4 h-4" /></template>
                  <template x-if="copied"><x-icon name="check" class="w-4 h-4" /></template>
                  <span x-text="copied ? @js(__('tch.invite.copied')) : @js(__('tch.invite.copy'))"></span>
                </button>
                <form method="POST" action="{{ route('settings.teachers.cancelInvite', $i->id) }}">
                  @csrf @method('DELETE')
                  <x-confirm
                    :title="__('confirm.cancelInvite.title')"
                    :message="__('confirm.cancelInvite.message', ['name' => $i->name])"
                    :confirmText="__('tch.invite.cancel')"
                    size="sm"
                  />
                </form>
              </div>
            @endif
          </div>
          @if (! empty($entries))
            <div class="mt-3 space-y-1.5">
              @foreach ($entries as $e)
                <div class="flex items-start gap-2 text-sm">
                  <x-badge :variant="$e['isPrimary'] ? 'accent' : 'neutral'">
                    {{ $e['name'] }}@if ($e['isPrimary']) ★ @endif
                  </x-badge>
                  @if (! empty($e['subjects']))
                    <div class="flex flex-wrap gap-1">
                      @foreach ($e['subjects'] as $s)
                        <span class="text-sm text-[var(--color-ink-muted)] bg-[var(--color-elevated)] px-1.5 py-0.5 rounded">{{ $s }}</span>
                      @endforeach
                    </div>
                  @else
                    <span class="text-sm text-[var(--color-ink-subtle)] italic">{{ __('tch.subjects.allByDefault') }}</span>
                  @endif
                </div>
              @endforeach
            </div>
          @endif
        </x-card>
      @endforeach
    </div>
  </section>
@endif

{{-- Invite dialog --}}
@php
  $autoOpenInvite = $errors->any() && session('inviteUrl') === null;
  // Initial editor state for the invite — every class unassigned.
  $inviteEditorState = [];
  foreach ($classes as $c) {
    $inviteEditorState[$c->id] = [
      'assigned'    => false,
      'isPrimary'   => false,
      'subjects'    => [],
      'allSubjects' => $schoolSubjectsByGrade[$c->grade_level ?? ''] ?? [],
    ];
  }
@endphp
<div x-data="{ open: {{ $autoOpenInvite ? 'true' : 'false' }} }" @open-invite.window="open = true">
  <div x-show="open" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/30 backdrop-blur-[2px]"
       x-transition.opacity style="display:none">
    <div @click.outside="open = false"
         class="bg-[var(--color-surface)] border border-[var(--color-border)] rounded-[var(--radius-lg)] shadow-[var(--shadow-lg)] w-full max-w-lg p-6 max-h-[90vh] overflow-y-auto">
      <h2 class="font-serif text-xl text-[var(--color-ink)] mb-1">{{ __('tch.invite.title') }}</h2>
      <p class="text-sm text-[var(--color-ink-muted)] mb-5">{{ __('tch.invite.desc') }}</p>

      @if ($errors->any())
        <div class="bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/30 text-[var(--color-danger)]
                    rounded-[var(--radius-md)] px-3.5 py-3 text-sm mb-4">
          <ul class="space-y-0.5">
            @foreach ($errors->all() as $e)<li>· {{ $e }}</li>@endforeach
          </ul>
        </div>
      @endif

      <form method="POST" action="{{ url('/settings/teachers/invite') }}" class="space-y-4"
            x-data='{ rows: @json($inviteEditorState) }'>
        @csrf
        <x-input name="name"  :label="__('tch.invite.name')" :value="old('name')" required />
        <x-input name="email" type="email" :label="__('auth.login.email')" :value="old('email')" required />

        @if ($classes->isNotEmpty())
          <div>
            <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('tch.invite.assignmentsLabel') }}</label>

            <div class="space-y-2">
              @foreach ($classes as $c)
                <div class="border border-[var(--color-border)] rounded-[var(--radius-md)] p-3">
                  <div class="flex items-center justify-between gap-3 flex-wrap mb-1">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                      <input type="checkbox" x-model="rows['{{ $c->id }}'].assigned" class="accent-[var(--color-accent)]">
                      <span class="font-serif text-sm text-[var(--color-ink)]">{{ $c->name }}</span>
                      @if ($c->grade_level)
                        <span class="text-sm text-[var(--color-ink-subtle)]">{{ __('common.gradeLabel', ['grade' => $c->grade_level]) }}</span>
                      @endif
                    </label>
                    <label class="inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)] cursor-pointer"
                           x-show="rows['{{ $c->id }}'].assigned">
                      <input type="checkbox"
                             value="1"
                             :name="`assignments[{{ $c->id }}][is_primary]`"
                             :disabled="!rows['{{ $c->id }}'].assigned"
                             x-model="rows['{{ $c->id }}'].isPrimary"
                             class="accent-[var(--color-accent)]">
                      {{ __('tch.primaryClass') }}
                    </label>
                  </div>

                  <div x-show="rows['{{ $c->id }}'].assigned" class="flex flex-wrap gap-1.5 mt-2">
                    <template x-if="rows['{{ $c->id }}'].allSubjects.length === 0">
                      <span class="text-sm text-[var(--color-ink-subtle)]">{{ __('tch.subjects.noneForGrade') }}</span>
                    </template>
                    <template x-for="s in rows['{{ $c->id }}'].allSubjects" :key="s">
                      <label class="inline-flex items-center gap-1.5 text-sm border border-[var(--color-border)]
                                    rounded-full px-3 py-2 cursor-pointer transition-colors"
                             :class="rows['{{ $c->id }}'].subjects.includes(s)
                                       ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] border-[var(--color-accent)]/40'
                                       : 'hover:bg-[var(--color-elevated)]'">
                        <input type="checkbox"
                               :value="s"
                               :name="`assignments[{{ $c->id }}][subjects][]`"
                               :disabled="!rows['{{ $c->id }}'].assigned"
                               :checked="rows['{{ $c->id }}'].subjects.includes(s)"
                               @change="
                                 if ($event.target.checked) rows['{{ $c->id }}'].subjects.push(s);
                                 else rows['{{ $c->id }}'].subjects = rows['{{ $c->id }}'].subjects.filter(x => x !== s);
                               "
                               class="accent-[var(--color-accent)]">
                        <span x-text="s"></span>
                      </label>
                    </template>
                    <span class="text-sm text-[var(--color-ink-subtle)] basis-full mt-1">{{ __('tch.subjects.allByDefault') }}</span>
                  </div>
                </div>
              @endforeach
            </div>
          </div>
        @endif

        <div class="flex justify-end gap-2 pt-2">
          <x-button type="button" variant="ghost" @click="open = false">{{ __('btn.cancel') }}</x-button>
          <x-button type="submit">{{ __('tch.invite.generate') }}</x-button>
        </div>
      </form>
    </div>
  </div>
</div>
</x-layouts.app>
