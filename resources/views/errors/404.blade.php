@php
  $title    = __('errors.404.title');
  $code     = '404';
  $headline = __('errors.404.headline');
  $body     = __('errors.404.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
