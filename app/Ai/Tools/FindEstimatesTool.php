<?php

namespace App\Ai\Tools;

use App\Currency;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailTemplateType;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Tools\Request;

/**
 * Estimates, which every other lookup leaves out: nothing is owed on one. An
 * estimate sent and past its date has expired, as the app's emails call it.
 */
class FindEstimatesTool extends InkyTool
{
    private const STATES = ['awaiting', 'expired', 'accepted', 'draft', 'void', 'any'];

    private const SORTS = ['newest', 'largest', 'expiring'];

    private const MAX_ROWS = 15;

    public function name(): string
    {
        return 'find_estimates';
    }

    public function label(): string
    {
        return 'Looking through estimates';
    }

    public function description(): string
    {
        return 'Finds estimates (quotes) and lists up to '.self::MAX_ROWS.' of them, with how many match and their total value '
            .'per currency. "awaiting" is sent, not yet accepted and still within its date; "expired" is sent, not accepted and '
            .'past its date; "accepted", "draft" and "void" are those statuses; "any" is all but void. Estimates are not money '
            .'owed or received. Whether an estimate was later turned into an invoice is not recorded, so never say either way.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'state' => $schema->string()->enum(self::STATES)->description('Which estimates. Defaults to any.'),
            'customer' => $schema->string()->description('Only this customer, by the name used in this conversation, such as "Customer 2".'),
            'number' => $schema->string()->description('Part of an estimate number.'),
            'issued_from' => $schema->string()->description('Issued on or after this date, YYYY-MM-DD.'),
            'issued_to' => $schema->string()->description('Issued on or before this date, YYYY-MM-DD.'),
            'sort' => $schema->string()->enum(self::SORTS)->description('newest is by issue date; largest is by total; expiring is the earliest date first. Defaults to expiring for awaiting, otherwise newest.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list. Defaults to 10.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $state = (string) $request->string('state');
        $state = in_array($state, self::STATES, true) ? $state : 'any';
        $today = $this->run->today->copy()->startOfDay();
        $customerId = $this->customerId($request);

        $query = Invoice::query()
            ->forOrganization($this->run->organization->id)
            ->estimates()
            ->with([
                'customer',
                // Dates only: recipients and error text can name a person.
                'emailDeliveries' => fn ($deliveries) => $deliveries->getQuery()
                    ->where(fn (Builder $query) => $query
                        ->whereNull('template_type')
                        ->orWhere('template_type', '!=', EmailTemplateType::EstimateThankYou))
                    ->where('status', EmailDeliveryStatus::SENT)
                    ->select(['id', 'invoice_id', 'sent_at']),
            ]);

        match ($state) {
            'awaiting' => $query->where('status', InvoiceStatus::SENT)
                ->where(fn (Builder $q) => $q->whereNull('due_at')->orWhere('due_at', '>=', $today)),
            'expired' => $query->where('status', InvoiceStatus::SENT)->where('due_at', '<', $today),
            'accepted' => $query->where('status', InvoiceStatus::ACCEPTED),
            'draft' => $query->where('status', InvoiceStatus::DRAFT),
            'void' => $query->where('status', InvoiceStatus::VOID),
            default => $query->where('status', '!=', InvoiceStatus::VOID),
        };

        $query
            ->when($customerId, fn (Builder $q) => $q->where('customer_id', $customerId))
            ->when(filled($number = trim((string) $request->string('number'))), fn (Builder $q) => $q->where('invoice_number', 'like', '%'.addcslashes($number, '%_\\').'%'))
            ->when($this->date($request, 'issued_from'), fn (Builder $q, string $date) => $q->whereDate('issued_at', '>=', $date))
            ->when($this->date($request, 'issued_to'), fn (Builder $q, string $date) => $q->whereDate('issued_at', '<=', $date));

        $totals = (clone $query)->toBase()
            ->reorder()
            ->selectRaw('currency, count(*) as documents, coalesce(sum(total), 0) as value')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        $sort = (string) $request->string('sort');
        $sort = in_array($sort, self::SORTS, true) ? $sort : ($state === 'awaiting' ? 'expiring' : 'newest');

        match ($sort) {
            'expiring' => $query->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('id'),
            'largest' => $query->orderByDesc('total')->orderBy('id'),
            default => $query->orderByDesc('issued_at')->orderByDesc('id'),
        };

        $limit = min(self::MAX_ROWS, max(1, $request->integer('limit', 10)));
        $estimates = $query->limit($limit)->get();
        $matching = (int) $totals->sum('documents');

        $expired = fn (Invoice $estimate): bool => $estimate->status === InvoiceStatus::SENT
            && $estimate->due_at !== null && $estimate->due_at->copy()->startOfDay()->lt($today);
        $lastEmailed = fn (Invoice $estimate): ?string => $estimate->emailDeliveries->max('sent_at')?->toDateString();
        $everEmailed = $estimates->contains(fn (Invoice $estimate): bool => $lastEmailed($estimate) !== null);

        if ($estimates->isNotEmpty()) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => $this->title($state),
                'columns' => [
                    ['key' => 'estimate', 'label' => 'Estimate', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'customer', 'label' => 'Customer', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'status', 'label' => 'Status', 'align' => 'left', 'kind' => 'status'],
                    ['key' => 'due', 'label' => 'Due', 'align' => 'left', 'kind' => 'date'],
                    ['key' => 'total', 'label' => 'Total', 'align' => 'right', 'kind' => 'money'],
                    ...($everEmailed ? [['key' => 'emailed', 'label' => 'Emailed', 'align' => 'left', 'kind' => 'date']] : []),
                ],
                'rows' => $estimates->map(fn (Invoice $estimate): array => [
                    'href' => route('invoices.show', $estimate->id, false),
                    'cells' => [
                        'estimate' => $estimate->invoice_number,
                        'customer' => $estimate->customer?->name,
                        'status' => $estimate->status->value,
                        'due' => $estimate->due_at?->toDateString(),
                        'total' => $this->money($estimate->total, $estimate->currency),
                        ...($everEmailed ? ['emailed' => $lastEmailed($estimate)] : []),
                    ],
                ])->all(),
                'note' => $matching > $estimates->count() ? 'Showing '.$estimates->count().' of '.$matching : null,
            ]);
        }

        return [
            'matching' => $matching,
            'showing' => $estimates->count(),
            'value_of_matching' => $totals->map(function (object $row): ?array {
                $currency = Currency::tryFrom((string) $row->currency);

                return $currency ? ['currency' => $currency->value, 'estimates' => (int) $row->documents, ...$this->amount((int) $row->value, $currency)] : null;
            })->filter()->values()->all(),
            'estimates' => $estimates->map(fn (Invoice $estimate): array => [
                'number' => $estimate->invoice_number,
                'customer' => $estimate->customer ? $this->run->masker->aliasFor($estimate->customer) : null,
                'status' => $estimate->status->label(),
                'expired' => $expired($estimate),
                'issued' => $estimate->issued_at?->toDateString(),
                'due' => $estimate->due_at?->toDateString(),
                'total' => $this->amount($estimate->total, $estimate->currency)['display'],
                'last_emailed' => $lastEmailed($estimate),
            ])->all(),
        ];
    }

    private function date(Request $request, string $key): ?string
    {
        $value = trim((string) $request->string($key));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
    }

    private function title(string $state): string
    {
        return match ($state) {
            'awaiting' => 'Estimates awaiting an answer',
            'expired' => 'Expired estimates',
            'accepted' => 'Accepted estimates',
            'draft' => 'Draft estimates',
            'void' => 'Void estimates',
            default => 'Estimates',
        };
    }
}
