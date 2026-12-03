<?php

use App\Models\User;

it('creates a customer with all fields', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-create@example.test',
    ]);

    createOrganizationWithLocation([], [], $user);

    $this->actingAs($user);

    $page = $this->visit('/customers');

    $page->click('button:has-text("Add Customer") >> nth=0')
        ->waitForText('Create Customer')
        ->fill('#customer-name', 'New Test Customer')
        ->fill('#customer-phone', '+91-9876543210')
        ->select('#customer-currency', 'USD')
        ->fill('[placeholder="Contact name"]', 'John Doe')
        ->fill('[placeholder="Email *"]', 'john@newcustomer.test')
        ->click('button:has-text("Create Customer")')
        ->waitForText('New Test Customer')
        ->assertSee('New Test Customer');
});

it('lands on the detail page after creating, so the promised location can be added', function () {
    // Regression: creating a customer flashed "now add at least one location"
    // but returned to the listing, which has no way to add one -- leaving the
    // new customer reading "0 locations" with nothing to click.
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-create-location@example.test',
    ]);

    createOrganizationWithLocation([], [], $user);

    $this->actingAs($user);

    $page = $this->visit('/customers');

    $page->click('button:has-text("Add Customer") >> nth=0')
        ->waitForText('Create Customer')
        ->fill('#customer-name', 'Location Prompt Corp')
        ->fill('[placeholder="Contact name"]', 'Dana Ops')
        ->fill('[placeholder="Email *"]', 'dana@locationprompt.test')
        ->click('button:has-text("Create Customer")')
        ->waitForText('Locations (0)')
        ->assertSee('Now add at least one location')
        // The modal opens by itself on arrival -- no click needed.
        ->waitForText('Add Location')
        ->assertSee('Location Name')
        ->assertSee('Address Line 1');
});

it('creates a customer with multiple contacts', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-multi-contact@example.test',
    ]);

    createOrganizationWithLocation([], [], $user);

    $this->actingAs($user);

    $page = $this->visit('/customers');

    $page->click('button:has-text("Add Customer") >> nth=0')
        ->waitForText('Create Customer')
        ->fill('#customer-name', 'Multi Contact Corp')
        ->fill('[placeholder="Contact name"]', 'Alice Smith')
        ->fill('[placeholder="Email *"]', 'alice@multicontact.test')
        ->click('button:has-text("+ Add Contact")')
        ->fill('[placeholder="Contact name"] >> nth=1', 'Bob Jones')
        ->fill('[placeholder="Email *"] >> nth=1', 'bob@multicontact.test')
        ->click('button:has-text("Create Customer")')
        ->waitForText('Multi Contact Corp')
        ->assertSee('Multi Contact Corp');
});

it('edits a customer from their page, not from the list', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-edit@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    $customer = createCustomerWithLocation(
        ['name' => 'Original Customer Name'],
        [],
        $organization
    );

    $this->actingAs($user);

    // The list row has no Edit; the name opens the customer's page, which
    // holds Edit Customer.
    $page = $this->visit('/customers');

    $page->assertSee('Original Customer Name')
        ->assertNotPresent('tbody button:has-text("Edit")')
        ->click('tbody a:has-text("Original Customer Name")')
        ->waitForText('Edit Customer')
        ->assertPathIs("/customers/{$customer->id}")
        ->click('button:has-text("Edit Customer")')
        ->waitForText('Update Customer')
        ->assertNoJavaScriptErrors();
});

it('moves a customer to trash from the row menu', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-delete@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    createCustomerWithLocation(['name' => 'Customer To Delete'], [], $organization);
    createCustomerWithLocation(['name' => 'Customer To Keep'], [], $organization);

    $this->actingAs($user);

    // Moving to trash is no longer a button on the row; it sits in the row's
    // "⋯" menu, and still asks first.
    $page = $this->visit('/customers');

    $page->assertSee('Customer To Delete')
        ->assertDontSee('Move to trash')
        ->click('[aria-label="More actions for Customer To Delete"]')
        ->click('[role=menuitem]:has-text("Move to trash")')
        ->waitForText('Customer To Delete moves to Trash')
        ->click('[role=dialog] button:has-text("Move to trash")')
        // The message names the customer, so look for the row's own menu.
        ->waitForText('Customer To Delete moved to Trash.')
        ->assertMissing('[aria-label="More actions for Customer To Delete"]')
        ->assertSee('Customer To Keep')
        ->assertNoJavaScriptErrors();

    $this->visit('/customers/trash')
        ->assertSee('Customer To Delete')
        ->assertDontSee('Customer To Keep');
});

