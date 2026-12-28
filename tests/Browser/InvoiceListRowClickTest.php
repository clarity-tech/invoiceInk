<?php

use App\Models\Invoice;
use App\Models\User;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Playwright\Page;

/**
 * A whole row of the invoice list opens its document, through the number's
 * own link stretched over the row, so a click anywhere on it is a click on a
 * real link. These click where people click -- the total, the date, the empty
 * end of a row -- rather than on the number.
 *
 * @return array{0: User, 1: Invoice}
 */
function seedRowClickFixture(): array
{
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-row-click@example.test',
    ]);

    $organization = createOrganizationWithLocation([
        'currency' => 'INR',
        'setup_completed_at' => now(),
    ], [], $user);

    $customer = createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    $rows = [
        ['CT-INV-001', 'invoice', now()->subDays(10)],
        ['CT-INV-002', 'invoice', now()->addDays(20)],
        ['CT-EST-001', 'estimate', now()->addDays(30)],
    ];

    $invoices = [];
    foreach ($rows as $i => [$number, $type, $due]) {
        $invoices[$number] = createInvoiceWithItems([
            'invoice_number' => $number,
            'type' => $type,
            'status' => 'sent',
            'subject' => 'Patient kiosk software licences',
            'issued_at' => now()->subDays(40),
            'due_at' => $due,
        ], null, $organization, $customer);
        $invoices[$number]->forceFill(['created_at' => now()->subMinutes($i)])->saveQuietly();
    }

    return [$user, $invoices['CT-INV-002']];
}

/**
 * The Playwright page under a Pest page, for a click at a given point, which
 * Pest's own click() does not offer.
 */
function playwrightPage(object $page): Page
{
    if ($page instanceof PendingAwaitablePage) {
        $page->assertNoJavaScriptErrors();
        $page = (fn () => $this->waitablePage)->call($page);
    }

    return (fn () => $this->page)->call($page);
}

/** What a click at the middle of each part of the second row would land on. */
const ROW_POINTS_JS = <<<'JS'
function () {
    const row = document.querySelectorAll('tbody tr')[1];
    const cells = Array.from(row.children);
    const actions = cells[cells.length - 1];
    const hit = (x, y) => {
        const el = document.elementFromPoint(x, y);
        const link = el && el.closest('a');
        return link ? link.getAttribute('href') : (el ? el.tagName : null);
    };
    const middle = (el) => {
        const r = el.getBoundingClientRect();
        return [r.left + r.width / 2, r.top + r.height / 2];
    };

    // The actions cell's empty end: the side its buttons are not on.
    const box = actions.getBoundingClientRect();
    const buttons = actions.querySelector('div').getBoundingClientRect();
    const emptyX = buttons.left - box.left > box.right - buttons.right
        ? box.left + 4
        : box.right - 4;

    return {
        customer: hit(...middle(cells[1])),
        total: hit(...middle(cells[2])),
        status: hit(...middle(cells[3])),
        date: hit(...middle(cells[4])),
        actionsGap: hit(emptyX, buttons.top + buttons.height / 2),
    };
}
JS;

it('opens the document from anywhere on its row, at desktop and phone widths', function () {
    [$user, $invoice] = seedRowClickFixture();
    $this->actingAs($user);

    $page = visit('/invoices');
    $href = "/invoices/{$invoice->id}";

    foreach ([[1440, 900], [390, 844]] as [$width, $height]) {
        $points = $page->resize($width, $height)->script(ROW_POINTS_JS);

        expect($points)->toBe([
            'customer' => $href,
            'total' => $href,
            'status' => $href,
            'date' => $href,
            'actionsGap' => $href,
        ], "at {$width}px");
    }

    // And a real click on the second row's total opens that document, not
    // the first row's.
    $offset = $page->resize(1440, 900)->script(<<<'JS'
    function () {
        const row = document.querySelectorAll('tbody tr')[1];
        const link = row.querySelector('a').getBoundingClientRect();
        const total = row.children[2].getBoundingClientRect();
        return {
            x: Math.round(total.left + total.width / 2 - link.left),
            y: Math.round(total.top + total.height / 2 - link.top),
        };
    }
    JS);

    playwrightPage($page)->locator('tbody tr:nth-child(2) a[aria-label^="Open"]')
        ->click(['position' => $offset]);

    $page->waitForText('Download PDF')
        ->assertPathIs($href)
        ->assertNoJavaScriptErrors();
});

it("keeps the row's own buttons working", function () {
    [$user] = seedRowClickFixture();
    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    // Whatever controls the row carries, each is still what a click at its
    // centre reaches, not the row's link underneath.
    $targets = $page->script(<<<'JS'
    function () {
        const row = document.querySelector('tbody tr');

        return Object.fromEntries(Array.from(row.querySelectorAll('td:last-child a, td:last-child button')).map(control => {
            const r = control.getBoundingClientRect();
            const el = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
            return [control.getAttribute('aria-label'), el.closest('a, button') === control];
        }));
    }
    JS);

    expect($targets)->toHaveKeys([
        'Download PDF of invoice CT-INV-001',
        'Duplicate invoice CT-INV-001',
        'Remind invoice CT-INV-001',
    ])
        ->each->toBeTrue();

    $page->click('[aria-label="Remind invoice CT-INV-001"]')
        ->waitForText('Email to Lakeside Clinic')
        ->assertQueryStringHas('remind', '1');
});

it('leaves Cmd/Ctrl-click and middle-click to the browser', function () {
    [$user, $invoice] = seedRowClickFixture();
    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);
    $link = playwrightPage($page)->locator('tbody tr:nth-child(2) a[aria-label^="Open"]');

    $offset = $page->script(<<<'JS'
    function () {
        const row = document.querySelectorAll('tbody tr')[1];
        const link = row.querySelector('a').getBoundingClientRect();
        const date = row.children[4].getBoundingClientRect();
        return {
            x: Math.round(date.left + date.width / 2 - link.left),
            y: Math.round(date.top + date.height / 2 - link.top),
        };
    }
    JS);

    // Both open a new tab. Inertia leaves them alone, so this page stays put.
    $link->click(['position' => $offset, 'modifiers' => ['ControlOrMeta']]);
    $link->click(['position' => $offset, 'button' => 'middle']);

    $page->assertPathIs('/invoices')
        ->assertSee('CT-INV-002')
        ->assertNoJavaScriptErrors();
});

it('opens the document from the keyboard', function () {
    [$user, $invoice] = seedRowClickFixture();
    $this->actingAs($user);

    $page = visit('/invoices')->resize(1440, 900);

    $page->keys('a[aria-label="Open invoice CT-INV-002"]', 'Enter')
        ->waitForText('Download PDF')
        ->assertPathIs("/invoices/{$invoice->id}");
});

/**
 * The row's buttons sit on top of the row's link, so following one of them
 * must never also open the row. A link, so Enter follows it; Space does not
 * activate a link, here or anywhere else.
 */
it('follows Duplicate, not the row, by click and by keyboard', function (string $how) {
    [$user] = seedRowClickFixture();
    $this->actingAs($user);

    $duplicate = 'a[aria-label="Duplicate invoice CT-INV-002"]';

    $page = visit('/invoices')->resize(1440, 900);

    match ($how) {
        'click' => $page->click($duplicate),
        'Enter' => $page->keys($duplicate, 'Enter'),
    };

    // The duplicate form, not the row's own document.
    $page->waitForText('Reviewing a copy of CT-INV-002')
        ->assertPathIs('/invoices/create')
        ->assertNoJavaScriptErrors();
})->with(['click', 'Enter']);
