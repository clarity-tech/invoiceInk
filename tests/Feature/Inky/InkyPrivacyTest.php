<?php

use App\Ai\Inky\AliasBook;
use App\Ai\Inky\Masker;
use App\Ai\Inky\MaskOutgoing;
use App\Enums\EmailTemplateType;
use App\Models\Customer;
use App\Models\EmailDelivery;
use App\Models\InkyConversation;
use App\Models\Organization;
use App\ValueObjects\ContactCollection;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;

/*
 * The promise Inky makes: no customer's name, contact or address reaches
 * Anthropic. These tests do not fake the agent. They let the real SDK build
 * the real requests and fake only the HTTP call, then look at every byte sent.
 */

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'test-key']);

    $this->organization = createOrganizationWithLocation([
        'name' => 'Harborview Studio',
        'company_name' => 'Harborview Studio Pvt Ltd',
        'currency' => 'INR',
        'ai_drafting_enabled' => true,
    ]);
    $this->user = $this->organization->owner;

    $this->sandline = createCustomerWithLocation([
        'name' => 'Sandline Pharmacy LLC',
        'phone' => '+971501234567',
        'emails' => new ContactCollection([['name' => 'Priya Menon', 'email' => 'priya@sandline.test']]),
    ], ['address_line_1' => '12 Marina Walk', 'city' => 'Dubai'], $this->organization);

    // Names in the places a tool might be tempted to read from.
    $this->invoice = createInvoiceWithItems([
        'status' => 'sent',
        'currency' => 'INR',
        'issued_at' => now()->subDays(40),
        'due_at' => now()->subDays(10),
        'subject' => 'Rooftop dispensary fit-out for Sandline Pharmacy',
        'notes' => 'Call Priya Menon on +971501234567 before delivering',
        'order_number' => 'PO-SANDLINE-77',
    ], [['description' => 'Shelving for Sandline Pharmacy LLC', 'quantity' => 1, 'unit_price' => 50000]], $this->organization, $this->sandline);

    // A reminder's record holds an address, and a failed one the server's words.
    EmailDelivery::factory()->failed('550 rejected bounce-marker@sandline.test')->create([
        'organization_id' => $this->organization->id,
        'invoice_id' => $this->invoice->id,
        'template_type' => EmailTemplateType::InvoiceOverdue,
        'recipients' => ['accounts-marker@sandline.test'],
    ]);

    $this->markers = ['Sandline', 'Priya', 'Menon', 'sandline.test', '971501234567', '501234567', 'Marina Walk', 'Rooftop dispensary', 'Harborview'];
});

