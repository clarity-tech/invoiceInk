{{-- Hidden inbox preview line (preheader), shared by the branded layout and the
     Markdown mail layout. Mail clients build the preview from the first text in
     the markup and keep reading until it is full, so a short preheader is
     followed by invisible filler: without it the preview runs on into the header
     (logo alt text, wordmark, slogan). Keep it on one line, so no stray text
     sits between the preheader and the filler. --}}
<span style="display: none !important; visibility: hidden; opacity: 0; color: transparent; height: 0; width: 0; max-height: 0; max-width: 0; overflow: hidden; mso-hide: all;">{{ $text ?? '' }}{!! str_repeat('&zwnj;&nbsp;', 150) !!}</span>
