@php
  $title    = __('errors.419.title');
  $code     = '419';
  $headline = __('errors.419.headline');
  $body     = __('errors.419.body');
@endphp
@include('errors.minimal', compact('title', 'code', 'headline', 'body'))
