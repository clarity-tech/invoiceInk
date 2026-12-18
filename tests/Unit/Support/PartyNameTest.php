<?php

use App\Support\PartyName;

it('treats the legal form of a company as no part of its name', function () {
    expect(PartyName::normalize('Acme Pvt. Ltd.'))->toBe('acme')
        ->and(PartyName::normalize('ACME Private Limited'))->toBe('acme');
});

it('matches names as banks and people write them', function (?string $payer, ?string $customer, bool $same) {
    expect(PartyName::same($payer, $customer))->toBe($same);
})->with([
    'the same name' => ['Northwind Traders', 'Northwind Traders', true],
    'case and punctuation' => ['NORTHWIND-TRADERS.', 'Northwind Traders', true],
    'a legal form left out' => ['Northwind Traders', 'Northwind Traders Pvt Ltd', true],
    'a name cut short by the bank' => ['NORTHWIND TRADE', 'Northwind Traders Pvt Ltd', true],
    'only the first word' => ['Northwind', 'Northwind Traders', true],
    'words in another order' => ['Traders Northwind', 'Northwind Traders', true],
    'a different company' => ['Contoso Traders', 'Northwind Traders', false],
    'a short word is not the start of another' => ['Nor', 'Northwind Traders', false],
    'an extra word on the payers side' => ['Northwind Traders Unit 2', 'Northwind Traders', true],
    'no payer' => [null, 'Northwind Traders', false],
    'nothing but a legal form' => ['Pvt Ltd', 'Northwind Traders', false],
]);
