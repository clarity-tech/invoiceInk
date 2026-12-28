<?php

namespace App\ValueObjects;

use App\Enums\Country;
use App\Enums\IndianState;
use App\Models\Customer;
use App\Models\Location;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Everything outside a recurring profile that decides an invoice's tax,
 * currency or number, as it stood when the profile was saved.
 *
 * An invoice reads the customer's and organization's details live when it is
 * issued. If any of these moved since the profile was saved, the invoice would
 * silently come out with a different GST split, currency or series than the
 * owner agreed to, so the cycle goes to review instead, showing before and
 * after.
 *
 * The catalog rates are the item GST rates that were in the country's tax
 * catalog at save. One that has since left the catalog sends auto-send cycles
 * to review; rates the owner typed in deliberately are not tracked.
 *
 * @implements Arrayable<string, mixed>
 */
readonly class RecurringTaxContext implements Arrayable, JsonSerializable
{
    /**
     * The fields compared by {@see diff()}, in the order a reviewer reads them.
     */
    public const COMPARED = [
        'supplier_gstin_state',
        'customer_gst_treatment',
        'currency',
        'billing_country',
        'billing_state',
        'billing_gstin_state',
        'place_of_supply',
        'series_id',
    ];

    /**
     * @param  list<int>  $catalogRates
     */
    public function __construct(
        public ?string $supplierGstinState,
        public ?string $customerGstTreatment,
        public ?string $currency,
        public ?string $billingCountry,
        public ?string $billingState,
        public ?string $billingGstinState,
        public ?string $placeOfSupply,
        public ?int $seriesId,
        public array $catalogRates = [],
    ) {}

    /**
     * Read the context from the records an invoice would be issued from.
     *
     * @param  list<int>  $itemRates  the GST rates of the profile's items, in basis points
     */
    public static function capture(
        Location $organizationLocation,
        Customer $customer,
        Location $billingLocation,
        ?int $seriesId,
        array $itemRates,
        ?Country $country,
    ): self {
        return new self(
            supplierGstinState: self::gstinState($organizationLocation),
            customerGstTreatment: $customer->gst_treatment?->value,
            currency: $customer->currency?->value,
            billingCountry: $billingLocation->country,
            billingState: $billingLocation->state,
            billingGstinState: self::gstinState($billingLocation),
            placeOfSupply: $customer->place_of_supply,
            seriesId: $seriesId,
            catalogRates: self::ratesInCatalog($itemRates, $country),
        );
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null) {
            return null;
        }

        return new self(
            supplierGstinState: $data['supplier_gstin_state'] ?? null,
            customerGstTreatment: $data['customer_gst_treatment'] ?? null,
            currency: $data['currency'] ?? null,
            billingCountry: $data['billing_country'] ?? null,
            billingState: $data['billing_state'] ?? null,
            billingGstinState: $data['billing_gstin_state'] ?? null,
            placeOfSupply: $data['place_of_supply'] ?? null,
            seriesId: isset($data['series_id']) ? (int) $data['series_id'] : null,
            catalogRates: array_map('intval', $data['catalog_rates'] ?? []),
        );
    }

    /**
     * What differs between this (the saved context) and $current, field by
     * field. Empty when nothing that matters moved.
     *
     * @return array<string, array{before: string|int|null, after: string|int|null}>
     */
    public function diff(self $current): array
    {
        $before = $this->toArray();
        $after = $current->toArray();
        $changes = [];

        foreach (self::COMPARED as $field) {
            if ($before[$field] !== $after[$field]) {
                $changes[$field] = ['before' => $before[$field], 'after' => $after[$field]];
            }
        }

        return $changes;
    }

    /**
     * The catalog rates saved with the profile that the country's catalog no
     * longer offers.
     *
     * @return list<int>
     */
    public function ratesNoLongerInCatalog(?Country $country): array
    {
        $catalog = self::catalog($country);

        return array_values(array_diff($this->catalogRates, $catalog));
    }

    /**
     * @return array{supplier_gstin_state: string|null, customer_gst_treatment: string|null, currency: string|null, billing_country: string|null, billing_state: string|null, billing_gstin_state: string|null, place_of_supply: string|null, series_id: int|null, catalog_rates: list<int>}
     */
    public function toArray(): array
    {
        return [
            'supplier_gstin_state' => $this->supplierGstinState,
            'customer_gst_treatment' => $this->customerGstTreatment,
            'currency' => $this->currency,
            'billing_country' => $this->billingCountry,
            'billing_state' => $this->billingState,
            'billing_gstin_state' => $this->billingGstinState,
            'place_of_supply' => $this->placeOfSupply,
            'series_id' => $this->seriesId,
            'catalog_rates' => $this->catalogRates,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * The GST state code in a location's GSTIN. The supplier's decides, with
     * the place of supply, CGST/SGST against IGST (null: no split at all).
     * The customer's stands in for the place of supply when an invoice has
     * none, so a changed customer GSTIN can flip the split too.
     */
    private static function gstinState(Location $location): ?string
    {
        if (! $location->isIndian() || strlen((string) $location->tax_id) < 2) {
            return null;
        }

        return IndianState::tryFrom(substr((string) $location->tax_id, 0, 2))?->value;
    }

    /**
     * @param  list<int>  $itemRates
     * @return list<int>
     */
    private static function ratesInCatalog(array $itemRates, ?Country $country): array
    {
        $rates = array_values(array_unique(array_intersect(array_map('intval', $itemRates), self::catalog($country))));
        sort($rates);

        return $rates;
    }

    /**
     * @return list<int>
     */
    private static function catalog(?Country $country): array
    {
        if ($country === null) {
            return [];
        }

        return array_values(array_unique(array_column($country->taxOptions(), 'rate')));
    }
}
