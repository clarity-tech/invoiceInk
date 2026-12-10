{{--
    The launch splash: what the installed app shows between its first paint and
    the moment the page's script has mounted, instead of an empty canvas.

    It only exists in the installed app (a home-screen or desktop install), so a
    browser tab and a crawler never see it. The script below marks <html> with
    `is-app` before the first paint when the page runs as an installed app, and
    every rule is keyed on that class. The matching markup is partials/splash.

    Self-contained on purpose: this runs before app.css and the bundle arrive,
    so it carries its own colours (the manifest's background_color for light,
    Tailwind's gray-950 for dark) and has no image, web font or script dependency.
    Light is the manifest colour so the system splash Android draws from the
    manifest flows into this one without a jump.

    It leaves by itself: once Vue has put anything inside #app, :has() fades it
    out, with no code in app.ts. The last animation is a backstop that hides it
    after 20s, so a bundle that never loads cannot leave it spinning forever.

    The launch screen (views/launch.blade.php) reuses this partial and hands
    over to the real page through sessionStorage: it leaves a `splash-warm` flag,
    which sets the class of the same name here, and the slogan is then shown
    already revealed instead of wiping in a second time.
--}}
<script>
    (function () {
        var installed = '(display-mode: standalone), (display-mode: minimal-ui), (display-mode: fullscreen), (display-mode: window-controls-overlay)';

        // navigator.standalone is how older iOS reports a home-screen launch.
        if (window.matchMedia(installed).matches || window.navigator.standalone === true) {
            document.documentElement.classList.add('is-app');
        }

        try {
            if (window.sessionStorage.getItem('splash-warm')) {
                window.sessionStorage.removeItem('splash-warm');
                document.documentElement.classList.add('splash-warm');
            }
        } catch (e) {}
    })();
</script>
<style>
    #boot-splash { display: none; }

    html.is-app { background: #f3f4f6; }
    html.is-app.dark { background: #030712; }

    html.is-app #boot-splash {
        position: fixed;
        inset: 0;
        z-index: 2147483000;
        display: grid;
        place-items: center;
        background: #f3f4f6;
        --boot-splash-size: clamp(104px, 30vmin, 176px);
        pointer-events: none;
        transition: opacity .25s ease, visibility 0s linear .25s;
        animation: boot-splash-giveup .01s linear 20s forwards;
    }

    html.is-app.dark #boot-splash { background: #030712; }

    html.is-app body:has(#app > *) #boot-splash {
        opacity: 0;
        visibility: hidden;
    }

    #boot-splash svg {
        width: var(--boot-splash-size);
        height: auto;
        overflow: visible;
    }

    /* Ink spreading on paper: three rings leave the drop, a third of a cycle apart. */
    #boot-splash .boot-splash-ring {
        opacity: 0;
        transform-origin: 24px 32px;
        animation: boot-splash-ring 2.4s cubic-bezier(.2, .6, .4, 1) infinite;
    }
    #boot-splash .boot-splash-ring:nth-child(1) { animation-delay: -1.6s; }
    #boot-splash .boot-splash-ring:nth-child(2) { animation-delay: -.8s; }
    #boot-splash .boot-splash-ring:nth-child(3) { animation-delay: 0s; }

    #boot-splash .boot-splash-drop {
        transform-origin: 24px 32px;
        animation: boot-splash-breathe 2.4s ease-in-out infinite;
    }

    /* Ink moving inside the drop. 48 is two wave lengths, so the loop has no seam. */
    #boot-splash .boot-splash-wave {
        animation: boot-splash-wave 2.4s linear infinite;
    }

    /*
     * The slogan, under the mark. It is revealed once from left to right by a soft
     * mask sliding across it, then a highlight keeps sweeping the same way while
     * the app loads. The element is as wide as its text (max-content) so both
     * effects travel across the text, not the screen; the side padding gives the
     * italic's overhang room, which the clipped background would otherwise cut off.
     *
     * An italic serif, for a hand-set, crafted feel against the ink drop. Only
     * fonts already on the device, so nothing has to download first and nothing
     * swaps in and moves the centred line: ui-serif is Apple's New York (every
     * iPhone and Mac in Safari or the installed app), then Iowan Old Style where
     * ui-serif is not understood (Chrome on a Mac), Palatino Linotype on Windows,
     * and Noto Serif on Android.
     */
    #boot-splash .boot-splash-slogan {
        position: absolute;
        left: 50%;
        top: calc(50% + var(--boot-splash-size) * .84);
        transform: translateX(-50%);
        width: max-content;
        margin: 0;
        padding: 0 .4em;
        font: italic 400 clamp(15px, 4.2vmin, 22px)/1.3 ui-serif, 'New York', 'Iowan Old Style', 'Palatino Linotype', Palatino, Georgia, 'Noto Serif', serif;
        letter-spacing: .01em;
        white-space: nowrap;
        color: transparent;
        background: linear-gradient(100deg, #4b5563 0 44%, #7c3aed 50%, #4b5563 56% 100%) 100% 0 / 260% 100% no-repeat;
        -webkit-background-clip: text;
        background-clip: text;
        -webkit-mask: linear-gradient(90deg, #000 40%, transparent 60%) 0 0 / 250% 100% no-repeat;
        mask: linear-gradient(90deg, #000 40%, transparent 60%) 0 0 / 250% 100% no-repeat;
        animation:
            boot-splash-reveal 1.1s cubic-bezier(.3, .7, .2, 1) .25s both,
            boot-splash-shimmer 2.6s linear 1.5s infinite;
    }
    html.is-app.dark #boot-splash .boot-splash-slogan {
        background-image: linear-gradient(100deg, #9ca3af 0 44%, #c4b5fd 50%, #9ca3af 56% 100%);
    }
    html.splash-warm #boot-splash .boot-splash-slogan {
        -webkit-mask: none;
        mask: none;
        animation: boot-splash-shimmer 2.6s linear infinite;
    }

    @keyframes boot-splash-ring {
        0% { transform: scale(1); opacity: .6; }
        100% { transform: scale(2.1); opacity: 0; }
    }
    @keyframes boot-splash-breathe {
        0%, 100% { transform: scale(1); }
        50% { transform: scale(1.045); }
    }
    @keyframes boot-splash-wave {
        to { transform: translateX(48px); }
    }
    @keyframes boot-splash-reveal {
        from { -webkit-mask-position: 100% 0; mask-position: 100% 0; }
        to { -webkit-mask-position: 0 0; mask-position: 0 0; }
    }
    @keyframes boot-splash-shimmer {
        from { background-position: 100% 0; }
        to { background-position: 0 0; }
    }
    @keyframes boot-splash-giveup {
        to { opacity: 0; visibility: hidden; }
    }

    @media (prefers-reduced-motion: reduce) {
        #boot-splash .boot-splash-ring { display: none; }
        #boot-splash .boot-splash-drop,
        #boot-splash .boot-splash-wave,
        #boot-splash .boot-splash-slogan,
        html.splash-warm #boot-splash .boot-splash-slogan { animation: none; }
    }
</style>
