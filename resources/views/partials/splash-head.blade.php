{{--
    The launch splash: what the installed app shows between its first paint and
    the moment the page's script has mounted, instead of an empty canvas.

    It only exists in the installed app (a home-screen or desktop install), so a
    browser tab and a crawler never see it. The script below marks <html> with
    `is-app` before the first paint when the page runs as an installed app, and
    every rule is keyed on that class. The matching markup is partials/splash.

    Self-contained on purpose: this runs before app.css and the bundle arrive,
    so it carries its own colours (the manifest's background_color for light,
    Tailwind's gray-950 for dark) and has no image, font or script dependency.
    Light is the manifest colour so the system splash Android draws from the
    manifest flows into this one without a jump.

    It leaves by itself: once Vue has put anything inside #app, :has() fades it
    out, with no code in app.ts. The last animation is a backstop that hides it
    after 20s, so a bundle that never loads cannot leave it spinning forever.
--}}
<script>
    (function () {
        var installed = '(display-mode: standalone), (display-mode: minimal-ui), (display-mode: fullscreen), (display-mode: window-controls-overlay)';

        // navigator.standalone is how older iOS reports a home-screen launch.
        if (window.matchMedia(installed).matches || window.navigator.standalone === true) {
            document.documentElement.classList.add('is-app');
        }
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
        width: clamp(104px, 30vmin, 176px);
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

    @keyframes boot-splash-ring {
        0% { transform: scale(1); opacity: .6; }
        100% { transform: scale(2.4); opacity: 0; }
    }
    @keyframes boot-splash-breathe {
        0%, 100% { transform: scale(1); }
        50% { transform: scale(1.045); }
    }
    @keyframes boot-splash-wave {
        to { transform: translateX(48px); }
    }
    @keyframes boot-splash-giveup {
        to { opacity: 0; visibility: hidden; }
    }

    @media (prefers-reduced-motion: reduce) {
        #boot-splash .boot-splash-ring { display: none; }
        #boot-splash .boot-splash-drop,
        #boot-splash .boot-splash-wave { animation: none; }
    }
</style>
