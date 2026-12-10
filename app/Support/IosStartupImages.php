<?php

namespace App\Support;

/**
 * The <link rel="apple-touch-startup-image"> tags that give an installed web app
 * something to show on iOS and iPadOS from the moment it is tapped, instead of
 * white (iOS ignores the manifest's background_color).
 *
 * iOS uses an image only when its pixel size matches the screen and orientation
 * exactly, so there is one per screen, in light and dark. The screens are in
 * resources/pwa/ios-screens.json and the files are drawn from that same table by
 * scripts/ios-startup-images.mjs (`bun run pwa:ios-images`).
 */
final class IosStartupImages
{
    public const DIRECTORY = '/icons/ios-startup';

    /** @var list<array{media: string, href: string}>|null */
    private static ?array $links = null;

    /**
     * @return list<array{media: string, href: string}>
     */
    public static function links(): array
    {
        return self::$links ??= self::build();
    }

    /**
     * @return list<array{media: string, href: string}>
     */
    private static function build(): array
    {
        $table = json_decode(file_get_contents(resource_path('pwa/ios-screens.json')), true, flags: JSON_THROW_ON_ERROR);
        $links = [];

        foreach ($table['screens'] as $screen) {
            foreach ($screen['orientations'] as $orientation) {
                // device-width and device-height are the screen's portrait size
                // whichever way it is held; only the image is turned.
                $landscape = $orientation === 'landscape';
                $pixelWidth = ($landscape ? $screen['height'] : $screen['width']) * $screen['ratio'];
                $pixelHeight = ($landscape ? $screen['width'] : $screen['height']) * $screen['ratio'];

                foreach (['light', 'dark'] as $scheme) {
                    $links[] = [
                        'media' => sprintf(
                            '(device-width: %dpx) and (device-height: %dpx) and (-webkit-device-pixel-ratio: %d) and (orientation: %s) and (prefers-color-scheme: %s)',
                            $screen['width'], $screen['height'], $screen['ratio'], $orientation, $scheme,
                        ),
                        'href' => sprintf('%s/%dx%d-%s.png', self::DIRECTORY, $pixelWidth, $pixelHeight, $scheme),
                    ];
                }
            }
        }

        return $links;
    }
}
