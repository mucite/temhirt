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
      'route' => 'verify.phone', 'done' => bool ]
--}}
@if (! empty($items))
  @php
    $total = count($items);
    $done  = collect($items)->where('done', true)->count();
    $pct   = $total > 0 ? (int) round(($done / $total) * 100) : 0;
    $firstPending = collect($items)->search(fn ($i) => ! $i['done']);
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
        @php $isFirstPending = ($i === $firstPending); @endphp
        <li class="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
          <div class="shrink-0 mt-0.5">
            @if ($item['done'])
              <span class="inline-flex items-center justify-center w-5 h-5 rounded-full
                           bg-[var(--color-success)] text-white">
                <x-icon name="check" class="w-3.5 h-3.5" />
              </span>
            @else
              <span class="inline-flex items-center justify-center w-5 h-5 rounded-full
                           border-2
                           {{ $isFirstPending
                              ? 'border-[var(--color-accent)]'
                              : 'border-[var(--color-border)]' }}"
                    aria-hidden="true"></span>
            @endif
          </div>

          <div class="flex-1 min-w-0">
            <div class="text-sm font-medium
                        {{ $item['done']
                           ? 'text-[var(--color-ink-muted)] line-through decoration-[var(--color-ink-faint)]'
                           : 'text-[var(--color-ink)]' }}">
              {{ $item['title'] }}
            </div>
            @if (! $item['done'])
              <div class="text-xs text-[var(--color-ink-muted)] mt-0.5 leading-relaxed">
                {{ $item['desc'] }}
              </div>
            @endif
          </div>

          <div class="shrink-0 self-center">
            @if ($item['done'])
              <span class="text-xs text-[var(--color-ink-subtle)]">
                {{ __('dash.checklist.done') }}
              </span>
            @elseif ($isFirstPending)
              <x-button :href="route($item['route'])" size="sm">
                {{ __('dash.checklist.cta') }} →
              </x-button>
            @else
              <a href="{{ route($item['route']) }}"
                 class="text-xs font-medium text-[var(--color-accent)] hover:underline">
                {{ __('dash.checklist.cta') }} →
              </a>
            @endif
          </div>
        </li>
      @endforeach
    </ol>
  </x-card>
@endif
