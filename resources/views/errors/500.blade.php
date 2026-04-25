@php
  $title    = __('errors.500.title');
  $code     = '500';
  $headline = __('errors.500.headline');
  $body     = __('errors.500.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
