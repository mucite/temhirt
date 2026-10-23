{{-- Temhirt wordmark instead of Laravel's logo, matching mail.layouts.html. --}}
@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block; font-size: 20px; font-weight: 700; color: #000000; text-decoration: none;">
{{ config('app.name') === 'Laravel' ? 'Temhirt' : $slot }}
</a>
</td>
</tr>
