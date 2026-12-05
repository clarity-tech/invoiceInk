<?php

namespace App\Mail\Templates;

use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Support\Str;

/**
 * Resolves template variables from an Invoice model.
 *
 * All values are HTML-escaped to prevent XSS when rendered
 * via {!! !!} in Blade templates.
 */
class TemplateVariableResolver
{
    /**
     * @return array<string, string>
     */
    public static function resolve(Invoice $invoice): array
    {
        $invoice->loadMissing(['customer', 'organization', 'items']);

        $currencyCode = $invoice->currency?->value ?? $invoice->currency ?? 'INR';
        $subtotal = $invoice->items->sum(fn ($item) => $item->getLineTotal());
        $total = $invoice->items->sum(fn ($item) => $item->getLineTotalWithTax());
        $tax = $total - $subtotal;

        $orgEmail = $invoice->organization?->emails?->first()['email'] ?? '';

        return [
            '{{customer_name}}' => e($invoice->customer?->name ?? 'Customer'),
            '{{invoice_number}}' => e($invoice->invoice_number ?? ''),
            '{{amount_due}}' => e((new Money($total, new Currency($currencyCode)))->format()),
            '{{balance_due}}' => e((new Money($invoice->remaining_balance, new Currency($currencyCode)))->format()),
            '{{subtotal}}' => e((new Money($subtotal, new Currency($currencyCode)))->format()),
            '{{tax_amount}}' => e((new Money($tax, new Currency($currencyCode)))->format()),
            '{{currency}}' => e($currencyCode),
            '{{due_date}}' => e($invoice->due_at?->format('M d, Y') ?? ''),
            '{{issue_date}}' => e($invoice->issued_at?->format('M d, Y') ?? ''),
            '{{organization_name}}' => e($invoice->organization?->company_name ?? $invoice->organization?->name ?? ''),
            '{{organization_email}}' => e($orgEmail),
            '{{view_url}}' => e($invoice->shareUrl()),
            // The count the app shows, so an overdue notice never says "0 days".
            // A draft counts as sent, since the email is what sends it.
            '{{days_overdue}}' => (string) ($invoice->asSent()->daysOverdue() ?? 0),
            '{{status}}' => e(ucfirst($invoice->status?->value ?? 'draft')),
        ];
    }

    /**
     * Variables for an email about a customer rather than one document. The
     * document variables resolve to nothing, so a stray one is not sent as-is.
     *
     * @return array<string, string>
     */
    public static function resolveForCustomer(Customer $customer): array
    {
        $customer->loadMissing('organization');
        $organization = $customer->organization;

        return array_merge(
            array_fill_keys(array_keys(DefaultEmailTemplates::availableVariables()), ''),
            [
                '{{customer_name}}' => e($customer->name),
                '{{organization_name}}' => e($organization?->company_name ?? $organization?->name ?? ''),
                '{{organization_email}}' => e($organization?->emails?->first()['email'] ?? ''),
            ],
        );
    }

    /**
     * Replace all {{variables}} in a string with resolved values.
     *
     * Templates write the overdue count followed by its unit, as
     * "{{days_overdue}} days". The built-in overdue template does, and so do
     * the copies organizations saved from it, so an invoice one day late read
     * "1 days". That phrase is written out first, as "1 day" or "N days"; a
     * bare {{days_overdue}} is still just the number.
     */
    public static function render(string $template, array $variables): string
    {
        $days = $variables['{{days_overdue}}'] ?? null;

        if (is_numeric($days)) {
            $template = str_replace('{{days_overdue}} days', $days.' '.Str::plural('day', (int) $days), $template);
        }

        return str_replace(array_keys($variables), array_values($variables), $template);
    }
}
