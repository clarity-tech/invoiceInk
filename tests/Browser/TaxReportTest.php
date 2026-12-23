<?php

use App\Enums\InvoiceStatus;

it('shows the totals of the period picked and fits a phone', function () {
    $user = createUserWithTeam();
    $organization = createOrganizationWithLocation([], [], $user);
    createInvoiceWithItems([
        'status' => InvoiceStatus::SENT,
        'issued_at' => now(),
        'subtotal' => 1_000_000,
        'tax' => 180_000,
        'total' => 1_180_000,
        'tax_breakdown' => ['IGST @ (18%)' => 180_000],
    ], null, $organization);

    $this->actingAs($user);

    $page = visit('/reports/tax');

    $page->assertSee('Nothing was billed or withheld in this period.')
        ->select('period', 'this_month')
        ->assertSee('IGST @ (18%)')
        ->assertSee('₹10,000.00')
        ->assertNoJavascriptErrors();

    $page->resize(375, 800)->assertScript(
        'function () { const d = document.documentElement; return d.scrollWidth - d.clientWidth <= 1; }',
    );
});
