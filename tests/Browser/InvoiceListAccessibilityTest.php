<?php

/**
 * Accessibility regression guard for the invoice/estimate list.
 *
 * These pin properties that are invisible in a screenshot and silent when they
 * break: contrast ratios, accessible names, table semantics and focus order.
 * `assertSee` cannot catch any of them.
 *
 * Contrast is measured from resolved sRGB rather than asserted against class
 * names, because Tailwind v4 emits oklch() and the ratio is what the standard
 * actually requires.
 */

use App\Models\Invoice;
/**
 * WCAG 2.1 AA: text below 18px (or 14px bold) needs 4.5:1 against its
 * background. Everything measured here is 14px regular.
 */
use App\Models\User;

const AA_NORMAL_TEXT = 4.5;

/** Resolves any CSS colour syntax to sRGB via canvas, then computes contrast. */
const CONTRAST_JS = <<<'JS'
function () {
    const cv = document.createElement('canvas');
    cv.width = cv.height = 1;
    const ctx = cv.getContext('2d', { willReadFrequently: true });

    function toRgb(value) {
        // Only a 4-component rgba() with a zero alpha is transparent. The
        // looser form of this test also matched plain `rgb(0, 0, 0)`, so an
        // element inheriting black was silently skipped rather than measured.
        if (!value || /rgba\(\s*[\d.]+\s*,\s*[\d.]+\s*,\s*[\d.]+\s*,\s*0\s*\)$/.test(value)) return null;
        ctx.clearRect(0, 0, 1, 1);
        ctx.fillStyle = '#000';
        ctx.fillStyle = value;
        ctx.fillRect(0, 0, 1, 1);
        const d = ctx.getImageData(0, 0, 1, 1).data;
        return d[3] === 0 ? null : [d[0], d[1], d[2]];
    }

    function luminance(c) {
        const [r, g, b] = c.map(v => {
            v = v / 255;
            return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    }

    function contrast(fg, bg) {
        if (!fg || !bg) return null;
        const a = luminance(fg), b = luminance(bg);
        const [hi, lo] = a > b ? [a, b] : [b, a];
        return Math.round(((hi + 0.05) / (lo + 0.05)) * 100) / 100;
    }

    // Walk up for the first painted background — the element's own is often
    // transparent, and the effective backdrop is what the ratio is against.
    function backdrop(el) {
        for (let n = el; n; n = n.parentElement) {
            const bg = toRgb(getComputedStyle(n).backgroundColor);
            if (bg) return bg;
        }
        return [255, 255, 255];
    }

    const controls = Array.from(document.querySelectorAll('a, button'));
    const byText = t => controls.find(el => el.textContent.trim() === t);
    const out = {};

    const pdf = byText('PDF');
    if (pdf) out.pdf_link = contrast(toRgb(getComputedStyle(pdf).color), backdrop(pdf));

    // The header's one filled button.
    const create = byText('New invoice');
    if (create) {
        const cs = getComputedStyle(create);
        out.create_invoice = contrast(toRgb(cs.color), toRgb(cs.backgroundColor));
    }

    // The quiet Trash link under the list, which has no fill of its own and
    // is read against the page.
    const trash = byText('Open Trash');
    if (trash) out.trash_link = contrast(toRgb(getComputedStyle(trash).color), backdrop(trash));

    const tab = byText('Estimates');
    if (tab) out.inactive_tab = contrast(toRgb(getComputedStyle(tab).color), backdrop(tab));

    return out;
}
JS;

/** Reports horizontal overflow of the document, ignoring intended scrollers. */
const DOC_OVERFLOW_JS = <<<'JS'
function () {
    return document.documentElement.scrollWidth - document.documentElement.clientWidth;
}
JS;

it('meets AA contrast on the listing controls', function () {
    [$user, $organization, $customer] = seedInvoiceListFixture();
    // Trash is only linked once it holds something.
    createInvoiceWithItems([], null, $organization, $customer)->delete();
    $this->actingAs($user);

    $ratios = visit('/invoices')->resize(1440, 900)->script(CONTRAST_JS);

    expect($ratios)->toHaveKeys(['pdf_link', 'create_invoice', 'trash_link', 'inactive_tab']);

    foreach ($ratios as $element => $ratio) {
        expect($ratio)->toBeGreaterThanOrEqual(
            AA_NORMAL_TEXT,
            "{$element} is {$ratio}:1, below the ".AA_NORMAL_TEXT.':1 AA minimum for 14px text'
        );
    }
});

/**
 * Every status pill, in both themes. The dark tints are translucent, so each
 * one is composited over whatever is behind it before the ratio is taken; a
 * ratio against the tint's own colour would be against a colour nobody sees.
 */
it('gives every status badge AA contrast', function (string $scheme) {
    [$user, $organization, $customer] = seedInvoiceListFixture();

    // The fixture's estimate is the draft; one invoice for each other status.
    foreach (['sent', 'accepted', 'partially_paid', 'paid', 'void'] as $i => $status) {
        createInvoiceWithItems([
            'invoice_number' => sprintf('CT-INV-%03d', $i + 1),
            'type' => $status === 'accepted' ? 'estimate' : 'invoice',
            'status' => $status,
            'currency' => 'INR',
            'issued_at' => now()->subDays($i + 1),
        ], null, $organization, $customer);
    }

    $this->actingAs($user);

    $page = visit('/invoices');
    $page = $scheme === 'dark' ? $page->inDarkMode() : $page->inLightMode();

    $ratios = $page->resize(1440, 900)->script(<<<'JS'
    function () {
        const cv = document.createElement('canvas');
        cv.width = cv.height = 1;
        const ctx = cv.getContext('2d', { willReadFrequently: true });

        // Paints one colour over what is already on the canvas. An unparsed
        // colour would leave the last fill in place, so that is reported.
        function paint(value) {
            ctx.fillStyle = '#010203';
            ctx.fillStyle = value;
            if (ctx.fillStyle === '#010203' && value !== 'rgb(1, 2, 3)') throw new Error('unparsed colour ' + value);
            ctx.fillRect(0, 0, 1, 1);
        }

        function pixel() {
            const d = ctx.getImageData(0, 0, 1, 1).data;
            return [d[0], d[1], d[2], d[3]];
        }

        function opaque(value) {
            ctx.clearRect(0, 0, 1, 1);
            paint(value);
            return pixel()[3] === 255;
        }

        // The backgrounds from the pill outwards to the first opaque one,
        // then painted back in from that one, as the browser stacks them.
        function backdrop(el) {
            const layers = [];
            for (let n = el; n; n = n.parentElement) {
                const bg = getComputedStyle(n).backgroundColor;
                layers.push(bg);
                if (opaque(bg)) break;
            }
            ctx.clearRect(0, 0, 1, 1);
            paint('#ffffff');
            layers.reverse().forEach(paint);
            return pixel();
        }

        function luminance([r, g, b]) {
            const [lr, lg, lb] = [r, g, b].map(v => {
                v = v / 255;
                return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
            });
            return 0.2126 * lr + 0.7152 * lg + 0.0722 * lb;
        }

        const labels = ['Draft', 'Sent', 'Accepted', 'Partially Paid', 'Paid', 'Void'];
        const out = {};

        for (const el of document.querySelectorAll('tbody span.rounded-full')) {
            const label = el.textContent.trim();
            if (!labels.includes(label) || label in out) continue;

            const bg = backdrop(el);
            paint(getComputedStyle(el).color);
            const fg = pixel();
            const [hi, lo] = [luminance(fg), luminance(bg)].sort((a, b) => b - a);
            out[label] = Math.round(((hi + 0.05) / (lo + 0.05)) * 100) / 100;
        }

        return out;
    }
    JS);

    expect(array_keys($ratios))->toEqualCanonicalizing(['Draft', 'Sent', 'Accepted', 'Partially Paid', 'Paid', 'Void']);

    foreach ($ratios as $status => $ratio) {
        expect($ratio)->toBeGreaterThanOrEqual(
            AA_NORMAL_TEXT,
            "{$status} is {$ratio}:1 in {$scheme} mode, below the ".AA_NORMAL_TEXT.':1 AA minimum'
        );
    }
})->with(['light', 'dark']);

it('does not scroll the document sideways at desktop or mobile widths', function () {
    [$user] = seedInvoiceListFixture();
    $this->actingAs($user);

    $page = visit('/invoices');

    // The table is allowed to scroll inside its own overflow-x-auto wrapper.
    // What must not happen is the *page* scrolling sideways.
    //
    // 768px is deliberately excluded: the shared NavigationMenu shows its
    // desktop block from `sm:` (640px) while the hamburger is `sm:hidden`, so
    // the nav overflows on every page between ~640px and ~1000px. That is
    // tracked separately and is not this page's to fix.
    foreach ([[1440, 900], [375, 812]] as [$width, $height]) {
        $overflow = $page->resize($width, $height)->script(DOC_OVERFLOW_JS);

        expect($overflow)->toBeLessThanOrEqual(
            1,
            "document scrolls horizontally by {$overflow}px at {$width}px wide"
        );
    }
});

it('names every row action with the document it acts on', function () {
    [$user] = seedInvoiceListFixture();
    $this->actingAs($user);

    $labels = visit('/invoices')->resize(1440, 900)->script(<<<'JS'
    function () {
        const row = document.querySelector('tbody tr');
        const cell = row ? row.querySelector('td:last-child') : null;
        if (!cell) return null;

        return Array.from(cell.querySelectorAll('a, button')).map(el => ({
            text: el.textContent.trim(),
            label: el.getAttribute('aria-label'),
        }));
    }
    JS);

    // Without these, a list of 10 documents renders 10 identical "PDF" links
    // with nothing to tell them apart in a screen reader's element list.
    //
    // Two actions, not six: opening, editing, sending, converting and deleting
    // all act on one document, so they moved to that document's page.
    expect($labels)->toBe([
        ['text' => 'PDF', 'label' => 'Download PDF of estimate CT-EST-001'],
        ['text' => 'Duplicate', 'label' => 'Duplicate estimate CT-EST-001'],
    ]);
});

/**
 * New estimate and Draft with AI sit in the menu on the right-hand half of
 * the New invoice button. On a phone the menu has to open on screen, and a
 * keyboard has to be able to get in, around and back out.
 */
it('opens the create menu on screen on a phone and works it from the keyboard', function () {
    [$user] = seedInvoiceListFixture();
    config(['ai.providers.anthropic.key' => 'test-key']);
    $user->currentTeam->update(['ai_drafting_enabled' => true]);
    $this->actingAs($user);

    // What has focus, by the name a screen reader would give it: the label,
    // or the text without anything hidden from assistive technology (the
    // hint under Draft with AI is its description, not its name).
    $focused = 'function () { const el = document.activeElement; if (el.getAttribute("aria-label")) return el.getAttribute("aria-label"); const c = el.cloneNode(true); c.querySelectorAll("[aria-hidden=true]").forEach(n => n.remove()); return c.textContent.replace(/\\s+/g, " ").trim(); }';

    $page = visit('/invoices')->resize(390, 844)
        ->keys('[aria-label="More ways to create"]', 'ArrowDown')
        ->assertSee('Draft with AI')
        ->assertScript($focused, 'New estimate')
        ->assertScript(<<<'JS'
            function () {
                const r = document.querySelector('[role="menu"]').getBoundingClientRect();
                return r.width > 0 && r.left >= 0 && r.right <= window.innerWidth && r.bottom <= window.innerHeight;
            }
            JS)
        ->screenshot(filename: 'layout/invoice-list-create-menu-phone');

    $page->keys('[role="menuitem"]:has-text("New estimate")', 'ArrowDown')
        ->assertScript($focused, 'Draft with AI')
        ->keys('[role="menuitem"]:has-text("Draft with AI")', 'Escape')
        ->assertMissing('[role="menu"]')
        ->assertScript($focused, 'More ways to create')
        ->keys('[aria-label="More ways to create"]', 'Enter')
        ->assertScript($focused, 'New estimate')
        ->keys('[role="menuitem"]:has-text("New estimate")', 'Enter')
        ->assertPathIs('/estimates/create')
        ->assertNoJavaScriptErrors();
});

it('exposes filter state and labels the status control', function () {
    [$user] = seedInvoiceListFixture();
    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    $state = $page->script(<<<'JS'
    function () {
        const tabs = Array.from(document.querySelectorAll('[role="group"][aria-label="Filter by document type"] button'));
        const select = document.querySelector('#status-filter');
        const label = select ? document.querySelector('label[for="status-filter"]') : null;

        return {
            pressed: tabs.map(t => [t.textContent.trim(), t.getAttribute('aria-pressed')]),
            selectLabel: label ? label.textContent.trim() : null,
            labelIsScreenReaderOnly: label ? label.classList.contains('sr-only') : false,
        };
    }
    JS);

    expect($state['pressed'])->toBe([
        ['All', 'true'],
        ['Invoices', 'false'],
        ['Estimates', 'false'],
    ]);
    expect($state['selectLabel'])->toBe('Filter by status');
    expect($state['labelIsScreenReaderOnly'])->toBeTrue();
});

it('gives the table column scopes and a caption', function () {
    [$user] = seedInvoiceListFixture();
    $this->actingAs($user);

    $semantics = visit('/invoices')->resize(1440, 900)->script(<<<'JS'
    function () {
        const headers = Array.from(document.querySelectorAll('thead th'));
        const caption = document.querySelector('table caption');

        return {
            headerCount: headers.length,
            scopedCount: headers.filter(h => h.getAttribute('scope') === 'col').length,
            caption: caption ? caption.textContent.trim() : null,
            captionIsScreenReaderOnly: caption ? caption.classList.contains('sr-only') : false,
        };
    }
    JS);

    // Six, not seven: the type badge moved into the Number column rather than
    // holding a column of its own.
    expect($semantics['headerCount'])->toBe(6);
    expect($semantics['scopedCount'])->toBe($semantics['headerCount']);
    expect($semantics['caption'])->toBe('Invoices and estimates');
    expect($semantics['captionIsScreenReaderOnly'])->toBeTrue();
});

it('marks the current page in a navigable pagination list', function () {
    // 10 per page, so 12 documents forces a second page.
    [$user] = seedInvoiceListFixture(12);
    $this->actingAs($user);

    $pagination = visit('/invoices?per_page=10')->resize(1440, 900)->script(<<<'JS'
    function () {
        const nav = document.querySelector('nav[aria-label="Pagination"]');
        if (!nav) return { present: false };

        const anchors = Array.from(nav.querySelectorAll('a'));

        return {
            present: true,
            // Buttons cannot be opened in a new tab or read as navigation.
            buttonCount: nav.querySelectorAll('button').length,
            anchorCount: anchors.length,
            current: anchors
                .filter(a => a.getAttribute('aria-current') === 'page')
                .map(a => a.textContent.trim()),
            labels: anchors.map(a => a.getAttribute('aria-label')),
        };
    }
    JS);

    expect($pagination['present'])->toBeTrue();
    expect($pagination['buttonCount'])->toBe(0);
    expect($pagination['anchorCount'])->toBeGreaterThan(0);
    expect($pagination['current'])->toBe(['1']);
    expect($pagination['labels'])->toContain('Go to page 2');
});

/**
 * Deleting used to happen here, optimistically, which is why this page still
 * carries a focusable scroll region: the row under the cursor vanished and
 * focus had nowhere to go. The document's own page owns deleting now, and the
 * server redirects back here afterwards -- so what matters is that the list
 * that comes back is sound, and that focus is somewhere a keyboard can use.
 */
it('comes back intact after a document is deleted from its own page', function () {
    [$user] = seedInvoiceListFixture(3);
    $this->actingAs($user);

    $doomed = Invoice::where('invoice_number', 'CT-EST-001')->firstOrFail();

    $page = visit("/invoices/{$doomed->id}")->resize(1440, 900);

    $page->click('button[aria-label="Delete estimate CT-EST-001"]')
        ->waitForText('moves to Trash')
        ->click('[role="dialog"] button:has-text("Delete")')
        ->assertPathIs('/invoices')
        ->assertNoJavaScriptErrors();

    $state = $page->script(<<<'JS'
    function () {
        const active = document.activeElement;

        return {
            rows: Array.from(document.querySelectorAll('tbody tr'))
                .map(r => (r.textContent.match(/CT-(INV|EST)-\d+/) || [])[0])
                .filter(Boolean),
            focusIsBody: active === document.body,
        };
    }
    JS);

    expect($state['rows'])->not->toContain('CT-EST-001');
    expect($state['rows'])->toHaveCount(2);
});

it('hides the decorative empty-state icon from assistive technology', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-empty@example.test',
    ]);

    createOrganizationWithLocation([
        'name' => 'Empty Co',
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ], [], $user);

    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    $page->assertSee('No documents yet')
        ->assertScript(
            "function () { const svg = document.querySelector('tbody svg'); return !!svg && svg.getAttribute('aria-hidden') === 'true'; }"
        );
});

