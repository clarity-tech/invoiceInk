<?php

namespace App\Support;

use App\Enums\FinancialYearType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The invoice list's filter bar: customer, issue-date period, currency and
 * the outstanding, overdue and paid-this-month toggles, read from the query
 * string.
 *
 * Every value is checked against what this organization can actually show,
 * and anything else is dropped rather than rejected, the way the status
 * filter already treats a status the tab does not offer. An old or edited
 * link then lists more than it asked for instead of failing, and the bar
 * never shows a choice the list is not applying.
 */
final class InvoiceListFilters
{
    public const PERIODS = ['this_month', 'last_month', 'this_fy_quarter', 'this_fy', 'custom'];

    /**
     * @param  Collection<int, array{id: int, name: string, archived: bool}>  $customerOptions
     * @param  list<string>  $currencyOptions
     */
    private function __construct(
        private readonly Organization $organization,
        private readonly Collection $customerOptions,
        private readonly array $currencyOptions,
        public readonly ?int $customer,
        public readonly ?string $period,
        public readonly ?CarbonImmutable $from,
        public readonly ?CarbonImmutable $to,
        public readonly ?string $currency,
        public readonly bool $overdue,
        public readonly bool $outstanding,
        public readonly ?string $paid,
    ) {}

    public static function fromRequest(Request $request, Organization $organization): self
    {
        $customerOptions = self::customerOptionsFor($organization);
        $currencyOptions = self::currencyOptionsFor($organization);

        $customer = filter_var($request->query('customer'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $customer = $customer !== false && $customerOptions->contains('id', $customer) ? $customer : null;

        $currency = strtoupper((string) self::queryString($request, 'currency'));
        $currency = in_array($currency, $currencyOptions, true) ? $currency : null;

        $period = self::queryString($request, 'period');
        $period = in_array($period, self::PERIODS, true) ? $period : null;

        [$from, $to] = [null, null];

        if ($period === 'custom') {
            $from = self::parseDate(self::queryString($request, 'from'));
            $to = self::parseDate(self::queryString($request, 'to'));

            // Typed the wrong way round, the range still means the days
            // between the two dates, so it is read that way.
            if ($from && $to && $from->gt($to)) {
                [$from, $to] = [$to, $from];
            }

            // With no usable date yet, "custom" stays chosen and filters
            // nothing: it is the state the bar is in between picking
            // "Custom dates" and entering the first date.
        }

        return new self(
            $organization,
            $customerOptions,
            $currencyOptions,
            $customer,
            $period,
            $from,
            $to,
            $currency,
            $request->boolean('overdue'),
            $request->boolean('outstanding'),
            // One value for now; the summary strip links to it.
            self::queryString($request, 'paid') === 'this_month' ? 'this_month' : null,
        );
    }

    /** @param  Builder<Invoice>  $query */
    public function apply(Builder $query): void
    {
        if ($this->customer !== null) {
            $query->where('customer_id', $this->customer);
        }

        if ($this->currency !== null) {
            $query->where('currency', $this->currency);
        }

        // On the issue date, the date the list shows first. A draft that has
        // none yet falls outside every period.
        if ($range = $this->dateRange()) {
            [$start, $end] = $range;

            if ($start) {
                $query->where('issued_at', '>=', $start);
            }

            if ($end) {
                $query->where('issued_at', '<', $end->addDay());
            }
        }

        // The model's own rule, so the toggle lists exactly what each row
        // labels overdue: due before today, and neither paid nor void.
        if ($this->overdue) {
            $query->overdue();
        }

        // The same rules InvoiceListSummary totals, so a figure and the list
        // its link opens are always the same documents.
        if ($this->outstanding) {
            $query->outstanding();
        }

        if ($this->paid === 'this_month') {
            [$start, $end] = InvoiceListSummary::thisMonth();

            $query->paidBetween($start, $end);
        }
    }

    /**
     * The first and last day of the chosen period, either end open on a
     * custom range given only one date. Null when no period is chosen.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}|null
     */
    public function dateRange(): ?array
    {
        $today = CarbonImmutable::today();

        return match ($this->period) {
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()->startOfDay()],
            'last_month' => [
                $today->subMonthNoOverflow()->startOfMonth(),
                $today->subMonthNoOverflow()->endOfMonth()->startOfDay(),
            ],
            'this_fy_quarter' => $this->financialQuarter($today),
            'this_fy' => $this->financialYear($today),
            'custom' => [$this->from, $this->to],
            default => null,
        };
    }

    /**
     * What the page needs to echo the bar back: the values applied, never the
     * raw query string.
     *
     * @return array{customer: ?int, period: ?string, from: ?string, to: ?string, currency: ?string, overdue: bool, outstanding: bool, paid: ?string}
     */
    public function toArray(): array
    {
        return [
            'customer' => $this->customer,
            'period' => $this->period,
            'from' => $this->from?->toDateString(),
            'to' => $this->to?->toDateString(),
            'currency' => $this->currency,
            'overdue' => $this->overdue,
            'outstanding' => $this->outstanding,
            'paid' => $this->paid,
        ];
    }

    /**
     * The choices the bar offers. Periods are labelled with the months they
     * cover, because "this quarter" means a different three months under an
     * April-March year than under a calendar one.
     *
     * @return array{customers: list<array{id: int, name: string, archived: bool}>, periods: list<array{value: string, label: string}>, currencies: list<string>}
     */
    public function options(): array
    {
        $today = CarbonImmutable::today();
        [$quarterStart, $quarterEnd] = $this->financialQuarter($today);
        [$yearStart, $yearEnd] = $this->financialYear($today);

        $quarterNumber = intdiv(($quarterStart->year - $yearStart->year) * 12 + $quarterStart->month - $yearStart->month, 3) + 1;
        $yearLabel = $yearStart->year === $yearEnd->year
            ? (string) $yearStart->year
            : $yearStart->year.'-'.$yearEnd->format('y');

        return [
            'customers' => $this->customerOptions->values()->all(),
            'periods' => [
                ['value' => 'this_month', 'label' => 'This month'],
                ['value' => 'last_month', 'label' => 'Last month'],
                [
                    'value' => 'this_fy_quarter',
                    'label' => "This quarter (Q{$quarterNumber}, {$quarterStart->format('M')}–{$quarterEnd->format('M')})",
                ],
                ['value' => 'this_fy', 'label' => "This financial year ({$yearLabel})"],
                ['value' => 'custom', 'label' => 'Custom dates'],
            ],
            'currencies' => $this->currencyOptions,
        ];
    }

    /**
     * The financial year today falls in, worked out from today alone.
     *
     * FinancialYearType::getFinancialYearStartDate() is not used: it compares
     * the start month with the current month only when given the current
     * year, so any other input lands a year out. Reading the start month and
     * placing today against it has no such case.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function financialYear(CarbonImmutable $today): array
    {
        $type = $this->organization->financial_year_type ?? FinancialYearType::APRIL_MARCH;
        $startMonth = $type->getStartMonth();
        $startYear = $today->month >= $startMonth ? $today->year : $today->year - 1;

        $start = CarbonImmutable::create($startYear, $startMonth, 1);

        return [$start, $start->addYear()->subDay()];
    }

    /**
     * The quarter of the financial year today falls in: Q1 is the first three
     * months of the organization's year, not January to March.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function financialQuarter(CarbonImmutable $today): array
    {
        [$yearStart] = $this->financialYear($today);

        $monthsIn = ($today->year - $yearStart->year) * 12 + $today->month - $yearStart->month;
        $start = $yearStart->addMonths(intdiv($monthsIn, 3) * 3);

        return [$start, $start->addMonths(3)->subDay()];
    }

    /**
     * Customers with at least one document here, archived ones included: the
     * list still shows their documents, so it has to be able to filter them.
     * A customer with no documents would only ever filter to an empty list.
     *
     * @return Collection<int, array{id: int, name: string, archived: bool}>
     */
    private static function customerOptionsFor(Organization $organization): Collection
    {
        return Customer::withTrashed()
            ->forOrganization($organization->id)
            ->whereIn('id', Invoice::query()->forOrganization($organization->id)->select('customer_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'deleted_at'])
            ->map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'archived' => $customer->trashed(),
            ]);
    }

    /**
     * The currencies this organization has documents in. The page offers the
     * filter only when there is more than one.
     *
     * @return list<string>
     */
    private static function currencyOptionsFor(Organization $organization): array
    {
        return Invoice::query()
            ->forOrganization($organization->id)
            ->toBase()
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency')
            ->all();
    }

    /**
     * A query parameter as a string, or null. `?period[]=x` arrives as an
     * array, and casting that to a string is an error, not a filter.
     */
    private static function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }

    private static function parseDate(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        // createFromFormat rolls 2026-02-30 over into March; a date that does
        // not survive the round trip was not a real one.
        return $date && $date->toDateString() === $value ? $date : null;
    }
}
