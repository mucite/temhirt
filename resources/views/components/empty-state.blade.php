@props([
  'icon'  => null,
  'title' => '',
  'description' => null,
])

<div class="text-center py-10">
  @if ($icon)
    <div class="inline-flex w-12 h-12 rounded-full bg-[var(--color-border-soft)] text-[var(--color-ink-faint)] items-center justify-center mb-3">
      <x-icon :name="$icon" class="w-6 h-6" />
    </div>
  @endif
  <div class="font-serif text-base text-[var(--color-ink)] mb-1">{{ $title }}</div>
  @if ($description)
    <p class="text-sm text-[var(--color-ink-muted)] max-w-xs mx-auto">{{ $description }}</p>
  @endif
  @if (isset($action))
    <div class="mt-4">{{ $action }}</div>
  @endif
</div>
