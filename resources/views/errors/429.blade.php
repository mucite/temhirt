@php
  $title    = __('errors.429.title');
  $code     = '429';
  $headline = __('errors.429.headline');
  $body     = __('errors.429.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
