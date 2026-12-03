import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';

const mockUsePage = vi.fn();

// The component subscribes to Inertia's visit events, so the mock supplies a
// router whose `on` hands back an unsubscribe the way the real one does.
const mockRouterOn = vi.fn(
    (_event: string, _callback: (event?: unknown) => void) => vi.fn(),
);

/** Fires a router event at whatever the component subscribed to it. */
function fire(event: string, detail?: unknown) {
    for (const [name, callback] of mockRouterOn.mock.calls) {
        if (name === event) {
            callback({ detail });
        }
    }
}

/** A visit as the `start` event carries it, with only what the component reads. */
function visit(only: string[] = [], except: string[] = []) {
    return { visit: { only, except } };
}

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => mockUsePage(),
    // Called rather than passed: `vi.mock` is hoisted above the const above,
    // so the factory must not read it until it runs.
    router: {
        on: (event: string, callback: (event?: unknown) => void) =>
            mockRouterOn(event, callback),
    },
}));

import FlashMessages from '@/Components/FlashMessages.vue';

describe('FlashMessages', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        mockRouterOn.mockClear();
        mockUsePage.mockReturnValue({
            props: { flash: { success: null, error: null, message: null } },
        });
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('renders nothing when no flash messages', () => {
        const wrapper = mount(FlashMessages);
        expect(wrapper.find('.rounded-md').exists()).toBe(false);
    });

    it('renders success flash with green styling', () => {
        mockUsePage.mockReturnValue({
            props: { flash: { success: 'Saved!', error: null, message: null } },
        });
        const wrapper = mount(FlashMessages);
        expect(wrapper.text()).toContain('Saved!');
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(true);
    });

    it('renders error flash with red styling', () => {
        mockUsePage.mockReturnValue({
            props: {
                flash: { success: null, error: 'Failed!', message: null },
            },
        });
        const wrapper = mount(FlashMessages);
        expect(wrapper.text()).toContain('Failed!');
        expect(wrapper.find('.bg-destructive-soft\\/50').exists()).toBe(true);
    });

    it('renders info message with blue styling', () => {
        mockUsePage.mockReturnValue({
            props: { flash: { success: null, error: null, message: 'FYI' } },
        });
        const wrapper = mount(FlashMessages);
        expect(wrapper.text()).toContain('FYI');
        expect(wrapper.find('.bg-info-soft\\/50').exists()).toBe(true);
    });

    it('auto-hides after 4 seconds', async () => {
        mockUsePage.mockReturnValue({
            props: { flash: { success: 'Done', error: null, message: null } },
        });
        const wrapper = mount(FlashMessages);
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(true);

        vi.advanceTimersByTime(4000);
        await wrapper.vm.$nextTick();

        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(false);
    });

    /**
     * Saving twice on an edit page sends the same words back twice. Inertia
     * hands the component the previous object whenever a prop comes back
     * deep-equal, so nothing about the value changes and the second save used
     * to confirm itself silently. The visit event is what it listens to.
     */
    it('says it again when the next response repeats the message', async () => {
        mockUsePage.mockReturnValue({
            props: {
                flash: { success: 'Saved!', error: null, message: null },
            },
        });
        const wrapper = mount(FlashMessages);
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(true);

        vi.advanceTimersByTime(4000);
        await wrapper.vm.$nextTick();
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(false);

        fire('start', visit());
        fire('success');
        await wrapper.vm.$nextTick();

        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(true);
    });

    /**
     * A partial reload leaves the flash prop at its last value, so the page
     * still holds news that has already been shown. A send settling on the
     * document page reloads only the invoice, and used to repeat "Sending the
     * invoice." beside "Email sent".
     */
    it('stays quiet after a partial reload that did not ask for the flash', async () => {
        mockUsePage.mockReturnValue({
            props: {
                flash: {
                    success: 'Sending the invoice.',
                    error: null,
                    message: null,
                },
            },
        });
        const wrapper = mount(FlashMessages);

        vi.advanceTimersByTime(4000);
        await wrapper.vm.$nextTick();

        fire('start', visit(['invoice', 'emailSending']));
        fire('success');
        await wrapper.vm.$nextTick();
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(false);

        fire('start', visit([], ['flash']));
        fire('success');
        await wrapper.vm.$nextTick();
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(false);

        // One that asks for it gets the server's word, as a full visit does.
        fire('start', visit(['invoice', 'flash']));
        fire('success');
        await wrapper.vm.$nextTick();
        expect(wrapper.find('.bg-success-soft\\/50').exists()).toBe(true);
    });
});
