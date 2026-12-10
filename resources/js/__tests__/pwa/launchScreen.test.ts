import {
    LAUNCH_RACE_MS,
    handleLaunch,
    isLaunchNavigation,
    type LaunchDeps,
} from '@/pwa/launchScreen';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const page = () => new Response('the real page', { status: 200 });
const screen = () => new Response('the launch screen', { status: 200 });
const offline = () => new Response('offline', { status: 200 });

function deps(overrides: Partial<LaunchDeps> = {}): LaunchDeps {
    return {
        network: () => Promise.resolve(page()),
        launchScreen: () => Promise.resolve(screen()),
        offline,
        keepAlive: vi.fn(),
        ...overrides,
    };
}

const text = async (response: Response) => response.text();

describe('isLaunchNavigation', () => {
    const navigate = { mode: 'navigate' } as Request;

    it('matches the start url of the installed app', () => {
        expect(
            isLaunchNavigation(
                navigate,
                new URL('https://app.test/dashboard?source=pwa'),
            ),
        ).toBe(true);
    });

    it.each([
        ['another page', 'https://app.test/invoices?source=pwa'],
        ['no marker', 'https://app.test/dashboard'],
        ['another marker', 'https://app.test/dashboard?source=home'],
        [
            'the address the launch screen hands over to',
            'https://app.test/dashboard?page=2',
        ],
    ])('does not match %s', (_name, url) => {
        expect(isLaunchNavigation(navigate, new URL(url))).toBe(false);
    });

    it('does not match a request that is not a navigation', () => {
        expect(
            isLaunchNavigation(
                { mode: 'cors' } as Request,
                new URL('https://app.test/dashboard?source=pwa'),
            ),
        ).toBe(false);
    });
});

describe('handleLaunch', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('serves a page that answers in time as it is', async () => {
        const launchScreen = vi.fn();
        const response = await handleLaunch(deps({ launchScreen }));

        expect(await text(response)).toBe('the real page');
        expect(launchScreen).not.toHaveBeenCalled();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('covers a slow start with the launch screen once the race is lost', async () => {
        const keepAlive = vi.fn();
        let answer!: (response: Response) => void;
        const network = () =>
            new Promise<Response>((resolve) => (answer = resolve));

        const result = handleLaunch(deps({ network, keepAlive }));
        await vi.advanceTimersByTimeAsync(LAUNCH_RACE_MS);

        expect(await text(await result)).toBe('the launch screen');
        expect(keepAlive).toHaveBeenCalledOnce();

        // The abandoned request finishing later is harmless.
        answer(page());
        await vi.advanceTimersByTimeAsync(10_000);
    });

    it('waits the full second before giving up on the page', async () => {
        const network = () => new Promise<Response>(() => {});
        let settled = false;
        const result = handleLaunch(deps({ network })).then((r) => {
            settled = true;
            return r;
        });

        await vi.advanceTimersByTimeAsync(LAUNCH_RACE_MS - 1);
        expect(settled).toBe(false);

        await vi.advanceTimersByTimeAsync(1);
        expect(await text(await result)).toBe('the launch screen');
    });

    it.each([502, 503, 504])(
        'covers a %i, which is what a server that is not up yet answers',
        async (status) => {
            const response = await handleLaunch(
                deps({
                    network: () =>
                        Promise.resolve(
                            new Response('bad gateway', { status }),
                        ),
                }),
            );

            expect(await text(response)).toBe('the launch screen');
        },
    );

    it.each([302, 401, 404, 500])(
        'serves a real %i as it is, since that is the app answering',
        async (status) => {
            const launchScreen = vi.fn();
            const response = await handleLaunch(
                deps({
                    launchScreen,
                    network: () =>
                        Promise.resolve(
                            new Response('app says so', { status }),
                        ),
                }),
            );

            expect(response.status).toBe(status);
            expect(launchScreen).not.toHaveBeenCalled();
        },
    );

    it('serves a redirect as it is (a signed-out launch goes to the login page)', async () => {
        const redirect = { status: 0, type: 'opaqueredirect' } as Response;
        const response = await handleLaunch(
            deps({ network: () => Promise.resolve(redirect) }),
        );

        expect(response).toBe(redirect);
    });

    it('shows the offline page, not the launch screen, when the network fails at once', async () => {
        const launchScreen = vi.fn();
        const response = await handleLaunch(
            deps({
                launchScreen,
                network: () => Promise.reject(new TypeError('Failed to fetch')),
            }),
        );

        expect(await text(response)).toBe('offline');
        expect(launchScreen).not.toHaveBeenCalled();
    });

    it('falls back to the slow page itself when there is no launch screen to show', async () => {
        let answer!: (response: Response) => void;
        const network = () =>
            new Promise<Response>((resolve) => (answer = resolve));

        const result = handleLaunch(
            deps({ network, launchScreen: () => Promise.resolve(undefined) }),
        );
        await vi.advanceTimersByTimeAsync(LAUNCH_RACE_MS);
        answer(page());

        expect(await text(await result)).toBe('the real page');
    });

    it('serves the 503 itself when there is no launch screen either', async () => {
        const response = await handleLaunch(
            deps({
                network: () =>
                    Promise.resolve(new Response('down', { status: 503 })),
                launchScreen: () => Promise.resolve(undefined),
            }),
        );

        expect(response.status).toBe(503);
    });

    it('shows the offline page if the slow page then fails with no launch screen to fall back on', async () => {
        let fail!: (error: Error) => void;
        const network = () =>
            new Promise<Response>((_resolve, reject) => (fail = reject));

        const result = handleLaunch(
            deps({ network, launchScreen: () => Promise.resolve(undefined) }),
        );
        await vi.advanceTimersByTimeAsync(LAUNCH_RACE_MS);
        fail(new TypeError('Failed to fetch'));

        expect(await text(await result)).toBe('offline');
    });

    it('does not leave an unhandled rejection when the abandoned request later fails', async () => {
        const unhandled = vi.fn();
        process.on('unhandledRejection', unhandled);

        let fail!: (error: Error) => void;
        const network = () =>
            new Promise<Response>((_resolve, reject) => (fail = reject));

        const result = handleLaunch(deps({ network }));
        await vi.advanceTimersByTimeAsync(LAUNCH_RACE_MS);
        await result;
        fail(new TypeError('Failed to fetch'));
        await vi.advanceTimersByTimeAsync(1000);

        expect(unhandled).not.toHaveBeenCalled();
        process.off('unhandledRejection', unhandled);
    });
});
