<x-layouts.app inline-errors>
<x-slot:title>{{ __('admin.account.title') }}</x-slot:title>

<header class="mb-6">
  <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-2">{{ __('admin.label') }}</div>
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.account.title') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('admin.account.subtitle') }}</p>
</header>

@if (session('error'))
  <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
    <div class="text-sm text-[var(--color-danger)]">{{ session('error') }}</div>
  </x-card>
@endif
@if (session('toast'))
  <x-card class="mb-4 border-[var(--color-success)]/30 bg-[var(--color-success-bg)]">
    <div class="text-sm text-[var(--color-success)]">{{ session('toast') }}</div>
  </x-card>
@endif

<x-card padding="lg" class="mb-4">
  <form method="POST" action="{{ route('admin.account.update') }}" class="space-y-4">
    @csrf
    <x-input name="name" :label="__('common.fullName')" :value="old('name', $me->name)" required />

    {{-- Email is read-only — see controller comment for why. --}}
    <div>
      <label class="block text-sm font-medium text-[var(--color-ink)] mb-2">{{ __('auth.login.email') }}</label>
      <div class="text-sm text-[var(--color-ink)] py-2">{{ $me->email }}</div>
      <div class="text-sm text-[var(--color-ink-subtle)] mt-0.5">{{ __('admin.account.emailLocked') }}</div>
    </div>

    <div class="border-t border-[var(--color-border)] pt-4">
      <div class="text-sm uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('acct.changePassword') }}</div>
      {{-- No show/hide eye in a change-password flow: typed-twice (new + confirm)
           already verifies typing, and the toggle adds shoulder-surfing risk on
           shared screens. The server returns clear errors on wrong-current /
           same-as-current / mismatched-confirm. --}}
      <div class="space-y-3">
        <x-input type="password" name="current_password" :label="__('auth.login.password')"
                 autocomplete="current-password" />
        <x-input type="password" name="new_password" :label="__('auth.reset.newPassword')"
                 autocomplete="new-password" minlength="8"
                 :hint="__('auth.signup.passwordHint')" />
        <x-input type="password" name="new_password_confirmation" :label="__('auth.reset.confirm')"
                 autocomplete="new-password" minlength="8" />
      </div>
    </div>

    <div class="flex justify-end">
      <x-button type="submit">{{ __('btn.save') }}</x-button>
    </div>
  </form>
</x-card>

{{-- Security shortcut --}}
<x-card padding="lg">
  <div class="flex items-center justify-between gap-3 flex-wrap">
    <div class="min-w-0">
      <div class="font-serif text-base text-[var(--color-ink)]">{{ __('admin.account.tfaTitle') }}</div>
      <div class="text-sm text-[var(--color-ink-muted)] mt-1">
        @if ($me->hasTotpEnabled())
          <span class="text-[var(--color-success)]">●</span> {{ __('admin.account.tfaOn') }}
        @else
          <span class="text-[var(--color-warning)]">●</span> {{ __('admin.account.tfaOff') }}
        @endif
      </div>
    </div>
    <x-button variant="secondary" :href="route('admin.security')">
      {{ $me->hasTotpEnabled() ? __('admin.account.tfaManage') : __('admin.account.tfaSetup') }}
    </x-button>
  </div>
</x-card>
</x-layouts.app>
