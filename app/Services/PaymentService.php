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
     * @param  array{amount: int, tds_amount?: int, tds_section?: string, payment_date: string, payment_method?: string, reference?: string, notes?: string}  $data
     */
    public function recordPayment(Invoice $invoice, array $data): Payment
    {
        $this->assertPayable($invoice);
        $this->validateAmount($data['amount'], $data['tds_amount'] ?? 0);

        return DB::transaction(function () use ($invoice, $data) {
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'amount' => $data['amount'],
                'tds_amount' => $data['tds_amount'] ?? 0,
                'tds_section' => ($data['tds_amount'] ?? 0) > 0 ? ($data['tds_section'] ?? null) : null,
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
