<?php

namespace App\Services;

use App\Enums\PaymentActivityEvent;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentActivity;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recording, editing and deleting payments, for InvoiceController and anything
 * else.
 *
 * Which documents take a payment is Invoice::acceptsPayments(); the status a
 * payment leaves behind is Invoice::recalculatePaymentStatus(). This class
 * applies both, so there is one rule rather than one per caller.
 *
 * Every change is written together with its PaymentActivity entry, and the
 * invoice's amount_paid and status, in one transaction: a change cannot be
 * saved without its trail, or leave the invoice out of step with its payments.
 */
class PaymentService
{
    /**
     * `received_amount` is what the bank credited for `amount`, in the
     * ORGANIZATION's currency and in minor units; leave it out when it is not
     * known. It is taken only on an invoice in another currency, see
     * assertReceivedAmount().
     *
     * @param  array{amount: int, tds_amount?: int, tds_section?: ?string, received_amount?: ?int, payment_date: string, payment_method?: ?string, reference?: ?string, notes?: ?string}  $data
     */
    public function recordPayment(Invoice $invoice, array $data): Payment
    {
        $this->assertPayable($invoice);

        $attributes = $this->attributesFrom($data);
        $this->validateAmount($attributes['amount'], $attributes['tds_amount']);
        $this->assertReceivedAmount($invoice, $attributes['amount'], $attributes['received_amount']);

        return DB::transaction(function () use ($invoice, $attributes) {
            $payment = Payment::create($attributes + [
                'invoice_id' => $invoice->id,
                'currency' => $invoice->currency,
            ]);

            $this->log($invoice, $payment, PaymentActivityEvent::RECORDED, after: $payment->auditSnapshot());

            $this->updateInvoicePaymentStatus($invoice);

            return $payment;
        });
    }

    /**
     * Change a recorded payment. The invoice and the currency stay as they
     * were; everything else is replaced by what is given, as the form sends it.
     *
     * Saving what is already stored changes nothing: no write, no trail entry,
     * no recalculation. Otherwise the entry holds only the fields that moved.
     *
     * Returns the stored payment, a fresh copy rather than the one passed in.
     *
     * `received_amount` is replaced like the rest, so leaving it out clears it.
     * It is checked against the invoice as when recording, see
     * assertReceivedAmount().
     *
     * @param  array{amount: int, tds_amount?: int, tds_section?: ?string, received_amount?: ?int, payment_date: string, payment_method?: ?string, reference?: ?string, notes?: ?string}  $data
     *
     * @throws InvalidArgumentException
     */
    public function updatePayment(Payment $payment, array $data): Payment
    {
        $attributes = $this->attributesFrom($data);
        $this->validateAmount($attributes['amount'], $attributes['tds_amount']);

        return DB::transaction(function () use ($payment, $attributes) {
            // Locked and read again, so the "before" in the trail is what is
            // stored now and not what the request loaded a moment ago.
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $invoice = $this->invoiceOf($current);

            $this->assertEditable($invoice);
            $this->assertReceivedAmount($invoice, $attributes['amount'], $attributes['received_amount']);

            $stored = $current->auditSnapshot();
            $changed = array_values(array_filter(
                Payment::AUDITED,
                fn (string $field): bool => $stored[$field] !== $attributes[$field],
            ));

            if ($changed === []) {
                return $current;
            }

            $current->update(Arr::only($attributes, $changed));

            $this->log(
                $invoice,
                $current,
                PaymentActivityEvent::EDITED,
                before: Arr::only($stored, $changed),
                after: Arr::only($attributes, $changed),
            );

            // A void invoice stays void; its amount_paid still follows its payments.
            $this->updateInvoicePaymentStatus($invoice);

            return $current;
        });
    }

