@props([
  'name' => '',
  'size' => 40,
  'idx'  => null,    // optional palette seed; defaults to a hash of the name
])

@php
  // Muted tints off the lut.fi palette (green, grey, orange, blue, pink),
  // each text colour at AA on its own background.
  $palette = [
    ['bg-[#E6F3E2]', 'text-[#146E00]'],
    ['bg-[#EAEDF0]', 'text-[#3D3D3D]'],
    ['bg-[#FFF3E8]', 'text-[#A64B00]'],
    ['bg-[#EAF4FA]', 'text-[#005A8C]'],
    ['bg-[#FDECEF]', 'text-[#C8102E]'],
    ['bg-[#E3E8E1]', 'text-[#2F4A28]'],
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
