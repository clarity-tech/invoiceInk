<?php

namespace App\Services;

use App\Contracts\Services\InvoiceNumberingServiceInterface;
use App\Enums\OccurrenceReason;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceNumberingSeries;
use App\Models\Location;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\Scopes\OrganizationScope;
use App\Support\EmailRecipients;
use App\ValueObjects\BillingPeriod;
use App\ValueObjects\RecurringGuardFailure;
use App\ValueObjects\RecurringTaxContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Decides whether a recurring cycle can be issued as it stands, before any
 * number is minted.
 *
 * Each check stands for one way an unattended invoice comes out wrong: an
 * archived customer or address, an archived organization location (an
 * invoice reads it without withTrashed(), so its GST split would silently
 * vanish), an organization that has not finished setup, a financial-year
 * placeholder without a financial year, a series that cannot number it, tax
 * details that moved since the profile was saved, and for auto-send, an email
 * to an address the customer no longer has or at a GST rate that left the
 * catalog. The first that fails is returned and the cycle waits for review.
 *
 * Every lookup filters by the profile's organization rather than relying on
 * {@see OrganizationScope}, which filters nothing when nobody is signed in.
 */
class RecurringInvoiceGuard
{
    /**
     * What an invoice can hold, so a rendered placeholder never pushes a
     * field past it mid-transaction. Mirrors the invoice form's limits.
     */
    public const TEXT_LIMITS = [
        'subject' => 255,
        'order_number' => 255,
        'notes' => 5000,
        'terms' => 5000,
        'description' => 2000,
    ];

    public function __construct(
        private readonly RecurringPlaceholderRenderer $renderer,
        private readonly InvoiceNumberingServiceInterface $numbering,
    ) {}

    /**
     * The first reason the cycle billing $period cannot be issued, or null.
     *
     * @param  bool  $delivering  whether this issue will email the customer; recipient
     *                            and catalog-rate checks only matter then
     */
    public function inspect(RecurringInvoice $profile, BillingPeriod $period, bool $delivering): ?RecurringGuardFailure
    {
        $organization = Organization::find($profile->organization_id);

        if ($organization === null || $organization->needsSetup()) {
            return new RecurringGuardFailure(OccurrenceReason::OrganizationIncomplete, [
                'archived' => $organization === null,
            ]);
        }

        $organizationLocation = $this->organizationLocation($profile);

        if ($organizationLocation === null || $organizationLocation->trashed()) {
            return new RecurringGuardFailure(OccurrenceReason::OrganizationLocationArchived, [
                'location_id' => $profile->organization_location_id,
            ]);
        }

        $customer = $this->customer($profile);

        if ($customer === null || $customer->trashed()) {
            return new RecurringGuardFailure(OccurrenceReason::CustomerArchived, [
                'customer_id' => $profile->customer_id,
            ]);
        }

        $billingLocation = $this->customerLocation($customer, $profile->customer_location_id);
        $unusable = array_keys(array_filter([
            'billing' => $billingLocation,
            'shipping' => $this->customerLocation($customer, $profile->customer_shipping_location_id),
        ], fn (?Location $location) => $location === null || $location->trashed()));

        if ($unusable !== []) {
            return new RecurringGuardFailure(OccurrenceReason::CustomerLocationArchived, [
                'locations' => $unusable,
            ]);
        }

        if ($organization->financial_year_type === null && $this->renderer->usesFinancialYear(...$this->templateTexts($profile))) {
            return new RecurringGuardFailure(OccurrenceReason::FinancialYearMissing);
        }

        if ($failure = $this->numberingFailure($profile, $organization)) {
            return $failure;
        }

        $current = $this->contextFor($profile, $organization, $organizationLocation, $customer, $billingLocation);
        $saved = $profile->context_snapshot ?? RecurringTaxContext::fromArray([]);
        $changes = $saved->diff($current);

        // The invoice takes the customer's currency; the profile was saved with one.
        if ($profile->currency?->value !== $current->currency && ! isset($changes['currency'])) {
            $changes['currency'] = ['before' => $profile->currency?->value, 'after' => $current->currency];
        }

        if ($changes !== []) {
            return new RecurringGuardFailure(OccurrenceReason::TaxContextChanged, ['changes' => $changes]);
        }

        if ($delivering && ($failure = $this->deliveryFailure($profile, $customer, $saved, $organization))) {
            return $failure;
        }

        $tooLong = $this->overlongFields($profile, $period, $organization);

        if ($tooLong !== []) {
            return new RecurringGuardFailure(OccurrenceReason::TextTooLong, ['fields' => $tooLong]);
        }

        return null;
    }

    /**
     * The tax context the profile would be issued under right now. Take it
     * when the profile is saved; {@see inspect()} compares against it.
     *
     * @throws ModelNotFoundException when a reference is missing or another organization's
     */
    public function captureContext(RecurringInvoice $profile): RecurringTaxContext
    {
        $organization = Organization::findOrFail($profile->organization_id);
        $organizationLocation = $this->organizationLocation($profile) ?? throw (new ModelNotFoundException)->setModel(Location::class, [$profile->organization_location_id]);
        $customer = $this->customer($profile) ?? throw (new ModelNotFoundException)->setModel(Customer::class, [$profile->customer_id]);
        $billingLocation = $this->customerLocation($customer, $profile->customer_location_id) ?? throw (new ModelNotFoundException)->setModel(Location::class, [$profile->customer_location_id]);

        return $this->contextFor($profile, $organization, $organizationLocation, $customer, $billingLocation);
    }

