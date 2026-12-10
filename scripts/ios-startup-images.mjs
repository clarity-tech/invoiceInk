#!/usr/bin/env node
/**
 * Draws the iOS startup images: the picture an installed web app shows from the
 * moment it is tapped until it has painted anything itself.
 *
 * iOS ignores the manifest's background_color, so without these it shows white.
 * It also only uses an image whose pixel size matches the screen and orientation
 * exactly, which is why there is one per screen in resources/pwa/ios-screens.json
 * (the table is also what App\Support\IosStartupImages links from), in light and
 * dark. They are plain files in public/icons/ios-startup, committed, so nothing
 * has to run at deploy time. Run this after changing the table or the mark:
 *
 *     bun run pwa:ios-images
 *
 * It needs Playwright's Chromium (`bunx playwright install chromium`); set
 * CHROMIUM_EXECUTABLE_PATH to use a browser that is installed elsewhere.
 *
 * Each image is the splash's first frame (partials/splash): the ink drop,
 * centred, at the same size, on the same two backgrounds. The slogan is left out
 * because it is configurable and these are files; the splash writes it in a
 * moment later, on the same background, so nothing jumps.
 */
import { mkdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const { background, screens } = JSON.parse(
    readFileSync(join(root, 'resources/pwa/ios-screens.json'), 'utf8'),
);
const outDir = join(root, 'public/icons/ios-startup');

// The drawing in partials/splash, as its first frame: no rings, the wave at rest.
const MARK = `<svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
<defs><clipPath id="c"><path d="M24 4C24 4 10 22 10 32a14 14 0 0028 0C38 22 24 4 24 4z"/></clipPath></defs>
<path d="M24 4C24 4 10 22 10 32a14 14 0 0028 0C38 22 24 4 24 4z" fill="#7c3aed"/>
<g clip-path="url(#c)"><path d="M-48 36q12-5 24 0t24 0 24 0 24 0 24 0 24 0V52H-48z" fill="#fff" fill-opacity=".16"/></g>
<path d="M24 14l-4 12h8L24 14z" fill="#fff" fill-opacity=".9"/>
</svg>`;

mkdirSync(outDir, { recursive: true });

const browser = await chromium.launch({
    executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined,
});

let written = 0;

for (const screen of screens) {
    for (const orientation of screen.orientations) {
        const landscape = orientation === 'landscape';
        const width = landscape ? screen.height : screen.width;
        const height = landscape ? screen.width : screen.height;

        // clamp(104px, 30vmin, 176px), as in the splash.
        const mark = Math.min(
            176,
            Math.max(104, 0.3 * Math.min(width, height)),
        );

        const context = await browser.newContext({
            viewport: { width, height },
            deviceScaleFactor: screen.ratio,
        });
        const page = await context.newPage();

        for (const scheme of ['light', 'dark']) {
            await page.setContent(
                `<style>html,body{margin:0;height:100%;background:${background[scheme]}}` +
                    `body{display:grid;place-items:center}svg{width:${mark}px;height:auto}</style>${MARK}`,
            );

            const name = `${width * screen.ratio}x${height * screen.ratio}-${scheme}.png`;
            await page.screenshot({ path: join(outDir, name), type: 'png' });
            written++;
        }

        await context.close();
    }
}

await browser.close();
console.log(`Wrote ${written} images to public/icons/ios-startup.`);
