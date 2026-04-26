{{-- Install-Temhirt prompt.

     Two paths because the platforms diverge:

       Android Chrome / Edge: fires `beforeinstallprompt`. We capture the
         event, show a small bottom-of-screen banner with an "Install"
         button. Tapping calls `prompt()` and the native install sheet
         opens. One tap, no thinking.

       iOS Safari: no install API, no banner. The user has to do the
         "Share → Add to Home Screen" dance manually. We show a single
         pill at first that opens a small sheet with three illustrated
         steps when tapped. We never show a fullscreen takeover.

     Dismissed (or already installed) → hidden for 14 days via localStorage
     so we don't nag anyone. Already-installed is detected via the standalone
     display-mode media query (`display-mode: standalone` is true once the
     PWA is launched from the home screen).
--}}
<div
  x-data="installPrompt()"
  x-init="init()"
  x-cloak
>
  {{-- ── Android / desktop Chromium banner ─────────────────────── --}}
  <div
    x-show="canPromptNative && !dismissed"
    x-transition.duration.300ms
    class="fixed bottom-0 inset-x-0 z-40 px-3 pb-3 pointer-events-none"
    style="display: none"
  >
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
        <div class="text-xs text-[var(--color-ink-muted)] mt-0.5">
          {{ __('pwa.install.subtitle') }}
        </div>
      </div>
      <button type="button" @click="installNative()"
              class="px-3 py-1.5 text-xs font-medium rounded-[var(--radius-sm)]
                     bg-[var(--color-accent)] text-white hover:opacity-90 transition-opacity shrink-0">
        {{ __('pwa.install.cta') }}
      </button>
      <button type="button" @click="dismiss()"
              aria-label="{{ __('btn.dismiss') }}"
              class="w-8 h-8 rounded-[var(--radius-sm)] text-[var(--color-ink-subtle)]
                     hover:bg-[var(--color-elevated)] flex items-center justify-center shrink-0">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
        </svg>
      </button>
    </div>
  </div>

  {{-- ── iOS pill that opens the steps sheet on tap ────────────── --}}
  <button type="button"
          x-show="isIos && !dismissed && !iosSheetOpen"
          x-transition.duration.300ms
          @click="iosSheetOpen = true"
          class="fixed bottom-3 right-3 z-40
                 inline-flex items-center gap-2 px-3 py-2 rounded-full
                 bg-[var(--color-accent)] text-white text-xs font-medium shadow-[var(--shadow-md)]
                 hover:opacity-90 transition-opacity"
          style="display: none">
    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
      <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>
    </svg>
    {{ __('pwa.install.iosPillCta') }}
  </button>

  {{-- ── iOS install steps sheet ───────────────────────────────── --}}
  <div
    x-show="isIos && iosSheetOpen"
    x-transition.opacity.duration.200ms
    @keydown.escape.window="iosSheetOpen = false"
    class="fixed inset-0 z-50 flex items-end justify-center"
    style="display: none">
    <div @click="iosSheetOpen = false"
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
          <p class="text-xs text-[var(--color-ink-muted)] mt-1">{{ __('pwa.install.iosSubtitle') }}</p>
        </div>
        <button type="button" @click="iosSheetOpen = false; dismiss()"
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
                      flex items-center justify-center text-xs font-semibold shrink-0">1</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep1') }}</div>
            <div class="mt-1 inline-flex items-center gap-1.5 text-xs text-[var(--color-ink-muted)]
                        bg-[var(--color-elevated)] border border-[var(--color-border)]
                        rounded-[var(--radius-sm)] px-2 py-1">
              {{-- iOS share icon --}}
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 12v7a2 2 0 002 2h12a2 2 0 002-2v-7M16 6l-4-4-4 4M12 2v13"/>
              </svg>
              <span>Share</span>
            </div>
          </div>
        </li>
        <li class="flex items-start gap-3">
          <div class="w-7 h-7 rounded-full bg-[var(--color-accent-soft)] text-[var(--color-accent-text)]
                      flex items-center justify-center text-xs font-semibold shrink-0">2</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep2') }}</div>
            <div class="mt-1 inline-flex items-center gap-1.5 text-xs text-[var(--color-ink-muted)]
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
                      flex items-center justify-center text-xs font-semibold shrink-0">3</div>
          <div class="flex-1 min-w-0 pt-0.5">
            <div class="text-sm text-[var(--color-ink)]">{{ __('pwa.install.iosStep3') }}</div>
          </div>
        </li>
      </ol>

      <button type="button" @click="iosSheetOpen = false; dismiss()"
              class="w-full py-2.5 text-sm font-medium rounded-[var(--radius-md)]
                     bg-[var(--color-accent)] text-white hover:opacity-90 transition-opacity">
        {{ __('pwa.install.iosGotIt') }}
      </button>
    </div>
  </div>
</div>

<script>
  function installPrompt() {
    return {
      // Native install API state.
      deferredPrompt: null,
      canPromptNative: false,

      // iOS state — no native API, sheet is opt-in.
      isIos: false,
      iosSheetOpen: false,

      dismissed: false,

      DISMISS_KEY: 'tmh-pwa-dismissed-until',
      DISMISS_DAYS: 14,

      init() {
        // If we're already running as an installed PWA, hide everything —
        // standalone display-mode is the canonical "the user already
        // installed me" signal across browsers.
        if (window.matchMedia('(display-mode: standalone)').matches
            || window.navigator.standalone === true) {
          this.dismissed = true;
          return;
        }

        // Honour an earlier "not now" tap for 14 days. We don't nag.
        const until = parseInt(localStorage.getItem(this.DISMISS_KEY) || '0', 10);
        if (until && Date.now() < until) {
          this.dismissed = true;
          return;
        }

        // Sniff iOS Safari (Chrome on iOS uses WebKit too — same path).
        this.isIos = /iPad|iPhone|iPod/.test(navigator.userAgent)
                  && !window.MSStream;

        // Capture the Chromium install event when it fires. Holding the
        // event lets us call .prompt() later in response to a real click,
        // which is the only context Chrome accepts.
        window.addEventListener('beforeinstallprompt', (e) => {
          e.preventDefault();
          this.deferredPrompt = e;
          this.canPromptNative = true;
        });

        // If install completes, hide the prompt for good.
        window.addEventListener('appinstalled', () => {
          this.canPromptNative = false;
          this.dismissed = true;
        });
      },

      async installNative() {
        if (!this.deferredPrompt) return;
        this.deferredPrompt.prompt();
        try {
          const { outcome } = await this.deferredPrompt.userChoice;
          if (outcome !== 'accepted') this.dismiss();
        } catch (_) { /* user closed sheet, treat as not-now */ }
        this.deferredPrompt = null;
        this.canPromptNative = false;
      },

      dismiss() {
        this.dismissed = true;
        localStorage.setItem(this.DISMISS_KEY,
          String(Date.now() + this.DISMISS_DAYS * 24 * 60 * 60 * 1000));
      },
    };
  }
</script>
