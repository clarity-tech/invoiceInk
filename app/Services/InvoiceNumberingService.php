<?php

namespace App\Services;

use App\Contracts\Services\InvoiceNumberingServiceInterface;
use App\Enums\ResetFrequency;
use App\Exceptions\InvoiceNumberUnavailable;
use App\Models\Invoice;
use App\Models\InvoiceNumberingSeries;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class InvoiceNumberingService implements InvoiceNumberingServiceInterface
{
    /**
     * Generate a new invoice number for the given organization and location.
     */
    public function generateInvoiceNumber(
        Organization $organization,
        ?Location $location = null,
        ?string $seriesName = null
    ): array {
        // Find the series outside the lock to avoid holding it during lookups
        $series = $this->getNumberingSeries($organization, $location, $seriesName);

        // Validate financial year setup for FY-based series
        $this->validateFinancialYearSetup($series, $organization);

        return $this->allocateNumber($series, $organization);
    }

    /**
     * Take the next number from exactly this series, or refuse.
     *
     * generateInvoiceNumber() finds a pinned series by name, and names are not
     * unique, so it can number from a same-named sibling; it is also allowed
     * to create a default series. This goes by id, so the number comes from the
     * series the caller pinned or from none. Re-read here rather than trusting
     * the model passed in, which may predate a deactivation.
     *
     * @return array{invoice_number: string, series_id: int, sequence_number: int}
     *
     * @throws InvoiceNumberUnavailable when the series is another organization's or inactive,
     *                                  FY setup is missing for an FY pattern, or no free number is left
     */
    public function generateInvoiceNumberForSeries(Organization $organization, InvoiceNumberingSeries $series): array
    {
        $current = InvoiceNumberingSeries::withoutGlobalScope(OrganizationScope::class)
            ->forOrganization($organization->id)
            ->whereKey($series->getKey())
            ->first();

        if (! $current) {
            throw InvoiceNumberUnavailable::seriesNotInOrganization($series->getKey(), $organization->id);
        }

        if (! $current->is_active) {
            throw InvoiceNumberUnavailable::seriesInactive($current);
        }

        try {
            $this->validateFinancialYearSetup($current, $organization);

            return $this->allocateNumber($current, $organization);
        } catch (InvalidArgumentException $e) {
            throw InvoiceNumberUnavailable::refused($e, $current->id);
        }
    }

    /**
     * Commit the next free number in the series, under a lock so two requests
     * cannot take the same one. The series is refreshed inside the lock, and a
     * number some invoice already holds (the counter drifted behind) is skipped
     * rather than reused.
     *
     * @return array{invoice_number: string, series_id: int, sequence_number: int}
     *
     * @throws InvalidArgumentException when no free number turns up within 1000 attempts
     */
    protected function allocateNumber(InvoiceNumberingSeries $series, Organization $organization): array
    {
        // Use atomic lock to prevent concurrent number generation for the same series
        $lockKey = "invoice-numbering-series-{$series->id}";

        return Cache::lock($lockKey, 10)->block(5, function () use ($series, $organization) {
            $this->lockLatestCounter($series);

            $sequenceNumber = $this->getNextNumber($series);
            $maxAttempts = 1000;

            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $invoiceNumber = $this->formatInvoiceNumber($series, $sequenceNumber);

                if (! $this->numberExists($invoiceNumber, $organization)) {
                    $series->commitSequenceNumber($sequenceNumber);

                    return [
                        'invoice_number' => $invoiceNumber,
                        'series_id' => $series->id,
                        'sequence_number' => $sequenceNumber,
                    ];
                }

                // Counter is out of sync with actual invoices — walk forward.
                $sequenceNumber++;
            }

            throw new InvalidArgumentException(
                "Unable to allocate a unique invoice number for series '{$series->name}' after {$maxAttempts} attempts."
            );
        });
    }

    /**
     * Re-read the series with a row lock that lasts until the caller's
     * transaction ends.
     *
     * A plain re-read is not enough inside a transaction. Under MySQL's default
     * REPEATABLE READ it returns the snapshot from the transaction's first read,
     * so a number another request committed after that is invisible, and the
     * same number is taken twice. A locking read always returns the latest
     * committed counter. The row lock also makes a concurrent mint from this
     * series wait until this transaction commits or rolls back. The cache lock
     * cannot do that: it is released as soon as the number is taken, before the
     * commit. Outside a transaction the row lock ends with the statement, and
     * the cache lock is what serializes.
     */
    protected function lockLatestCounter(InvoiceNumberingSeries $series): void
    {
        $latest = $series->newQueryWithoutScopes()
            ->whereKey($series->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $series->setRawAttributes($latest->getAttributes(), true);
    }

    /**
     * Get the next sequence number for a series.
     */
    public function getNextNumber(InvoiceNumberingSeries $series): int
    {
        return $series->getNextSequenceNumber();
    }

    /**
     * Create a default numbering series for a new organization.
     */
    public function createDefaultSeries(Organization $organization): InvoiceNumberingSeries
    {
        // Check if default series already exists
        $existingDefault = InvoiceNumberingSeries::withoutGlobalScopes()
            ->forOrganization($organization->id)
            ->default()
            ->first();

        if ($existingDefault) {
            return $existingDefault;
        }

        // Choose format pattern and reset frequency based on organization's financial year setup.
        //
        // Both branches produce the same short shape (INV-26001): a two-digit year
        // followed by a three-digit sequence. They differ only in which year that
        // is. An organization without financial year setup cannot use {FY:2} --
        // generateInvoiceNumber() rejects any FY token in that case -- so it falls
        // back to the calendar year, which rolls in January rather than April.
        //
        // Note the sequence pads to three digits, so the 1000th document in a
        // period renders as INV-261000 rather than overflowing or wrapping.
        // Numbers stay unique; only the visual width changes.
        $formatPattern = '{PREFIX}-{YEAR:2}{SEQUENCE:3}';
        $resetFrequency = ResetFrequency::YEARLY;

        if ($organization->financial_year_type && $organization->country_code) {
            $formatPattern = '{PREFIX}-{FY:2}{SEQUENCE:3}';
            $resetFrequency = ResetFrequency::FINANCIAL_YEAR;
        }

        return InvoiceNumberingSeries::create([
            'organization_id' => $organization->id,
            'location_id' => null, // Organization-wide default
            'name' => 'Default Invoice Series',
            'prefix' => 'INV',
            'format_pattern' => $formatPattern,
            'current_number' => 0,
            'reset_frequency' => $resetFrequency,
            'is_active' => true,
            'is_default' => true,
        ]);
    }

    /**
     * Create a location-specific numbering series.
     */
    public function createLocationSeries(
        Organization $organization,
        Location $location,
        string $name,
        string $prefix,
        string $formatPattern = '{PREFIX}{YEAR}{SEQUENCE:4}'
    ): InvoiceNumberingSeries {
        return InvoiceNumberingSeries::create([
            'organization_id' => $organization->id,
            'location_id' => $location->id,
            'name' => $name,
            'prefix' => $prefix,
            'format_pattern' => $formatPattern,
            'current_number' => 0,
            'reset_frequency' => ResetFrequency::YEARLY,
            'is_active' => true,
            'is_default' => false,
        ]);
    }

    /**
     * Validate financial year setup for series that require it.
     */
    public function validateFinancialYearSetup(InvoiceNumberingSeries $series, Organization $organization): bool
    {
        // Check if series uses financial year reset frequency
        if ($series->reset_frequency === ResetFrequency::FINANCIAL_YEAR) {
            if (! $organization->financial_year_type) {
                throw new InvalidArgumentException(
                    "Organization must have financial year configuration to use financial year-based numbering series '{$series->name}'."
                );
            }

            if (! $organization->country_code) {
                throw new InvalidArgumentException(
                    "Organization must have country configuration to use financial year-based numbering series '{$series->name}'."
                );
            }
        }

        // Check if series format pattern uses FY tokens
        if (str_contains($series->format_pattern, '{FY')) {
            if (! $organization->financial_year_type) {
                throw new InvalidArgumentException(
                    "Organization must have financial year configuration to use FY tokens in numbering series '{$series->name}'."
                );
            }
        }

        return true;
    }

    /**
     * Validate that the invoice number is unique within the organization.
     */
    public function validateNumberUniqueness(string $invoiceNumber, Organization $organization): bool
    {
        if ($this->numberExists($invoiceNumber, $organization)) {
            throw new InvalidArgumentException("Invoice number '{$invoiceNumber}' already exists for this organization.");
        }

        return true;
    }

    /**
     * Check whether an invoice number already exists for the organization.
     */
    protected function numberExists(string $invoiceNumber, Organization $organization): bool
    {
        return Invoice::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('invoice_number', $invoiceNumber)
            ->where('type', 'invoice') // Only check invoices, not estimates
            ->exists();
    }

    /**
     * Get or create the appropriate numbering series.
     */
    protected function getNumberingSeries(
        Organization $organization,
        ?Location $location = null,
        ?string $seriesName = null
    ): InvoiceNumberingSeries {
        $query = InvoiceNumberingSeries::withoutGlobalScopes()
            ->forOrganization($organization->id)
            ->active();

        // If a specific series name is requested
        if ($seriesName) {
            $series = $query->where('name', $seriesName)->first();
            if (! $series) {
                throw new InvalidArgumentException("Numbering series '{$seriesName}' not found for organization.");
            }

            return $series;
        }

        // If a location is specified, try to find a location-specific series
        if ($location) {
            $series = $query->forLocation($location->id)->first();
            if ($series) {
                return $series;
            }
        }

        // Fall back to default series for the organization
        $series = $query->default()->first();
        if ($series) {
            return $series;
        }

        // If no default series exists, create one
        return $this->createDefaultSeries($organization);
    }

    /**
     * Format the invoice number based on the series pattern.
     */
    protected function formatInvoiceNumber(InvoiceNumberingSeries $series, int $sequenceNumber): string
    {
        $pattern = $series->format_pattern;
        $now = now();

        // Get financial year information if organization has financial year setup
        $financialYearReplacements = [];
        if ($series->organization && $series->organization->financial_year_type) {
            $fyType = $series->organization->financial_year_type;
            $currentFY = $fyType->getCurrentFinancialYear($now);
            $fyStartDate = $fyType->getFinancialYearStartDate($now->year);
            $fyEndDate = $fyType->getFinancialYearEndDate($now->year);

            // If we're before the FY start date, adjust to previous year
            if ($now->lt($fyStartDate)) {
                $fyStartDate = $fyStartDate->subYear();
                $fyEndDate = $fyType->getFinancialYearEndDate($fyStartDate->year);
                $currentFY = $fyType->getCurrentFinancialYear($fyStartDate);
            }

            $financialYearReplacements = [
                '{FY}' => $currentFY,                             // e.g., "2024-25" - Full FY format
                // Two-digit financial year, matching the {YEAR:2} convention. Takes
                // the year the FY *starts* in, so FY 2026-27 renders as "26".
                '{FY:2}' => $fyStartDate->format('y'),          // e.g., "24"
                '{FY_START}' => $fyStartDate->format('Y'),      // e.g., "2024"
                '{FY_END}' => $fyEndDate->format('Y'),          // e.g., "2025"
                '{FY_FULL}' => $currentFY,                      // e.g., "2024-25" - Full FY format
                '{FY_RANGE}' => $fyType->getFinancialYearLabel($now), // e.g., "2024-2025" - Full range
            ];
        }

        // Replace pattern tokens
        $replacements = [
            '{PREFIX}' => $series->prefix,
            '{YEAR}' => $now->year,
            '{YEAR:2}' => $now->format('y'),
            '{MONTH}' => $now->format('m'),
            '{MONTH:3}' => $now->format('M'),
            '{DAY}' => $now->format('d'),
        ];

        // Merge financial year replacements
        $replacements = array_merge($replacements, $financialYearReplacements);

        // Handle sequence number with padding
        $pattern = preg_replace_callback(
            '/\{SEQUENCE:(\d+)\}/',
            function ($matches) use ($sequenceNumber) {
                $padding = (int) $matches[1];

                return str_pad($sequenceNumber, $padding, '0', STR_PAD_LEFT);
            },
            $pattern
        );

        // Handle sequence number without padding
        $pattern = str_replace('{SEQUENCE}', $sequenceNumber, $pattern);

        // Apply all other replacements
        return str_replace(array_keys($replacements), array_values($replacements), $pattern);
    }

    /**
     * Get all active series for an organization.
     */
    public function getSeriesForOrganization(Organization $organization): Collection
    {
        return InvoiceNumberingSeries::withoutGlobalScopes()
            ->forOrganization($organization->id)
            ->active()
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->get();
    }

    /**
     * Preview what the next invoice number will be for a series.
     */
    public function previewNextNumber(InvoiceNumberingSeries $series): string
    {
        $nextSequenceNumber = $series->getNextSequenceNumber();

        return $this->formatInvoiceNumber($series, $nextSequenceNumber);
    }
}
