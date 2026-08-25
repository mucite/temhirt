{{-- hreflang for the legal pages, which are shaped differently from the
     landing page.

     `/` and `/am` are two URLs serving one language each, so they get a
     real per-language hreflang pair. /terms, /privacy and /dpa are ONE URL
     serving both languages, picked from the visitor's `tmh_ui_lang`
     cookie. Emitting hreflang="am" and hreflang="en" for the same href
     would be a false claim — Google fetches both, gets whichever language
     the cookie-less crawl happens to return, and drops the annotation as
     self-contradictory.

     A self-referencing x-default is the documented signal for exactly this
     shape: "this URL serves multiple languages, treat it as the fallback
     for every locale." One href, no contradiction.

     Caller passes $url — the page's canonical absolute URL. --}}
<link rel="alternate" hreflang="x-default" href="{{ $url }}">
