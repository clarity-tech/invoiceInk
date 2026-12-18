import { vi } from 'vitest';

/** One server-sent event, as the server writes it. */
export function frame(event: string, data: unknown): string {
    return `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
}

interface FakeResponse {
    ok: boolean;
    status: number;
    headers: { get: (name: string) => string | null };
    body?: { getReader: () => unknown };
    json: () => Promise<unknown>;
}

function headers(contentType: string) {
    return {
        get: (name: string) =>
            name.toLowerCase() === 'content-type' ? contentType : null,
    };
}

/** A refused request: JSON `{ message }` with a status, before any stream. */
export function failure(
    status: number,
    body: unknown = {},
    contentType = 'application/json',
): FakeResponse {
    return {
        ok: false,
        status,
        headers: headers(contentType),
        json: async () => body,
    };
}

/** A 200 that is not the stream: what a redirect to the login page comes back as. */
export function htmlPage(): FakeResponse {
    return {
        ok: true,
        status: 200,
        headers: headers('text/html; charset=UTF-8'),
        json: async () => {
            throw new SyntaxError('Unexpected token <');
        },
    };
}

/** A JSON answer to a plain request (history, a conversation). */
export function jsonResponse(body: unknown, status = 200): FakeResponse {
    return {
        ok: status >= 200 && status < 300,
        status,
        headers: headers('application/json'),
        json: async () => body,
    };
}

/**
 * A response whose body you feed by hand, one chunk at a time, and end when
 * you like. Reading it rejects with an AbortError once `signal` aborts, as a
 * real fetch body does. Chunks may be strings or raw bytes.
 */
export function controllableStream(signal?: AbortSignal) {
    const encoder = new TextEncoder();
    const queue: Uint8Array[] = [];
    let ended = false;
    let aborted = false;
    let waiting: {
        resolve: (value: { done: boolean; value?: Uint8Array }) => void;
        reject: (error: unknown) => void;
    } | null = null;

    function abortError() {
        return new DOMException('The operation was aborted.', 'AbortError');
    }

    signal?.addEventListener('abort', () => {
        aborted = true;
        waiting?.reject(abortError());
        waiting = null;
    });

    function settle() {
        if (!waiting) {
            return;
        }

        if (queue.length > 0) {
            waiting.resolve({ done: false, value: queue.shift() });
            waiting = null;
        } else if (ended) {
            waiting.resolve({ done: true });
            waiting = null;
        }
    }

    const reader = {
        read: () =>
            new Promise<{ done: boolean; value?: Uint8Array }>(
                (resolve, reject) => {
                    if (aborted) {
                        reject(abortError());

                        return;
                    }

                    waiting = { resolve, reject };
                    settle();
                },
            ),
        cancel: vi.fn(async () => {}),
    };

    const response: FakeResponse = {
        ok: true,
        status: 200,
        headers: headers('text/event-stream'),
        body: { getReader: () => reader },
        json: async () => ({}),
    };

    return {
        response,
        reader,
        push(chunk: string | Uint8Array) {
            queue.push(
                typeof chunk === 'string' ? encoder.encode(chunk) : chunk,
            );
            settle();
        },
        end() {
            ended = true;
            settle();
        },
    };
}

/** A finished stream: every chunk already queued, and then the end. */
export function streamOf(...chunks: (string | Uint8Array)[]) {
    const stream = controllableStream();

    chunks.forEach((chunk) => stream.push(chunk));
    stream.end();

    return stream.response;
}
