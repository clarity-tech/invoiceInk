<?php

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceNumberingSeries;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use App\ValueObjects\ContactCollection;
use Illuminate\Http\Client\Request;

// Global test counter to ensure unique values
$GLOBALS['test_counter'] = $GLOBALS['test_counter'] ?? 0;

if (! function_exists('getUniqueTestId')) {
    function getUniqueTestId(): int
    {
        return ++$GLOBALS['test_counter'].rand(1, 9999999);
    }
}

if (! function_exists('makeUniqueInvoiceNumber')) {
    function makeUniqueInvoiceNumber(string $baseNumber): string
    {
        // With database cleanup, just add a simple counter for uniqueness within test run
        $counter = getUniqueTestId();

        return $baseNumber.'-T'.$counter;
    }
}

if (! function_exists('createUserWithTeam')) {
    function createUserWithTeam(array $userAttributes = [], array $teamAttributes = []): User
    {
        $defaultUserAttributes = [
            'name' => 'Test User',
            'email' => 'user'.uniqid().rand(1, 99999999).'@example.test',
            'email_verified_at' => now(),
            'password' => 'password', // Laravel will hash this automatically via User model cast
        ];

        $user = User::create(array_merge($defaultUserAttributes, $userAttributes));

        $defaultTeamAttributes = [
            'name' => 'Test Organization',
            'user_id' => $user->id,
            'company_name' => 'Test Organization Inc.',
            'currency' => 'INR',
            'setup_completed_at' => now(),
        ];

        $team = $user->ownedTeams()->create(array_merge($defaultTeamAttributes, $teamAttributes));

        // Set the team as the user's current team
        $user->switchTeam($team);

        return $user->fresh(['teams', 'currentTeam']);
    }
}

if (! function_exists('createOrganizationWithLocation')) {
    function createOrganizationWithLocation(array $orgAttributes = [], array $locationAttributes = [], ?User $user = null): Organization
    {
        // Create a user with team if not provided
        if (! $user && auth()->check()) {
            $user = auth()->user();
        } elseif (! $user) {
            $user = createUserWithTeam();
        }

        $defaultLocationAttributes = [
            'name' => 'Head Office',
            'address_line_1' => '123 Business Street',
            'city' => 'Business City',
            'state' => 'Business State',
            'country' => 'IN',
            'postal_code' => '12345',
            'locatable_type' => Organization::class,
            'locatable_id' => 1, // Temporary
        ];

        $location = Location::create(array_merge($defaultLocationAttributes, $locationAttributes));

        $defaultOrgAttributes = [
            'name' => 'Test Organization',
            'company_name' => 'Test Organization Inc.',
            'tax_number' => 'TX-'.getUniqueTestId(),
            'registration_number' => 'REG-'.getUniqueTestId(),
            'emails' => new ContactCollection([['name' => 'Test Org Contact', 'email' => 'org'.getUniqueTestId().'@example.test']]),
            'phone' => '+14155550123',
            'phone_country' => 'US',
            'website' => 'https://testorg.com',
            'currency' => 'INR',
            'country_code' => 'IN',
            'financial_year_type' => 'april_march',
            'financial_year_start_month' => 4,
            'financial_year_start_day' => 1,
            'primary_location_id' => $location->id,
            'setup_completed_at' => now(), // Mark setup as complete for tests
        ];

        $organization = $user->currentTeam;
        $organization->update(array_merge($defaultOrgAttributes, $orgAttributes));

        // Update location with correct organization ID
        $location->update(['locatable_id' => $organization->id]);

        return $organization->fresh(['primaryLocation']);
    }
}

if (! function_exists('createCustomerWithLocation')) {
    function createCustomerWithLocation(array $customerAttributes = [], array $locationAttributes = [], ?Organization $organization = null): Customer
    {
        // Create an organization if not provided
        if (! $organization) {
            $organization = createOrganizationWithLocation();
        }

        $defaultLocationAttributes = [
            'name' => 'Customer Office',
            'address_line_1' => '456 Customer Avenue',
            'city' => 'Customer City',
            'state' => 'Customer State',
            'country' => 'IN',
            'postal_code' => '54321',
            'locatable_type' => Customer::class,
            'locatable_id' => 1, // Temporary
        ];

        $location = Location::create(array_merge($defaultLocationAttributes, $locationAttributes));

        $defaultCustomerAttributes = [
            'name' => 'Test Customer',
            'emails' => new ContactCollection([['name' => 'Test Customer Contact', 'email' => 'customer'.getUniqueTestId().'@example.test']]),
            'primary_location_id' => $location->id,
            'organization_id' => $organization->id,
        ];

        $customer = Customer::create(array_merge($defaultCustomerAttributes, $customerAttributes));

        // Update location with correct customer ID
        $location->update(['locatable_id' => $customer->id]);

        return $customer->fresh(['primaryLocation']);
    }
}