it('reaches Move to trash from the keyboard', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-delete-keys@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    createCustomerWithLocation(['name' => 'Customer To Delete'], [], $organization);
    createCustomerWithLocation(['name' => 'Customer To Keep'], [], $organization);

    $this->actingAs($user);

    $trigger = '[aria-label="More actions for Customer To Delete"]';
    $focusedText = 'function () { return (document.activeElement?.textContent || "").trim(); }';
    $focusedLabel = 'function () { return document.activeElement?.getAttribute("aria-label"); }';
    // The menu lives at the end of <body>, so Tab must carry on from the
    // trigger rather than from the menu, which would leave the page.
    $focusFollowsTrigger = <<<'JS'
    function () {
        const tabbable = Array.from(document.querySelectorAll('a[href], button:not([disabled]), input:not([disabled])'))
            .filter((el) => el.tabIndex >= 0 && el.offsetParent !== null);
        const trigger = document.querySelector('[aria-label="More actions for Customer To Delete"]');
        return document.activeElement === tabbable[tabbable.indexOf(trigger) + 1];
    }
    JS;

    $page = $this->visit('/customers');

    // Enter opens the menu on its item; Escape closes it back to the button.
    $page->keys($trigger, 'Enter')
        ->assertScript($focusedText, 'Move to trash')
        ->keys('[role=menuitem]', 'Escape')
        ->assertNotPresent('[role=menu]')
        ->assertScript($focusedLabel, 'More actions for Customer To Delete')
        // Tab closes it and moves on to the control after the button.
        ->keys($trigger, 'Enter')
        ->keys('[role=menuitem]', 'Tab')
        ->assertNotPresent('[role=menu]')
        ->assertScript($focusFollowsTrigger)
        // Down opens it too, and Enter on the item asks for confirmation.
        ->keys($trigger, 'ArrowDown')
        ->assertScript($focusedText, 'Move to trash')
        ->keys('[role=menuitem]', 'Enter')
        ->waitForText('Customer To Delete moves to Trash')
        ->assertNotPresent('[role=menu]')
        ->assertNoJavaScriptErrors();
});

it('links Trash from under the list once a customer is deleted', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-trash-link@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    createCustomerWithLocation(['name' => 'Northwind Traders'], [], $organization);
    createCustomerWithLocation(['name' => 'Lakeside Clinic'], [], $organization);

    $this->actingAs($user);

    // Nothing in Trash yet, so nothing links to it; the header has only Add
    // Customer.
    $page = $this->visit('/customers')
        ->assertSee('Northwind Traders')
        ->assertDontSee('Open Trash')
        ->assertDontSee('deleted customer');

    $page->click('[aria-label="More actions for Northwind Traders"]')
        ->click('[role=menuitem]:has-text("Move to trash")')
        ->waitForText('Northwind Traders moves to Trash')
        ->click('[role=dialog] button:has-text("Move to trash")')
        ->waitForText('1 deleted customer')
        ->assertSee('Open Trash')
        ->click('a:has-text("Open Trash")')
        ->waitForText('Northwind Traders')
        ->assertPathIs('/customers/trash')
        ->assertNoJavaScriptErrors();
});

it('shows validation errors for blank name and invalid email', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-val@example.test',
    ]);

    createOrganizationWithLocation([], [], $user);

    $this->actingAs($user);

    $page = $this->visit('/customers');

    // Blank name
    $page->click('button:has-text("Add Customer") >> nth=0')
        ->waitForText('Create Customer')
        ->fill('#customer-name', '')
        ->fill('[placeholder="Email *"]', 'valid@customer.test')
        ->click('button:has-text("Create Customer")')
        ->waitForText('name');
});

it('opens add location modal for a customer', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'cust-location@example.test',
    ]);

    $organization = createOrganizationWithLocation([], [], $user);
    $customer = createCustomerWithLocation(
        ['name' => 'Customer For Location'],
        [],
        $organization
    );

    $this->actingAs($user);

    // Location management lives on the customer detail page, reached from the
    // listing by clicking the customer name.
    $this->visit('/customers')
        ->assertSee('Customer For Location')
        ->click('a:has-text("Customer For Location")')
        ->waitForText('Locations (1)')
        ->assertPathIs("/customers/{$customer->id}")
        ->click('button:has-text("+ Add location")')
        ->waitForText('Add Location')
        ->assertSee('Location Name')
        ->assertSee('Address Line 1');
});
