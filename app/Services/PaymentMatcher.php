<?php

namespace App\Services;

use App\Ai\Agents\PaymentReader;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\PartyName;
use App\ValueObjects\InvoiceReference;
use App\ValueObjects\PaymentMatch;
use App\ValueObjects\PaymentSuggestion;
use App\ValueObjects\ReceivedPayment;
use App\ValueObjects\TdsPreset;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Works out which of the payments read from a document is for an invoice, and
 * what to put in its Record Payment form.
 *
 * It is the only thing that decides. The AI reads what the document says and
 * never sees the organization's invoices or customers, so it cannot point a
 * payment at the wrong one: a payment is matched here, by the invoice number
 * it names, or by who paid and how much. Every query is held to the
 * invoice's organization explicitly, as this may run where OrganizationScope
 * does not.
 */
class PaymentMatcher
{
    /** Other invoices a document may be shown to pay. */
    private const MAX_ALSO = 20;

    /**
     * @param  list<array<string, mixed>>  $lines  as PaymentReader::schema() describes them
     */
    public function match(Invoice $invoice, array $lines, string $source): PaymentSuggestion
    {
        $invoice->loadMissing(['customer', 'organization']);

        $payments = array_values(array_filter(array_map(
            ReceivedPayment::fromArray(...),
            array_slice(array_values(array_filter($lines, is_array(...))), 0, PaymentReader::MAX_PAYMENTS),
        )));

        if ($payments === []) {
            return new PaymentSuggestion(null, null, [__('messages.payment_suggestion.warning.nothing_read')], [], 0, $source);
        }

        $balance = max(0, $invoice->total - $invoice->amount_paid);
        $key = InvoiceReference::keyFor($invoice->invoice_number);

        $sameCurrency = fn (ReceivedPayment $payment): bool => $payment->currency === null || $payment->currency === $invoice->currency;
        $ours = array_values(array_filter($payments, $sameCurrency));
        $foreign = array_values(array_filter($payments, fn (ReceivedPayment $payment): bool => ! $sameCurrency($payment)));

        $idsByKey = $this->idsByKey($invoice->organization_id, $payments);

        $others = null;
        $otherOpenInvoices = function () use ($invoice, &$others): EloquentCollection {
            return $others ??= $this->otherOpenInvoicesOfCustomer($invoice);
        };

        /** @var list<PaymentMatch> $matches */
        $matches = [];
        /** @var list<array{0: ReceivedPayment, 1: int, 2: string}> $paysOthers payment, invoice id, reason */
        $paysOthers = [];

        foreach ($ours as $payment) {
            $named = $this->namedInvoiceIds($payment, $idsByKey);

            if (in_array($invoice->id, $named, true)) {
                $matches[] = $this->byReference($invoice, $payment, $named, $balance);

                foreach (array_diff($named, [$invoice->id]) as $id) {
                    $paysOthers[] = [$payment, $id, __('messages.payment_suggestion.also.names_it')];
                }

                continue;
            }

            if ($named !== []) {
                foreach ($named as $id) {
                    $paysOthers[] = [$payment, $id, __('messages.payment_suggestion.also.names_it')];
                }

                continue;
            }

            $found = $this->byPayer($invoice, $payment, $balance, $otherOpenInvoices);

            if ($found instanceof PaymentMatch) {
                $matches[] = $found;
            } elseif ($found instanceof Invoice) {
                $paysOthers[] = [$payment, $found->id, __('messages.payment_suggestion.also.settles_it')];
            }
        }

        usort($matches, fn (PaymentMatch $a, PaymentMatch $b): int => [$b->rank(), abs($a->amount + $a->tdsAmount - $balance)]
            <=> [$a->rank(), abs($b->amount + $b->tdsAmount - $balance)]);

        $warnings = [];

        foreach ($foreign as $payment) {
            if ($this->names($payment, $key)) {
                $warnings[] = __('messages.payment_suggestion.warning.foreign_currency', [
                    'amount' => $payment->currency->formatAmount($payment->amount),
                    'invoice' => $invoice->currency->value,
                ]);
            }
        }

        $chosen = $matches[0] ?? null;

        if ($chosen === null) {
            $warnings[] = $ours === [] && $foreign !== []
                ? __('messages.payment_suggestion.warning.other_currency', ['invoice' => $invoice->currency->value])
                : trans_choice('messages.payment_suggestion.warning.no_match', count($payments), ['count' => count($payments)]);

            return new PaymentSuggestion(null, null, $warnings, $this->also($invoice, $paysOthers), count($payments), $source);
        }

        if (count($matches) > 1) {
            $warnings[] = trans_choice('messages.payment_suggestion.warning.also_matches', count($matches) - 1, ['count' => count($matches) - 1]);
        }

        return new PaymentSuggestion(
            $this->prefill($invoice, $chosen, $balance, $otherOpenInvoices, $warnings),
            $chosen->reason,
            array_values(array_unique([...$chosen->warnings, ...$warnings])),
            $this->also($invoice, $paysOthers),
            count($payments),
            $source,
        );
    }

