@php
  $title    = __('errors.503.title');
  $code     = '503';
  $headline = __('errors.503.headline');
  $body     = __('errors.503.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
