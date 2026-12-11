<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recording and deleting payments, for InvoiceController and anything else.
 *
 * Which documents take a payment is Invoice::acceptsPayments(); the status a
 * payment leaves behind is Invoice::recalculatePaymentStatus(). This class
 * applies both, so there is one rule rather than one per caller.
 */
class PaymentService
{
    /**
     * `received_amount` is what the bank credited for `amount`, in the
     * ORGANIZATION's currency and in minor units; leave it out when it is not
     * known. It is taken only on an invoice in another currency, see
     * assertReceivedAmount().
     *
     * @param  array{amount: int, tds_amount?: int, tds_section?: string, received_amount?: int|null, payment_date: string, payment_method?: string, reference?: string, notes?: string}  $data
     */
    public function recordPayment(Invoice $invoice, array $data): Payment
    {
        $this->assertPayable($invoice);
        $this->validateAmount($data['amount'], $data['tds_amount'] ?? 0);
        $this->assertReceivedAmount($invoice, $data['amount'], $data['received_amount'] ?? null);

        return DB::transaction(function () use ($invoice, $data) {
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'amount' => $data['amount'],
                'tds_amount' => $data['tds_amount'] ?? 0,
                'tds_section' => ($data['tds_amount'] ?? 0) > 0 ? ($data['tds_section'] ?? null) : null,
                'received_amount' => $data['received_amount'] ?? null,
                'currency' => $invoice->currency,
                'payment_date' => $data['payment_date'],
                'payment_method' => $data['payment_method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->updateInvoicePaymentStatus($invoice);

            return $payment;
        });
    }

    public function deletePayment(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $invoice = $payment->invoice;
            $payment->delete();
            $this->updateInvoicePaymentStatus($invoice->fresh());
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
