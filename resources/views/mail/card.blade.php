{{-- Standard card email, rendered by App\Mail\BrandedMail from card(). --}}
@extends('mail.layouts.html')

@section('content')
  @if (! empty($badge))
    <x-email.badge>{{ $badge }}</x-email.badge>
  @endif
  <x-email.heading>{{ $heading }}</x-email.heading>
  @if (! empty($intro))
    <x-email.text>{{ $intro }}</x-email.text>
  @endif
  @if (! empty($rows))
    <x-email.details :rows="$rows" />
  @endif
  @if (! empty($cta))
    <x-email.button :url="$cta['url']">{{ $cta['label'] }}</x-email.button>
  @endif
@endsection
