{{--
    The launch screen: what the installed app shows while the server is still
    starting up, which is the one thing the in-page splash (partials/splash)
    cannot cover, because no HTML has arrived for it to live in.

    The service worker (resources/js/sw.ts) precaches this page. When the app's
    start URL has not answered within a second, or answers that the server is not
    ready, the worker serves this instead, and the page polls /up until the
    server is awake. It then goes to the same address without ?source=pwa, which
    the worker no longer treats as a launch, so it cannot loop.

    It is the same splash as the one in the app shell, so the two read as one:
    the partials are shared, and a flag in sessionStorage makes the real page
    skip the slogan's reveal (see partials/splash-head).

    No session and no cookies (see the route): it is fetched by the worker's
    install step, for everyone, signed in or not.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="is-app launching">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#7c3aed">
    <title>{{ config('app.name', 'InvoiceInk') }}</title>
    @include('partials.appearance')
    @include('partials.splash-head')
    <style>
        body { margin: 0; }

        /* The 20s giveup backstop is for a page that is waiting on a script; this one leaves by navigating, however long that takes. */
        html.launching #boot-splash { animation: none; }

        /* Only if the wait turns out to be a long one. Not motion, so reduced-motion leaves it be. */
        .launch-hint {
            position: fixed;
            left: 0;
            right: 0;
            bottom: calc(env(safe-area-inset-bottom, 0px) + 10vmin);
            z-index: 2147483001;
            margin: 0;
            padding: 0 24px;
            text-align: center;
            font: 500 14px/1.4 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            color: #6b7280;
            opacity: 0;
            visibility: hidden;
            animation: launch-hint-in .4s ease 20s forwards;
        }
        html.dark .launch-hint { color: #9ca3af; }
        @keyframes launch-hint-in {
            to { opacity: 1; visibility: visible; }
        }
    </style>
    <script>
        (function () {
            // The address the app was launched at, without the marker that got it here.
            // A path that is not plainly one of ours (or this page itself) means the start page.
            var path = /^\/[^\/\\]/.test(location.pathname) && location.pathname !== '/launch' ? location.pathname : '/dashboard';
            var params = new URLSearchParams(location.search);
            params.delete('source');
            var query = params.toString();
            var target = path + (query ? '?' + query : '') + location.hash;

            var delay = 500;
            var timer;
            var busy = false;
            var done = false;

            function go() {
                if (done) { return; }
                done = true;
                try { window.sessionStorage.setItem('splash-warm', '1'); } catch (e) {}
                location.replace(target);
            }

            function again() {
                clearTimeout(timer);
                delay = Math.min(delay * 1.5, 3000);
                timer = setTimeout(check, delay);
            }

            // /up answers as soon as the server is awake, so the request waits out the cold start
            // by itself; the retry only covers a connection that drops or hangs along the way.
            function check() {
                if (done || busy) { return; }
                busy = true;

                var controller = window.AbortController ? new AbortController() : null;
                var giveUp = controller ? setTimeout(function () { controller.abort(); }, 15000) : null;

                fetch('/up', { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined })
                    .then(function (response) {
                        clearTimeout(giveUp);
                        busy = false;
                        response.ok ? go() : again();
                    }, function () {
                        clearTimeout(giveUp);
                        busy = false;
                        // No network at all: the worker has the offline page for that, and it is quick.
                        navigator.onLine === false ? go() : again();
                    });
            }

            // A phone that was put away mid-wait throttles timers; ask again the moment it is back.
            document.addEventListener('visibilitychange', function () { if (!document.hidden) { check(); } });
            window.addEventListener('online', check);
            check();
        })();
    </script>
</head>
<body>
    @include('partials.splash')
    <p class="launch-hint" role="status">Taking longer than usual. Hang tight.</p>
</body>
</html>