    public function deletePayment(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $current = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $invoice = $this->invoiceOf($current);

            $snapshot = $current->auditSnapshot();
            $current->delete();

            $this->log($invoice, $current, PaymentActivityEvent::DELETED, before: $snapshot);

            $this->updateInvoicePaymentStatus($invoice);
        });
    }

    public function updateInvoicePaymentStatus(Invoice $invoice): void
    {
        $invoice->recalculatePaymentStatus();
    }

    /**
     * Refuse a payment on a document that cannot take one, saying why.
     *
     * @throws InvalidArgumentException
     */
    public function assertPayable(Invoice $invoice): void
    {
        if ($invoice->acceptsPayments()) {
            return;
        }

        throw new InvalidArgumentException($invoice->isEstimate()
            ? 'Payments can only be recorded on invoices, not estimates.'
            : "Cannot record payment on a {$invoice->status->label()} invoice.");
    }

    /**
     * Refuse an amount received that the payment cannot carry, saying why.
     * Nothing to check when it is null, which is how it is left unrecorded.
     *
     * It is the amount the bank credited for the cash, so it needs an invoice
     * in a currency other than the organization's (in its own, nothing is
     * converted and there is nothing to record), cash to have been credited
     * for (a payment of TDS alone has none; the customer pays that to the
     * government), and a positive sum no larger than Payment::MAX_RECEIVED_AMOUNT.
     * TDS itself is never part of it.
     *
     * @throws InvalidArgumentException
     */
    public function assertReceivedAmount(Invoice $invoice, int $amount, ?int $receivedAmount): void
    {
        if ($receivedAmount === null) {
            return;
        }

        $currency = $invoice->organization?->currency?->value;

        if (! $invoice->isForeignCurrency()) {
            throw new InvalidArgumentException(__('forms.validation.received_amount_same_currency'));
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException(__('forms.validation.received_amount_needs_cash', ['currency' => $currency]));
        }

        if ($receivedAmount <= 0) {
            throw new InvalidArgumentException(__('forms.validation.received_amount_positive', ['currency' => $currency]));
        }

        if ($receivedAmount > Payment::MAX_RECEIVED_AMOUNT) {
            throw new InvalidArgumentException(__('forms.validation.received_amount_too_large', ['currency' => $currency]));
        }
    }

    /**
     * Refuse an edit on a document that never takes payments.
     *
     * A void invoice is deliberately not refused, though it takes no new
     * payment: deleting one stays open there as a correction, and so does
     * editing, which is the gentler fix for a mistyped amount. The invoice
     * stays void and its amount_paid follows its payments either way.
     *
     * @throws InvalidArgumentException
     */
    public function assertEditable(Invoice $invoice): void
    {
        if ($invoice->isEstimate()) {
            throw new InvalidArgumentException(__('messages.payment_activity.estimate_not_editable'));
        }
    }

    /**
     * The payment's columns from what a caller sends, the same way for a new
     * payment and an edited one: whole numbers, `Y-m-d` for the date, empty
     * text as null, and a TDS section only where there is TDS to name it for.
     *
     * @param  array<string, mixed>  $data
     * @return array{amount: int, tds_amount: int, tds_section: ?string, received_amount: ?int, payment_date: string, payment_method: ?string, reference: ?string, notes: ?string}
     */
    private function attributesFrom(array $data): array
    {
        $tdsAmount = (int) ($data['tds_amount'] ?? 0);

        return [
            'amount' => (int) $data['amount'],
            'tds_amount' => $tdsAmount,
            'tds_section' => $tdsAmount > 0 ? $this->textOrNull($data['tds_section'] ?? null) : null,
            'received_amount' => isset($data['received_amount']) ? (int) $data['received_amount'] : null,
            'payment_date' => Carbon::parse($data['payment_date'])->toDateString(),
            'payment_method' => $this->textOrNull($data['payment_method'] ?? null),
            'reference' => $this->textOrNull($data['reference'] ?? null),
            'notes' => $this->textOrNull($data['notes'] ?? null),
        ];
    }

    private function textOrNull(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * The invoice a payment belongs to, whoever is signed in. Whether they may
     * touch it was settled by the caller; the organization scope would only
     * make a payment unreachable from a session on another organization.
     */
    private function invoiceOf(Payment $payment): Invoice
    {
        return $payment->invoice()->withoutGlobalScope(OrganizationScope::class)->firstOrFail();
    }

    /**
     * Add the entry for a change to the trail, in the caller's transaction.
     *
     * The actor is whoever is signed in when it is called, read here rather
     * than held, so nothing of one request is left for the next on a
     * long-running worker. Nobody signed in (a seeder, a queued job) is a null
     * user, shown as "System".
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Invoice $invoice, Payment $payment, PaymentActivityEvent $event, ?array $before = null, ?array $after = null): void
    {
        $actor = auth()->user();

        PaymentActivity::create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'payment_id' => $payment->id,
            'user_id' => $actor?->getAuthIdentifier(),
            'user_name' => $actor?->name,
            'event' => $event,
            'currency' => $payment->currency,
            'old_values' => $before,
            'new_values' => $after,
        ]);
    }

    /**
     * A payment can be TDS alone, recorded when the certificate arrives after
     * the cash, so only the two together must be positive.
     */
    private function validateAmount(int $amount, int $tdsAmount): void
    {
        if ($amount < 0 || $tdsAmount < 0 || $amount + $tdsAmount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }
    }
}