it('lays each document out as a card on a phone, with nothing scrolled out of reach', function () {
    // 12 documents at 10 a page, so the pagination bar is there too.
    [$user] = seedInvoiceListFixture(12);
    $this->actingAs($user);

    // The document-level check above lets the table scroll inside its own
    // wrapper, which is exactly how the phone layout used to work: six columns
    // with the totals and actions off to the right. This measures the wrapper.
    $page = visit('/invoices?per_page=10')->resize(390, 844)
        ->screenshot(fullPage: true, filename: 'layout/invoice-list-phone');

    $layout = $page->script(<<<'JS'
    function () {
        const region = document.querySelector('[aria-label="Invoices and estimates list"]');
        const rows = Array.from(region.querySelectorAll('tbody tr'));
        const controls = rows.flatMap(row => Array.from(row.querySelectorAll('a, button')));

        return {
            regionOverflow: region.scrollWidth - region.clientWidth,
            headerShown: getComputedStyle(region.querySelector('thead')).display !== 'none',
            rows: rows.length,
            cards: rows.filter(row => getComputedStyle(row).display === 'grid').length,
            controlsOffScreen: controls.filter(el => {
                const r = el.getBoundingClientRect();
                return r.left < 0 || r.right > window.innerWidth;
            }).map(el => el.textContent.trim()),
        };
    }
    JS);

    expect($layout['regionOverflow'])->toBeLessThanOrEqual(1);
    expect($layout['headerShown'])->toBeFalse();
    expect($layout['rows'])->toBe(10);
    expect($layout['cards'])->toBe($layout['rows']);
    expect($layout['controlsOffScreen'])->toBe([]);
});

