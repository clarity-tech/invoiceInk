<?php

use App\Models\Invoice;
use App\Models\User;

/**
 * A row keeps PDF as a word and puts Duplicate and reminders behind a "⋯"
 * menu; an overdue row also shows Remind, in a slot every row keeps. These
 * cover what only a real browser can show: where each control lands, and a
 * menu that has to escape the table's scroll area on its last rows.
 */
function seedRowActionsFixture(int $paid = 0): User
{
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-row-actions@example.test',
    ]);

    $organization = createOrganizationWithLocation([
        'currency' => 'INR',
        'setup_completed_at' => now(),
    ], [], $user);

    $customer = createCustomerWithLocation([
        'name' => 'Northwind Traders',
        'emails' => [['name' => 'Accounts', 'email' => 'accounts@northwind.test']],
    ], [], $organization);

    createInvoiceWithItems([
        'invoice_number' => 'CT-INV-LATE',
        'status' => 'sent',
        'issued_at' => now()->subDays(40),
        'due_at' => now()->subDays(10),
    ], null, $organization, $customer)->forceFill(['created_at' => now()])->saveQuietly();

    createInvoiceWithItems([
        'invoice_number' => 'CT-INV-CURRENT',
        'status' => 'sent',
        'issued_at' => now()->subDays(2),
        'due_at' => now()->addDays(28),
        'email_recipients' => [],
    ], null, $organization, $customer)->forceFill(['created_at' => now()->subMinute()])->saveQuietly();

    // Older, settled documents below them, so the last row sits at the
    // bottom of the table.
    for ($i = 1; $i <= $paid; $i++) {
        createInvoiceWithItems([
            'invoice_number' => sprintf('CT-INV-PAID-%02d', $i),
            'status' => 'paid',
            'issued_at' => now()->subDays(60 + $i),
            'due_at' => now()->subDays(30 + $i),
            'amount_paid' => 11800,
        ], null, $organization, $customer)->forceFill(['created_at' => now()->subMinutes(1 + $i)])->saveQuietly();
    }

    return $user;
}

const ROW_ACTIONS_JS = <<<'JS'
function () {
    const rows = Array.from(document.querySelectorAll('tbody tr'));

    return Object.fromEntries(rows.map(row => {
        const number = row.querySelector('a').textContent.trim();
        const place = (selector) => {
            const el = row.querySelector(selector);
            if (!el) return null;
            const r = el.getBoundingClientRect();
            return { left: Math.round(r.left), width: Math.round(r.width) };
        };

        return [number, {
            pdf: place('a[aria-label^="Download PDF"]'),
            more: place('button[aria-label^="More actions"]'),
            remind: place('a[aria-label^="Remind"]'),
        }];
    }));
}
JS;

it('keeps PDF and the menu in the same place whether or not the row can be reminded', function () {
    $this->actingAs(seedRowActionsFixture());

    $page = visit('/invoices')->assertNoJavaScriptErrors();

    // A phone matters as much as a desktop here: its actions start from the
    // left, so a "Remind" in front of them pushed the rest along.
    foreach ([[1440, 900], [390, 844]] as [$width, $height]) {
        $places = $page->resize($width, $height)->script(ROW_ACTIONS_JS);

        $late = $places['CT-INV-LATE'];
        $current = $places['CT-INV-CURRENT'];

        expect($late['remind'])->not->toBeNull("no Remind at {$width}px")
            ->and($current['remind'])->toBeNull()
            ->and($current['pdf'])->toBe($late['pdf'], "PDF moved at {$width}px")
            ->and($current['more'])->toBe($late['more'], "the menu moved at {$width}px");
    }
});

