<?php

namespace App\Ai\Tools;

use App\Currency;
use App\Services\OutstandingAging;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class OutstandingAgingTool extends InkyTool
{
    private const SHORT = [
        'not_yet_due' => 'Not due',
        'overdue_1_30' => '1-30',
        'overdue_31_60' => '31-60',
        'overdue_61_90' => '61-90',
        'overdue_90_plus' => '90+',
    ];

    public function name(): string
    {
        return 'outstanding_aging';
    }

    public function label(): string
    {
        return 'Checking what is owed';
    }

    public function description(): string
    {
        return 'What is still owed, by how overdue it is (not yet due, 1-30, 31-60, 61-90 and over 90 days), as of today. '
            .'One total per currency, because currencies cannot be added together. Covers every open invoice, drafts included. '
            .'Optionally for one customer.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->string()->description('A customer by the name used in this conversation, such as "Customer 2". Leave out for everyone.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $customerId = $this->customerId($request);
        $report = (new OutstandingAging)->report($this->run->organization, null, $customerId, $this->run->today);
        $who = $customerId === null ? null : $this->run->masker->unmask($this->run->masker->aliasForId($customerId));

        $currencies = [];

        foreach ($report['by_currency'] as $row) {
            $currency = Currency::tryFrom($row['currency']);

            if ($currency === null) {
                continue;
            }

            $buckets = array_map(fn (array $bucket): array => [
                'label' => $bucket['label'],
                'invoice_count' => $bucket['invoice_count'],
                ...$this->amount($bucket['balance_cents'], $currency),
            ], $row['buckets']);

            $this->run->figures->add([
                'kind' => 'bars',
                'title' => ($who === null ? 'Owed' : "Owed by {$who}").' in '.$currency->value.', by how overdue',
                'currency' => $currency->value,
                'series' => [['key' => 'owed', 'label' => 'Owed']],
                'points' => array_map(fn (array $bucket): array => [
                    'label' => $bucket['label'],
                    'short' => self::SHORT[$bucket['key']] ?? $bucket['label'],
                    'values' => ['owed' => $bucket['balance_cents']],
                ], $row['buckets']),
                'note' => 'Days past the due date',
            ]);

            $currencies[] = [
                'currency' => $currency->value,
                'open_invoices' => $row['invoice_count'],
                'total_owed' => $this->amount($row['total_outstanding_cents'], $currency),
                'oldest_due_date' => $row['oldest_due_date'],
                'buckets' => $buckets,
            ];
        }

        return [
            'as_of' => $report['as_of'],
            'open_invoices' => $report['open_invoice_count'],
            'by_currency' => $currencies,
            'note' => 'Totals are per currency and must not be added across currencies.',
        ];
    }
}
