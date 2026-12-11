<?php

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;

/*
 * What a payment is worth in the organization's currency, and the gain or
 * loss against the invoice's issue-date rate. Pure arithmetic on models held
 * in memory: the worked example is a seller whose own currency is INR, a USD
 * invoice raised at 82.50, and ₹6,64,400.00 credited for USD 8,000.00.
 *
 * Amounts are minor units throughout, so USD 8,000.00 is 800000.
 */

/** An invoice in $currency in an organization that keeps its books in $home. */
function invoiceAt(string|float $rate, string $currency = 'USD', string $home = 'INR'): Invoice
{
    $invoice = new Invoice(['currency' => $currency, 'exchange_rate' => $rate]);
    $invoice->setRelation('organization', new Organization(['currency' => $home]));

    return $invoice;
}

/** @param  list<Payment>  $payments */
function withPayments(Invoice $invoice, array $payments): Invoice
{
    return $invoice->setRelation('payments', collect($payments));
}

function paymentOf(int $amount, ?int $received = null, int $tds = 0): Payment
{
    return new Payment(['amount' => $amount, 'tds_amount' => $tds, 'received_amount' => $received]);
}

describe('converting at the invoice rate', function () {
    it('values the worked example', function () {
        expect(invoiceAt(82.5)->toOrganizationCurrency(800000))->toBe(66000000);
    });

    it('reads the rate as the integer the column holds', function () {
        expect(invoiceAt('83.123457')->exchangeRateMicro())->toBe(83123457)
            ->and(invoiceAt(82.5)->exchangeRateMicro())->toBe(82500000)
            // No rate set is the column's own default, 1.0.
            ->and((new Invoice)->exchangeRateMicro())->toBe(1000000);
    });

    it('rounds half up, to the nearest minor unit', function (string|float $rate, int $amount, int $expected) {
        expect(invoiceAt($rate)->toOrganizationCurrency($amount))->toBe($expected);
    })->with([
        'exactly half rounds up' => [0.5, 1, 1],
        'a hair under half rounds down' => [0.499999, 1, 0],
        'a hair over half rounds up' => [0.500001, 1, 1],
        'a third of a paisa rounds down' => ['0.333333', 1, 0],
        'zero stays zero' => [82.5, 0, 0],
        'six decimals in the rate' => ['83.123457', 100000000, 8312345700],
        'a rate and an amount that land between two paise' => ['96.123456', 12345, 1186644],
        'just over the half-way line' => ['82.500001', 99999, 8249918],
        // Yen: the app stores every currency x100, so ¥10,00,000 is 100000000.
        'a currency worth less than the home one' => ['0.552341', 100000000, 55234100],
    ]);

    it('does not overflow where the plain product would', function () {
        // 100000000000000 x 82500000 is 8.25e21, past a 64-bit integer. The
        // answer, 8.25e15, is well inside it.
        expect(invoiceAt(82.5)->toOrganizationCurrency(100_000_000_000_000))->toBe(8_250_000_000_000_000);
    });

    it('is the identity at a rate of exactly 1.0', function () {
        expect(invoiceAt(1.0, 'INR')->toOrganizationCurrency(123457))->toBe(123457);
    });
});

describe('which invoices are foreign', function () {
    it('compares the invoice currency with the organization\'s', function (string $invoice, string $home, bool $foreign) {
        expect(invoiceAt(82.5, $invoice, $home)->isForeignCurrency())->toBe($foreign);
    })->with([
        'USD in an INR organization' => ['USD', 'INR', true],
        'INR in a USD organization' => ['INR', 'USD', true],
        'INR in an INR organization' => ['INR', 'INR', false],
    ]);

    it('is not foreign when the organization or the currency is unknown', function () {
        $noOrganization = new Invoice(['currency' => 'USD', 'exchange_rate' => 82.5]);
        $noCurrency = new Invoice(['exchange_rate' => 82.5]);
        $noCurrency->setRelation('organization', new Organization(['currency' => 'INR']));

        expect($noOrganization->isForeignCurrency())->toBeFalse()
            ->and($noCurrency->isForeignCurrency())->toBeFalse();
    });

    it('does not compare against the 1.0 placeholder an invoice got while the rate feed was down', function () {
        expect(invoiceAt(82.5)->hasComparableExchangeRate())->toBeTrue()
            ->and(invoiceAt(1.0)->hasComparableExchangeRate())->toBeFalse()
            ->and(invoiceAt(1.0, 'INR')->hasComparableExchangeRate())->toBeFalse()
            ->and(invoiceAt(0.000001)->hasComparableExchangeRate())->toBeTrue();
    });
});