it('opens the menu of the last row in full, above the row when there is no room below', function () {
    $this->actingAs(seedRowActionsFixture(paid: 8));

    $page = visit('/invoices')->resize(1440, 700);

    // The last row's trigger at the very bottom of the window.
    $page->script("() => document.querySelector('button[aria-label=\"More actions for invoice CT-INV-PAID-08\"]').scrollIntoView({ block: 'end' })");
    $page->click('button[aria-label="More actions for invoice CT-INV-PAID-08"]');

    $menu = $page->script(<<<'JS'
    function () {
        const trigger = document.querySelector('button[aria-label="More actions for invoice CT-INV-PAID-08"]');
        const menu = document.querySelector('[role="menu"]');
        if (!menu) return null;

        const box = menu.getBoundingClientRect();
        const region = document.querySelector('[aria-label="Invoices and estimates list"]');

        return {
            expanded: trigger.getAttribute('aria-expanded'),
            above: box.bottom <= trigger.getBoundingClientRect().top,
            onScreen: box.top >= 0 && box.bottom <= window.innerHeight && box.right <= window.innerWidth,
            // What a click at each item's centre would land on: the item
            // itself, not the table drawn over it or nothing at all.
            reachable: Array.from(menu.querySelectorAll('[role="menuitem"]')).map(item => {
                const r = item.getBoundingClientRect();
                return document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) === item;
            }),
            focused: document.activeElement.textContent.trim(),
            regionOverflow: region.scrollWidth - region.clientWidth,
        };
    }
    JS);

    expect($menu)->toBe([
        'expanded' => 'true',
        'above' => true,
        'onScreen' => true,
        'reachable' => [true],
        'focused' => 'Duplicate',
        'regionOverflow' => 0,
    ]);

    $page->keys('[role="menuitem"]', 'Escape');

    expect($page->script(<<<'JS'
    function () {
        return {
            open: !!document.querySelector('[role="menu"]'),
            focus: document.activeElement.getAttribute('aria-label'),
        };
    }
    JS))->toBe([
        'open' => false,
        'focus' => 'More actions for invoice CT-INV-PAID-08',
    ]);
});

it('keeps the menu items real links, so they open in a new tab like the row did', function () {
    $this->actingAs(seedRowActionsFixture());

    $id = Invoice::where('invoice_number', 'CT-INV-CURRENT')->value('id');

    $page = visit('/invoices')->resize(1440, 900)
        ->click('button[aria-label="More actions for invoice CT-INV-CURRENT"]');

    $items = $page->script(<<<'JS'
    function () {
        return Array.from(document.querySelectorAll('[role="menu"] [role="menuitem"]'))
            .map(item => [item.textContent.trim(), item.tagName, item.getAttribute('href')]);
    }
    JS);

    expect($items)->toBe([
        ['Duplicate', 'A', "/invoices/{$id}/duplicate"],
        ['Send a reminder', 'A', "/invoices/{$id}?remind=1"],
    ]);
});

it('opens Duplicate from the menu with the keyboard alone', function () {
    $this->actingAs(seedRowActionsFixture());

    $page = visit('/invoices')->resize(1440, 900);

    $page->script("() => document.querySelector('button[aria-label=\"More actions for invoice CT-INV-CURRENT\"]').focus()");
    $page->keys('button[aria-label="More actions for invoice CT-INV-CURRENT"]', 'Enter')
        ->keys('[role="menuitem"]:has-text("Duplicate")', 'Enter')
        ->waitForText('Reviewing a copy of CT-INV-CURRENT')
        ->assertPathIs('/invoices/create')
        ->assertNoJavaScriptErrors();
});

it('reminds about an invoice that is not late yet from the menu', function () {
    $this->actingAs(seedRowActionsFixture());

    // The row has no Remind button -- it is not overdue -- but the menu still
    // offers one, and its page drafts a reminder rather than an overdue notice.
    visit('/invoices')->resize(1440, 900)
        ->assertMissing('a[aria-label="Remind invoice CT-INV-CURRENT"]')
        ->click('button[aria-label="More actions for invoice CT-INV-CURRENT"]')
        ->click('[role="menuitem"]:has-text("Send a reminder")')
        ->waitForText('Email to Northwind Traders')
        ->assertSee('accounts@northwind.test')
        ->assertNoJavaScriptErrors();
});