it('sends Anthropic no customer name, contact or address, across a whole question that uses two lookups', function () {
    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('outstanding_aging', ['customer' => 'Customer 1']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicToolCall('customer_payment_habits', ['customer' => 'Customer 1']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['Cus', 'tomer', ' 1 owes ', '**₹590.00**', ', all of it overdue. They usually pay late.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $response = $this->actingAs($this->user)->post('/inky/messages', [
        'message' => 'How much does Sandline Pharmacy LLC owe, and does Priya Menon (priya@sandline.test, +971 50 123 4567) usually pay late?',
        'context' => ['page' => 'Invoices/Show', 'invoice_id' => $this->invoice->id, 'customer_id' => $this->sandline->id],
    ]);

    $stream = $response->streamedContent();

    $bodies = sentToAnthropic();
    expect($bodies)->toHaveCount(3);

    foreach ($bodies as $body) {
        foreach ($this->markers as $marker) {
            expect($body)->not->toContain($marker);
        }
    }

    // What did go: the aliases, the question and the lookups' results.
    expect($bodies[0])->toContain('Customer 1')
        ->and($bodies[2])->toContain('tool_result')
        ->and($bodies[2])->toContain('"customer":"Customer 1"');

    // And what the person gets back has the real name in it.
    expect($stream)->toContain('Sandline Pharmacy LLC owes ')
        ->not->toContain('Customer 1')
        ->and($stream)->toContain('event: figure');

    // What was kept for the model never had the name in it either.
    foreach (InkyConversation::sole()->messages as $message) {
        expect($message->content)->not->toContain('Sandline');
    }
});

it('tells Anthropic a reminder failed without the address or the server\'s words', function () {
    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('find_invoices', ['state' => 'overdue']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['Yes.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $this->actingAs($this->user)->post('/inky/messages', ['message' => 'have we sent reminders?'])->streamedContent();

    $bodies = sentToAnthropic();

    expect($bodies[1])->toContain('last_reminder_failed')
        ->not->toContain('bounce-marker')
        ->not->toContain('accounts-marker')
        ->not->toContain('550 rejected');
});

it('sends no line description when ranking items or summing tax', function () {
    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('top_items', ['period' => 'all_time']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicToolCall('tax_summary', ['period' => 'all_time']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['Done.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $this->actingAs($this->user)->post('/inky/messages', ['message' => 'what earns most?'])->streamedContent();

    $bodies = sentToAnthropic();

    // Both lookups returned real results, so their leaving words out means something.
    expect($bodies[1])->toContain('\\"rank\\":1')
        ->and($bodies[2])->toContain('tax_charged');

    foreach ($bodies as $body) {
        foreach ([...$this->markers, 'Shelving'] as $marker) {
            expect($body)->not->toContain($marker);
        }
    }
});

it('sends no free text from a payment or an estimate', function () {
    $this->invoice->payments()->create([
        'amount' => 1000,
        'currency' => 'INR',
        'payment_date' => today(),
        'payment_method' => 'NEFT from Priya Menon',
        'reference' => 'SANDLINE-UTR-1',
        'notes' => 'Priya Menon confirmed by phone',
    ]);
    createInvoiceWithItems([
        'type' => 'estimate',
        'status' => 'sent',
        'currency' => 'INR',
        'subject' => 'Cold room for Sandline Pharmacy',
        'notes' => 'Priya Menon to approve',
    ], [['description' => 'Cold room for Sandline', 'quantity' => 1, 'unit_price' => 90000]], $this->organization, $this->sandline);

    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('payments_received', []), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicToolCall('find_estimates', []), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['Done.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $stream = $this->actingAs($this->user)->post('/inky/messages', ['message' => 'what came in, and what is quoted?'])->streamedContent();

    $bodies = sentToAnthropic();

    // Both lookups found something, so what they leave out means something.
    expect($bodies[1])->toContain('\\"method\\":\\"Other\\"')
        ->and($bodies[2])->toContain('value_of_matching')->toContain('\\"matching\\":1')
        ->and($stream)->toContain('Sandline Pharmacy LLC');

    foreach ($bodies as $body) {
        foreach ([...$this->markers, 'UTR-1', 'NEFT', 'Cold room'] as $marker) {
            expect($body)->not->toContain($marker);
        }
    }
});

it('also keeps names out of what the person typed when the customer was only half named', function () {
    Http::fake(['*' => Http::response(anthropicText(['Fine.']), 200, ['Content-Type' => 'text/event-stream'])]);

    $this->actingAs($this->user)
        ->post('/inky/messages', ['message' => 'is sandline late? mail priya@sandline.test'])
        ->streamedContent();

    foreach (sentToAnthropic() as $body) {
        expect($body)->not->toContain('andline')->not->toContain('priya');
    }
});

it('does not send the organization\'s own name either', function () {
    Http::fake(['*' => Http::response(anthropicText(['Fine.']), 200, ['Content-Type' => 'text/event-stream'])]);

    $this->actingAs($this->user)->post('/inky/messages', ['message' => 'hello'])->streamedContent();

    expect(sentToAnthropic()[0])->not->toContain('Harborview');
});

it('masks again at the last step, whatever an earlier stage let through', function () {
    $masker = new Masker($this->organization, new AliasBook);
    $middleware = new MaskOutgoing($masker);

    $step = new PendingStep(
        number: 1,
        isFinalStep: false,
        provider: 'anthropic',
        model: 'claude-haiku-5-5',
        instructions: 'Context: invoice for Sandline Pharmacy LLC',
        messages: [
            new UserMessage('How is Sandline Pharmacy LLC doing?'),
            new AssistantMessage('Priya Menon at Sandline says hello'),
            new ToolResultMessage(collect([new ToolResult('t1', 'find_invoices', [], '{"customer":"Sandline Pharmacy LLC","email":"priya@sandline.test"}')])),
        ],
        tools: [],
        schema: null,
        options: null,
    );

    $sent = null;
    $middleware->handle($step, function (PendingStep $step) use (&$sent) {
        $sent = $step;

        return null;
    });

    $everything = $sent->instructions.json_encode($sent->messages);

    foreach (['Sandline', 'Priya', 'Menon', 'sandline.test'] as $marker) {
        expect($everything)->not->toContain($marker);
    }

    expect($everything)->toContain('Customer 1');
});

it('cannot be asked about a customer of another organization, by alias or by guessing', function () {
    Customer::factory()->create([
        'organization_id' => Organization::factory()->create()->id,
        'name' => 'Zephyr Textiles',
    ]);

    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('outstanding_aging', ['customer' => 'Customer 1']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['I could not find that customer.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    // No customer has been mentioned, so "Customer 1" was never handed out in
    // this conversation. The lookup fails and says so, without naming anyone.
    $stream = $this->actingAs($this->user)
        ->post('/inky/messages', ['message' => 'How much does the other firm owe?'])
        ->streamedContent();

    expect(sentToAnthropic()[1])->toContain('There is no customer called')
        ->and($stream)->not->toContain('event: figure');
});

it('answers in paragraphs when the model writes before and after a lookup', function () {
    Http::fake(['*' => Http::sequence()
        ->push(anthropicToolCall('business_snapshot', ['period' => 'this_month']), 200, ['Content-Type' => 'text/event-stream'])
        ->push(anthropicText(['Here', ' is the month.']), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $stream = $this->actingAs($this->user)
        ->post('/inky/messages', ['message' => 'How is this month?'])
        ->streamedContent();

    $text = collect(sseFrames($stream))->where(0, 'text')->map(fn ($frame) => $frame[1]['delta'])->implode('');

    expect($text)->toBe('Here is the month.');
});
