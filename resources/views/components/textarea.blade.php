@props([
  'label' => null,
  'name'  => '',
  'rows'  => 4,
  'value' => null,
  'placeholder' => '',
  'hint'  => null,
  'maxlength' => null,
  'required' => false,
])

<div>
  @if ($label)
    <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5" for="{{ $name }}">
      {{ $label }}
    </label>
  @endif
  <textarea
    id="{{ $name }}"
    name="{{ $name }}"
    rows="{{ $rows }}"
    placeholder="{{ $placeholder }}"
    @if ($maxlength) maxlength="{{ $maxlength }}" @endif
    @if ($required) required @endif
    {{ $attributes->class([
      'w-full bg-[var(--color-surface)] border border-[var(--color-border)]',
      'rounded-[var(--radius-md)] px-3 py-2.5 text-sm',
      'placeholder:text-[var(--color-ink-faint)]',
      'hover:border-[var(--color-ink-faint)]',
      'focus:border-[var(--color-accent)] focus:outline-none',
      'resize-vertical',
    ]) }}
  >{{ old($name, $value) }}</textarea>
  @if ($hint)
    <div class="text-xs text-[var(--color-ink-subtle)] mt-1">{{ $hint }}</div>
  @endif
  @error($name)
    <p class="mt-1 text-xs text-[var(--color-danger)]">{{ $message }}</p>
  @enderror
</div>