describe('one payment', function () {
    it('works out the rate the bank gave from what it credited', function () {
        $payment = paymentOf(800000, 66440000);

        expect($payment->hasReceivedAmount())->toBeTrue()
            ->and($payment->realisedRateMicro())->toBe(83050000)
            ->and($payment->realisedRate())->toBe('83.050000');
    });

    it('rounds the realised rate half up at the sixth decimal', function (int $amount, int $received, int $expected) {
        expect(paymentOf($amount, $received)->realisedRateMicro())->toBe($expected);
    })->with([
        'exact' => [800000, 66440000, 83050000],
        'a rounded-down remainder' => [800000, 66440001, 83050001],
        'a third rounds down' => [3, 1, 333333],
        'two thirds rounds up' => [3, 2, 666667],
        'a small rate' => [300000, 100, 333],
        'at the largest amount received' => [1, Payment::MAX_RECEIVED_AMOUNT, 9_000_000_000_000_000_000],
    ]);

    it('has no realised rate without an amount credited, without cash, or past the limit', function () {
        expect(paymentOf(800000)->realisedRate())->toBeNull()
            ->and(paymentOf(0, 100, tds: 5)->realisedRate())->toBeNull()
            ->and(paymentOf(800000, Payment::MAX_RECEIVED_AMOUNT + 1)->realisedRateMicro())->toBeNull();
    });

    it('formats the rate with its leading zeros', function () {
        expect(paymentOf(1000000, 5000)->realisedRate())->toBe('0.005000')
            ->and(paymentOf(1000000, 1000000)->realisedRate())->toBe('1.000000');
    });

    it('is worth what the bank credited when that is recorded', function () {
        $invoice = invoiceAt(82.5);
        $payment = paymentOf(800000, 66440000);

        expect($payment->cashValueInOrganizationCurrency($invoice))->toBe(66440000)
            ->and($payment->valueAtIssueRate($invoice))->toBe(66000000)
            ->and($payment->exchangeDifference($invoice))->toBe(440000);
    });

    it('is worth the cash at the invoice rate when it is not, with nothing gained or lost', function () {
        $invoice = invoiceAt('83.123457');
        $payment = paymentOf(123457);

        expect($payment->cashValueInOrganizationCurrency($invoice))->toBe($payment->valueAtIssueRate($invoice))
            ->and($payment->exchangeDifference($invoice))->toBeNull();
    });

    it('shows a loss as a negative number', function () {
        expect(paymentOf(800000, 65880000)->exchangeDifference(invoiceAt(82.5)))->toBe(-120000);
    });

    it('is worth no gain at all when the bank gave exactly the invoice rate', function () {
        expect(paymentOf(800000, 66000000)->exchangeDifference(invoiceAt(82.5)))->toBe(0);
    });

    it('counts the TDS at the invoice rate on top of the cash, as amount_paid counts it', function () {
        $invoice = invoiceAt(82.5);
        $payment = paymentOf(784000, 65000000, tds: 16000);

        // 160.00 of TDS at 82.50 is ₹13,200.00.
        expect($payment->valueInOrganizationCurrency($invoice))->toBe(65000000 + 1320000)
            // Unrecorded, the whole payment is the invoice's own figure, as the dashboard has it.
            ->and(paymentOf(784000, tds: 16000)->valueInOrganizationCurrency($invoice))->toBe($invoice->toOrganizationCurrency(800000));
    });

    it('withholds the gain when the invoice rate is the 1.0 placeholder, but not the amount credited', function () {
        $invoice = invoiceAt(1.0);
        $payment = paymentOf(800000, 66440000);

        expect($payment->exchangeDifference($invoice))->toBeNull()
            ->and($payment->realisedRate())->toBe('83.050000')
            ->and($payment->cashValueInOrganizationCurrency($invoice))->toBe(66440000);
    });
});

