{{-- Footer code the owner pastes in the site settings: the footer HTML box and the chat widget, printed last in <body>.
     A layout without a cookie banner passes consentAsked => false, since its visitors are never asked. --}}
{!! iSeo('html-footer', '', $consentAsked ?? true) !!}
{!! iSeo('widget', '', $consentAsked ?? true) !!}
