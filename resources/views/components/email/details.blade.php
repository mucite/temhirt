{{-- Label/value table. Pass ['Label' => 'value', …]; values are escaped. --}}
@props(['rows' => []])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:4px 0 8px 0;">
  @foreach ($rows as $label => $value)
    <tr>
      <td valign="top" style="padding:10px 12px 10px 0;border-top:1px solid #EEF2F7;width:38%;font-size:13px;line-height:1.4;color:#64748B;">{{ $label }}</td>
      <td valign="top" style="padding:10px 0;border-top:1px solid #EEF2F7;font-size:14px;line-height:1.4;font-weight:600;color:#0F172A;word-break:break-word;">{{ $value }}</td>
    </tr>
  @endforeach
</table>
