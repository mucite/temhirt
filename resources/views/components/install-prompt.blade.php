{{-- Install-Temhirt prompt + global Alpine store.

     Two surfaces here:
       1. The store (window-level, registered before Alpine.start()) holds
          `canPrompt`, `isIos`, `isInstalled`, plus actions. Anything in the
          app that needs to show / hide / trigger an install reads
          `$store.install.*` and gets reactive updates for free.
       2. A bottom-banner / iOS sheet rendered from the same store. The
          banner auto-shows once the install criteria fire; the sheet
          opens on demand from anywhere via `$store.install.show()`.

     UX rules:
       - Already-installed (display-mode: standalone, navigator.standalone)
         → store.isInstalled = true → all surfaces hide.
       - Dismissed → 14 days of silence in localStorage → all surfaces hide.
       - Manual button (sidebar, etc.) shows whenever installable AND not
         dismissed AND not already installed — explicit user action ignores
         the dismiss timer.
--}}

{{-- Auto-banner / iOS sheet, both reading the global store. --}}
<div x-data x-cloak>
  {{-- Android / desktop Chromium banner — auto-appears when Chrome fires
       beforeinstallprompt. Honors the dismiss cookie. --}}
  <div
    x-show="$store.install.canPrompt && !$store.install.dismissed && !$store.install.isInstalled"
    x-transition.duration.300ms
    class="fixed bottom-0 inset-x-0 z-40 px-3 pb-3 pointer-events-none"
    style="display: none">
    <div class="mx-auto max-w-md pointer-events-auto
                bg-[var(--color-surface)] border border-[var(--color-border)]
                rounded-[var(--radius-lg)] shadow-[var(--shadow-lg)] p-3
                flex items-center gap-3">
      <div class="w-10 h-10 rounded-[var(--radius-md)] bg-[#1F3F73] text-[#D4A24A]
                  flex items-center justify-center font-serif text-xl shrink-0">ት</div>
      <div class="flex-1 min-w-0">
        <div class="font-medium text-sm text-[var(--color-ink)] leading-tight">
          {{ __('pwa.install.title') }}
        </div>
        <div class="text-sm text-[var(--color-ink-muted)] mt-0.5">
          {{ __('pwa.install.subtitle') }}
        </div>
      </div>
      <button type="button" @click="$store.install.installNative()"
              class="px-4 py-2.5 text-sm font-medium rounded-[var(--radius-sm)]
                     bg-[var(--color-accent)] text-white hover:opacity-90 transition-opacity shrink-0">
        {{ __('pwa.install.cta') }}
      </button>
      <button type="button" @click="$store.install.dismiss()"
              aria-label="{{ __('btn.dismiss') }}"
              class="w-8 h-8 rounded-[var(--radius-sm)] text-[var(--color-ink-subtle)]
                     hover:bg-[var(--color-elevated)] flex items-center justify-center shrink-0">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
        </svg>
      </button>
    </div>
  </div>

  {{-- iOS install steps sheet — opened by the manual button, never auto. --}}
  <div
    x-show="$store.install.iosSheetOpen"
    x-transition.opacity.duration.200ms
    @keydown.escape.window="$store.install.iosSheetOpen = false"
    class="fixed inset-0 z-50 flex items-end justify-center"
    style="display: none">
    <div @click="$store.install.iosSheetOpen = false"
         class="absolute inset-0 bg-black/40 backdrop-blur-[2px]"></div>
    <div @click.stop
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="translate-y-full"
         x-transition:enter-end="translate-y-0"
         class="relative w-full max-w-md
                bg-[var(--color-surface)] border-t border-[var(--color-border)]
                rounded-t-[var(--radius-lg)] shadow-[var(--shadow-lg)] p-5">
      <div class="flex items-start gap-3 mb-4">
        <div class="w-12 h-12 rounded-[var(--radius-md)] bg-[#1F3F73] text-[#D4A24A]
                    flex items-center justify-center font-serif text-2xl shrink-0">ት</div>
        <div class="flex-1">
          <div class="font-serif text-lg text-[var(--color-ink)] leading-tight">
            {{ __('pwa.install.iosTitle') }}
          </div>
          <p class="text-sm text-[var(--color-ink-muted)] mt-1">{{ __('pwa.install.iosSubtitle') }}</p>
        </div>
        <button type="button" @click="$store.install.iosSheetOpen = false"
                aria-label="{{ __('btn.dismiss') }}"
                class="w-8 h-8 rounded-[var(--radius-sm)] text-[var(--color-ink-subtle)]
                       hover:bg-[var(--color-elevated)] flex items-center justify-center shrink-0">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
          </svg>
        </button>
      </div>

      <ol class="space-y-3 mb-5">
        <li class="flex items-start gap-3">
          <div class="w-7 h-7 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]
                      flex items-center justify-center text-sm font-semibold shrink-0">1</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep1') }}</div>
            <div class="mt-1 inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-2 py-1">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 12v7a2 2 0 002 2h12a2 2 0 002-2v-7M16 6l-4-4-4 4M12 2v13"/>
              </svg>
              <span>Share</span>
            </div>
          </div>
        </li>
        <li class="flex items-start gap-3">
          <div class="w-7 h-7 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]
                      flex items-center justify-center text-sm font-semibold shrink-0">2</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep2') }}</div>
            <div class="mt-1 inline-flex items-center gap-1.5 text-sm text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-2 py-1">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <rect x="4" y="4" width="16" height="16" rx="3"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v8M8 12h8"/>
              </svg>
              <span>Add to Home Screen</span>
            </div>
          </div>
        </li>
        <li class="flex items-start gap-3">
          <div class="w-7 h-7 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]
                      flex items-center justify-center text-sm font-semibold shrink-0">3</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep3') }}</div>
          </div>
        </li>
      </ol>

      <button type="button" @click="$store.install.iosSheetOpen = false"
              class="w-full py-2.5 text-sm font-medium rounded-[var(--radius-md)]
                     bg-[var(--color-accent)] text-white hover:opacity-90 transition-opacity">
        {{ __('pwa.install.iosGotIt') }}
      </button>
    </div>
  </div>
