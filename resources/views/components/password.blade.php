<?php /*
  Password input with a show/hide eye toggle. Drop-in replacement for
  <x-input type="password">. Same labelled-input shell + a button that
  flips the input's `type` between password and text. Built on Alpine
  so it's stateless to the server — no JS bundle changes, no event bus.

  Why a dedicated component (vs. just a flag on x-input):
    - The eye button is a chunk of markup with its own a11y wiring
      (aria-label, aria-pressed, focus ring) and we want it consistent
      across every password field — login, signup, reset, change,
      admin-create-school. A flag on the generic input would clutter
      that component for the 90% of inputs that aren't passwords.
    - Login (current-password) and change-password (new-password)
      need different `autocomplete` hints so browsers don't suggest
      the wrong saved password. Easier to expose as a prop here.
*/ ?>
@props([
  'label'        => null,
  'name'         => '',
  'hint'         => null,
  'required'     => false,
  'autocomplete' => null,           // current-password | new-password | off
  'minlength'    => null,
])

<div x-data="{ visible: false }">
  @if ($label)
    <label class="block text-sm font-medium text-[var(--color-ink)] mb-2" for="{{ $name }}">
      {{ $label }}
    </label>
  @endif

  <div class="relative">
    <input
      id="{{ $name }}"
      name="{{ $name }}"
      :type="visible ? 'text' : 'password'"
      @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
      @if ($required) required @endif
      @if ($minlength) minlength="{{ $minlength }}" @endif
      {{ $attributes->class([
        'w-full bg-[var(--color-surface)] border border-[var(--color-border)]',
        'rounded-[var(--radius-md)] pl-3.5 pr-12 py-3 text-sm',
        'placeholder:text-[var(--color-ink-faint)]',
        'hover:border-[var(--color-ink-faint)]',
        'focus:border-[var(--color-accent)] focus:outline-none',
      ]) }}
    >
    <button type="button"
            @click="visible = !visible"
            tabindex="-1"
            class="absolute right-1 top-1/2 -translate-y-1/2 w-11 h-11 flex items-center justify-center
                   text-[var(--color-ink-subtle)] hover:text-[var(--color-ink)]
                   focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/30
                   rounded transition-colors"
            :aria-label="visible ? '{{ __('common.hide') }}' : '{{ __('common.show') }}'"
            :aria-pressed="visible">
      <x-icon name="eye"     class="w-5 h-5" x-show="!visible" />
      <x-icon name="eye-off" class="w-5 h-5" x-show="visible"  x-cloak />
    </button>
  </div>

  @if ($hint)
    <div class="text-sm text-[var(--color-ink-subtle)] mt-1.5">{{ $hint }}</div>
  @endif
  @error($name)
    <p class="mt-1.5 text-sm font-medium text-[var(--color-danger)]">{{ $message }}</p>
  @enderror
</div>
