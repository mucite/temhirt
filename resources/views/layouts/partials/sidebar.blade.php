{{--
  Sidebar partial — used by both the desktop and mobile drawers.
  Reads:
    $me               (App\Models\User)  injected by ShareAppData middleware
    $availableClasses (Collection)       classes the user can switch to
    $activeClass      (?Class)           currently scoped class
    $uiLang           ('am'|'en')        active UI language
--}}

@php
  // Admin staff (super-admin + sales) get a totally different nav — they
  // don't operate inside a single school, they operate the platform.
  // Hide the class context block and show only admin-relevant entries.
  // Without this, sales falls into the principal nav and every link
  // bounces back to /admin via AuthSchool — looks like the menu items
  // "go nowhere".
  $isAdminStaff = method_exists($me, 'isAdminStaff') ? $me->isAdminStaff() : in_array($me->role ?? null, ['super_admin', 'sales'], true);
  $nav = $isAdminStaff ? [
    ['route' => 'admin.dashboard', 'key' => 'admin.nav.dashboard', 'icon' => 'grid'],
    ['route' => 'admin.schools',   'key' => 'admin.nav.schools',   'icon' => 'users'],
    ['route' => 'admin.account',   'key' => 'admin.nav.account',   'icon' => 'user'],
  ] : [
    ['route' => 'dashboard',      'key' => 'nav.overview',      'icon' => 'grid'],
    ['route' => 'attendance',     'key' => 'nav.attendance',    'icon' => 'check'],
    ['route' => 'grades',         'key' => 'nav.grades',        'icon' => 'award'],
    ['route' => 'announcements',  'key' => 'nav.announcements', 'icon' => 'megaphone'],
    ['route' => 'students',       'key' => 'nav.students',      'icon' => 'users'],
    ['route' => 'sms-log',        'key' => 'nav.smsLog',        'icon' => 'message'],
    ['route' => 'settings',       'key' => 'nav.settings',      'icon' => 'settings'],
  ];
@endphp

{{-- Brand --}}
<div class="px-6 pt-6 pb-5 border-b border-[var(--color-border)]">
  <div class="flex items-center gap-2.5">
    <div class="w-8 h-8 rounded-[var(--radius-sm)] flex items-center justify-center
                font-serif text-lg text-white"
         style="background: var(--color-accent)">
      <span style="color: var(--color-brand-gold)">ት</span>
    </div>
    <x-brand class="font-serif text-lg leading-none text-[var(--color-ink)]" />
  </div>
</div>

{{-- Class context — hidden for admin staff (super-admin + sales). Neither
     belongs to a school, so the class switcher is meaningless. --}}