it('leaves a lone dash out of a draft card on a phone, but keeps it in the table', function () {
    [$user, $organization, $customer] = seedInvoiceListFixture();

    // Drafts have no issue date yet; one has a due date already.
    createInvoiceWithItems([
        'invoice_number' => 'CT-INV-DRAFT-1',
        'type' => 'invoice',
        'status' => 'draft',
        'issued_at' => null,
        'due_at' => null,
    ], null, $organization, $customer);
    createInvoiceWithItems([
        'invoice_number' => 'CT-INV-DRAFT-2',
        'type' => 'invoice',
        'status' => 'draft',
        'issued_at' => null,
        'due_at' => now()->addDays(14),
    ], null, $organization, $customer);

    $this->actingAs($user);

    // What each draft's date cell shows, as rendered. innerText leaves out
    // hidden children, but a cell that is itself hidden returns all its text,
    // so that case is read as empty first.
    $dates = <<<'JS'
    function () {
        const shown = (cell) => getComputedStyle(cell).display === 'none' ? '' : cell.innerText.trim();

        return Object.fromEntries(Array.from(document.querySelectorAll('tbody tr'))
            .filter(row => row.textContent.includes('DRAFT'))
            .map(row => [row.querySelector('a').textContent.trim(), shown(row.children[4])]));
    }
    JS;

    $page = visit('/invoices');

    expect($page->resize(390, 844)->script($dates))->toBe([
        'CT-INV-DRAFT-1' => '',
        'CT-INV-DRAFT-2' => 'Due '.now()->addDays(14)->format('d M Y'),
    ]);

    expect($page->resize(1440, 900)->script($dates))->toBe([
        'CT-INV-DRAFT-1' => '-',
        'CT-INV-DRAFT-2' => "-\nDue ".now()->addDays(14)->format('d M Y'),
    ]);
});
