import { flushPromises, mount, type DOMWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import { DropdownMenu, DropdownMenuItem } from '@/Components/ui/dropdown-menu';

/**
 * A row's actions: a control before the menu, then the menu with an ordinary
 * item and a destructive one. Each item records where focus was when its
 * action ran, which is what a dialog opened from it would return to.
 */
function mountMenu() {
    const focusedOnSelect: (Element | null)[] = [];

    const Host = defineComponent({
        components: { DropdownMenu, DropdownMenuItem },
        setup() {
            return {
                record: () => focusedOnSelect.push(document.activeElement),
            };
        },
        template: `
            <div>
                <button type="button">Edit</button>
                <DropdownMenu label="More actions for Acme Labs">
                    <DropdownMenuItem @select="record">Duplicate</DropdownMenuItem>
                    <DropdownMenuItem variant="destructive" @select="record">
                        Move to trash
                    </DropdownMenuItem>
                </DropdownMenu>
            </div>
        `,
    });

    const wrapper = mount(Host, { attachTo: document.body });
    const trigger = wrapper.get('[aria-haspopup="menu"]');

    return { wrapper, trigger, focusedOnSelect };
}

/**
 * Opens the menu with a click, then waits for the clock to move on before the
 * test presses anything.
 *
 * Vue ignores an event at a handler that was attached in the same millisecond
 * the event was first handled, so a click that renders a handler cannot also
 * set it off. A key pressed on an item reaches the item's own handler first
 * and then the menu's, which was attached when the menu opened. Pressed in
 * the same millisecond, the menu never sees it. No person types that fast,
 * but a test does, so the keyboard tests below failed now and then.
 */
async function openByClick(trigger: Pick<DOMWrapper<Element>, 'trigger'>) {
    await trigger.trigger('click');
    await flushPromises();

    const openedAt = Date.now();
    while (Date.now() === openedAt) {
        await new Promise((resolve) => setTimeout(resolve, 1));
    }
}

function menu(): HTMLElement | null {
    return document.querySelector('[role="menu"]');
}

function items(): HTMLElement[] {
    return Array.from(document.querySelectorAll('[role="menuitem"]'));
}

function press(target: Element, key: string, init: KeyboardEventInit = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...init,
    });
    target.dispatchEvent(event);

    return event;
}

