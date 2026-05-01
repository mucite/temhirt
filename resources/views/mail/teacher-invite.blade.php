{{--
  Teacher invite email body. Designed for broad mail-client tolerance:
  table layout (Outlook), inline styles (Gmail strips <style>), neutral
  colours, no @media queries we can't fall back on. Plain text-y vibe
  on purpose — this is a transactional onboarding mail, not a marketing
  email, and a quiet greeting reads more legitimate.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{{ __('mail.teacherInvite.subject', ['school' => $schoolName]) }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f6f6f4;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#2a2a2a;line-height:1.55;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f6f6f4;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background-color:#ffffff;border:1px solid #e5e3df;border-radius:12px;">
          <tr>
            <td style="padding:32px 32px 8px 32px;">
              <div style="font-family:Georgia,'Times New Roman',serif;font-size:22px;color:#1a1a1a;letter-spacing:0.2px;">{{ config('app.name', 'Temhirt') }}</div>
            </td>
          </tr>
          <tr>
            <td style="padding:8px 32px 0 32px;font-size:16px;color:#1a1a1a;">
              <p style="margin:8px 0 16px 0;">{{ __('mail.teacherInvite.hello', ['name' => $inviteName]) }}</p>
              <p style="margin:0 0 16px 0;">
                {!! __('mail.teacherInvite.body', [
                  'inviter' => '<strong>'.e($inviterName).'</strong>',
                  'school' => '<strong>'.e($schoolName).'</strong>',
                  'role' => '<strong>'.e(__('mail.teacherInvite.role.'.$role)).'</strong>',
                ]) !!}
              </p>
              <p style="margin:0 0 24px 0;color:#5a5a5a;font-size:14px;">
                {{ __('mail.teacherInvite.linkBelow') }}
              </p>
            </td>
          </tr>
          <tr>
            <td align="center" style="padding:0 32px 24px 32px;">
              <a href="{{ $joinUrl }}"
                 style="display:inline-block;background-color:#7a4a2c;color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;padding:12px 24px;border-radius:8px;">
                {{ __('mail.teacherInvite.cta') }}
              </a>
            </td>
          </tr>
          <tr>
            <td style="padding:0 32px 8px 32px;font-size:13px;color:#5a5a5a;">
              <p style="margin:0 0 8px 0;">{{ __('mail.teacherInvite.fallbackHelp') }}</p>
              <p style="margin:0 0 16px 0;word-break:break-all;">
                <a href="{{ $joinUrl }}" style="color:#7a4a2c;text-decoration:underline;">{{ $joinUrl }}</a>
              </p>
            </td>
          </tr>
          <tr>
            <td style="padding:8px 32px 24px 32px;border-top:1px solid #ececec;color:#7a7a7a;font-size:12px;">
              <p style="margin:12px 0 4px 0;">
                {{ __('mail.teacherInvite.expires', ['date' => $expiresAt->isoFormat('LL')]) }}
              </p>
              <p style="margin:0;">{{ __('mail.teacherInvite.unexpected') }}</p>
            </td>
          </tr>
        </table>
        <div style="color:#9a9a9a;font-size:11px;padding:12px 8px;">
          {{ __('mail.teacherInvite.platform') }}
        </div>
      </td>
    </tr>
  </table>
</body>
</html>
