{{--
  Base HTML shell for every Temhirt email. Extend it:

    @extends('mail.layouts.html')
    @section('content') …card body… @endsection

  Inline styles + table layout on purpose: Gmail and Outlook strip
  <style> blocks and ignore flexbox/grid. Colours mirror the app's light
  theme and resources/views/vendor/mail/html/themes/temhirt.css — keep
  them in sync if you change them. Always {{ }}-escape values; most content is user input.

  Optional vars: $preheader (inbox preview line), $footerNote.
--}}
<!DOCTYPE html>
<html lang="{{ $lang ?? 'en' }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <meta name="supported-color-schemes" content="light">
  <title>{{ $title ?? 'Temhirt' }}</title>
</head>
<body style="margin:0;padding:0;background-color:#F7F9FC;-webkit-text-size-adjust:100%;">
  @if (! empty($preheader))
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">{{ $preheader }}</div>
  @endif

  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F7F9FC;">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">
          <tr>
            <td style="padding:0 4px 20px 4px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:20px;font-weight:700;letter-spacing:-0.2px;color:#1F3F73;">
              Temhirt
            </td>
          </tr>
          <tr>
            <td style="background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;padding:32px 28px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#475569;">
              @yield('content')
            </td>
          </tr>
          <tr>
            <td style="padding:20px 4px 0 4px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:1.5;color:#94A3B8;">
              @if (! empty($footerNote))
                {{ $footerNote }}<br>
              @endif
              Temhirt &middot; <a href="{{ config('app.url') }}" style="color:#94A3B8;">{{ parse_url((string) config('app.url'), PHP_URL_HOST) }}</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
