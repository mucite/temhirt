@php
  $title    = __('errors.403.title');
  $code     = '403';
  $headline = __('errors.403.headline');
  $body     = __('errors.403.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
