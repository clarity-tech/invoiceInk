<?php

namespace App\Support;

use App\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Organization;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The "scan to pay" code on an invoice billed in rupees: a UPI link for the
 * balance due, as a QR.
 *
 * It is only ever shown to be scanned, never as a link to tap: a UPI app must
 * not take a person-to-person payment started by a link (NPCI's UPI
 * consolidated circular, September 2026, clause 7.9).
 */
final readonly class UpiQr
{
    private function __construct(
        public string $upiId,
        public string $payee,
        /** In paise. */
        public int $amount,
        public string $note,
    ) {}

    /**
     * Null where there is nothing to pay this way: no UPI ID, an estimate, a
     * currency UPI does not take, or nothing left to pay.
     */
    public static function for(Invoice $invoice, Organization $organization): ?self
    {
        $bank = $organization->bank_details;

        if (blank($bank?->upiId)
            || ! $invoice->isInvoice()
            || $invoice->currency !== Currency::INR
            || in_array($invoice->status, [InvoiceStatus::VOID, InvoiceStatus::PAID], true)
            || $invoice->remaining_balance <= 0
        ) {
            return null;
        }

        return new self(
            upiId: $bank->upiId,
            payee: $bank->accountName ?: ($organization->company_name ?? $organization->name),
            // What the document shows as due, which TDS and payments are
            // already taken off.
            amount: $invoice->remaining_balance,
            note: 'Invoice '.$invoice->invoice_number,
        );
    }

    public function link(): string
    {
        $query = http_build_query([
            'pa' => $this->upiId,
            'pn' => $this->payee,
            'am' => number_format($this->amount / 100, 2, '.', ''),
            'cu' => Currency::INR->value,
            'tn' => $this->note,
        ], '', '&', PHP_QUERY_RFC3986);

        // "@" may stand as it is in a query, and is how a UPI ID is written.
        return 'upi://pay?'.str_replace('%40', '@', $query);
    }

    /** The QR as a data URI, so the same markup works on the page and in the PDF. */
    public function image(): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 4), new SvgImageBackEnd));
        $svg = $writer->writeString($this->link(), Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::M());

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
