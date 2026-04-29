{{-- Plain-text security alert; minimal markup so it lands cleanly in
     mail clients (Gmail's "promotions" classifier is hostile to
     marketing-styled HTML for low-volume domains). The phone alert
     fires alongside this one — both must be readable on a feature
     phone or a cold-start inbox. --}}
<p>Hi {{ $name }},</p>

<p>Your Temhirt account <strong>{{ $what }}</strong> was just changed.</p>

<p>If this was you, no action needed.</p>

<p>If this <strong>wasn't</strong> you:</p>
<ul>
  <li>Call us immediately: <a href="tel:{{ $supportPhone }}">{{ $supportPhone }}</a></li>
  <li>Or reply to this email: {{ $supportEmail }}</li>
</ul>

<p>— {{ $schoolName }} (via Temhirt)</p>
