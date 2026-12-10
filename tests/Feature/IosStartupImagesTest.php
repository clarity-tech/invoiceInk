<?php

/**
 * The installed app's first screen on iOS and iPadOS. iOS ignores the manifest's
 * background_color, so without these it shows white until the page has painted,
 * and it only uses an image whose pixel size matches the screen exactly.
 *
 * @return list<array{media: string, href: string}>
 */
function iosStartupLinks(string $html): array
{
    preg_match_all('#<link rel="apple-touch-startup-image" media="([^"]+)" href="([^"]+)">#', $html, $matches, PREG_SET_ORDER);

    return array_map(fn ($match) => ['media' => html_entity_decode($match[1]), 'href' => $match[2]], $matches);
}

/** The colour of one pixel, as #rrggbb. */
function pixelOf(GdImage $image, int $x, int $y): string
{
    return sprintf('#%06x', imagecolorat($image, $x, $y) & 0xFFFFFF);
}

test('the app shell gives every iPhone and iPad a startup image, in light and dark', function () {
    $links = iosStartupLinks($this->get('/login')->assertOk()->getContent());

    // 11 iPhone sizes in portrait, and 9 iPad sizes in both orientations, each
    // in two colour schemes: (11 + 9 * 2) * 2.
    expect($links)->toHaveCount(58)
        ->and(array_column($links, 'media'))->toHaveCount(count(array_unique(array_column($links, 'media'))))
        ->and(array_column($links, 'href'))->toHaveCount(count(array_unique(array_column($links, 'href'))));

    $byHref = array_column($links, 'media', 'href');

    // An iPhone 14, held upright.
    expect($byHref['/icons/ios-startup/1170x2532-light.png'])
        ->toBe('(device-width: 390px) and (device-height: 844px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait) and (prefers-color-scheme: light)')
        ->and($byHref['/icons/ios-startup/1170x2532-dark.png'])
        ->toBe('(device-width: 390px) and (device-height: 844px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait) and (prefers-color-scheme: dark)')
        // A 13-inch iPad Pro on its side: device-width and device-height stay the
        // portrait size, and only the image is turned.
        ->and($byHref['/icons/ios-startup/2732x2048-dark.png'])
        ->toBe('(device-width: 1024px) and (device-height: 1366px) and (-webkit-device-pixel-ratio: 2) and (orientation: landscape) and (prefers-color-scheme: dark)');
});

test('every startup image is exactly the pixel size its media query asks for', function () {
    $links = iosStartupLinks($this->get('/login')->assertOk()->getContent());

    foreach ($links as $link) {
        // Worked out from the query itself, not from the table that made it.
        preg_match('/device-width: (\d+)px\) and \(device-height: (\d+)px\) and \(-webkit-device-pixel-ratio: (\d)\) and \(orientation: (portrait|landscape)\)/', $link['media'], $m);
        [, $width, $height, $ratio, $orientation] = $m;

        $expected = $orientation === 'landscape'
            ? [$height * $ratio, $width * $ratio]
            : [$width * $ratio, $height * $ratio];

        expect(public_path($link['href']))->toBeFile();
        expect(array_slice(getimagesize(public_path($link['href'])), 0, 2))
            ->toBe($expected, "{$link['href']} is not the size its media query asks for");
    }
});

test('the startup images open on the same colours as the launch splash, with the mark in the middle', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
    $links = iosStartupLinks($this->get('/login')->assertOk()->getContent());

    // The manifest's background_color is the splash's light colour (see PwaTest),
    // and the dark one is Tailwind's gray-950, as in the splash.
    $background = ['light' => $manifest['background_color'], 'dark' => '#030712'];

    foreach ($links as $link) {
        $scheme = str_ends_with($link['media'], '(prefers-color-scheme: dark)') ? 'dark' : 'light';
        $image = imagecreatefrompng(public_path($link['href']));

        // The corners are the background, and the centre is the drop, not more background.
        expect(pixelOf($image, 2, 2))->toBe($background[$scheme], "{$link['href']} corner")
            ->and(pixelOf($image, imagesx($image) - 3, imagesy($image) - 3))->toBe($background[$scheme])
            ->and(pixelOf($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2)))->not->toBe($background[$scheme], "{$link['href']} centre");
    }
});

test('there is a file for every startup image link and no file left over', function () {
    $links = iosStartupLinks($this->get('/login')->assertOk()->getContent());

    $files = array_map(fn ($path) => '/icons/ios-startup/'.basename($path), glob(public_path('icons/ios-startup/*.png')));

    expect($files)->toEqualCanonicalizing(array_column($links, 'href'));
});

test('the app shell has no startup images while the PWA is switched off', function () {
    config(['app.pwa_enabled' => false]);

    $this->get('/login')->assertOk()->assertDontSee('apple-touch-startup-image', false);
});