describe('DropdownMenu', () => {
    it('renders an item as a link when asked, which Space activates', async () => {
        const selected: string[] = [];
        const Host = defineComponent({
            components: { DropdownMenu, DropdownMenuItem },
            setup: () => ({ selected }),
            template: `
                <DropdownMenu label="More actions for Acme Labs">
                    <DropdownMenuItem as="a" href="/invoices/create?from=7" @select="selected.push('duplicate')">
                        Duplicate
                    </DropdownMenuItem>
                </DropdownMenu>
            `,
        });
        const wrapper = mount(Host, { attachTo: document.body });

        await wrapper.get('[aria-haspopup="menu"]').trigger('click');
        await flushPromises();

        const link = document.querySelector('[role="menuitem"]') as HTMLElement;
        expect(link.tagName).toBe('A');
        expect(link.getAttribute('href')).toBe('/invoices/create?from=7');
        expect(link.hasAttribute('type')).toBe(false);

        // jsdom does not navigate; the click is what a real browser follows.
        link.addEventListener('click', (event) => event.preventDefault());
        press(link, ' ');
        await flushPromises();

        expect(selected).toEqual(['duplicate']);
        expect(menu()).toBeNull();
        wrapper.unmount();
    });

    it('draws its own trigger icon when given one, and "⋯" otherwise', () => {
        const { wrapper, trigger } = mountMenu();

        expect(trigger.find('svg').classes()).toContain('lucide-ellipsis');
        wrapper.unmount();

        const Host = defineComponent({
            components: { DropdownMenu, DropdownMenuItem },
            template: `
                <DropdownMenu label="More ways to create">
                    <template #trigger><span data-test="chevron">v</span></template>
                    <DropdownMenuItem>New estimate</DropdownMenuItem>
                </DropdownMenu>
            `,
        });
        const custom = mount(Host, { attachTo: document.body });
        const customTrigger = custom.get('[aria-haspopup="menu"]');

        expect(customTrigger.find('[data-test="chevron"]').exists()).toBe(true);
        expect(customTrigger.find('svg').exists()).toBe(false);
        expect(customTrigger.attributes('aria-label')).toBe(
            'More ways to create',
        );
        custom.unmount();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('names the icon-only trigger and starts closed', () => {
        const { wrapper, trigger } = mountMenu();

        expect(trigger.attributes('aria-label')).toBe(
            'More actions for Acme Labs',
        );
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(trigger.attributes('aria-controls')).toBeUndefined();
        expect(menu()).toBeNull();

        wrapper.unmount();
    });

    it('opens on click with focus on the first item', async () => {
        const { wrapper, trigger } = mountMenu();

        await trigger.trigger('click');
        await flushPromises();

        expect(trigger.attributes('aria-expanded')).toBe('true');
        expect(trigger.attributes('aria-controls')).toBe(menu()?.id);
        expect(menu()?.getAttribute('aria-labelledby')).toBe(
            trigger.attributes('id'),
        );
        expect(document.activeElement).toBe(items()[0]);

        wrapper.unmount();
    });

    it('opens from the keyboard on the first or last item', async () => {
        const { wrapper, trigger } = mountMenu();

        expect(press(trigger.element, 'ArrowDown').defaultPrevented).toBe(true);
        await flushPromises();
        expect(document.activeElement).toBe(items()[0]);

        press(menu()!, 'Escape');
        await flushPromises();

        press(trigger.element, 'ArrowUp');
        await flushPromises();
        expect(document.activeElement).toBe(items()[1]);

        wrapper.unmount();
    });

    it('moves between items with the arrows, Home and End, wrapping', async () => {
        const { wrapper, trigger } = mountMenu();
        await openByClick(trigger);
        const [first, last] = items();

        press(first, 'ArrowDown');
        expect(document.activeElement).toBe(last);

        press(last, 'ArrowDown');
        expect(document.activeElement).toBe(first);

        press(first, 'ArrowUp');
        expect(document.activeElement).toBe(last);

        press(last, 'Home');
        expect(document.activeElement).toBe(first);

        press(first, 'End');
        expect(document.activeElement).toBe(last);

        wrapper.unmount();
    });

    it('closes on Escape and returns focus to the trigger', async () => {
        const { wrapper, trigger } = mountMenu();
        await openByClick(trigger);

        press(items()[0], 'Escape');
        await flushPromises();

        expect(menu()).toBeNull();
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(trigger.element);

        wrapper.unmount();
    });

    it('closes on Tab from the trigger, leaving the browser to move on', async () => {
        const { wrapper, trigger } = mountMenu();
        await openByClick(trigger);

        // Not prevented: the browser's Tab then carries focus from the
        // trigger to the next control instead of to the end of the page,
        // where the teleported menu lives.
        const tab = press(items()[0], 'Tab');
        await flushPromises();

        expect(tab.defaultPrevented).toBe(false);
        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(trigger.element);

        wrapper.unmount();
    });

    it('closes before running an action, with focus already on the trigger', async () => {
        const { wrapper, trigger, focusedOnSelect } = mountMenu();
        await trigger.trigger('click');
        await flushPromises();

        items()[1].click();
        await flushPromises();

        // A dialog opened by the action records this as the element to
        // return to; the menu item itself is about to be removed.
        expect(focusedOnSelect).toEqual([trigger.element]);
        expect(menu()).toBeNull();

        wrapper.unmount();
    });

    it('closes on a press outside without taking focus back', async () => {
        const { wrapper, trigger } = mountMenu();
        await trigger.trigger('click');
        await flushPromises();

        const elsewhere = wrapper.get('button:not([aria-haspopup])').element;
        elsewhere.dispatchEvent(
            new PointerEvent('pointerdown', { bubbles: true }),
        );
        (elsewhere as HTMLElement).focus();
        await flushPromises();

        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(elsewhere);

        wrapper.unmount();
    });

    it('stays open for a press inside the menu', async () => {
        const { wrapper, trigger } = mountMenu();
        await trigger.trigger('click');
        await flushPromises();

        items()[0].dispatchEvent(
            new PointerEvent('pointerdown', { bubbles: true }),
        );
        await flushPromises();

        expect(menu()).not.toBeNull();

        wrapper.unmount();
    });

    it('closes when its trigger is clicked again', async () => {
        const { wrapper, trigger } = mountMenu();
        await trigger.trigger('click');
        await flushPromises();
        await trigger.trigger('click');
        await flushPromises();

        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(trigger.element);

        wrapper.unmount();
    });

    describe('placement', () => {
        /** Lays out the trigger and the menu as a browser would. */
        function layOut(trigger: DOMRect) {
            vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(800);
            vi.spyOn(
                document.documentElement,
                'clientWidth',
                'get',
            ).mockReturnValue(390);
            vi.spyOn(
                Element.prototype,
                'getBoundingClientRect',
            ).mockImplementation(function (this: Element) {
                return this.getAttribute('role') === 'menu'
                    ? new DOMRect(0, 0, 180, 100)
                    : trigger;
            });
        }

        it('opens below the trigger, lined up with its right edge', async () => {
            layOut(new DOMRect(300, 200, 32, 32));
            const { wrapper, trigger } = mountMenu();
            await trigger.trigger('click');
            await flushPromises();

            expect(menu()!.style.top).toBe('236px');
            expect(menu()!.style.left).toBe('152px');

            wrapper.unmount();
        });

        it('flips above the trigger when there is no room below', async () => {
            layOut(new DOMRect(300, 740, 32, 32));
            const { wrapper, trigger } = mountMenu();
            await trigger.trigger('click');
            await flushPromises();

            expect(menu()!.style.top).toBe('636px');

            wrapper.unmount();
        });

        it('stays inside a narrow viewport', async () => {
            layOut(new DOMRect(4, 200, 32, 32));
            const { wrapper, trigger } = mountMenu();
            await trigger.trigger('click');
            await flushPromises();

            // Right-aligned it would start at -144px, off the screen.
            expect(menu()!.style.left).toBe('8px');

            wrapper.unmount();
        });
    });
});
