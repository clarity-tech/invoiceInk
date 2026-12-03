<?php

use App\Models\User;

/**
 * Customer names used to be cut at 220px on one line, even with the date
 * column half empty beside them. The customer column now takes the table's
 * spare width and a name may wrap to two lines. What matters is what a person
 * can read, so this measures the rendered names rather than their classes.
 */
function seedRowTextFixture(): User
{
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'invoice-list-row-text@example.test',
    ]);

    $organization = createOrganizationWithLocation([
        'currency' => 'INR',
        'setup_completed_at' => now(),
    ], [], $user);

    foreach ([
        'Riverbend Institute of Medical Sciences Limited',
        'Harbourview Logistics and Warehousing Company LLC',
        'Kestrel Ridge Hospitality Private Limited',
    ] as $i => $name) {
        $customer = createCustomerWithLocation(['name' => $name], [], $organization);

        createInvoiceWithItems([
            'invoice_number' => sprintf('CT-INV-%03d', $i + 1),
            'status' => 'sent',
            'subject' => 'Annual maintenance contract for the diagnostic equipment in the cardiology wing',
            'issued_at' => now()->subDays($i),
            'due_at' => now()->addDays(30),
        ], null, $organization, $customer);
    }

    return $user;
}

const NAME_FIT_JS = <<<'JS'
function () {
    const region = document.querySelector('[aria-label="Invoices and estimates list"]');

    return {
        names: Array.from(document.querySelectorAll('tbody tr td:nth-child(2) [title]'))
            .filter(el => !el.dataset.slot)
            .map(el => {
                const lineHeight = parseFloat(getComputedStyle(el).lineHeight);

                return {
                    name: el.textContent.trim(),
                    // Cut sideways (one-line truncation) or clamped below.
                    cut: el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1,
                    lines: Math.round(el.getBoundingClientRect().height / lineHeight),
                };
            }),
        subjectOneLine: Array.from(document.querySelectorAll('[data-slot="subject"]'))
            .every(el => el.getBoundingClientRect().height <= parseFloat(getComputedStyle(el).lineHeight) + 1),
        regionOverflow: region.scrollWidth - region.clientWidth,
    };
}
JS;

it('shows long customer names in full at desktop width', function () {
    $this->actingAs(seedRowTextFixture());

    $fit = visit('/invoices')->resize(1440, 900)
        ->assertNoJavaScriptErrors()
        ->script(NAME_FIT_JS);

    expect($fit['names'])->toHaveCount(3);

    foreach ($fit['names'] as $name) {
        expect($name['cut'])->toBeFalse("{$name['name']} is cut off")
            ->and($name['lines'])->toBeLessThanOrEqual(2);
    }

    expect($fit['subjectOneLine'])->toBeTrue()
        ->and($fit['regionOverflow'])->toBeLessThanOrEqual(1);
});

it('wraps a name onto a second line before cutting it on a narrow desktop', function () {
    $this->actingAs(seedRowTextFixture());

    // Just above the phone layout, the narrowest the table gets. (At 1024px
    // every name here already fits on one line.)
    $fit = visit('/invoices')->resize(800, 900)->script(NAME_FIT_JS);

    foreach ($fit['names'] as $name) {
        expect($name['lines'])->toBeLessThanOrEqual(2);
    }

    // At least one long name needs the second line here, and gets it. (The
    // table may scroll a little inside its own wrapper at this width, as it
    // did when the column was a fixed 220px.)
    expect(collect($fit['names'])->max('lines'))->toBe(2)
        ->and($fit['subjectOneLine'])->toBeTrue();
});
