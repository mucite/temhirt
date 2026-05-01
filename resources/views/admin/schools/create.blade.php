<x-layouts.app>
<x-slot:title>{{ __('admin.schools.createTitle') }}</x-slot:title>

<div class="flex items-center gap-2 text-sm text-[var(--color-ink-subtle)] mb-4">
  <a href="{{ route('admin.schools') }}" class="hover:text-[var(--color-ink)]">{{ __('admin.schools.title') }}</a>
  <span>/</span>
  <span class="text-[var(--color-ink)]">{{ __('admin.schools.createTitle') }}</span>
</div>

<header class="mb-6">
  <h1 class="font-serif text-3xl text-[var(--color-ink)]">{{ __('admin.schools.createTitle') }}</h1>
  <p class="text-sm text-[var(--color-ink-muted)] mt-2">{{ __('admin.schools.createSubtitle') }}</p>
</header>

@if ($errors->any())
  <x-card class="mb-4 border-[var(--color-danger)]/30 bg-[var(--color-danger-bg)]">
    <ul class="text-sm text-[var(--color-danger)] space-y-0.5">
      @foreach ($errors->all() as $e)<li>· {{ $e }}</li>@endforeach
    </ul>
  </x-card>
@endif

<x-card padding="lg">
  <form method="POST" action="{{ route('admin.schools.store') }}" class="space-y-4"
        x-data="{ region: @js(old('region', '')), regionOpen: false, submitting: false }"
        @submit="submitting = true">
    @csrf

    <div class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)]">{{ __('auth.signup.section.school') }}</div>
    <x-input name="school_name"    :label="__('auth.signup.schoolName')"    placeholder="Bole Primary School" :value="old('school_name')" required />
    <x-input name="school_phone"   :label="__('auth.signup.schoolPhone')"   placeholder="0911000111" :value="old('school_phone')"
             inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
             :hint="__('common.phoneHint')" required />
    <x-input name="license_number" :label="__('auth.signup.licenseNumber')" :value="old('license_number')" required />

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
      @php
        $regionLabels = collect(\App\Http\Controllers\AuthController::REGIONS)
          ->mapWithKeys(fn ($r) => [$r => __($r)])->all();
      @endphp
      <div class="relative" @click.outside="regionOpen = false">
        <label class="block text-xs font-medium text-[var(--color-ink-muted)] mb-1.5">{{ __('auth.signup.region') }}</label>
        <input type="hidden" name="region" :value="region">
        <button type="button" @click="regionOpen = !regionOpen"
                x-data="{ labels: @js($regionLabels) }"
                class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                       rounded-[var(--radius-md)] px-3 h-9 text-sm hover:border-[var(--color-ink-faint)]
                       focus:border-[var(--color-accent)] focus:outline-none transition-colors">
          <span class="truncate"
                :class="region ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-faint)]'"
                x-text="region ? labels[region] : '{{ __('common.choose') }}'"></span>
          <svg class="w-4 h-4 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="regionOpen && 'rotate-180'"
               fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
          </svg>
        </button>
        <div x-show="regionOpen" x-transition.scale.origin.top
             class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                    rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
             style="display: none">
          @foreach (\App\Http\Controllers\AuthController::REGIONS as $r)
            <button type="button"
                    @click="region = '{{ $r }}'; regionOpen = false"
                    :class="region === '{{ $r }}' ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                    class="w-full text-left py-2 px-2.5 rounded-[var(--radius-sm)] text-sm">
              <span :class="region === '{{ $r }}' ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'">{{ __($r) }}</span>
            </button>
          @endforeach
        </div>
      </div>
      <x-city-field :value="old('city', '')" />
    </div>

    {{-- Street-level: kebele / building / landmark. Same hint as signup. --}}
    <x-input name="address" :label="__('set.school.address')"
             :hint="__('set.school.kyc.address.hint')"
             :value="old('address')" />

    <div class="text-xs uppercase tracking-wider text-[var(--color-ink-subtle)] pt-2">{{ __('auth.signup.section.principal') }}</div>
    <x-input name="principal_name"  :label="__('auth.signup.principalName')"  :value="old('principal_name')" required />
    <x-input name="principal_phone" :label="__('auth.signup.principalPhone')" :value="old('principal_phone')"
             inputmode="tel" pattern="0\d{9}" maxlength="10" autocomplete="tel-national"
             :hint="__('common.phoneHint')" required />
    <x-input name="email" type="email" :label="__('auth.login.email')" :value="old('email')" required />
    <x-password name="password" :label="__('auth.login.password')"
                autocomplete="new-password" minlength="8"
                :hint="__('auth.signup.passwordHint')" required />

    <div class="text-xs text-[var(--color-ink-subtle)] bg-[var(--color-elevated)] rounded-md px-3 py-2">
      {{ __('admin.schools.createNote') }}
    </div>

    <div class="flex justify-end gap-2 pt-2">
      <x-button variant="secondary" :href="route('admin.schools')">{{ __('btn.cancel') }}</x-button>
      <x-button type="submit" loading :loadingLabel="__('admin.schools.create.submitting')">
        {{ __('admin.schools.createBtn') }}
      </x-button>
    </div>
  </form>
</x-card>
</x-layouts.app>