@if (! $isAdminStaff)
<div class="px-6 py-4 border-b border-[var(--color-border)]">
  <div class="text-[10px] text-[var(--color-ink-subtle)] uppercase tracking-wider mb-1.5">
    {{ in_array($me->role ?? null, ['principal', 'admin'])
        ? __('shell.viewingClass')
        : __('shell.yourClass') }}
  </div>

  @php $canManage = in_array($me->role ?? null, ['principal', 'admin']); @endphp

  <div x-data="{ open: false }" class="relative">
    <button
      type="button"
      @click="open = !open"
      class="w-full flex items-center justify-between gap-2 -mx-2 px-2 py-1.5
             rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)] transition-colors"
    >
      <div class="min-w-0 flex-1 text-left">
        <div class="font-serif text-base text-[var(--color-ink)] leading-tight truncate">
          {{ $activeClass->name ?? '—' }}
        </div>
        @if ($activeClass?->grade_level)
          <div class="text-[11px] text-[var(--color-ink-subtle)] mt-0.5">
            {{ __('common.gradeLabel', ['grade' => $activeClass->grade_level]) }} · {{ $activeClass->student_count ?? 0 }}
          </div>
        @endif
      </div>
      <svg class="w-3.5 h-3.5 text-[var(--color-ink-faint)] transition-transform" :class="open && 'rotate-180'"
           fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
        <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
      </svg>
    </button>

    <div
      x-show="open"
      x-transition.scale.origin.top
      @click.outside="open = false"
      class="absolute z-30 left-0 right-0 mt-1
             bg-[var(--color-surface)] border border-[var(--color-border)]
             rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[320px] overflow-y-auto"
      style="display: none"
    >
      <div class="text-[10px] uppercase tracking-wider text-[var(--color-ink-subtle)] px-2.5 py-1.5">
        {{ __('shell.switchClass') }}
      </div>

      @forelse ($availableClasses ?? [] as $c)
        <form action="{{ route('class.set') }}" method="POST">
          @csrf
          <input type="hidden" name="class_id" value="{{ $c->id }}">
          <button type="submit" class="w-full flex items-start gap-2 py-2 px-2.5 rounded-[var(--radius-sm)]
                                       {{ $c->id === ($activeClass?->id ?? null) ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]' }}">
            <div class="min-w-0 flex-1 text-left">
              <div class="font-serif text-sm leading-tight truncate
                          {{ $c->id === ($activeClass?->id ?? null) ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]' }}">
                {{ $c->name }}
              </div>
              <div class="text-[11px] text-[var(--color-ink-subtle)] mt-0.5">
                @if ($c->grade_level){{ __('common.gradeLabel', ['grade' => $c->grade_level]) }} · @endif {{ __('stu.list.studentsCount', ['count' => $c->student_count ?? 0]) }}
              </div>
            </div>
            @if ($c->id === ($activeClass?->id ?? null))
              <x-icon name="check" class="w-4 h-4 text-[var(--color-accent)] shrink-0 mt-0.5" />
            @endif
          </button>
        </form>
      @empty
        <div class="px-2.5 py-2 text-xs text-[var(--color-ink-muted)]">
          {{ __('shell.noClasses') }}
        </div>
      @endforelse

      @if ($canManage)
        <div class="border-t border-[var(--color-border)] my-1"></div>
        <a href="{{ route('settings.classes') }}"
           class="flex items-center gap-2 px-2.5 py-2 text-sm rounded-[var(--radius-sm)]
                  text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]">
          <x-icon name="settings" class="w-4 h-4" />
          {{ __('shell.manageClasses') }}
        </a>
      @endif
    </div>
  </div>

  <div class="text-xs text-[var(--color-ink-muted)] mt-1 truncate">{{ $me->school->name ?? '' }}</div>
</div>
@else
{{-- Admin staff: just a brand-of-platform line in place of the class switcher --}}
<div class="px-6 py-4 border-b border-[var(--color-border)]">
  <div class="text-[10px] text-[var(--color-ink-subtle)] uppercase tracking-wider mb-1">{{ __('admin.label') }}</div>
  <div class="font-serif text-sm text-[var(--color-ink)] truncate">{{ $me->name }}</div>
</div>
@endif

{{-- Nav --}}
<nav class="flex-1 p-2 overflow-y-auto">
  @foreach ($nav as $item)
    @php $active = request()->routeIs($item['route'] . '*'); @endphp
    <a href="{{ route($item['route']) }}"
       class="flex items-center gap-3 px-3 py-2 rounded-[var(--radius-md)] mb-0.5 text-sm transition-all
              {{ $active
                  ? 'bg-[var(--color-accent-soft)] text-[var(--color-accent-text)] font-medium'
                  : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-elevated)] hover:text-[var(--color-ink)]' }}">
      <x-icon :name="$item['icon']" class="w-4 h-4 shrink-0" />
      <span class="flex-1 truncate">{{ __($item['key']) }}</span>
    </a>
  @endforeach
</nav>

{{-- User menu — clickable pill opens the dropdown for account / security
     / language / theme. Sign-out lives BELOW outside the Alpine block
     so it's always reachable even if JS fails to load. --}}
<div class="p-3 border-t border-[var(--color-border)]" x-data="{ open: false }">
  <button
    @click="open = !open"
    class="w-full flex items-center gap-3 px-2 py-1.5 rounded-[var(--radius-md)]
           hover:bg-[var(--color-elevated)] transition-colors"
  >
    <x-avatar :name="$me->name ?? ''" :size="32" />
    <div class="flex-1 min-w-0 text-left">
      <div class="text-sm text-[var(--color-ink)] truncate">{{ $me->name ?? '' }}</div>
      <div class="text-xs text-[var(--color-ink-subtle)]">{{ __('role.'.($me->role ?? 'teacher')) }}</div>
    </div>
    <svg class="w-3.5 h-3.5 text-[var(--color-ink-faint)]" fill="none" stroke="currentColor"
         viewBox="0 0 24 24" stroke-width="1.8">
      <path stroke-linecap="round" stroke-linejoin="round" d="M8 9l4-4 4 4m0 6l-4 4-4-4"/>
    </svg>
  </button>

  <div
    x-show="open"
    x-transition.scale.origin.bottom
    @click.outside="open = false"
    class="mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
           rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1"
    style="display: none"
  >
    {{-- Admin staff (super-admin + sales): dropdown points to /admin/account
         (the only place they manage their own profile + 2FA). Tenant
         /settings routes are bounced by AuthSchool — pointing at them
         looked "disabled". Regular users keep the existing Account +
         Settings links. --}}
    @if ($isAdminStaff)
      <a href="{{ route('admin.account') }}" class="flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
        <x-icon name="user" class="w-4 h-4" /> {{ __('menu.account') }}
      </a>
      <a href="{{ route('admin.security') }}" class="flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
        <x-icon name="settings" class="w-4 h-4" /> {{ __('menu.security') }}
      </a>
    @else
      <a href="{{ route('settings.account') }}" class="flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
        <x-icon name="user" class="w-4 h-4" /> {{ __('menu.account') }}
      </a>
      <a href="{{ route('settings') }}" class="flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
        <x-icon name="settings" class="w-4 h-4" /> {{ __('menu.settings') }}
      </a>
    @endif
    <div class="border-t border-[var(--color-border)] my-1"></div>

    {{-- Language toggle --}}
    <form action="{{ route('lang.set') }}" method="POST">
      @csrf
      <input type="hidden" name="lang" value="{{ $uiLang === 'am' ? 'en' : 'am' }}">
      <button type="submit" class="w-full flex items-center justify-between gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]">
        <span class="flex items-center gap-2">
          <x-icon name="languages" class="w-4 h-4" /> {{ __('menu.language') }}
        </span>
        <span class="text-xs text-[var(--color-ink-subtle)]">
          {{ $uiLang === 'am' ? 'English' : 'አማርኛ' }}
        </span>
      </button>
    </form>

    {{-- Theme toggle --}}
    <button
      type="button"
      @click="
        const cur = localStorage.getItem('tmh-theme') ?? 'system';
        const next = cur === 'light' ? 'dark' : cur === 'dark' ? 'system' : 'light';
        window.tmhSetTheme(next);
      "
      class="w-full flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-elevated)]"
    >
      <x-icon name="sun" class="w-4 h-4" /> {{ __('menu.theme') }}
    </button>

    {{-- Install-as-app button. Reads the global Alpine store registered
         by <x-install-prompt /> in the layout. Visible across mobile,
         tablet, and desktop whenever the browser tells us the PWA is
         installable; hidden once already installed. Clicking dispatches
         the platform-correct flow (native prompt on Chromium, the
         3-step sheet on iOS). --}}
    <button type="button" x-show="$store.install && $store.install.installable"
            @click="$store.install.show()"
            class="w-full flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)]
                   hover:bg-[var(--color-elevated)] text-[var(--color-accent)]"
            style="display: none">
      <x-icon name="plus" class="w-4 h-4" /> {{ __('pwa.install.cta') }}
    </button>

    <div class="border-t border-[var(--color-border)] my-1"></div>
    <form action="{{ route('logout') }}" method="POST">
      @csrf
      <button type="submit" class="w-full flex items-center gap-2 px-2.5 py-1.5 text-sm rounded-[var(--radius-sm)] hover:bg-[var(--color-danger-bg)] text-[var(--color-danger)]">
        <x-icon name="logout" class="w-4 h-4" /> {{ __('menu.signOut') }}
      </button>
    </form>
  </div>
</div>