    /**
     * The payment names this invoice, so it is this invoice's whatever the
     * payer or amount. A payment for several invoices with no amounts given
     * gets what the invoice can take, to be checked.
     *
     * @param  list<int>  $named  every invoice of the organization the payment names
     */
    private function byReference(Invoice $invoice, ReceivedPayment $payment, array $named, int $balance): PaymentMatch
    {
        $reference = collect($payment->invoices)
            ->first(fn (InvoiceReference $candidate): bool => $candidate->key === InvoiceReference::keyFor($invoice->invoice_number));

        $shared = count($named) > 1;
        $warnings = [];
        $amount = $payment->amount;
        $tdsAmount = $payment->tdsAmount;

        if ($shared) {
            if ($reference?->amount !== null) {
                $amount = $reference->amount;
            } else {
                $amount = min($payment->amount, $balance);
                $warnings[] = __('messages.payment_suggestion.warning.shared');
            }

            if ($tdsAmount > 0) {
                $warnings[] = __('messages.payment_suggestion.warning.tds_shared', ['amount' => $invoice->currency->formatAmount($tdsAmount)]);
                $tdsAmount = 0;
            }
        } elseif ($reference?->amount !== null) {
            $amount = $reference->amount;
        }

        return new PaymentMatch(
            $payment,
            PaymentMatch::REFERENCE,
            $amount,
            $tdsAmount,
            $tdsAmount > 0 ? $payment->tdsSection : null,
            __('messages.payment_suggestion.reason.reference', ['number' => $invoice->invoice_number]),
            $warnings,
        );
    }

    /**
     * A payment that names no invoice of this organization: it is this
     * invoice's when the customer paid it and the amount fits, or when it
     * names nobody at all and is the balance exactly.
     *
     * Returns another of the customer's invoices when the amount is exactly
     * that one's balance, so it is offered there rather than here.
     *
     * @param  Closure(): EloquentCollection<int, Invoice>  $otherOpenInvoices
     */
    private function byPayer(Invoice $invoice, ReceivedPayment $payment, int $balance, Closure $otherOpenInvoices): PaymentMatch|Invoice|null
    {
        $total = $payment->amount + $payment->tdsAmount;
        $paid = $invoice->currency->formatAmount($payment->amount);

        if (! PartyName::same($payment->payer, $invoice->customer?->name)) {
            if ($payment->payer !== null || $payment->invoices !== [] || $total !== $balance) {
                return null;
            }

            return new PaymentMatch($payment, PaymentMatch::AMOUNT_ONLY, $payment->amount, $payment->tdsAmount, $payment->tdsSection, __('messages.payment_suggestion.reason.amount_only'));
        }

        $warnings = $payment->invoices === []
            ? []
            : [__('messages.payment_suggestion.warning.unknown_invoice', ['number' => $payment->invoices[0]->number])];

        if ($total === $balance) {
            return new PaymentMatch($payment, PaymentMatch::PAYER_AND_AMOUNT, $payment->amount, $payment->tdsAmount, $payment->tdsSection, __('messages.payment_suggestion.reason.payer_and_amount', ['payer' => $payment->payer, 'amount' => $paid]), $warnings);
        }

        foreach ($otherOpenInvoices() as $other) {
            if ($total === max(0, $other->total - $other->amount_paid)) {
                return $other;
            }
        }

        if ($payment->tdsAmount === 0 && $payment->amount < $balance && ! $invoice->hasTds()) {
            foreach (TdsPreset::forInvoice($invoice) as $preset) {
                $deduction = $preset->deductionOn($invoice);

                if ($deduction > 0 && $payment->amount + $deduction === $balance) {
                    $warnings[] = __('messages.payment_suggestion.warning.tds_worked_out', ['amount' => $invoice->currency->formatAmount($deduction)]);

                    return new PaymentMatch($payment, PaymentMatch::PAYER_AND_TDS, $payment->amount, $deduction, $preset->section, __('messages.payment_suggestion.reason.payer_and_tds', [
                        'payer' => $payment->payer,
                        'amount' => $paid,
                        'rate' => rtrim(rtrim(number_format($preset->rateBasisPoints / 100, 2), '0'), '.'),
                        'section' => $preset->section,
                    ]), $warnings);
                }
            }
        }

        return new PaymentMatch($payment, PaymentMatch::PAYER, $payment->amount, $payment->tdsAmount, $payment->tdsSection, __('messages.payment_suggestion.reason.payer', [
            'payer' => $payment->payer,
            'amount' => $paid,
            'balance' => $invoice->currency->formatAmount($balance),
        ]), $warnings);
    }

