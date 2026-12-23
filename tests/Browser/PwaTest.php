<?php

use Illuminate\Support\Facades\Route;

/*
 * The service worker only registers in a production build (`vite build`), so
 * these need built assets in public/build and no public/hot, like the rest of
 * the browser suite. Each script stays well under the 5s script timeout, so a
 * miss fails an assertion rather than the call.
 */

/** Waits for an activated worker to control the page, then reports on it. */
function pwaWorkerStatusScript(): string
{
    return <<<'JS'
        async () => {
            const registration = await navigator.serviceWorker.ready;

            for (let i = 0; i < 30 && (!navigator.serviceWorker.controller || registration.active.state !== 'activated'); i++) {
                await new Promise((resolve) => setTimeout(resolve, 100));
            }

            return {
                scope: new URL(registration.scope).pathname,
                script: new URL(registration.active.scriptURL).pathname,
                state: registration.active.state,
                controlled: navigator.serviceWorker.controller !== null,
                navigationPreload: (await registration.navigationPreload.getState()).enabled,
                caches: (await caches.keys()).length > 0,
            };
        }
    JS;
}

/** Waits for every registration and cache to be gone, then reports what is left. */
function pwaRemovalScript(): string
{
    return <<<'JS'
        async () => {
            const left = async () => ({
                registrations: (await navigator.serviceWorker.getRegistrations()).length,
                caches: await caches.keys(),
            });

            // Long enough for the page's own fallback, which waits 2 seconds
            // for the self-removing worker before removing the old one itself.
            for (let i = 0; i < 40; i++) {
                const { registrations, caches } = await left();
                if (registrations === 0 && caches.length === 0) break;
                await new Promise((resolve) => setTimeout(resolve, 100));
            }

            return { ...(await left()), meta: document.querySelector('meta[name="pwa"]').content };
        }
    JS;
}

it('registers a service worker that controls the whole site', function () {
    $page = $this->visit('/login');

    expect($page->script(pwaWorkerStatusScript()))->toBe([
        'scope' => '/',
        'script' => '/sw.js',
        'state' => 'activated',
        'controlled' => true,
        'navigationPreload' => true,
        'caches' => true,
    ]);

    $page->assertNoJavascriptErrors();
});

it('precaches the entry bundle and caches page chunks as they load', function () {
    $page = $this->visit('/login');
    expect($page->script(pwaWorkerStatusScript()))->toMatchArray(['controlled' => true]);

    $cached = $page->script(<<<'JS'
        async () => {
            const paths = async (name) =>
                (await (await caches.open(name)).keys()).map((request) => new URL(request.url).pathname);

            const precache = (await caches.keys()).find((name) => name.startsWith('workbox-precache'));
            const precached = precache ? await paths(precache) : [];

            // The page's own chunk loaded before the worker took control; fetching
            // it again now goes through the worker, as a later visit's chunks would.
            const chunk = [...document.querySelectorAll('script[src], link[rel="modulepreload"]')]
                .map((el) => new URL(el.src || el.href).pathname)
                .find((path) => path.startsWith('/build/assets/') && !precached.includes(path));

            await fetch(chunk);

            // The cache write finishes after the response is returned.
            let runtime = [];
            for (let i = 0; i < 30 && !runtime.includes(chunk); i++) {
                await new Promise((resolve) => setTimeout(resolve, 100));
                runtime = await paths('build-assets');
            }

            return { precache: precached, chunk, runtime };
        }
    JS);

    // The entry bundle, plus the launch screen page (see sw.ts); nothing else.
    $assets = collect($cached['precache'])->reject(fn ($path) => $path === '/launch');

    expect($cached['precache'])->toContain('/launch')
        ->and($assets)->not->toBeEmpty()
        ->and($assets->every(fn ($path) => str_starts_with($path, '/build/assets/')))->toBeTrue()
        ->and($assets->contains(fn ($path) => str_ends_with($path, '.js')))->toBeTrue()
        ->and($assets->contains(fn ($path) => str_ends_with($path, '.css')))->toBeTrue()
        ->and($cached['chunk'])->toStartWith('/build/assets/')
        ->and($cached['runtime'])->toContain($cached['chunk']);
});

it('opens the app from the launch screen as soon as the server answers', function () {
    // /launch is what the worker shows while a cold server starts. Here the
    // server is already up, so it asks /up, is answered, and goes to the start
    // page, which sends a signed-out visitor to the sign-in page.
    $page = $this->visit('/launch');

    $page->wait(2)
        ->assertPathIs('/login')
        ->assertNoJavascriptErrors();
});

it('links a manifest that describes an installable app', function () {
    $page = $this->visit('/login');

    $manifest = $page->script(<<<'JS'
        async () => {
            const link = document.querySelector('link[rel="manifest"]');
            const response = await fetch(link.href);

            return { status: response.status, body: await response.json() };
        }
    JS);

    expect($manifest['status'])->toBe(200)
        ->and($manifest['body']['display'])->toBe('standalone')
        ->and(collect($manifest['body']['icons'])->pluck('sizes')->all())->toContain('192x192', '512x512');
});

it('removes the worker and its caches on the next page load once switched off, and restores them once back on', function () {
    $page = $this->visit('/login');
    expect($page->script(pwaWorkerStatusScript()))->toMatchArray(['controlled' => true, 'caches' => true]);

    config(['app.pwa_enabled' => false]);
    $page->refresh();

    expect($page->script(pwaRemovalScript()))
        ->toBe(['registrations' => 0, 'caches' => [], 'meta' => 'disabled']);

    config(['app.pwa_enabled' => true]);
    $page->refresh();

    expect($page->script(pwaWorkerStatusScript()))->toMatchArray(['controlled' => true, 'caches' => true]);
    $page->assertNoJavascriptErrors();
});

/*
 * Chromium sometimes leaves the self-removing worker waiting behind the old
 * one. A worker that never asks to take over waits there every time.
 */
it('removes the old worker itself when the replacement never takes over', function () {
    $page = $this->visit('/login');
    expect($page->script(pwaWorkerStatusScript()))->toMatchArray(['controlled' => true, 'caches' => true]);

    config(['app.pwa_enabled' => false]);
    Route::get('/sw.js', fn () => response('// waits its turn', 200, [
        'Content-Type' => 'text/javascript; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]));
    $page->refresh();

    expect($page->script(pwaRemovalScript()))
        ->toBe(['registrations' => 0, 'caches' => [], 'meta' => 'disabled']);
    $page->assertNoJavascriptErrors();
});

/*
 * The case the page cannot help with: a broken worker can stop page code from
 * running at all. The browser still fetches /sw.js on its own to look for an
 * update, so the switched-off worker must take over and remove itself unaided.
 */
it('replaces an installed worker with one that removes itself, without the page doing anything', function () {
    $page = $this->visit('/login');
    expect($page->script(pwaWorkerStatusScript()))->toMatchArray(['controlled' => true, 'caches' => true]);

    config(['app.pwa_enabled' => false]);

    // No reload: this page still says "enabled", so only the worker can act.
    $page->script('async () => { await (await navigator.serviceWorker.getRegistration()).update(); }');

    expect($page->script(pwaRemovalScript()))
        ->toBe(['registrations' => 0, 'caches' => [], 'meta' => 'enabled']);
});
