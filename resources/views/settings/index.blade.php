<x-layouts.app>
<x-slot:title>{{ __('set.title') }}</x-slot:title>

<header class="mb-8">
  <div class="font-sans text-xs text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.settings') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.title') }}</h1>
  <p class="font-sans text-sm text-[var(--color-ink-muted)] mt-2">
    {{ __('common.signedInAs') }}
    <span class="font-medium text-[var(--color-ink)]">{{ $me->name }}</span> · {{ __('role.'.($me->role ?? 'teacher')) }}
  </p>
</header>

@php
  // Settings index consolidated from 7 → 5 sections. Structure (grade
  // levels + sections) is now reachable from inside the Classes page;
  // Subjects from inside the School page. Their routes still resolve so
  // bookmarks and deep-links continue to work.
  $sections = [
    ['title' => __('set.section.teachers'),'desc' => __('set.section.teachers.desc'),'href' => 'settings.teachers','principalOnly' => true],
    ['title' => __('set.section.classes'), 'desc' => __('set.section.classes.desc'), 'href' => 'settings.classes', 'principalOnly' => true],
    ['title' => __('set.section.school'),  'desc' => __('set.section.school.desc'),  'href' => 'settings.school',  'principalOnly' => true],
    ['title' => __('set.section.billing'), 'desc' => __('set.section.billing.desc'), 'href' => 'settings.billing', 'principalOnly' => true],
    ['title' => __('set.section.account'), 'desc' => __('set.section.account.desc'), 'href' => 'settings.account', 'principalOnly' => false],
  ];
  $isPrincipal = $me->isPrincipal();
@endphp

<div class="space-y-3">
  @foreach ($sections as $s)
    @continue ($s['principalOnly'] && ! $isPrincipal)
    <a href="{{ route($s['href']) }}" class="block">
      <x-card class="hover:border-[var(--color-accent)] transition-colors cursor-pointer">
        <div class="flex items-center justify-between">
          <div>
            <div class="font-serif text-base text-[var(--color-ink)]">{{ $s['title'] }}</div>
            <div class="font-sans text-sm text-[var(--color-ink-muted)] mt-1">{{ $s['desc'] }}</div>
          </div>
          <span class="font-mono text-[var(--color-ink-subtle)]">→</span>
        </div>
      </x-card>
    </a>
  @endforeach
</div>
</x-layouts.app>