    /**
     * The Record Payment form's values for the chosen payment, and the
     * things to check about them, added to $warnings.
     *
     * @param  Closure(): EloquentCollection<int, Invoice>  $otherOpenInvoices
     * @param  list<string>  $warnings
     * @return array{amount: int, tds_amount: int, tds_section: ?string, payment_date: ?string, payment_method: ?string, reference: ?string, notes: ?string}
     */
    private function prefill(Invoice $invoice, PaymentMatch $match, int $balance, Closure $otherOpenInvoices, array &$warnings): array
    {
        $payment = $match->payment;
        $currency = $invoice->currency;
        $tdsAmount = $match->tdsAmount;
        $tdsSection = $match->tdsSection;

        if ($tdsAmount > 0 && (TdsPreset::forInvoice($invoice) === [] || $invoice->hasTds())) {
            $warnings[] = __($invoice->hasTds()
                ? 'messages.payment_suggestion.warning.tds_on_invoice'
                : 'messages.payment_suggestion.warning.tds_not_offered', ['amount' => $currency->formatAmount($tdsAmount)]);
            $tdsAmount = 0;
            $tdsSection = null;
        }

        if ($match->amount + $tdsAmount > $balance) {
            $warnings[] = __('messages.payment_suggestion.warning.more_than_due', [
                'amount' => $currency->formatAmount($match->amount + $tdsAmount),
                'balance' => $currency->formatAmount($balance),
            ]);
        }

        if (in_array($match->basis, [PaymentMatch::REFERENCE, PaymentMatch::AMOUNT_ONLY], true)
            && $payment->payer !== null
            && ! PartyName::same($payment->payer, $invoice->customer?->name)) {
            $warnings[] = __('messages.payment_suggestion.warning.payer_differs', [
                'payer' => $payment->payer,
                'customer' => $invoice->customer?->name,
            ]);
        }

        $payerBased = in_array($match->basis, [PaymentMatch::PAYER, PaymentMatch::PAYER_AND_AMOUNT, PaymentMatch::PAYER_AND_TDS], true);
        $others = $payerBased ? $otherOpenInvoices()->count() : 0;

        if ($others > 0) {
            $warnings[] = trans_choice('messages.payment_suggestion.warning.other_open_invoices', $others, ['count' => $others]);
        }

        if ($payment->reference !== null && ($recorded = $this->recordedUnder($invoice, $payment->reference)) !== null) {
            $warnings[] = __('messages.payment_suggestion.warning.duplicate_reference', [
                'reference' => $payment->reference,
                'invoice' => $recorded,
            ]);
        }

        if ($payment->date !== null) {
            $date = CarbonImmutable::parse($payment->date)->startOfDay();

            if ($date->gt(today())) {
                $warnings[] = __('messages.payment_suggestion.warning.future_date', ['date' => $date->format('j M Y')]);
            } elseif ($invoice->issued_at !== null && $date->lt($invoice->issued_at->startOfDay())) {
                $warnings[] = __('messages.payment_suggestion.warning.before_issue', [
                    'date' => $date->format('j M Y'),
                    'issued' => $invoice->issued_at->format('j M Y'),
                ]);
            }
        }

        return [
            'amount' => $match->amount,
            'tds_amount' => $tdsAmount,
            'tds_section' => $tdsSection,
            'payment_date' => $payment->date,
            'payment_method' => $payment->method,
            'reference' => $payment->reference,
            'notes' => $payment->narration,
        ];
    }