describe('every payment on an invoice', function () {
    it('adds up what the bank credited against the same payments at the issue-date rate', function () {
        // USD 3,000.00 -> ₹2,49,300.00, then USD 5,000.00 -> ₹4,15,000.00.
        $valuation = withPayments(invoiceAt(82.5), [
            paymentOf(300000, 24930000),
            paymentOf(500000, 41500000),
        ])->paymentValuation();

        expect($valuation->received)->toBe(66430000)
            ->and($valuation->atIssueRate)->toBe(66000000)
            ->and($valuation->difference())->toBe(430000)
            ->and($valuation->recordedCount)->toBe(2)
            ->and($valuation->unrecordedCount)->toBe(0)
            ->and($valuation->hasRecorded())->toBeTrue();
    });

    it('values a payment with nothing recorded at the invoice rate, and says how many', function () {
        $valuation = withPayments(invoiceAt(82.5), [
            paymentOf(300000, 24930000),
            paymentOf(500000),
        ])->paymentValuation();

        // ₹2,49,300.00 credited, and USD 5,000.00 at 82.50 for the other.
        expect($valuation->received)->toBe(24930000 + 41250000)
            ->and($valuation->atIssueRate)->toBe(66000000)
            // The unrecorded one adds the same to both, so it is no part of the difference.
            ->and($valuation->difference())->toBe(180000)
            ->and($valuation->recordedCount)->toBe(1)
            ->and($valuation->unrecordedCount)->toBe(1);
    });

    it('has nothing to say when none is recorded', function () {
        $valuation = withPayments(invoiceAt(82.5), [paymentOf(300000), paymentOf(500000)])->paymentValuation();

        expect($valuation->received)->toBe($valuation->atIssueRate)
            ->and($valuation->difference())->toBe(0)
            ->and($valuation->hasRecorded())->toBeFalse()
            ->and($valuation->unrecordedCount)->toBe(2);
    });

    it('rounds each payment on its own and sums the rounded figures', function () {
        // 1 minor unit at 0.5 rounds up to 1 each time: three of them are 3, not round(1.5) = 2.
        $valuation = withPayments(invoiceAt(0.5), [paymentOf(1), paymentOf(1), paymentOf(1)])->paymentValuation();

        expect($valuation->atIssueRate)->toBe(3)
            ->and($valuation->received)->toBe(3);
    });

    it('skips a payment of TDS alone, which has no cash to have been credited', function () {
        $valuation = withPayments(invoiceAt(82.5), [
            paymentOf(784000, 65000000, tds: 16000),
            paymentOf(0, tds: 5000),
        ])->paymentValuation();

        expect($valuation->recordedCount)->toBe(1)
            ->and($valuation->unrecordedCount)->toBe(0)
            ->and($valuation->received)->toBe(65000000);
    });

    it('withholds the difference when the invoice rate is the 1.0 placeholder', function () {
        $valuation = withPayments(invoiceAt(1.0), [paymentOf(800000, 66440000)])->paymentValuation();

        expect($valuation->received)->toBe(66440000)
            ->and($valuation->atIssueRate)->toBe(0)
            ->and($valuation->hasComparableRate)->toBeFalse()
            ->and($valuation->difference())->toBeNull();
    });

    it('cannot value a payment with nothing recorded when the invoice has no real rate', function () {
        // USD 3,000.00 credited as ₹2,49,300.00, and USD 5,000.00 with nothing
        // recorded, on an invoice stored at the 1.0 placeholder. At 1.0 the
        // second would count as 5,000.00 rupees.
        $valuation = withPayments(invoiceAt(1.0), [
            paymentOf(300000, 24930000),
            paymentOf(500000),
        ])->paymentValuation();

        expect($valuation->received)->toBe(24930000)
            ->and($valuation->atIssueRate)->toBe(0)
            ->and($valuation->difference())->toBeNull()
            ->and($valuation->recordedCount)->toBe(1)
            ->and($valuation->unrecordedCount)->toBe(1);
    });

    it('is all zeros for an invoice with no payments', function () {
        $valuation = withPayments(invoiceAt(82.5), [])->paymentValuation();

        expect($valuation->received)->toBe(0)
            ->and($valuation->difference())->toBe(0)
            ->and($valuation->recordedCount + $valuation->unrecordedCount)->toBe(0);
    });
});
