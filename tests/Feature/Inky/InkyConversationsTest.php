<?php

use App\Ai\Agents\Inky;
use App\Models\Customer;
use App\Models\InkyConversation;
use App\Models\InkyMessage;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/*
 * Who may ask Inky, and who may see and delete a conversation. A conversation
 * is private to the person who had it, in the organization they had it in.
 */

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'test-key']);

    $this->organization = createOrganizationWithLocation(['currency' => 'INR', 'ai_drafting_enabled' => true]);
    $this->user = $this->organization->owner;
});

function conversationFor(User $user, array $attributes = []): InkyConversation
{
    return InkyConversation::factory()->create([
        'user_id' => $user->id,
        'organization_id' => $user->currentTeam->id,
        ...$attributes,
    ]);
}

describe('availability', function () {
    it('is closed to a guest', function () {
        $this->postJson('/inky/messages', ['message' => 'hi'])->assertUnauthorized();
        $this->getJson('/inky/conversations')->assertUnauthorized();
    });

    it('is off until the organization turns AI on', function () {
        $this->organization->update(['ai_drafting_enabled' => false]);

        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi'])
            ->assertForbidden()->assertJson(['message' => __('messages.inky.unavailable')]);
        $this->actingAs($this->user)->getJson('/inky/conversations')->assertForbidden();
        $this->actingAs($this->user)->getJson('/inky/conversations/'.conversationFor($this->user)->id)->assertForbidden();
        $this->actingAs($this->user)->deleteJson('/inky/conversations/'.conversationFor($this->user)->id)->assertForbidden();
    });

    it('is off without an API key', function () {
        config(['ai.providers.anthropic.key' => null]);

        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi'])->assertForbidden();
    });
});

