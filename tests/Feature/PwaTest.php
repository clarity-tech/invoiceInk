<?php

use App\Models\User;
use Illuminate\Support\Facades\File;

/**
 * Point public_path() at a scratch directory, with or without a built worker,
 * so the real public/build is never touched.
 */
function usePublicPathWithWorker(?string $worker): void
{
    $public = storage_path('framework/testing/pwa-'.uniqid());
    File::ensureDirectoryExists("{$public}/build");

    if ($worker !== null) {
        File::put("{$public}/build/sw.js", $worker);
    }

    app()->usePublicPath($public);
    test()->beforeApplicationDestroyed(fn () => File::deleteDirectory($public));
}

test('the web app manifest is installable', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)
        ->name->toBe('InvoiceInk')
        ->display->toBe('standalone')
        ->start_url->toStartWith('/')
        ->and(collect($manifest['icons'])->pluck('sizes'))->toContain('192x192', '512x512')
        ->and(collect($manifest['icons'])->pluck('purpose'))->toContain('maskable');

    foreach ($manifest['icons'] as $icon) {
        expect(public_path($icon['src']))->toBeFile();
    }
});

test('the manifest offers home screen shortcuts that open real pages', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    // Long-pressing the installed app's icon lists these, in this order.
    expect(collect($manifest['shortcuts'])->pluck('url')->all())
        ->toBe(['/invoices/create', '/invoices', '/estimates/create', '/customers']);

    $user = User::factory()->withPersonalTeam()->create();
    $user->currentTeam->update(['setup_completed_at' => now(), 'currency' => 'INR', 'country_code' => 'IN']);

    foreach ($manifest['shortcuts'] as $shortcut) {
        expect($shortcut['name'])->not->toBeEmpty();

        // Not a redirect: a shortcut that bounced through another page would
        // open the app on the wrong screen.
        $this->actingAs($user)->get($shortcut['url'])->assertOk();

        foreach ($shortcut['icons'] as $icon) {
            [$width, $height] = getimagesize(public_path($icon['src']));
            expect("{$width}x{$height}")->toBe($icon['sizes']);
        }

        expect(collect($shortcut['icons'])->pluck('sizes'))->toContain('96x96');
    }
});

test('the service worker is served from the site root without starting a session', function () {
    usePublicPathWithWorker('// built worker');

    $response = $this->get('/sw.js')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
        ->assertCookieMissing('XSRF-TOKEN');

    expect($response->streamedContent())->toBe('// built worker')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache');
});

test('an unchanged service worker is answered with a 304', function () {
    usePublicPathWithWorker('// built worker');
    $lastModified = $this->get('/sw.js')->headers->get('Last-Modified');

    $this->get('/sw.js', ['If-Modified-Since' => $lastModified])->assertNoContent(304);
});

test('the service worker removes itself while the PWA is switched off', function () {
    usePublicPathWithWorker('// built worker');
    config(['app.pwa_enabled' => false]);

    $response = $this->get('/sw.js')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/javascript; charset=utf-8');

    expect($response->getContent())
        ->not->toContain('// built worker')
        ->toContain('skipWaiting()', 'caches.delete(key)', 'self.registration.unregister()')
        ->not->toContain('navigate(')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache');
});

test('the service worker removes itself rather than 404ing when none was built', function () {
    usePublicPathWithWorker(null);

    expect($this->get('/sw.js')->assertOk()->getContent())
        ->toContain('self.registration.unregister()');
});

test('the app shell links the manifest and tells the page to register the worker', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('<meta name="pwa" content="enabled">', false)
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
        ->assertSee('<meta name="theme-color" content="#7c3aed">', false);
});

test('the app shell has a launch splash that only an installed app shows', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    // Off by default; a script switches it on, before the first paint, when the
    // page runs as an installed app. A browser tab and a crawler never match.
    expect($html)
        ->toContain('#boot-splash { display: none; }')
        ->toContain('html.is-app #boot-splash {')
        ->toContain("document.documentElement.classList.add('is-app')")
        ->toContain('(display-mode: standalone)')
        ->toContain('window.navigator.standalone === true')
        ->toContain('@media (prefers-reduced-motion: reduce)');

    // Before the mount point, so it is on screen while the bundle loads. Hidden
    // from assistive technology and kept out of search snippets; the only text
    // in it is the brand slogan.
    expect(strpos($html, '<div id="boot-splash" aria-hidden="true" data-nosnippet>'))
        ->toBeLessThan(strpos($html, '<div id="app"'));

    preg_match('#<div id="boot-splash"[^>]*>(.*?)</div>#s', $html, $splash);

    expect(trim(strip_tags($splash[1])))->toBe('Invoices that get paid faster.');
});

