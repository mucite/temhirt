{{-- Open Graph + Twitter card block, shared by every publicly crawlable
     page (landing, signup, login, legal).

     Centralised because these tags fail silently: a missing or wrong
     og:image renders no error anywhere, it just makes the link land as a
     bare grey rectangle in Telegram and WhatsApp — which is where most of
     our links actually get shared, not on search.

     Required vars from the caller:
       $title       — page title, already localized
       $description — meta description, already localized
       $url         — the page's canonical absolute URL

     Optional:
       $ogType      — defaults to 'website'; 'article' for legal pages
       $ogImage     — defaults to the shared 1200x630 card

     Dimensions are declared so Facebook/LinkedIn can lay out the preview
     before the image finishes downloading. --}}
@php
  $socialLocale = app()->getLocale() === 'am' ? 'am_ET' : 'en_US';
  $socialLocaleAlt = app()->getLocale() === 'am' ? 'en_US' : 'am_ET';
  // Canonical host, not the request host — see App\Support\Seo.
  $socialImage = $ogImage ?? \App\Support\Seo::url('/og-image.png');
@endphp
<meta property="og:type" content="{{ $ogType ?? 'website' }}">
<meta property="og:url" content="{{ $url }}">
<meta property="og:site_name" content="Temhirt by Easymaz">
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ $description }}">
<meta property="og:locale" content="{{ $socialLocale }}">
<meta property="og:locale:alternate" content="{{ $socialLocaleAlt }}">
<meta property="og:image" content="{{ $socialImage }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ __('common.ogImageAlt') }}">
{{-- summary_large_image, not summary: the card is a 1.91:1 banner, and the
     small-square variant crops it to an illegible centre slice. --}}
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $title }}">
<meta name="twitter:description" content="{{ $description }}">
<meta name="twitter:image" content="{{ $socialImage }}">
<meta name="twitter:image:alt" content="{{ __('common.ogImageAlt') }}">