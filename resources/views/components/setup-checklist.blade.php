@props([
  'flavor' => 'principal',   // 'principal' | 'teacher' — drives the subtitle tone
  'items'  => [],
])

{{--
  First-run setup checklist. Renders a card with a small progress strip
  and a list of step rows: ✓ for done, an empty circle for pending, with
  a CTA on the first pending row. Once every item is done, the controller
  returns [] and this component renders nothing — no "dismiss" state,
  no migration, no per-user flag.

  Two flavours:
    - principal: imperative ("complete these to start the school")
    - teacher:   orientation ("they tick off as you use them, try when
                 you need to") — feature tour, not a chore list.

  Items shape (each):
    [ 'key' => 'phone', 'title' => '…', 'desc' => '…',
      'route' => 'verify.phone', 'done' => bool,
      'state' => 'done'|'pending'|'todo'  (optional; derived from `done`),
      'cta'   => 'Fix details'             (optional; CTA label override) ]

  Three row states:
    - done    → green check + line-through title + "Done" badge
    - pending → clock + "Under review" badge, small View link, NOT
                eligible for the primary CTA. Used for things waiting on
                us (e.g. KYC review) so the principal sees the actual
                status instead of an empty checkbox they can't tick.
    - todo    → empty circle + title/desc; the first todo gets the
                primary "Start" button so attention has one home.
--}}
@if (! empty($items))
  @php
    // Normalise: derive a tri-state from `done` when an explicit `state`
    // isn't set. Keeps callers that only set `done` working unchanged.
    $items = collect($items)->map(function ($i) {
      $i['state'] ??= ($i['done'] ?? false) ? 'done' : 'todo';
      return $i;
    })->all();

    $total = count($items);
    $done  = collect($items)->where('state', 'done')->count();
    $pct   = $total > 0 ? (int) round(($done / $total) * 100) : 0;
    // Primary CTA goes on the first actionable todo. Pending rows are
    // skipped — the principal can't act on them and a big "Start" there
    // would just dump them on a "we're reviewing" page with nothing to do.
    $firstTodo = collect($items)->search(fn ($i) => $i['state'] === 'todo');
  @endphp

  <x-card padding="lg" class="mb-6">
    <div class="flex items-baseline justify-between gap-3 flex-wrap mb-1">
      <h2 class="font-serif text-lg text-[var(--color-ink)]">
        {{ __('dash.checklist.title') }}
      </h2>
      <div class="text-xs text-[var(--color-ink-muted)] tabular-nums">
        {{ __('dash.checklist.progress', ['done' => $done, 'total' => $total]) }}
      </div>
    </div>
    <p class="text-sm text-[var(--color-ink-muted)] mb-4">
      {{ __('dash.checklist.subtitle.' . ($flavor === 'teacher' ? 'teacher' : 'principal')) }}
    </p>

    <div class="h-1.5 rounded-full bg-[var(--color-elevated)] overflow-hidden mb-5">
      <div class="h-full rounded-full bg-[var(--color-accent)] transition-all"
           style="width: {{ $pct }}%;"></div>
    </div>

    <ol class="divide-y divide-[var(--color-border)]">
      @foreach ($items as $i => $item)
        @php
          $state = $item['state'];
          $isFirstTodo = ($state === 'todo' && $i === $firstTodo);
          $ctaLabel = $item['cta'] ?? __('dash.checklist.cta');
        @endphp
        <li class="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
          <div class="shrink-0 mt-0.5">
            @switch($state)
              @case('done')
                <span class="inline-flex items-center justify-center w-5 h-5 rounded-full
                             bg-[var(--color-success)] text-white">
                  <x-icon name="check" class="w-3.5 h-3.5" />
                </span>
                @break
              @case('pending')
                {{-- Clock + accent-soft fill: "we know about it, we're working
                     on it, no action needed from you." --}}
                <span class="inline-flex items-center justify-center w-5 h-5 rounded-full
                             bg-[var(--color-accent-soft)] text-[var(--color-accent)]">
                  <x-icon name="clock" class="w-3.5 h-3.5" />
                </span>
                @break
              @default
                <span class="inline-flex items-center justify-center w-5 h-5 rounded-full
                             border-2
                             {{ $isFirstTodo
                                ? 'border-[var(--color-accent)]'
                                : 'border-[var(--color-border)]' }}"
                      aria-hidden="true"></span>
            @endswitch
          </div>

          <div class="flex-1 min-w-0">
            <div class="text-sm font-medium
                        {{ $state === 'done'
                           ? 'text-[var(--color-ink-muted)] line-through decoration-[var(--color-ink-faint)]'
                           : 'text-[var(--color-ink)]' }}">
              {{ $item['title'] }}
            </div>
            @if ($state !== 'done')
              <div class="text-xs text-[var(--color-ink-muted)] mt-0.5 leading-relaxed">
                {{ $item['desc'] }}
              </div>
            @endif
          </div>

          <div class="shrink-0 self-center">
            @switch($state)
              @case('done')
                <span class="text-xs text-[var(--color-ink-subtle)]">
                  {{ __('dash.checklist.done') }}
                </span>
                @break
              @case('pending')
                <a href="{{ route($item['route']) }}"
                   class="text-xs font-medium text-[var(--color-accent)] hover:underline whitespace-nowrap">
                  {{ __('dash.checklist.underReview') }} →
                </a>
                @break
              @default
                @if ($isFirstTodo)
                  <x-button :href="route($item['route'])" size="sm">
                    {{ $ctaLabel }} →
                  </x-button>
                @else
                  <a href="{{ route($item['route']) }}"
                     class="text-xs font-medium text-[var(--color-accent)] hover:underline">
                    {{ $ctaLabel }} →
                  </a>
                @endif
            @endswitch
          </div>
        </li>
      @endforeach
    </ol>
  </x-card>
@endif
