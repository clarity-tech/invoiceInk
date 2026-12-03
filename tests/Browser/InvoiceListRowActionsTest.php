<?php

use App\Models\User;

/**
 * The row actions are icons in fixed slots on a desktop. As words they were a
 * ragged run of different widths, and on a phone an overdue card's extra
 * "Remind" pushed PDF and Duplicate along, so the same action sat somewhere
 * different from one card to the next. These measure where each action
 * actually lands, which a DOM or class assertion cannot see.
 */
function seedRowActionsFixture(): User
{
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-row-actions@example.test',
    ]);

    $organization = createOrganizationWithLocation([
        'currency' => 'INR',
        'setup_completed_at' => now(),
    ], [], $user);

    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);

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
    ], null, $organization, $customer)->forceFill(['created_at' => now()->subMinute()])->saveQuietly();

    return $user;
}

const ROW_ACTIONS_JS = <<<'JS'
function () {
    const rows = Array.from(document.querySelectorAll('tbody tr'));

    return Object.fromEntries(rows.map(row => {
        const number = row.querySelector('a').textContent.trim();
        const place = (prefix) => {
            const el = row.querySelector(`a[aria-label^="${prefix}"]`);
            if (!el) return null;
            const r = el.getBoundingClientRect();
            return { left: Math.round(r.left), width: Math.round(r.width) };
        };

        return [number, { pdf: place('Download PDF'), duplicate: place('Duplicate'), remind: place('Remind') }];
    }));
}
JS;

it('keeps each row action in the same place whether or not the row can be reminded', function () {
    $this->actingAs(seedRowActionsFixture());

    $page = visit('/invoices')->assertNoJavaScriptErrors();

    // A phone matters as much as a desktop here: its actions start from the
    // left, so a "Remind" in front of them pushed PDF and Duplicate along.
    foreach ([[1440, 900], [390, 844]] as [$width, $height]) {
        $places = $page->resize($width, $height)->script(ROW_ACTIONS_JS);

        $late = $places['CT-INV-LATE'];
        $current = $places['CT-INV-CURRENT'];

        expect($late['remind'])->not->toBeNull("no Remind at {$width}px")
            ->and($current['remind'])->toBeNull()
            ->and($current['pdf'])->toBe($late['pdf'], "PDF moved at {$width}px")
            ->and($current['duplicate'])->toBe($late['duplicate'], "Duplicate moved at {$width}px");
    }

    // Icon-sized on a desktop, not word-sized.
    $desktop = $page->resize(1440, 900)->script(ROW_ACTIONS_JS);
    expect($desktop['CT-INV-LATE']['pdf']['width'])->toBeLessThanOrEqual(36);
});

it('names an icon in a tooltip on hover and on keyboard focus', function () {
    $this->actingAs(seedRowActionsFixture());

    $page = visit('/invoices')->resize(1440, 900);

    $tooltip = <<<'JS'
    function () {
        const link = document.querySelector('a[aria-label="Download PDF of invoice CT-INV-LATE"]');
        const tip = link.parentElement.querySelector('[aria-hidden="true"]:not(svg)');
        const region = document.querySelector('[aria-label="Invoices and estimates list"]');

        return {
            shown: getComputedStyle(tip).display !== 'none',
            text: tip.textContent.trim(),
            // Inside the table's scroll area, so it neither clips nor makes
            // the table scroll sideways.
            insideRegion: tip.getBoundingClientRect().right <= region.getBoundingClientRect().right,
            regionOverflow: region.scrollWidth - region.clientWidth,
        };
    }
    JS;

    expect($page->script($tooltip)['shown'])->toBeFalse();

    $page->hover('a[aria-label="Download PDF of invoice CT-INV-LATE"]');
    expect($page->script($tooltip))->toMatchArray([
        'shown' => true,
        'text' => 'Download PDF',
        'insideRegion' => true,
    ])->and($page->script($tooltip)['regionOverflow'])->toBeLessThanOrEqual(1);

    $page->hover('#status-filter');
    $page->script("() => document.querySelector('a[aria-label=\"Download PDF of invoice CT-INV-LATE\"]').focus()");
    expect($page->script($tooltip)['shown'])->toBeTrue();
});

it('keeps the words beside the icons on a phone', function () {
    $this->actingAs(seedRowActionsFixture());

    $words = visit('/invoices')->resize(390, 844)->script(<<<'JS'
    function () {
        const row = Array.from(document.querySelectorAll('tbody tr'))
            .find(r => r.textContent.includes('CT-INV-LATE'));

        return Array.from(row.querySelectorAll('td:last-child a')).map(a => a.innerText.trim());
    }
    JS);

    expect($words)->toBe(['PDF', 'Duplicate', 'Remind']);
});