if (! function_exists('createInvoiceWithItems')) {
    function createInvoiceWithItems(
        array $invoiceAttributes = [],
        ?array $items = null,
        ?Organization $organization = null,
        ?Customer $customer = null
    ): Invoice {
        if (! $organization) {
            $organization = createOrganizationWithLocation();
        }

        if (! $customer) {
            $customer = createCustomerWithLocation([], [], $organization);
        }

        $defaultInvoiceAttributes = [
            'type' => 'invoice',
            'organization_id' => $organization->id,
            'organization_location_id' => $organization->primary_location_id,
            'customer_id' => $customer->id,
            'customer_location_id' => $customer->primary_location_id,
            'customer_shipping_location_id' => $customer->primary_location_id,
            'invoice_number' => 'INV-'.fake()->unique()->numerify('########'),
            'status' => 'draft',
            'currency' => $organization->currency ?? 'INR',
            'exchange_rate' => 1.000000,
            'subtotal' => 10000, // 100.00 in cents
            'tax' => 1800,       // 18.00 in cents
            'total' => 11800,    // 118.00 in cents
            'email_recipients' => ['customer@example.com'],
        ];

        // Merge attributes, only make auto-generated invoice numbers unique
        $mergedAttributes = array_merge($defaultInvoiceAttributes, $invoiceAttributes);

        // Only apply uniqueness suffix if invoice_number wasn't explicitly provided in test
        if (! isset($invoiceAttributes['invoice_number']) && isset($mergedAttributes['invoice_number'])) {
            $mergedAttributes['invoice_number'] = makeUniqueInvoiceNumber($mergedAttributes['invoice_number']);
        }

        $invoice = Invoice::create($mergedAttributes);

        // Create default items if none provided
        if ($items === null) {
            $items = [
                [
                    'description' => 'Test Product 1',
                    'quantity' => 2,
                    'unit_price' => 5000, // 50.00 in cents
                    'tax_rate' => 18.00,  // 18.00%
                ],
            ];
        }

        // Create invoice items
        foreach ($items as $itemData) {
            $defaultItemAttributes = [
                'invoice_id' => $invoice->id,
                'description' => 'Test Item',
                'quantity' => 1,
                'unit_price' => 10000, // 100.00 in cents
                'tax_rate' => 18.00,   // 18.00%
            ];

            InvoiceItem::create(array_merge($defaultItemAttributes, $itemData));
        }

        return $invoice->fresh(['items', 'organizationLocation', 'customerLocation', 'customer']);
    }
}

if (! function_exists('createLocation')) {
    function createLocation(string $locatableType, int $locatableId, array $attributes = []): Location
    {
        $defaultAttributes = [
            'name' => 'Default Location',
            'address_line_1' => '123 Default Street',
            'city' => 'Default City',
            'state' => 'Default State',
            'country' => 'IN',
            'postal_code' => '12345',
            'locatable_type' => $locatableType,
            'locatable_id' => $locatableId,
        ];

        return Location::create(array_merge($defaultAttributes, $attributes));
    }
}

if (! function_exists('createNumberingSeries')) {
    function createNumberingSeries(array $attributes = [], ?Organization $organization = null): InvoiceNumberingSeries
    {
        if (! $organization) {
            $organization = createOrganizationWithLocation();
        }

        $defaultAttributes = [
            'organization_id' => $organization->id,
            'name' => 'Test Series',
            'prefix' => 'TST',
            'format_pattern' => '{PREFIX}-{SEQUENCE:4}',
            'current_number' => 0,
            'reset_frequency' => 'never',
            'is_active' => true,
            'is_default' => false,
        ];

        return InvoiceNumberingSeries::create(array_merge($defaultAttributes, $attributes));
    }
}

if (! function_exists('seedInvoiceListFixture')) {
    /**
     * Seeds a fully set-up organization with `$documents` documents for the
     * invoice list browser tests. The first is always an estimate, which
     * carries the full six-action row — the worst case for both layout and for
     * telling row actions apart by name.
     *
     * @return array{0: User, 1: Organization, 2: Customer}
     */
    function seedInvoiceListFixture(int $documents = 1): array
    {
        $user = User::factory()->withPersonalTeam()->create([
            'name' => 'Maya Sharma',
            'email' => 'invoice-list-a11y@example.test',
        ]);

        $organization = createOrganizationWithLocation([
            'name' => 'Clarity Technologies',
            'currency' => 'INR',
            'country_code' => 'IN',
            'setup_completed_at' => now(),
        ], [], $user);

        $customer = createCustomerWithLocation([
            'name' => 'Riverbend Institute of Medical Sciences Limited',
        ], [], $organization);

        createInvoiceWithItems([
            'invoice_number' => 'CT-EST-001',
            'type' => 'estimate',
            'status' => 'draft',
            'currency' => 'INR',
            'issued_at' => now(),
            'subtotal' => 20000000,
            'tax' => 3600000,
            'total' => 23600000,
        ], null, $organization, $customer);

        for ($i = 1; $i < $documents; $i++) {
            createInvoiceWithItems([
                'invoice_number' => sprintf('CT-INV-%03d', $i),
                'type' => 'invoice',
                'status' => 'draft',
                'currency' => 'INR',
                'issued_at' => now()->subDays($i),
                'subtotal' => 1000000,
                'tax' => 180000,
                'total' => 1180000,
            ], null, $organization, $customer);
        }

        return [$user, $organization, $customer];
    }
}