</div>

<script>
  // Register the store BEFORE Alpine starts so x-show / $store calls
  // never see an undefined store on first paint.
  document.addEventListener('alpine:init', () => {
    Alpine.store('install', {
      deferredPrompt: null,
      canPrompt: false,        // Chromium beforeinstallprompt fired
      isIos: false,            // iPhone/iPad Safari
      isInstalled: false,      // running as installed PWA already
      dismissed: false,        // 14-day cookie set by Dismiss button
      iosSheetOpen: false,     // the bottom sheet visibility

      DISMISS_KEY: 'tmh-pwa-dismissed-until',
      DISMISS_DAYS: 14,

      init() {
        if (window.matchMedia('(display-mode: standalone)').matches
            || window.navigator.standalone === true) {
          this.isInstalled = true;
          return;
        }
        const until = parseInt(localStorage.getItem(this.DISMISS_KEY) || '0', 10);
        if (until && Date.now() < until) this.dismissed = true;

        this.isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;

        window.addEventListener('beforeinstallprompt', (e) => {
          e.preventDefault();
          this.deferredPrompt = e;
          this.canPrompt = true;
        });
        window.addEventListener('appinstalled', () => {
          this.canPrompt = false;
          this.isInstalled = true;
        });
      },

      // Public: triggered by manual buttons. Routes to native or iOS.
      show() {
        if (this.isInstalled) return;
        if (this.canPrompt) { this.installNative(); return; }
        if (this.isIos)     { this.iosSheetOpen = true; return; }
        // Desktop browsers Chrome hasn't deemed installable yet:
        // surface a hint pointing them at the address-bar install icon.
        // Falls back to the iOS sheet copy as a generic "how to install".
        this.iosSheetOpen = true;
      },

      // Whether ANY surface should expose an install affordance now.
      get installable() {
        if (this.isInstalled) return false;
        return this.canPrompt || this.isIos;
      },

      async installNative() {
        if (!this.deferredPrompt) return;
        this.deferredPrompt.prompt();
        try {
          const { outcome } = await this.deferredPrompt.userChoice;
          if (outcome !== 'accepted') this.dismiss();
        } catch (_) { /* user closed sheet */ }
        this.deferredPrompt = null;
        this.canPrompt = false;
      },

      dismiss() {
        this.dismissed = true;
        localStorage.setItem(this.DISMISS_KEY,
          String(Date.now() + this.DISMISS_DAYS * 24 * 60 * 60 * 1000));
      },
    });

    // Run init once Alpine boots so display-mode + UA sniff happen on
    // the first paint, before any x-show evaluates.
    Alpine.store('install').init();
  });
</script>