    /**
     * Other open invoices the document seems to pay, to open and record
     * there. Only open ones in this invoice's currency are offered.
     *
     * @param  list<array{0: ReceivedPayment, 1: int, 2: string}>  $paysOthers
     * @return list<array{invoice_id: int, invoice_number: string, amount: ?int, currency: string, url: string, reason: string}>
     */
    private function also(Invoice $invoice, array $paysOthers): array
    {
        if ($paysOthers === []) {
            return [];
        }

        $open = Invoice::query()
            ->forOrganization($invoice->organization_id)
            ->outstanding()
            ->where('status', '!=', InvoiceStatus::DRAFT)
            ->whereKey(array_unique(array_column($paysOthers, 1)))
            ->get(['id', 'invoice_number', 'type', 'status', 'total', 'amount_paid', 'currency'])
            ->keyBy('id');

        $also = [];

        foreach ($paysOthers as [$payment, $id, $reason]) {
            $other = $open->get($id);

            if ($other === null || $other->currency !== $invoice->currency || isset($also[$id])) {
                continue;
            }

            $reference = collect($payment->invoices)
                ->first(fn (InvoiceReference $candidate): bool => $candidate->key === InvoiceReference::keyFor($other->invoice_number));

            $also[$id] = [
                'invoice_id' => $other->id,
                'invoice_number' => $other->invoice_number,
                'amount' => $reference?->amount ?? (count($payment->invoices) <= 1 ? $payment->amount : null),
                'currency' => $other->currency->value,
                'url' => route('invoices.show', $other->id, false),
                'reason' => $reason,
            ];
        }

        return array_slice(array_values($also), 0, self::MAX_ALSO);
    }

    /**
     * The invoices of the organization that each number the document writes
     * is: a number that two invoices share once punctuation is ignored is
     * left alone rather than guessed at.
     *
     * @param  list<ReceivedPayment>  $payments
     * @return array<string, list<int>> by InvoiceReference::$key
     */
    private function idsByKey(int $organizationId, array $payments): array
    {
        $wanted = [];

        foreach ($payments as $payment) {
            foreach ($payment->invoices as $reference) {
                $wanted[$reference->key] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $ids = [];

        $numbers = Invoice::query()
            ->forOrganization($organizationId)
            ->where('type', 'invoice')
            ->toBase()
            ->pluck('invoice_number', 'id');

        foreach ($numbers as $id => $number) {
            $key = InvoiceReference::keyFor((string) $number);

            if (isset($wanted[$key])) {
                $ids[$key][] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, list<int>>  $idsByKey
     * @return list<int>
     */
    private function namedInvoiceIds(ReceivedPayment $payment, array $idsByKey): array
    {
        $ids = [];

        foreach ($payment->invoices as $reference) {
            $found = $idsByKey[$reference->key] ?? [];

            if (count($found) === 1) {
                $ids[] = $found[0];
            }
        }

        return array_values(array_unique($ids));
    }

    private function names(ReceivedPayment $payment, string $key): bool
    {
        foreach ($payment->invoices as $reference) {
            if ($reference->key === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * The customer's other invoices that are open, in the same currency, so
     * a payment for one of them is not taken for this one.
     *
     * @return EloquentCollection<int, Invoice>
     */
    private function otherOpenInvoicesOfCustomer(Invoice $invoice): EloquentCollection
    {
        return Invoice::query()
            ->forOrganization($invoice->organization_id)
            ->outstanding()
            ->where('customer_id', $invoice->customer_id)
            ->where('currency', $invoice->currency->value)
            ->where('status', '!=', InvoiceStatus::DRAFT)
            ->whereKeyNot($invoice->id)
            ->orderBy('issued_at')
            ->limit(50)
            ->get(['id', 'invoice_number', 'total', 'amount_paid', 'currency', 'customer_id']);
    }

    /**
     * The invoice number of this organization's payment recorded under the
     * same reference, if there is one. A payment has no organization of its
     * own, so it is reached through its invoice.
     */
    private function recordedUnder(Invoice $invoice, string $reference): ?string
    {
        $number = Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('invoices.organization_id', $invoice->organization_id)
            ->whereRaw('LOWER(payments.reference) = ?', [mb_strtolower($reference)])
            ->value('invoices.invoice_number');

        return $number === null ? null : (string) $number;
    }
}
