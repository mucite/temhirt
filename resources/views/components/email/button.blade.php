{{--
  Bulletproof CTA: colour lives on a table cell, not just the <a>, so
  Outlook keeps the shape. Prints the raw URL underneath for clients
  that block links.
--}}
@props(['url'])
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:24px;">
  <tr>
    <td align="center" bgcolor="#1F3F73" style="border-radius:8px;">
      <a href="{{ $url }}" target="_blank" style="display:inline-block;padding:12px 22px;font-size:15px;font-weight:600;color:#FFFFFF;text-decoration:none;border-radius:8px;">{{ $slot }} &rarr;</a>
    </td>
  </tr>
</table>
<p style="margin:16px 0 0 0;font-size:12px;line-height:1.5;color:#94A3B8;word-break:break-all;">Or open: <a href="{{ $url }}" style="color:#64748B;">{{ $url }}</a></p>
