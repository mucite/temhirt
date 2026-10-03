@extends('mail.layouts.text')

@section('content')
{!! $heading !!}

@if (! empty($intro))
{!! $intro !!}

@endif
@foreach ($rows ?? [] as $label => $value)
{!! str_pad($label.':', 14) !!}{!! $value !!}
@endforeach
@if (! empty($cta))

{!! $cta['label'] !!}: {!! $cta['url'] !!}
@endif
@endsection