    /**
     * The series the profile's invoices are numbered from: the pinned one by
     * id (active or not; the guard reports an inactive one), else the
     * organization location's active series, else the active default. The
     * same order the invoice form uses, but never by name and never created.
     */
    public function resolveSeries(RecurringInvoice $profile): ?InvoiceNumberingSeries
    {
        $series = fn () => InvoiceNumberingSeries::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($profile->organization_id);

        if ($profile->invoice_numbering_series_id !== null) {
            return $series()->find($profile->invoice_numbering_series_id);
        }

        return $series()->active()->forLocation($profile->organization_location_id)->first()
            ?? $series()->active()->default()->first();
    }

    /**
     * The addresses an auto-sent invoice goes to: the checked ones.
     *
     * @return list<string>
     */
    public function sendList(RecurringInvoice $profile): array
    {
        return collect(EmailRecipients::normalize($profile->email_recipients ?? []))
            ->filter(fn (array $recipient) => $recipient['checked'])
            ->pluck('email')
            ->values()
            ->all();
    }

    private function numberingFailure(RecurringInvoice $profile, Organization $organization): ?RecurringGuardFailure
    {
        $series = $this->resolveSeries($profile);

        if ($series === null) {
            return new RecurringGuardFailure(OccurrenceReason::NumberingUnavailable, [
                'series_id' => $profile->invoice_numbering_series_id,
                'problem' => $profile->invoice_numbering_series_id === null ? 'no_series' : 'missing',
            ]);
        }

        if (! $series->is_active) {
            return new RecurringGuardFailure(OccurrenceReason::NumberingUnavailable, [
                'series_id' => $series->id,
                'problem' => 'inactive',
            ]);
        }

        try {
            $this->numbering->validateFinancialYearSetup($series, $organization);
        } catch (InvalidArgumentException $e) {
            return new RecurringGuardFailure(OccurrenceReason::NumberingUnavailable, [
                'series_id' => $series->id,
                'problem' => 'financial_year',
                'message' => $e->getMessage(),
            ]);
        }

        return null;
    }

    private function deliveryFailure(RecurringInvoice $profile, Customer $customer, RecurringTaxContext $saved, Organization $organization): ?RecurringGuardFailure
    {
        $recipients = $this->sendList($profile);

        if ($recipients === []) {
            return new RecurringGuardFailure(OccurrenceReason::NoRecipients);
        }

        $known = array_map('strtolower', $customer->emails?->getEmails() ?? []);
        $dropped = array_values(array_filter($recipients, fn (string $email) => ! in_array(strtolower($email), $known, true)));

        if ($dropped !== []) {
            return new RecurringGuardFailure(OccurrenceReason::RecipientsChanged, ['dropped' => $dropped]);
        }

        $gone = $saved->ratesNoLongerInCatalog($organization->country_code);

        if ($gone !== []) {
            return new RecurringGuardFailure(OccurrenceReason::RateChanged, ['rates' => $gone]);
        }

        return null;
    }

    /**
     * Fields whose rendered text would not fit on the invoice, keyed by name
     * ("subject", "items.0.description") with the rendered length.
     *
     * @return array<string, int>
     */
    private function overlongFields(RecurringInvoice $profile, BillingPeriod $period, Organization $organization): array
    {
        $fields = [
            'subject' => [$profile->subject, self::TEXT_LIMITS['subject']],
            'order_number' => [$profile->order_number, self::TEXT_LIMITS['order_number']],
            'notes' => [$profile->notes, self::TEXT_LIMITS['notes']],
            'terms' => [$profile->terms, self::TEXT_LIMITS['terms']],
        ];

        foreach ($profile->items->values() as $position => $item) {
            $fields["items.{$position}.description"] = [$item->description, self::TEXT_LIMITS['description']];
        }

        $tooLong = [];

        foreach ($fields as $name => [$text, $limit]) {
            $length = mb_strlen((string) $this->renderer->render($text, $period, $organization->financial_year_type));

            if ($length > $limit) {
                $tooLong[$name] = $length;
            }
        }

        return $tooLong;
    }

    private function contextFor(
        RecurringInvoice $profile,
        Organization $organization,
        Location $organizationLocation,
        Customer $customer,
        Location $billingLocation,
    ): RecurringTaxContext {
        return RecurringTaxContext::capture(
            organizationLocation: $organizationLocation,
            customer: $customer,
            billingLocation: $billingLocation,
            seriesId: $this->resolveSeries($profile)?->id,
            itemRates: $profile->items->map(fn (RecurringInvoiceItem $item) => (int) $item->tax_rate)->all(),
            country: $organization->country_code,
        );
    }

    /**
     * @return list<string|null>
     */
    private function templateTexts(RecurringInvoice $profile): array
    {
        return [
            $profile->subject,
            $profile->order_number,
            $profile->notes,
            $profile->terms,
            ...$profile->items->pluck('description')->all(),
        ];
    }

    /**
     * Archived included, so the guard can say it is archived rather than missing.
     * Read explicitly because {@see Invoice::organizationLocation()} has no
     * withTrashed(): an archived one reads as null and drops the GST split.
     */
    private function organizationLocation(RecurringInvoice $profile): ?Location
    {
        return Location::withTrashed()
            ->where('locatable_type', Organization::class)
            ->where('locatable_id', $profile->organization_id)
            ->find($profile->organization_location_id);
    }

    private function customer(RecurringInvoice $profile): ?Customer
    {
        return Customer::withoutGlobalScope(OrganizationScope::class)
            ->withTrashed()
            ->forOrganization($profile->organization_id)
            ->find($profile->customer_id);
    }

    private function customerLocation(Customer $customer, int $locationId): ?Location
    {
        return Location::withTrashed()
            ->where('locatable_type', Customer::class)
            ->where('locatable_id', $customer->id)
            ->find($locationId);
    }
}
