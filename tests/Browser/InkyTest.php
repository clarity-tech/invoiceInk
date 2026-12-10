<?php

use App\Ai\Agents\Inky;
use App\Enums\InvoiceStatus;
use App\Models\User;
use Laravel\Ai\Responses\Data\ToolCall;

/**
 * Inky in a real browser: the panel opens from any page, a question streams an
 * answer, and the answer shows the customer's real name although the model
 * only ever saw "Customer 1". The model itself is faked.
 */
function inkyBrowserUser(bool $aiOn = true): array
{
    config(['ai.providers.anthropic.key' => 'browser-test-key']);

    $user = User::factory()->withPersonalTeam()->create(['email' => 'inky@example.test']);
    $organization = $user->currentTeam;
    $organization->update([
        'company_name' => 'Inky Test Corp',
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
        'ai_drafting_enabled' => $aiOn,
    ]);

    createOrganizationWithLocation([], [], $user);
    $organization->refresh();

    $customer = createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    createInvoiceWithItems(
        ['status' => InvoiceStatus::SENT, 'currency' => 'INR', 'issued_at' => now()->subDays(40), 'due_at' => now()->subDays(10), 'invoice_number' => 'INV-26001'],
        null,
        $organization,
        $customer,
    );

    return [$user, $organization];
}

it('opens from the dashboard, answers a question and names the customer', function () {
    [$user] = inkyBrowserUser();

    Inky::fake([
        new ToolCall('call-1', 'customers_owing', ['limit' => 5]),
        '**Customer 1** owes you the most, and the invoice is already overdue.',
    ]);

    $this->actingAs($user);

    visit('/dashboard')
        ->assertNoJavascriptErrors()
        ->click('[aria-label="Ask Inky"]:visible')
        ->assertVisible('[role="dialog"][aria-label="Inky"]')
        ->fill('[aria-label="Message Inky"]', 'Who owes me the most?')
        ->click('[aria-label="Send"]')
        ->assertSee('owes you the most, and the invoice is already overdue.')
        ->assertSee('Northwind Traders')
        ->assertDontSee('Customer 1')
        ->assertNoJavascriptErrors();
});

it('is not on the page when the organization has AI off', function () {
    [$user] = inkyBrowserUser(aiOn: false);

    $this->actingAs($user);

    visit('/dashboard')
        ->assertNoJavascriptErrors()
        ->assertMissing('[aria-label="Ask Inky"]');
});
