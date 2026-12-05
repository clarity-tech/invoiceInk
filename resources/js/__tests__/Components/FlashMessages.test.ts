import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';

const mockUsePage = vi.fn();

// The component subscribes to Inertia's visit events, so the mock supplies a
// router whose `on` hands back an unsubscribe the way the real one does.
const mockRouterOn = vi.fn(
    (_event: string, _callback: (event?: unknown) => void) => vi.fn(),
);

const mockRouterPost = vi.fn();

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
        post: (...args: unknown[]) => mockRouterPost(...args),
    },
}));

import FlashMessages from '@/Components/FlashMessages.vue';

describe('FlashMessages', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        mockRouterOn.mockClear();
        mockRouterPost.mockClear();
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

    describe('with a Restore action', () => {
        const deleted = {
            success: 'Invoice INV-26014 moved to Trash.',
            error: null,
            message: null,
            restore: '/invoices/7/restore',
        };

        const box = '.bg-success-soft\\/50';

        it('offers Restore only when the message carries a restore URL', () => {
            mockUsePage.mockReturnValue({
                props: { flash: { ...deleted, restore: null } },
            });
            expect(mount(FlashMessages).find('button').exists()).toBe(false);

            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const button = mount(FlashMessages).find('button');

            expect(button.exists()).toBe(true);
            expect(button.attributes('type')).toBe('button');
            expect(button.text()).toBe('Restore');
        });

        it('says what Restore restores when it is reached on its own', () => {
            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const wrapper = mount(FlashMessages);

            const describedBy = wrapper
                .find('button')
                .attributes('aria-describedby');

            expect(describedBy).toBeTruthy();
            expect(wrapper.find(`[id="${describedBy}"]`).text()).toBe(
                'Invoice INV-26014 moved to Trash.',
            );
        });

        it('posts to the restore URL, keeping the scroll position', async () => {
            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const wrapper = mount(FlashMessages);

            await wrapper.find('button').trigger('click');

            expect(mockRouterPost).toHaveBeenCalledOnce();
            expect(mockRouterPost).toHaveBeenCalledWith(
                '/invoices/7/restore',
                {},
                { preserveScroll: true },
            );
        });

        it('stays up for ten seconds rather than four', async () => {
            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const wrapper = mount(FlashMessages);

            vi.advanceTimersByTime(4000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(true);

            vi.advanceTimersByTime(6000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(false);
        });

        it('stays up while the pointer is on it, then hides once it leaves', async () => {
            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const wrapper = mount(FlashMessages);

            vi.advanceTimersByTime(8000);
            await wrapper.find(box).trigger('pointerenter');

            vi.advanceTimersByTime(30000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(true);

            // Leaving gives the full time again rather than whatever was left,
            // which could be nothing.
            await wrapper.find(box).trigger('pointerleave');
            vi.advanceTimersByTime(9000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(true);

            vi.advanceTimersByTime(1000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(false);
        });

        it('stays up while Restore has keyboard focus, then hides once focus moves on', async () => {
            mockUsePage.mockReturnValue({ props: { flash: deleted } });
            const wrapper = mount(FlashMessages, { attachTo: document.body });

            const button = wrapper.find('button').element as HTMLButtonElement;
            button.focus();
            expect(document.activeElement).toBe(button);

            vi.advanceTimersByTime(30000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(true);

            button.blur();
            vi.advanceTimersByTime(10000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(false);

            wrapper.unmount();
        });

        /**
         * Clicking Restore puts the pointer on the message, and the reply
         * replaces the message under it without the pointer ever leaving. A
         * hold that outlived its message kept "restored successfully" up for
         * good.
         */
        it('lets the reply that replaces it hide on time', async () => {
            const page = reactive({ props: { flash: { ...deleted } } });
            mockUsePage.mockReturnValue(page);
            const wrapper = mount(FlashMessages);

            await wrapper.find(box).trigger('pointerenter');

            page.props.flash = {
                success: 'Invoice restored successfully.',
                error: null,
                message: null,
                restore: null,
            } as typeof deleted & { restore: null };
            fire('start', visit());
            fire('success');
            await wrapper.vm.$nextTick();

            expect(wrapper.text()).toContain('Invoice restored successfully.');
            expect(wrapper.find('button').exists()).toBe(false);

            vi.advanceTimersByTime(4000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(false);
        });

        it('does not carry a hold over to the next message', async () => {
            const page = reactive({ props: { flash: { ...deleted } } });
            mockUsePage.mockReturnValue(page);
            const wrapper = mount(FlashMessages);

            await wrapper.find(box).trigger('pointerenter');

            // The next delete lands in the same box, under a pointer that
            // never left it as far as any event says.
            page.props.flash = {
                ...deleted,
                success: 'Invoice INV-26013 moved to Trash.',
                restore: '/invoices/6/restore',
            };
            fire('start', visit());
            fire('success');
            await wrapper.vm.$nextTick();

            vi.advanceTimersByTime(10000);
            await wrapper.vm.$nextTick();
            expect(wrapper.find(box).exists()).toBe(false);
        });

        it('does not hold a message that has nothing to act on', async () => {
            mockUsePage.mockReturnValue({
                props: {
                    flash: { success: 'Saved!', error: null, message: null },
                },
            });
            const wrapper = mount(FlashMessages);

            await wrapper.find(box).trigger('pointerenter');
            vi.advanceTimersByTime(4000);
            await wrapper.vm.$nextTick();

            expect(wrapper.find(box).exists()).toBe(false);
        });
    });
});
