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

class FindInvoicesTool extends InkyTool
{
    private const STATES = ['open', 'overdue', 'due_soon', 'paid', 'draft', 'void', 'any'];

    private const SORTS = ['due_date', 'largest', 'newest'];

    private const MAX_ROWS = 15;

    private const REMINDERS = [EmailTemplateType::InvoiceReminder, EmailTemplateType::InvoiceOverdue, EmailTemplateType::CustomerReminder];

    public function name(): string
    {
        return 'find_invoices';
    }

    public function label(): string
    {
        return 'Looking through invoices';
    }

    public function description(): string
    {
        return 'Finds invoices and lists up to '.self::MAX_ROWS.' of them, with how many match in all and what is still owed '
            .'on them per currency. "open" is anything with a balance left, drafts included; "overdue" is open and past its due '
            .'date; "due_soon" is open and due within the coming days; "paid", "draft" and "void" are those statuses; "any" is '
            .'every issued invoice. Estimates are never included. Each invoice says how many payment reminders were emailed for it, '
            .'the date of the last one, and whether the latest attempt failed, so use this to tell whether someone has been reminded. '
            .'Each also says when it was first and last emailed from the app at all; "emailed" narrows to those that were or '
            .'never were. An invoice shared by link or file outside the app shows as never emailed.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'state' => $schema->string()->enum(self::STATES)->description('Which invoices. Defaults to any.'),
            'customer' => $schema->string()->description('Only this customer, by the name used in this conversation, such as "Customer 2".'),
            'emailed' => $schema->string()->enum(['yes', 'no'])->description('Only invoices that were, or were never, emailed from the app.'),
            'number' => $schema->string()->description('Part of an invoice number, such as "26001".'),
            'due_within_days' => $schema->integer()->min(1)->max(90)->description('With state due_soon: how many days ahead. Defaults to 7.'),
            'issued_from' => $schema->string()->description('Issued on or after this date, YYYY-MM-DD.'),
            'issued_to' => $schema->string()->description('Issued on or before this date, YYYY-MM-DD.'),
            'sort' => $schema->string()->enum(self::SORTS)->description('due_date is the soonest or longest overdue first; largest is by invoice total; newest is by issue date. Defaults to due_date for open, overdue and due_soon, otherwise newest.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list. Defaults to 10.'),
        ];
    }

    protected function lookup(Request $request): array
    {
        $state = (string) $request->string('state');
        $state = in_array($state, self::STATES, true) ? $state : 'any';
        $today = $this->run->today->copy()->startOfDay();
        $days = min(90, max(1, $request->integer('due_within_days', 7)));
        $customerId = $this->customerId($request);

        $query = Invoice::query()
            ->forOrganization($this->run->organization->id)
            ->invoices()
            ->with([
                'customer',
                'emailDeliveries' => fn ($deliveries) => $this->aboutTheInvoice($deliveries->getQuery())
                    // No recipients or error text: nothing here may name a person.
                    ->select(['id', 'invoice_id', 'template_type', 'status', 'queued_at', 'sent_at'])
                    ->oldest('queued_at')->oldest('id'),
            ]);

        match ($state) {
            'open' => $query->outstanding(),
            'overdue' => $query->outstanding()->where('due_at', '<', $today),
            'due_soon' => $query->outstanding()->whereBetween('due_at', [$today, $today->copy()->addDays($days)]),
            'paid' => $query->where('status', InvoiceStatus::PAID),
            'draft' => $query->where('status', InvoiceStatus::DRAFT),
            'void' => $query->where('status', InvoiceStatus::VOID),
            default => $query->billed(),
        };

        $emailed = (string) $request->string('emailed');
        $sentByApp = fn (Builder $deliveries) => $this->aboutTheInvoice($deliveries)->where('status', EmailDeliveryStatus::SENT);

        $query
            ->when($emailed === 'yes', fn (Builder $q) => $q->whereHas('emailDeliveries', $sentByApp))
            ->when($emailed === 'no', fn (Builder $q) => $q->whereDoesntHave('emailDeliveries', $sentByApp))
            ->when($customerId, fn (Builder $q) => $q->where('customer_id', $customerId))
            ->when(filled($number = trim((string) $request->string('number'))), fn (Builder $q) => $q->where('invoice_number', 'like', '%'.addcslashes($number, '%_\\').'%'))
            ->when($this->date($request, 'issued_from'), fn (Builder $q, string $date) => $q->whereDate('issued_at', '>=', $date))
            ->when($this->date($request, 'issued_to'), fn (Builder $q, string $date) => $q->whereDate('issued_at', '<=', $date));

        // What is owed on all of them, not only the rows listed. The balance
        // sits in a CASE so a payment larger than the total reads as nothing owed.
        $totals = (clone $query)->toBase()
            ->reorder()
            ->selectRaw('currency, count(*) as documents, coalesce(sum(case when amount_paid < total then total - amount_paid else 0 end), 0) as balance')
            ->groupBy('currency')
            ->get();

        $sort = (string) $request->string('sort');
        $sort = in_array($sort, self::SORTS, true)
            ? $sort
            : (in_array($state, ['open', 'overdue', 'due_soon'], true) ? 'due_date' : 'newest');

        match ($sort) {
            'due_date' => $query->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('id'),
            'largest' => $query->orderByDesc('total')->orderBy('id'),
            default => $query->orderByDesc('issued_at')->orderByDesc('id'),
        };

        $limit = min(self::MAX_ROWS, max(1, $request->integer('limit', 10)));
        $invoices = $query->limit($limit)->get();

        $rows = $invoices->map(function (Invoice $invoice) use ($today): array {
            $balance = $invoice->remaining_balance;
            $owing = $balance > 0 && ! in_array($invoice->status, [InvoiceStatus::PAID, InvoiceStatus::VOID], true);
            $daysOverdue = $owing && $invoice->due_at && $invoice->due_at->copy()->startOfDay()->lt($today)
                ? (int) $today->diffInDays($invoice->due_at->copy()->startOfDay(), true)
                : null;

            $emails = $invoice->emailDeliveries->where('status', EmailDeliveryStatus::SENT);
            $reminders = $invoice->emailDeliveries->whereIn('template_type', self::REMINDERS);
            $sent = $reminders->where('status', EmailDeliveryStatus::SENT);

            return [
                'invoice' => $invoice,
                'balance' => $balance,
                'days_overdue' => $daysOverdue,
                'reminders_sent' => $sent->count(),
                'last_reminder' => $sent->max('sent_at')?->toDateString(),
                'last_reminder_failed' => $reminders->last()?->status === EmailDeliveryStatus::FAILED,
                'first_emailed' => $emails->min('sent_at')?->toDateString(),
                'last_emailed' => $emails->max('sent_at')?->toDateString(),
                'last_email_failed' => $invoice->emailDeliveries->last()?->status === EmailDeliveryStatus::FAILED,
            ];
        });

        $everEmailed = $rows->contains(fn (array $row): bool => $row['last_emailed'] !== null);
        $reminded = $rows->contains(fn (array $row): bool => $row['last_reminder'] !== null);

        if ($rows->isNotEmpty()) {
            $this->run->figures->add([
                'kind' => 'table',
                'title' => $this->title($state),
                'columns' => [
                    ['key' => 'invoice', 'label' => 'Invoice', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'customer', 'label' => 'Customer', 'align' => 'left', 'kind' => 'text'],
                    ['key' => 'status', 'label' => 'Status', 'align' => 'left', 'kind' => 'status'],
                    ['key' => 'due', 'label' => 'Due', 'align' => 'left', 'kind' => 'date'],
                    ['key' => 'total', 'label' => 'Total', 'align' => 'right', 'kind' => 'money'],
                    ['key' => 'balance', 'label' => 'Owed', 'align' => 'right', 'kind' => 'money'],
                    ...($everEmailed ? [['key' => 'emailed', 'label' => 'Emailed', 'align' => 'left', 'kind' => 'date']] : []),
                    ...($reminded ? [['key' => 'reminded', 'label' => 'Reminded', 'align' => 'left', 'kind' => 'date']] : []),
                ],
                'rows' => $rows->map(fn (array $row): array => [
                    'href' => route('invoices.show', $row['invoice']->id, false),
                    'cells' => [
                        'invoice' => $row['invoice']->invoice_number,
                        'customer' => $row['invoice']->customer?->name,
                        'status' => $row['invoice']->status->value,
                        'due' => $row['invoice']->due_at?->toDateString(),
                        'total' => $this->money($row['invoice']->total, $row['invoice']->currency),
                        'balance' => $this->money($row['balance'], $row['invoice']->currency),
                        ...($everEmailed ? ['emailed' => $row['last_emailed']] : []),
                        ...($reminded ? ['reminded' => $row['last_reminder']] : []),
                    ],
                ])->all(),
                'note' => $totals->sum('documents') > $invoices->count()
                    ? 'Showing '.$invoices->count().' of '.$totals->sum('documents')
                    : null,
            ]);
        }

        return [
            'matching' => (int) $totals->sum('documents'),
            'showing' => $invoices->count(),
            'owed_on_matching' => $totals->map(function ($row): ?array {
                $currency = Currency::tryFrom((string) $row->currency);

                return $currency ? ['currency' => $currency->value, 'invoices' => (int) $row->documents, ...$this->amount((int) $row->balance, $currency)] : null;
            })->filter()->values()->all(),
            'invoices' => $rows->map(fn (array $row): array => [
                'number' => $row['invoice']->invoice_number,
                'customer' => $row['invoice']->customer ? $this->run->masker->aliasFor($row['invoice']->customer) : null,
                'status' => $row['invoice']->status->label(),
                'issued' => $row['invoice']->issued_at?->toDateString(),
                'due' => $row['invoice']->due_at?->toDateString(),
                'days_overdue' => $row['days_overdue'],
                'total' => $this->amount($row['invoice']->total, $row['invoice']->currency)['display'],
                'owed' => $this->amount($row['balance'], $row['invoice']->currency)['display'],
                'reminders_sent' => $row['reminders_sent'],
                'last_reminder' => $row['last_reminder'],
                'last_reminder_failed' => $row['last_reminder_failed'],
                'first_emailed' => $row['first_emailed'],
                'last_emailed' => $row['last_emailed'],
                'last_email_failed' => $row['last_email_failed'],
            ])->all(),
        ];
    }

    /**
     * Emails that carried the invoice or chased it, not the thank-you for a
     * payment. A send from before the template was recorded has none, and
     * counts.
     */
    private function aboutTheInvoice(Builder $deliveries): Builder
    {
        return $deliveries->where(fn (Builder $query) => $query
            ->whereNull('template_type')
            ->orWhere('template_type', '!=', EmailTemplateType::InvoiceThankYou));
    }

    private function date(Request $request, string $key): ?string
    {
        $value = trim((string) $request->string($key));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
    }

    private function title(string $state): string
    {
        return match ($state) {
            'open' => 'Open invoices',
            'overdue' => 'Overdue invoices',
            'due_soon' => 'Due soon',
            'paid' => 'Paid invoices',
            'draft' => 'Drafts',
            'void' => 'Void invoices',
            default => 'Invoices',
        };
    }
}
