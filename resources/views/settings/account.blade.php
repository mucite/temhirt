<x-layouts.app>
<x-slot:title>{{ __('set.section.account') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('settings') }}" class="hover:text-[var(--color-ink)]">{{ __('nav.settings') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('set.section.account') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('set.section.account') }}</h1>
</header>

<x-card padding="lg">
  <form method="POST" action="{{ route('settings.account') }}" class="space-y-4">
    @csrf
    @if ($me->isPrincipal())
      <x-input name="name"  :label="__('common.fullName')" :value="old('name', $me->name)" required />
      <x-input name="email" :label="__('auth.login.email')" type="email"
               :value="old('email', $me->email)"
               :hint="__('set.account.emailHint')"
               required />
      <x-input name="phone" :label="__('common.phone')"
               :value="old('phone', $me->phone)"
               :hint="__('set.account.phoneHint')"
               inputmode="tel" pattern="0\d{9}" maxlength="10"
               autocomplete="tel-national" required />
    @else
      {{-- Teachers can't self-edit their identity fields. Name, email,
           and phone are all shown read-only with a clear "ask the
           principal" line. Same blast radius as the school phone
           (also principal-only). --}}
      <div>
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('common.fullName') }}</label>
        <div class="text-sm text-[var(--color-ink)] py-2">{{ $me->name }}</div>
      </div>
      <div>
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('auth.login.email') }}</label>
        <div class="text-sm text-[var(--color-ink)] py-2">{{ $me->email }}</div>
      </div>
      <div>
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('common.phone') }}</label>
        <div class="text-sm text-[var(--color-ink)] py-2 font-mono">{{ $me->phone ?? '—' }}</div>
      </div>
      <div class="text-[11px] text-[var(--color-ink-subtle)]">{{ __('set.account.identityLocked') }}</div>
    @endif

    <div class="border-t border-[var(--color-border)] pt-4">
      <div class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] mb-3">{{ __('acct.changePassword') }}</div>
      {{-- No show/hide eye on the change-password flow. Login uses
           x-password (single field, the toggle helps a user verify
           before submit), but a change flow already has typed-twice
           verification via new + confirm — adding a toggle just
           introduces shoulder-surfing risk on shared screens. The
           server still gives clear errors on (current wrong) /
           (new == current) / (new ≠ confirm). --}}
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

    @if (session('error'))
      <div class="text-xs text-[var(--color-danger)] bg-[var(--color-danger-bg)] border border-[var(--color-danger)]/20 rounded-md px-3 py-2">{{ session('error') }}</div>
    @endif

    <div class="flex justify-end">
      <x-button type="submit">{{ __('btn.save') }}</x-button>
    </div>
  </form>
</x-card>
</x-layouts.app>
