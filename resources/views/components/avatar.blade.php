@props([
  'name' => '',
  'size' => 40,
  'idx'  => null,    // optional palette seed; defaults to a hash of the name
])

@php
  // Cool-leaning pastels — same palette as the Next.js avatar.
  $palette = [
    ['bg-[#E0EAFB]', 'text-[#1F3F73]'],
    ['bg-[#D8EEE3]', 'text-[#047857]'],
    ['bg-[#FDE2E2]', 'text-[#B91C1C]'],
    ['bg-[#E4E9F2]', 'text-[#334E80]'],
    ['bg-[#F5E6CA]', 'text-[#8C6A1F]'],
    ['bg-[#DCE9F5]', 'text-[#0369A1]'],
  ];
  $seed = $idx ?? abs(crc32($name));
  [$bg, $fg] = $palette[$seed % count($palette)];

  $initials = collect(preg_split('/\s+/', trim($name)))
    ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))
    ->take(2)->implode('');
@endphp

<div
  {{ $attributes->class([$bg, $fg, 'rounded-full flex items-center justify-center font-semibold shrink-0']) }}
  style="width: {{ $size }}px; height: {{ $size }}px; font-size: {{ floor($size * 0.36) }}px"
>
  {{ $initials }}
</div>
