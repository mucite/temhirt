<x-layouts.app>
<x-slot:title>{{ __('ann.list.title') }}</x-slot:title>

<header class="mb-6 flex items-start justify-between gap-4 flex-wrap">
  <div>
    <div class="text-xs text-[var(--color-ink-subtle)] uppercase tracking-wider mb-2">{{ __('nav.announcements') }}</div>
    <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('ann.list.title') }}</h1>
    <p class="text-sm text-[var(--color-ink-muted)] mt-2">
      {{ __('ann.list.count', ['count' => $items->total()]) }}
    </p>
  </div>
  <x-button :href="route('announcements.create')">
    <x-icon name="plus" class="w-4 h-4" /> {{ __('ann.new') }}
  </x-button>
</header>

@if ($items->isEmpty())
  <x-card padding="lg">
    <div class="text-center py-6">
      <x-icon name="megaphone" class="w-8 h-8 mx-auto text-[var(--color-ink-faint)] mb-3" />
      <div class="font-serif text-base text-[var(--color-ink)] mb-2">{{ __('ann.list.empty.title') }}</div>
      <p class="text-sm text-[var(--color-ink-muted)] mb-4">{{ __('ann.list.empty.desc') }}</p>
      <x-button :href="route('announcements.create')">{{ __('ann.new') }}</x-button>
    </div>
  </x-card>
@else
  <div class="space-y-2">
    @foreach ($items as $a)
      <x-card>
        <div class="flex items-start justify-between gap-3 mb-1">
          <div class="font-serif text-base text-[var(--color-ink)]">{{ $a->title }}</div>
          <x-badge>{{ __("ann.type.{$a->type}") }}</x-badge>
        </div>
        <div class="text-sm text-[var(--color-ink-muted)] whitespace-pre-line">{{ $a->body }}</div>
        <div class="flex items-center gap-3 mt-3 text-xs text-[var(--color-ink-subtle)]">
          <x-badge variant="success">{{ __('ann.list.notified', ['count' => $a->sent_count]) }}</x-badge>
          <span>{{ ec_date($a->sent_at ?? $a->created_at, 'date_time') }}</span>
        </div>
      </x-card>
    @endforeach
  </div>

  @if ($items->hasPages())
    <div class="mt-6">
      {{ $items->links() }}
    </div>
  @endif
@endif
</x-layouts.app>