describe('conversations', function () {
    it('lists only the person\'s own, newest first, with the names put back', function () {
        $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Corniche Labs']);
        $older = conversationFor($this->user, ['title' => 'Older', 'updated_at' => now()->subDay()]);
        $newer = conversationFor($this->user, ['title' => 'Is Customer 1 late?', 'aliases' => [1 => ['id' => $customer->id, 'name' => 'Corniche Labs']]]);
        conversationFor(User::factory()->withPersonalTeam()->create(), ['title' => 'Somebody else\'s']);

        $response = $this->actingAs($this->user)->getJson('/inky/conversations')->assertOk();

        expect(array_column($response->json('conversations'), 'title'))->toBe(['Is Corniche Labs late?', 'Older'])
            ->and($response->json('conversations.0.id'))->toBe($newer->id)
            ->and($response->json('conversations.1.id'))->toBe($older->id);
    });

    it('keeps each organization\'s conversations apart for someone who is in two', function () {
        $second = createOrganizationWithLocation(['name' => 'Second', 'ai_drafting_enabled' => true], [], createUserWithTeam())->fresh();
        $this->user->teams()->attach($second, ['role' => 'admin']);

        $here = conversationFor($this->user, ['title' => 'In the first']);
        $there = InkyConversation::factory()->create(['user_id' => $this->user->id, 'organization_id' => $second->id, 'title' => 'In the second']);

        $this->actingAs($this->user)->getJson('/inky/conversations')->assertJsonCount(1, 'conversations')->assertJsonPath('conversations.0.title', 'In the first');
        $this->actingAs($this->user)->getJson('/inky/conversations/'.$there->id)->assertNotFound();
        $this->actingAs($this->user)->getJson('/inky/conversations/'.$here->id)->assertOk();
    });

    it('shows a conversation with the names put back, and its figures', function () {
        $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Corniche Labs']);
        $conversation = conversationFor($this->user, ['aliases' => [1 => ['id' => $customer->id, 'name' => 'Corniche Labs']]]);
        InkyMessage::create(['inky_conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'Is Customer 1 late?']);
        InkyMessage::create(['inky_conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => '**Customer 1** pays in 41 days.', 'figures' => [['id' => 'f1', 'kind' => 'stat', 'title' => 'How Corniche Labs pays', 'note' => null, 'stats' => []]]]);

        $response = $this->actingAs($this->user)->getJson('/inky/conversations/'.$conversation->id)->assertOk();

        expect($response->json('messages.0.content'))->toBe('Is Corniche Labs late?')
            ->and($response->json('messages.1.content'))->toBe('**Corniche Labs** pays in 41 days.')
            ->and($response->json('messages.1.figures.0.title'))->toBe('How Corniche Labs pays')
            ->and($response->json('messages.0.figures'))->toBe([])
            ->and($response->json('messages.*.role'))->toBe(['user', 'assistant']);
    });

    it('does not show or delete somebody else\'s conversation, and says it does not exist', function () {
        $theirs = conversationFor(User::factory()->withPersonalTeam()->create());

        $this->actingAs($this->user)->getJson('/inky/conversations/'.$theirs->id)->assertNotFound();
        $this->actingAs($this->user)->deleteJson('/inky/conversations/'.$theirs->id)->assertNotFound();
        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi', 'conversation_id' => $theirs->id])->assertNotFound();

        expect(InkyConversation::find($theirs->id))->not->toBeNull();
    });

    it('deletes a conversation with its messages', function () {
        $conversation = conversationFor($this->user);
        InkyMessage::create(['inky_conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'hi']);

        $this->actingAs($this->user)->deleteJson('/inky/conversations/'.$conversation->id)->assertNoContent();

        expect(InkyConversation::count())->toBe(0)->and(InkyMessage::count())->toBe(0);
    });
});

describe('asking', function () {
    it('rejects an empty or an over-long question before streaming', function () {
        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => ''])->assertUnprocessable()->assertJsonStructure(['message']);
        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => str_repeat('a', 2001)])->assertUnprocessable();
        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'ok', 'conversation_id' => 'short'])->assertUnprocessable();

        expect(InkyConversation::count())->toBe(0);
    });

    it('answers JSON, not a login page, when asked for a stream by a session that has expired', function () {
        $this->post('/inky/messages', ['message' => 'hi'], ['Accept' => 'application/json, text/event-stream'])->assertUnauthorized();
    });

    it('does not take context from another organization', function () {
        $stranger = createOrganizationWithLocation([], [], createUserWithTeam());
        $theirCustomer = createCustomerWithLocation(['name' => 'Elsewhere Ltd'], [], $stranger);
        $theirInvoice = createInvoiceWithItems([], null, $stranger, $theirCustomer);

        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi', 'context' => ['invoice_id' => $theirInvoice->id]])->assertNotFound();
        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi', 'context' => ['customer_id' => $theirCustomer->id]])->assertNotFound();

        expect(InkyConversation::count())->toBe(0);
    });

    it('tells the model which invoice is on screen, without a name', function () {
        $customer = createCustomerWithLocation(['name' => 'Sandline Pharmacy LLC'], [], $this->organization);
        $invoice = createInvoiceWithItems(['status' => 'sent', 'invoice_number' => 'INV-26077'], null, $this->organization, $customer);
        Http::fake(['*' => Http::response(anthropicText(['Ok.']), 200, ['Content-Type' => 'text/event-stream'])]);

        $this->actingAs($this->user)
            ->post('/inky/messages', ['message' => 'Does this customer pay late?', 'context' => ['page' => 'Invoices/Show', 'invoice_id' => $invoice->id]])
            ->streamedContent();

        $sent = sentToAnthropic()[0];

        expect($sent)->toContain('INV-26077')->toContain('Customer 1')->toContain('an invoice')
            ->not->toContain('Sandline');
    });

    it('still answers on the invoice of an archived customer, who is masked like any other', function () {
        $customer = createCustomerWithLocation(['name' => 'Harbour Freight Partners'], [], $this->organization);
        $invoice = createInvoiceWithItems(['status' => 'sent', 'invoice_number' => 'INV-26088'], null, $this->organization, $customer);
        $customer->delete();
        Http::fake(['*' => Http::response(anthropicText(['Ok.']), 200, ['Content-Type' => 'text/event-stream'])]);

        // The invoice page sends the invoice and its customer together.
        $response = $this->actingAs($this->user)
            ->post('/inky/messages', ['message' => 'Does Harbour Freight usually pay late?', 'context' => ['page' => 'Invoices/Show', 'invoice_id' => $invoice->id, 'customer_id' => $customer->id]]);

        $response->assertOk();
        $response->streamedContent();

        expect(sentToAnthropic()[0])->toContain('INV-26088')->toContain('Customer 1')
            ->not->toContain('Harbour');
    });

    it('carries the conversation forward and leaves out a question that never got an answer', function () {
        Http::fake(['*' => Http::sequence()
            ->push(anthropicText(['First answer.']), 200, ['Content-Type' => 'text/event-stream'])
            ->push('boom', 500)
            ->push(anthropicText(['Third answer.']), 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $first = $this->actingAs($this->user)->post('/inky/messages', ['message' => 'First question'])->streamedContent();
        $conversationId = sseFrames($first)[0][1]['id'];

        // The second one fails at the provider: it is stored, but never answered.
        $failed = $this->actingAs($this->user)->post('/inky/messages', ['message' => 'Doomed question', 'conversation_id' => $conversationId])->streamedContent();

        $this->actingAs($this->user)->post('/inky/messages', ['message' => 'Third question', 'conversation_id' => $conversationId])->streamedContent();

        $third = sentToAnthropic()[2];

        expect(collect(sseFrames($failed))->last()[0])->toBe('error')
            ->and($third)->toContain('First question')->toContain('First answer.')->toContain('Third question')
            ->not->toContain('Doomed question');
    });

    it('ends with a plain error, not the provider\'s words, when the AI service fails', function () {
        Http::fake(['*' => Http::response('{"error":{"message":"secret internal detail"}}', 500)]);

        $stream = $this->actingAs($this->user)->post('/inky/messages', ['message' => 'hi'])->streamedContent();
        $frames = sseFrames($stream);

        expect(end($frames))->toBe(['error', ['message' => __('messages.inky.failed')]])
            ->and($stream)->not->toContain('secret internal detail');

        expect(InkyMessage::where('role', 'assistant')->count())->toBe(0);
    });

    it('stops after the hourly limit with a message, before any model call', function () {
        config(['services.inky.per_hour' => 2]);
        Inky::fake(['One.', 'Two.', 'Three.']);

        foreach ([1, 2] as $ignored) {
            $this->actingAs($this->user)->post('/inky/messages', ['message' => 'hi'])->streamedContent();
        }

        $this->actingAs($this->user)->postJson('/inky/messages', ['message' => 'hi'])
            ->assertStatus(429)->assertJson(['message' => __('messages.inky.rate_limited')]);
    });
});
