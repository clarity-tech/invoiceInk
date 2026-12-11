<?php

use App\Ai\Inky\AliasBook;
use App\Ai\Inky\Masker;
use App\Models\Customer;
use App\Models\Organization;
use App\ValueObjects\ContactCollection;

function maskerFor(Organization $organization, array $aliases = []): Masker
{
    return new Masker($organization, AliasBook::fromArray($aliases));
}

beforeEach(function () {
    $this->organization = Organization::factory()->create();

    $this->sandline = Customer::factory()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Sandline Pharmacy LLC',
        'emails' => new ContactCollection([['name' => 'Priya Menon', 'email' => 'priya@sandline.test']]),
    ]);
    $this->corniche = Customer::factory()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Corniche Labs',
        'emails' => new ContactCollection([]),
    ]);
});

it('replaces a customer with the same alias every time it comes up', function () {
    $masker = maskerFor($this->organization);

    expect($masker->mask('What does Sandline Pharmacy LLC owe, and has Sandline Pharmacy LLC paid Corniche Labs?'))
        ->toBe('What does Customer 1 owe, and has Customer 1 paid Customer 2?');
});

it('recognises a name without its company suffix, in any case', function () {
    $masker = maskerFor($this->organization);

    expect($masker->mask('invoices for sandline pharmacy'))->toBe('invoices for Customer 1');
});

it('recognises a distinctive first word on its own', function () {
    $masker = maskerFor($this->organization);

    expect($masker->mask('Is Sandline late?'))->toBe('Is Customer 1 late?');
});

it('leaves a first word alone when it is an ordinary word or shared by two customers', function () {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Global Traders']);
    Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Harbour Freight']);
    Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Harbour Foods']);

    $masker = maskerFor($this->organization);

    expect($masker->mask('global sales for harbour'))->toBe('global sales for harbour');
});

it('does not match inside a longer word', function () {
    $masker = maskerFor($this->organization);

    expect($masker->mask('Corniches Labs'))->toBe('Corniches Labs');
});

it('removes email addresses, phone numbers and the names of contacts', function () {
    $masker = maskerFor($this->organization);

    $masked = $masker->mask('Ask Priya Menon (priya@sandline.test, +971 50 123 4567) about it');

    expect($masked)->toBe('Ask [contact] ([email], [phone]) about it')
        ->not->toContain('Priya')
        ->not->toContain('sandline.test');
});

it('keeps amounts and invoice numbers', function () {
    $masker = maskerFor($this->organization);

    expect($masker->mask('INV-26001 for 1,00,300.00 due 2026-12-20'))->toBe('INV-26001 for 1,00,300.00 due 2026-12-20');
});

it('never masks the same text differently by running it twice', function () {
    $masker = maskerFor($this->organization);

    $once = $masker->mask('Sandline Pharmacy LLC owes Corniche Labs');

    expect($masker->mask($once))->toBe($once);
});

it('turns an alias back into the customer, as the name is now', function () {
    $masker = maskerFor($this->organization);
    $masker->mask('Sandline Pharmacy LLC');

    $this->sandline->update(['name' => 'Sandline Pharma FZ-LLC']);

    expect(maskerFor($this->organization, $masker->book()->toArray())->unmask('Customer 1 is late.'))
        ->toBe('Sandline Pharma FZ-LLC is late.');
});

it('leaves an alias it never handed out as it is', function () {
    expect(maskerFor($this->organization)->unmask('Customer 7 is late.'))->toBe('Customer 7 is late.');
});

it('falls back to the name it saved when the customer is gone', function () {
    $masker = maskerFor($this->organization);
    $masker->mask('Corniche Labs');
    $this->corniche->forceDelete();

    expect(maskerFor($this->organization, $masker->book()->toArray())->unmask('Customer 1'))->toBe('Corniche Labs');
});

it('only resolves an alias this conversation handed out, and only to its own organization', function () {
    $other = Customer::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Elsewhere Ltd']);
    $masker = maskerFor($this->organization);
    $masker->mask('Corniche Labs');

    expect($masker->resolve('Customer 1'))->toBe($this->corniche->id)
        ->and($masker->resolve(' customer 1 '))->toBe($this->corniche->id)
        ->and($masker->resolve('Customer 2'))->toBeNull()
        ->and($masker->resolve('Corniche Labs'))->toBeNull();

    // An alias book pointing at another organization's customer resolves to nothing.
    $tampered = maskerFor($this->organization, [1 => ['id' => $other->id, 'name' => 'Elsewhere Ltd']]);
    expect($tampered->resolve('Customer 1'))->toBeNull();
});

it('does not use another organization\'s customers to mask', function () {
    Customer::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Elsewhere Ltd']);

    expect(maskerFor($this->organization)->mask('Elsewhere Ltd'))->toBe('Elsewhere Ltd');
});

it('masks text with invalid UTF-8 rather than passing it on', function () {
    $masked = maskerFor($this->organization)->mask("Corniche Labs \xC3\x28 owes");

    expect($masked)->not->toContain('Corniche');
});

it('unmasks a stream even when an alias is split across chunks', function () {
    $masker = maskerFor($this->organization);
    $masker->mask('Sandline Pharmacy LLC and Corniche Labs');
    $stream = $masker->streamUnmasker();

    $out = '';
    foreach (['Cu', 'stomer', ' ', '1', ' owes. Cust', 'omer 2 ', 'is ', 'fine. Customer', ' 1', '2 stays.', ' C'] as $chunk) {
        $out .= $stream->push($chunk);
    }
    $out .= $stream->flush();

    expect($out)->toBe('Sandline Pharmacy LLC owes. Corniche Labs is fine. Customer 12 stays. C');
});

it('does not hold back text that cannot become an alias', function () {
    $stream = maskerFor($this->organization)->streamUnmasker();

    expect($stream->push('All paid up.'))->toBe('All paid up.');
});

it('masks across many customers, whichever batch of names a customer falls in', function () {
    Customer::factory()->count(400)->sequence(fn ($sequence) => [
        'organization_id' => $this->organization->id,
        'name' => 'Firm '.str_pad((string) $sequence->index, 4, '0', STR_PAD_LEFT).' Holdings',
        'emails' => new ContactCollection([]),
    ])->create();

    $masker = maskerFor($this->organization);
    $original = 'Firm 0399 Holdings owes more than Firm 0002 Holdings, and Firm 0201 Holdings owes least.';

    $masked = $masker->mask($original);

    // Which number each gets depends on the batch it was found in; what matters
    // is that none is left, that all three are told apart, and that they unmask.
    expect($masked)->not->toContain('Firm')
        ->and($masked)->toMatch('/^Customer \d owes more than Customer \d, and Customer \d owes least\.$/')
        ->and(count(array_unique(preg_split('/\D+/', $masked, -1, PREG_SPLIT_NO_EMPTY))))->toBe(3)
        ->and($masker->unmask($masked))->toBe($original);
});

it('treats a name with punctuation as text, not as a pattern', function () {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'Smith & Sons (UK) Ltd.', 'emails' => new ContactCollection([])]);
    Customer::factory()->create(['organization_id' => $this->organization->id, 'name' => 'C++ Labs [Dubai]', 'emails' => new ContactCollection([])]);

    $masked = maskerFor($this->organization)->mask('Smith & Sons (UK) Ltd. and c++ labs [dubai] and Goldfinch & Sons (US)');

    expect($masked)->toBe('Customer 1 and Customer 2 and Goldfinch & Sons (US)');
});