test('the launch splash shows the configured slogan, and no line at all without one', function () {
    config(['branding.slogan' => 'Pay on time & stay friends.']);

    $this->get('/login')->assertOk()
        ->assertSee('<p class="boot-splash-slogan">Pay on time &amp; stay friends.</p>', false);

    config(['branding.slogan' => '']);

    $this->get('/login')->assertOk()
        ->assertDontSee('<p class="boot-splash-slogan">', false);
});

test('the launch splash opens on the colour the system splash is drawn in', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    // Android paints the manifest's background_color behind the icon until the
    // first frame; the splash has to start on that colour or the screen jumps.
    expect($manifest['background_color'])->toBe('#f3f4f6')
        ->and($this->get('/login')->getContent())
        ->toMatch('/html\.is-app #boot-splash \{[^}]*background: #f3f4f6;/')
        ->toContain('html.is-app { background: #f3f4f6; }')
        ->toContain('html.is-app.dark #boot-splash { background: #030712; }');
});

test('the launch screen is a public page that waits for the server and then hands over to the app', function () {
    $response = $this->get('/launch')->assertOk();
    $html = $response->getContent();

    // Precached by the worker's install step, which asks for it as anyone: no
    // session started, no cookie set, and nothing for a search engine to index.
    expect($response->headers->getCookies())->toBeEmpty()
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex')
        ->and($html)->not->toContain('data-page');

    // The splash from the app shell, always on (this page only exists for a
    // launch), asking /up until the server answers and then going to the
    // address it was opened at, minus the marker that routed it here.
    expect($html)
        ->toContain('class="is-app launching"')
        ->toContain('<div id="boot-splash" aria-hidden="true" data-nosnippet>')
        ->toContain('Invoices that get paid faster.')
        ->toContain("fetch('/up'")
        ->toContain("params.delete('source')")
        ->toContain('location.replace(target)')
        // It leaves by navigating, however long the server takes, so the app
        // shell's 20s "bundle never loaded" backstop must not blank it.
        ->toContain('html.launching #boot-splash { animation: none; }');
});

test('the launch screen only ever hands over to a path on this site', function () {
    $html = $this->get('/launch')->assertOk()->getContent();

    // A path starting "//" would be read as another host by location.replace().
    expect($html)->toContain('/^\/[^\/\\\\]/.test(location.pathname)');
});

test('the launch screen shows the configured slogan', function () {
    config(['branding.slogan' => 'Pay on time & stay friends.']);

    $this->get('/launch')->assertOk()
        ->assertSee('<p class="boot-splash-slogan">Pay on time &amp; stay friends.</p>', false);
});

test('the app shell skips the slogan reveal when the launch screen has already played it', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect($html)
        ->toContain("window.sessionStorage.getItem('splash-warm')")
        ->toContain("document.documentElement.classList.add('splash-warm')")
        ->toMatch('/html\.splash-warm #boot-splash \.boot-splash-slogan \{[^}]*mask: none;/')
        // What the launch screen writes is what the shell reads.
        ->and($this->get('/launch')->getContent())
        ->toContain("window.sessionStorage.setItem('splash-warm', '1')");
});

test('the service worker\'s launch route is the manifest\'s start url, and the launch page is precached', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
    $launch = file_get_contents(resource_path('js/pwa/launchScreen.ts'));
    $build = file_get_contents(base_path('vite.config.ts'));

    // If the start url moves, the launch screen would silently stop covering it.
    expect($manifest['start_url'])->toBe('/dashboard?source=pwa')
        ->and($launch)
        ->toContain("const START_PATH = '/dashboard';")
        ->toContain("url.searchParams.get('source') === 'pwa'")
        ->and($build)->toContain("{ url: '/launch', revision: launchScreenRevision }");
});

test('the app shell tells the page to remove the worker while the PWA is switched off', function () {
    config(['app.pwa_enabled' => false]);

    $this->get('/login')
        ->assertOk()
        ->assertSee('<meta name="pwa" content="disabled">', false)
        ->assertDontSee('rel="manifest"', false)
        ->assertDontSee('apple-mobile-web-app-capable', false);
});
