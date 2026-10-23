@props([
  // Initial value (from old() or model). Optional.
  'value' => '',
  // Name of the Alpine variable in the enclosing x-data scope that
  // holds the currently-selected region (English value, e.g.
  // 'Addis Ababa'). Default 'region' matches the convention used by
  // signup / admin-create / kyc-resubmit forms.
  'regionState' => 'region',
])

@php
  use App\Http\Controllers\AuthController;

  $addisSubs = AuthController::ADDIS_SUBCITIES;
  $direSubs  = AuthController::DIRE_DAWA_SUBCITIES;

  // en value → localised label, used in both modes (so the dropdown
  // shows "ቦሌ" in Amharic UI but the form still POSTs "Bole").
  $labels = collect(array_merge($addisSubs, $direSubs))
    ->mapWithKeys(fn ($s) => [$s => __('common.subcity.'.$s)])
    ->all();
@endphp

{{--
  City / sub-city field. Renders:
    - Free-text input  → for regions that are NOT chartered cities
    - Dropdown         → when region is "Addis Ababa" (11 sub-cities)
                         or "Dire Dawa" (urban / rural)
  Switches live as the user changes the region picker. If the typed
  free-text value is no longer valid in the new mode, it's cleared so
  the form can't POST a stale "Bole" against an Oromia region.
--}}
<div x-data="{
  city: @js($value),
  cityOpen: false,
  addisSubs: @js($addisSubs),
  direSubs: @js($direSubs),
  labels: @js($labels),
  get useDropdown() { return ['Addis Ababa', 'Dire Dawa'].includes({{ $regionState }}); },
  get currentOptions() {
    if ({{ $regionState }} === 'Addis Ababa') return this.addisSubs;
    if ({{ $regionState }} === 'Dire Dawa')   return this.direSubs;
    return [];
  },
}"
x-init="
  $watch('{{ $regionState }}', () => {
    // Region changed — drop any stale value that no longer fits the mode.
    if (city && useDropdown && !currentOptions.includes(city)) city = '';
  });
">
  <input type="hidden" name="city" :value="city">

  <label class="block text-sm font-medium text-[var(--color-ink)] mb-2"
         x-text="useDropdown ? @js(__('auth.signup.subCity')) : @js(__('auth.signup.city'))"></label>

  {{-- Free-text mode --}}
  <template x-if="!useDropdown">
    <input type="text" :value="city" @input="city = $event.target.value"
           maxlength="64" required
           class="w-full bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] px-3.5 h-12 text-sm text-[var(--color-ink)]
                  placeholder:text-[var(--color-ink-faint)]
                  hover:border-[var(--color-ink-faint)]
                  focus:border-[var(--color-accent)] focus:outline-none transition-colors"
           :placeholder="@js(__('auth.signup.cityPlaceholder'))">
  </template>

  {{-- Dropdown mode (Addis Ababa / Dire Dawa) --}}
  <template x-if="useDropdown">
    <div class="relative" @click.outside="cityOpen = false">
      <button type="button" @click="cityOpen = !cityOpen"
              class="w-full flex items-center justify-between gap-2 bg-[var(--color-surface)] border border-[var(--color-border)]
                     rounded-[var(--radius-md)] px-3.5 h-12 text-sm hover:border-[var(--color-ink-faint)]
                     focus:border-[var(--color-accent)] focus:outline-none transition-colors">
        <span class="truncate"
              :class="city ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-faint)]'"
              x-text="city ? labels[city] : @js(__('common.choose'))"></span>
        <svg class="w-5 h-5 text-[var(--color-ink-faint)] transition-transform shrink-0" :class="cityOpen && 'rotate-180'"
             fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      <div x-show="cityOpen" x-transition.scale.origin.top
           class="absolute z-30 left-0 right-0 mt-1 bg-[var(--color-surface)] border border-[var(--color-border)]
                  rounded-[var(--radius-md)] shadow-[var(--shadow-md)] p-1 max-h-[280px] overflow-y-auto"
           style="display: none">
        <template x-for="opt in currentOptions" :key="opt">
          <button type="button"
                  @click="city = opt; cityOpen = false"
                  :class="city === opt ? 'bg-[var(--color-accent-soft)]' : 'hover:bg-[var(--color-elevated)]'"
                  class="w-full flex items-center gap-2 py-3 px-3 rounded-[var(--radius-sm)] text-left">
            <span class="font-serif text-sm flex-1 truncate"
                  :class="city === opt ? 'text-[var(--color-accent-text)]' : 'text-[var(--color-ink)]'"
                  x-text="labels[opt]"></span>
            {{-- Check icon on the selected row — matches the region picker.
                 svg inline (rather than <x-icon>) because <template x-for>
                 child must be a single root element, and x-if inside the
                 for sometimes confuses Alpine's keyed reconciliation. --}}
            <svg x-show="city === opt"
                 class="w-5 h-5 text-[var(--color-accent-text)] shrink-0"
                 fill="none" stroke="currentColor" viewBox="0 0 24 24"
                 stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M5 12l5 5L20 7"/>
            </svg>
          </button>
        </template>
      </div>
    </div>
  </template>
</div>
