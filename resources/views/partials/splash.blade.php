{{-- The launch splash's markup; the styles and the installed-app check are in partials/splash-head. The only text is the brand slogan, and the whole splash is hidden from screen readers and kept out of search snippets (it is display:none anywhere but an installed app). --}}
<div id="boot-splash" aria-hidden="true" data-nosnippet>
    <svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
        <defs>
            <clipPath id="boot-splash-clip"><path d="M24 4C24 4 10 22 10 32a14 14 0 0028 0C38 22 24 4 24 4z"/></clipPath>
        </defs>
        <g stroke="#7c3aed" stroke-width="1.4">
            <circle class="boot-splash-ring" cx="24" cy="32" r="14"/>
            <circle class="boot-splash-ring" cx="24" cy="32" r="14"/>
            <circle class="boot-splash-ring" cx="24" cy="32" r="14"/>
        </g>
        <g class="boot-splash-drop">
            <path d="M24 4C24 4 10 22 10 32a14 14 0 0028 0C38 22 24 4 24 4z" fill="#7c3aed"/>
            <g clip-path="url(#boot-splash-clip)">
                <path class="boot-splash-wave" d="M-48 36q12-5 24 0t24 0 24 0 24 0 24 0 24 0V52H-48z" fill="#fff" fill-opacity=".16"/>
            </g>
            <path d="M24 14l-4 12h8L24 14z" fill="#fff" fill-opacity=".9"/>
        </g>
    </svg>
    @if (filled(config('branding.slogan')))
        <p class="boot-splash-slogan">{{ config('branding.slogan') }}</p>
    @endif
</div>
