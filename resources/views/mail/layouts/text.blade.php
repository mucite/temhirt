{{-- Base plain-text shell — twin of mail.layouts.html. text/plain is never parsed as HTML, so values are output raw. --}}
@yield('content')

--
@if (! empty($footerNote))
{!! $footerNote !!}
@endif
Temhirt · {!! config('app.url') !!}
