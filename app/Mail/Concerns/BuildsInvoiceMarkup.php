<?php

namespace App\Mail\Concerns;

use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use Illuminate\Support\Collection;

/**
 * Gmail's Invoice markup (schema.org JSON-LD), emitted into the head by
 * emails.layouts.branded. Gmail shows it only for senders registered with
 * Google: https://developers.google.com/workspace/gmail/markup/reference/invoice
 */
trait BuildsInvoiceMarkup
{
    /**
     * Estimates owe nothing and void invoices are cancelled: neither gets markup.
     */
    protected function hasInvoiceMarkup(Invoice $invoice): bool
    {
        return $invoice->isInvoice() && $invoice->status !== InvoiceStatus::VOID;
    }

    /**
     * Null for estimates and void invoices, which owe nothing.
     *
     * @return array<string, mixed>|null
     */
    protected function invoiceMarkup(Invoice $invoice, ?string $viewUrl): ?array
    {
        if (! $this->hasInvoiceMarkup($invoice)) {
            return null;
        }

        // The balance, as the email body and the reminder table show it.
        $amountDue = $this->priceSpecification($invoice->remaining_balance, $invoice->currency->value);

        return array_filter([
            '@context' => 'http://schema.org',
            '@type' => 'Invoice',
            'accountId' => $invoice->invoice_number,
            ...$this->partiesMarkup($invoice),
            'paymentDue' => $invoice->due_at?->toIso8601String(),
            'paymentStatus' => match (true) {
                $invoice->status === InvoiceStatus::PAID => 'PaymentComplete',
                // The email sends a draft, so it is read as sent; see asSent().
                $invoice->asSent()->isOverdue() => 'PaymentPastDue',
                default => 'PaymentDue',
            },
            'totalPaymentDue' => $amountDue,
            'minimumPaymentDue' => $amountDue,
            'referencesOrder' => $invoice->order_number ? [
                '@type' => 'Order',
                'orderNumber' => $invoice->order_number,
            ] : null,
            'url' => $viewUrl,
            'potentialAction' => $viewUrl ? [
                '@type' => 'ViewAction',
                'url' => $viewUrl,
                'name' => __('messages.email.view_invoice_action'),
            ] : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * One Invoice standing for several invoices that share a currency, for an
     * email that asks for them together. Gmail's reference says one or more
     * Orders may be combined into a single Invoice, and every example carries
     * one Invoice per email, so the total due is the sum of the balances rather
     * than a list of separate Invoices. Amounts in different currencies are
     * never added: the caller passes one currency's invoices at a time, as the
     * body's totals are built.
     *
     * There is no single page to link to, so it carries no View action.
     *
     * @param  Collection<int, Invoice>  $invoices  at least one, all in one currency, already filtered through hasInvoiceMarkup()
     * @return array<string, mixed>
     */
    protected function combinedInvoiceMarkup(Collection $invoices): array
    {
        $first = $invoices->first();
        $amountDue = $this->priceSpecification($invoices->sum('remaining_balance'), $first->currency->value);

        return array_filter([
            '@context' => 'http://schema.org',
            '@type' => 'Invoice',
            'accountId' => $invoices->pluck('invoice_number')->implode(', '),
            ...$this->partiesMarkup($first),
            // The first of these invoices to fall due.
            'paymentDue' => $invoices->pluck('due_at')->filter()->min()?->toIso8601String(),
            'paymentStatus' => $invoices->contains(fn (Invoice $invoice): bool => $invoice->isOverdue())
                ? 'PaymentPastDue'
                : 'PaymentDue',
            'totalPaymentDue' => $amountDue,
            'minimumPaymentDue' => $amountDue,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{provider: array<string, string|null>|null, customer: array<string, string>|null}
     */
    private function partiesMarkup(Invoice $invoice): array
    {
        $organization = $invoice->organization;

        return [
            'provider' => $organization ? [
                '@type' => 'Organization',
                'name' => $organization->company_name ?? $organization->name,
            ] : null,
            'customer' => $invoice->customer ? [
                '@type' => 'Organization',
                'name' => $invoice->customer->name,
            ] : null,
        ];
    }

    /**
     * @return array{'@type': string, price: string, priceCurrency: string}
     */
    private function priceSpecification(int $minorUnits, string $currency): array
    {
        $money = new Money($minorUnits, new Currency($currency));

        return [
            '@type' => 'PriceSpecification',
            'price' => number_format($money->getValue(), $money->getCurrency()->getPrecision(), '.', ''),
            'priceCurrency' => $currency,
        ];
    }
}