if (! function_exists('sharePath')) {
    /**
     * The path and query of a document's share link, without the host.
     *
     * The signature does not cover the host, and the browser plugin serves the
     * app on a random port, so visit() needs the link relative to wherever the
     * test is running.
     */
    function sharePath(Invoice $invoice): string
    {
        $url = $invoice->shareUrl();

        return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }
}

if (! function_exists('structuredData')) {
    /**
     * Every JSON-LD block in a page, decoded and keyed by its schema.org @type.
     *
     * A block that isn't valid JSON fails the test here rather than dropping
     * out of the result, because search engines drop it just as quietly. So
     * does a second block of the same type, which would contradict the first.
     *
     * @return array<string, array<string, mixed>>
     */
    function structuredData(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        $blocks = [];

        foreach ($matches[1] as $json) {
            $block = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            expect($block['@context'] ?? null)->toBe('https://schema.org')
                ->and($blocks)->not->toHaveKey($block['@type']);
            $blocks[$block['@type']] = $block;
        }

        return $blocks;
    }
}

if (! function_exists('viewerOf')) {
    /**
     * A read-only member of the organization, signed in to it.
     */
    function viewerOf(Organization $organization): User
    {
        $viewer = User::factory()->create();
        $organization->users()->attach($viewer, ['role' => 'viewer']);
        $viewer->switchTeam($organization);

        return $viewer;
    }
}

// Inky: helpers for reading its stream and faking what Anthropic sends.
if (! function_exists('sseFrames')) {
    /**
     * Parses a server-sent event body into [event, data] pairs.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    function sseFrames(string $body): array
    {
        $frames = [];

        foreach (array_filter(explode("\n\n", trim($body))) as $block) {
            preg_match('/^event: (.+)$/m', $block, $event);
            preg_match('/^data: (.+)$/m', $block, $data);
            $frames[] = [$event[1], json_decode($data[1], true)];
        }

        return $frames;
    }
}

if (! function_exists('inkyUser')) {
    function inkyUser(array $organization = []): User
    {
        config(['ai.providers.anthropic.key' => 'test-key']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->currentTeam->update(['ai_drafting_enabled' => true, 'currency' => 'INR', 'country_code' => 'IN', ...$organization]);

        return $user->fresh();
    }
}

if (! function_exists('anthropicEvent')) {
    /** One server-sent event the way Anthropic writes it. */
    function anthropicEvent(string $type, array $data): string
    {
        return "event: {$type}\ndata: ".json_encode(['type' => $type, ...$data])."\n\n";
    }
}

if (! function_exists('anthropicToolCall')) {
    /**
     * A streamed Anthropic reply that asks for one tool.
     *
     * @param  array<string, mixed>  $input
     */
    function anthropicToolCall(string $tool, array $input): string
    {
        return anthropicEvent('message_start', ['message' => ['id' => 'msg_1', 'model' => 'claude-haiku-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]])
            .anthropicEvent('content_block_start', ['index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $tool, 'input' => new stdClass]])
            .anthropicEvent('content_block_delta', ['index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($input)]])
            .anthropicEvent('content_block_stop', ['index' => 0])
            .anthropicEvent('message_delta', ['delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 20]])
            .anthropicEvent('message_stop', []);
    }
}

if (! function_exists('anthropicText')) {
    /**
     * A streamed Anthropic reply that answers in text, in the chunks given.
     *
     * @param  list<string>  $chunks
     */
    function anthropicText(array $chunks): string
    {
        $body = anthropicEvent('message_start', ['message' => ['id' => 'msg_2', 'model' => 'claude-haiku-5-5', 'usage' => ['input_tokens' => 50, 'output_tokens' => 1]]])
            .anthropicEvent('content_block_start', ['index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]);

        foreach ($chunks as $chunk) {
            $body .= anthropicEvent('content_block_delta', ['index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $chunk]]);
        }

        return $body
            .anthropicEvent('content_block_stop', ['index' => 0])
            .anthropicEvent('message_delta', ['delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 30]])
            .anthropicEvent('message_stop', []);
    }
}

if (! function_exists('sentToAnthropic')) {
    /**
     * @return list<string> every body sent to Anthropic
     */
    function sentToAnthropic(): array
    {
        return Http::recorded()
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_contains($request->url(), 'anthropic'))
            ->map(fn (Request $request): string => $request->body())
            ->values()
            ->all();
    }
}
