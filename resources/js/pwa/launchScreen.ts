/**
 * The launch screen decision, kept apart from sw.ts so it can be tested without
 * a service worker.
 *
 * A cold server (Cloud Run scaled to zero) takes about eight seconds to answer
 * the first request, and until it does the installed app has nothing to draw
 * but an empty window. So the launch navigation, and only that one, races the
 * network: an answer within a second is served as it is, and anything slower is
 * covered by the precached launch screen (resources/views/launch.blade.php),
 * which waits for the server and then loads the real page.
 */

/** The precached page. */
export const LAUNCH_URL = '/launch';

/** How long the real page gets before the launch screen steps in. */
export const LAUNCH_RACE_MS = 1000;

/** The manifest's start_url is `/dashboard?source=pwa`. */
const START_PATH = '/dashboard';

/** What a proxy or the platform answers while the server behind it is not up yet. */
const STARTING_UP = new Set([502, 503, 504]);

const SLOW = Symbol('slow');

/**
 * Only the launch itself: not the app's own navigations, and not the address
 * the launch screen sends the app to afterwards (it has no `source`), so that
 * handoff can never come back here.
 */
export function isLaunchNavigation(request: Request, url: URL): boolean {
    return (
        request.mode === 'navigate' &&
        url.pathname === START_PATH &&
        url.searchParams.get('source') === 'pwa'
    );
}

export interface LaunchDeps {
    /** The real page: the navigation preload if there is one, else a fetch. */
    network: () => Promise<Response>;
    /** The precached launch screen, if this worker has it. */
    launchScreen: () => Promise<Response | undefined>;
    /** What to show with no network at all. */
    offline: () => Response;
    /** Keeps the worker alive while the abandoned request finishes. */
    keepAlive: (work: Promise<unknown>) => void;
    raceMs?: number;
}

export async function handleLaunch(deps: LaunchDeps): Promise<Response> {
    const network = deps.network();
    let timer: ReturnType<typeof setTimeout> | undefined;
    const slow = new Promise<typeof SLOW>((resolve) => {
        timer = setTimeout(() => resolve(SLOW), deps.raceMs ?? LAUNCH_RACE_MS);
    });

    let first: Response | typeof SLOW;
    try {
        first = await Promise.race([network, slow]);
    } catch {
        // Failing fast is "offline", not "starting up": the offline page is
        // right, and waiting on a server that cannot be reached is not.
        return deps.offline();
    } finally {
        clearTimeout(timer);
    }

    if (first !== SLOW && !STARTING_UP.has(first.status)) {
        return first;
    }

    // The request keeps going either way; its answer is just not used.
    deps.keepAlive(network.catch(() => undefined));

    const screen = await deps.launchScreen();
    if (screen) {
        return screen;
    }

    // Nothing precached (a worker that has not finished installing): serve the real thing.
    return first === SLOW ? network.catch(() => deps.offline()) : first;
}
