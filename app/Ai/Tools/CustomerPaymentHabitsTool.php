<?php

namespace App\Ai\Tools;

use App\Currency;
use App\Models\Invoice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Ai\Tools\Request;

class CustomerPaymentHabitsTool extends InkyTool
{
    /** How many settled invoices the average is taken over. */
    private const HISTORY = 24;

    public function name(): string
    {
        return 'customer_payment_habits';
    }

    public function label(): string
    {
        return 'Checking how they pay';
    }

    public function description(): string
    {
        return 'How one customer has paid so far: for their invoices that were paid in full, how many days after issue and '
            .'after the due date the last payment landed, how often that was on time, plus what they owe now. Use it for '
            .'"does this customer usually pay late" or "when will they probably pay".';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->string()->required()->description('The customer, by the name used in this conversation, such as "Customer 2".'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $customerId = $this->customerId($request) ?? throw new InkyToolError('Say which customer, by name such as "Customer 2".');
        $alias = $this->run->masker->aliasForId($customerId);
        $name = $this->run->masker->unmask($alias);
        $today = $this->run->today->copy()->startOfDay();

        $invoices = Invoice::query()
            ->forOrganization($this->run->organization->id)
            ->invoices()
            ->billed()
            ->where('customer_id', $customerId)
            ->with('payments')
            ->orderByDesc('issued_at')
            ->limit(80)
            ->get();

        $settled = $invoices
            ->filter(fn (Invoice $invoice): bool => $invoice->total > 0 && $invoice->amount_paid >= $invoice->total && $invoice->payments->isNotEmpty())
            ->take(self::HISTORY)
            ->map(function (Invoice $invoice): array {
                $paidOn = $invoice->payments->sortByDesc('payment_date')->first()->payment_date->copy()->startOfDay();

                return [
                    'invoice' => $invoice,
                    'paid_on' => $paidOn,
                    'days_to_pay' => (int) $invoice->issued_at->copy()->startOfDay()->diffInDays($paidOn, false),
                    'days_late' => $invoice->due_at ? (int) $invoice->due_at->copy()->startOfDay()->diffInDays($paidOn, false) : null,
                ];
            })
            ->values();

        $open = $invoices->filter(fn (Invoice $invoice): bool => ! in_array($invoice->status->value, ['paid', 'void'], true) && $invoice->amount_paid < $invoice->total);
        $lastPayment = $invoices->flatMap->payments->sortByDesc('payment_date')->first();

        $owed = $open->groupBy(fn (Invoice $invoice): string => $invoice->currency->value)->map(function (Collection $group, string $code): array {
            $currency = Currency::from($code);

            return [
                'currency' => $code,
                'invoices' => $group->count(),
                'owed' => $this->amount((int) $group->sum(fn (Invoice $invoice): int => $invoice->remaining_balance), $currency),
                'overdue_invoices' => $group->filter(fn (Invoice $invoice): bool => $invoice->due_at && $invoice->due_at->copy()->startOfDay()->lt($this->run->today->copy()->startOfDay()))->count(),
            ];
        })->values();

        if ($settled->isEmpty()) {
            return [
                'customer' => $alias,
                'settled_invoices' => 0,
                'owes_now' => $owed->all(),
                'note' => 'This customer has no invoice paid in full yet, so there is no payment history to read a pattern from.',
            ];
        }

        $withDue = $settled->filter(fn (array $row): bool => $row['days_late'] !== null);
        $onTime = $withDue->filter(fn (array $row): bool => $row['days_late'] <= 0)->count();
        $averageToPay = (int) round($settled->avg('days_to_pay'));
        $averageLate = $withDue->isEmpty() ? null : (int) round($withDue->avg('days_late'));
        $longestLate = $withDue->isEmpty() ? null : max(0, (int) $withDue->max('days_late'));

        $pattern = match (true) {
            $averageLate === null => 'unknown',
            $onTime / max(1, $withDue->count()) >= 0.8 => 'on_time',
            $averageLate >= 3 && $onTime / max(1, $withDue->count()) <= 0.5 => 'pays_late',
            default => 'mixed',
        };

        $this->run->figures->add([
            'kind' => 'stat',
            'title' => "How {$name} pays",
            'stats' => array_values(array_filter([
                ['label' => 'Pays in', 'value' => $averageToPay.' '.str('day')->plural($averageToPay), 'tone' => 'default', 'hint' => 'after issue, on average'],
                $averageLate === null ? null : [
                    'label' => 'Against the due date',
                    'value' => $averageLate === 0 ? 'On the day' : abs($averageLate).' '.str('day')->plural(abs($averageLate)).($averageLate > 0 ? ' late' : ' early'),
                    'tone' => $averageLate > 0 ? 'bad' : 'good',
                    'hint' => 'on average',
                ],
                ['label' => 'On time', 'value' => "{$onTime} of {$withDue->count()}", 'tone' => $pattern === 'on_time' ? 'good' : 'default', 'hint' => 'paid by the due date'],
                ['label' => 'Owes now', 'value' => $owed->isEmpty() ? 'Nothing' : $owed->map(fn (array $row): string => $row['owed']['display'])->implode(' + '), 'tone' => $owed->isEmpty() ? 'good' : 'warn', 'hint' => null],
            ])),
            'note' => $settled->count() === 1 ? 'From their one invoice paid in full.' : 'From the last '.$settled->count().' invoices paid in full.',
        ]);

        $this->run->figures->add([
            'kind' => 'table',
            'title' => 'Recent invoices paid in full',
            'columns' => [
                ['key' => 'invoice', 'label' => 'Invoice', 'align' => 'left', 'kind' => 'text'],
                ['key' => 'due', 'label' => 'Due', 'align' => 'left', 'kind' => 'date'],
                ['key' => 'paid', 'label' => 'Paid', 'align' => 'left', 'kind' => 'date'],
                ['key' => 'late', 'label' => 'Against due date', 'align' => 'right', 'kind' => 'text'],
            ],
            'rows' => $settled->take(5)->map(fn (array $row): array => [
                'href' => route('invoices.show', $row['invoice']->id, false),
                'cells' => [
                    'invoice' => $row['invoice']->invoice_number,
                    'due' => $row['invoice']->due_at?->toDateString(),
                    'paid' => $row['paid_on']->toDateString(),
                    'late' => $row['days_late'] === null ? null : ($row['days_late'] === 0 ? 'On the day' : abs($row['days_late']).' '.($row['days_late'] > 0 ? 'late' : 'early')),
                ],
            ])->all(),
            'note' => null,
        ]);

        return [
            'customer' => $alias,
            'settled_invoices' => $settled->count(),
            'average_days_to_pay_after_issue' => $averageToPay,
            'average_days_after_due_date' => $averageLate,
            'paid_on_or_before_due_date' => $onTime,
            'paid_after_due_date' => $withDue->count() - $onTime,
            'longest_delay_days' => $longestLate,
            'pattern' => $pattern,
            'last_payment' => $lastPayment ? $lastPayment->payment_date->toDateString() : null,
            'owes_now' => $owed->all(),
            'note' => 'Negative days after the due date mean paid early. "pattern" is a rough reading: on_time (80% or more paid by the due date), '
                .'pays_late (half or fewer on time and late by 3 days or more on average), otherwise mixed. Say how many invoices it is based on.',
        ];
    }
}
