<?php

namespace App\Models;

use App\Casts\BankDetailsCast;
use App\Casts\ContactCollectionCast;
use App\Currency;
use App\Enums\Country;
use App\Enums\FinancialYearType;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Organization extends Model implements HasMedia
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, InteractsWithMedia, SoftDeletes;

    /**
     * The table associated with the model.
     */
    protected $table = 'teams';

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory
     */
    protected static function newFactory()
    {
        return OrganizationFactory::new();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'user_id',
        'company_name',
        'tax_number',
        'registration_number',
        'emails',
        'phone',
        'phone_country',
        'website',
        'currency',
        'notes',
        'default_terms',
        'bank_details',
        'primary_location_id',
        'custom_domain',
        'country_code',
        'financial_year_type',
        'financial_year_start_month',
        'financial_year_start_day',
        'setup_completed_at',
        'ai_drafting_enabled',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'logo_url',
        'formatted_phone',
    ];

    /**
     * The model's default attribute values.
     */
    protected $attributes = [];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'emails' => ContactCollectionCast::class,
            'currency' => Currency::class,
            'country_code' => Country::class,
            'financial_year_type' => FinancialYearType::class,
            'financial_year_start_month' => 'integer',
            'financial_year_start_day' => 'integer',
            'bank_details' => BankDetailsCast::class,
            'setup_completed_at' => 'datetime',
            'ai_drafting_enabled' => 'boolean',
        ];
    }

    /**
     * Get the owner of the team.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get all of the team's users including its owner.
     */
    public function allUsers(): Collection
    {
        return $this->users->merge([$this->owner]);
    }

    /**
     * Determine if the given user belongs to the team.
     */
    public function hasUser($user): bool
    {
        return $this->users->contains($user) || $user->ownsTeam($this);
    }

    /**
     * Determine if the given email address belongs to a user on the team.
     */
    public function hasUserWithEmail(string $email): bool
    {
        return $this->allUsers()->contains(function ($user) use ($email) {
            return $user->email === $email;
        });
    }

    /**
     * Determine if the given user has the given permission on the team.
     */
    public function userHasPermission($user, $permission): bool
    {
        return $user->hasTeamPermission($this, $permission);
    }

    /**
     * Remove the given user from the team.
     */
    public function removeUser($user): void
    {
        if ($user->current_team_id === $this->id) {
            $user->forceFill([
                'current_team_id' => null,
            ])->save();
        }

        $this->users()->detach($user);
    }

    /**
     * Soft delete the team, moving any users off it as their active organization.
     *
     * Memberships and child data (invoices, customers, etc.) are intentionally left
     * intact so the organization can be restored; a true hard wipe should go through
     * an explicit forceDelete().
     */
    public function purge(): void
    {
        $this->owner()->where('current_team_id', $this->id)
            ->update(['current_team_id' => null]);

        $this->users()->where('current_team_id', $this->id)
            ->update(['current_team_id' => null]);

        $this->delete();
    }

    /**
     * Get the organization's primary location.
     */
    public function primaryLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'primary_location_id');
    }

    /**
     * Get all customers for this organization.
     */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    /**
     * Get all invoices for this organization.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Get all invoice numbering series for this organization.
     */
    public function numberingSeries(): HasMany
    {
        return $this->hasMany(InvoiceNumberingSeries::class);
    }

    public function emailTemplates(): HasMany
    {
        return $this->hasMany(EmailTemplate::class);
    }

    /**
     * Get all locations for this organization.
     */
    public function locations()
    {
        return $this->morphMany(Location::class, 'locatable');
    }

    /**
     * Get the organization's public URL.
     */
    public function getUrlAttribute(): string
    {
        if ($this->custom_domain) {
            return "https://{$this->custom_domain}";
        }

        return "https://clarity-invoicing.com/organizations/{$this->id}";
    }

    /**
     * Get the display name for the organization.
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->company_name ?: $this->name;
    }

    /**
     * The phone number rendered in a human-readable international format
     * (e.g. "+1 415 555 2671"). Falls back to the raw stored value when the
     * E.164 string can't be parsed, and null when no phone is set.
     */
    public function getFormattedPhoneAttribute(): ?string
    {
        return PhoneNumber::format($this->phone);
    }

    /**
     * Normalize a website value so a bare domain becomes a valid URL.
     *
     * Users shouldn't be forced to type the scheme; prepend https:// when
     * it's missing so the stored value works as an href everywhere.
     */
    public static function normalizeWebsite(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! preg_match('~^https?://~i', $value)) {
            $value = "https://{$value}";
        }

        return $value;
    }

    /**
     * Always store the website as a normalized URL.
     */
    public function setWebsiteAttribute(?string $value): void
    {
        $this->attributes['website'] = self::normalizeWebsite($value);
    }

    /**
     * Get the organization's currency symbol.
     */
    public function getCurrencySymbolAttribute(): string
    {
        return match ($this->currency) {
            Currency::USD => '$',
            Currency::EUR => '€',
            Currency::GBP => '£',
            Currency::INR => '₹',
            default => $this->currency->value,
        };
    }

    /**
     * Get all of the users that belong to the organization.
     *
     * Override the JetstreamTeam method to specify correct foreign key names.
     *
     * @return BelongsToMany
     */
    public function users()
    {
        return $this->belongsToMany(
            User::class,
            Membership::class,
            'team_id',     // Foreign key on pivot table for Team/Organization model
            'user_id'      // Foreign key on pivot table for User model
        )->withPivot('role')
            ->withTimestamps()
            ->as('membership');
    }

    /**
     * Get all of the pending user invitations for the organization.
     *
     * Override the JetstreamTeam method to specify correct foreign key names.
     *
     * @return HasMany
     */
    public function teamInvitations()
    {
        return $this->hasMany(TeamInvitation::class, 'team_id');
    }

    /**
     * Get the current financial year for this organization.
     */
    public function getCurrentFinancialYear(?Carbon $date = null): string
    {
        $financialYearType = $this->financial_year_type ?? FinancialYearType::APRIL_MARCH;

        return $financialYearType->getCurrentFinancialYear($date);
    }

    /**
     * Get the financial year label for this organization.
     */
    public function getFinancialYearLabel(?Carbon $date = null): string
    {
        $financialYearType = $this->financial_year_type ?? FinancialYearType::APRIL_MARCH;

        return $financialYearType->getFinancialYearLabel($date);
    }

    /**
     * Get the financial year start date for this organization.
     */
    public function getFinancialYearStartDate(?int $year = null): Carbon
    {
        $financialYearType = $this->financial_year_type ?? FinancialYearType::APRIL_MARCH;

        return $financialYearType->getFinancialYearStartDate($year);
    }

    /**
     * Get the financial year end date for this organization.
     */
    public function getFinancialYearEndDate(?int $year = null): Carbon
    {
        $financialYearType = $this->financial_year_type ?? FinancialYearType::APRIL_MARCH;

        return $financialYearType->getFinancialYearEndDate($year);
    }

    /**
     * Get the next financial year reset date for this organization.
     */
    public function getNextFinancialYearResetDate(): Carbon
    {
        $currentFYStart = $this->getFinancialYearStartDate();
        $currentFYEnd = $this->getFinancialYearEndDate();

        // If we're past the current financial year end, return next year's start
        if (now()->gt($currentFYEnd)) {
            return $this->getFinancialYearStartDate(now()->year + 1);
        }

        // If we're before the current financial year start, return current year's start
        if (now()->lt($currentFYStart)) {
            return $currentFYStart;
        }

        // We're in the current financial year, so return next year's start
        return $this->getFinancialYearStartDate($currentFYStart->year + 1);
    }

    /**
     * Check if the financial year has changed since the last reset.
     */
    public function hasFinancialYearChanged(Carbon $lastResetDate, ?Carbon $currentDate = null): bool
    {
        $financialYearType = $this->financial_year_type ?? FinancialYearType::APRIL_MARCH;

        return $financialYearType->hasFinancialYearChanged($lastResetDate, $currentDate);
    }

    /**
     * Get the country information for this organization.
     */
    public function getCountryAttribute(): ?Country
    {
        return $this->country_code;
    }

    /**
     * Get setup recommendations for this organization based on its country.
     */
    public function getSetupRecommendations(): array
    {
        if (! $this->country_code) {
            return [];
        }

        $country = $this->country_code;
        $taxInfo = $country->getTaxSystemInfo();
        $fyOptions = $country->getFinancialYearOptions();
        $defaultFY = $country->getDefaultFinancialYearType();

        return [
            'currency' => $country->getDefaultCurrency(),
            'financial_year_type' => $defaultFY,
            'recommended_numbering_format' => $country->getRecommendedNumberingFormat(),
            'tax_system' => $taxInfo['name'],
            'common_tax_rates' => $taxInfo['rates'],
            'financial_year_options' => $fyOptions,
            'default_financial_year_option' => $fyOptions[$defaultFY->value] ?? null,
        ];
    }

    /**
     * Get the tax system information for this organization's country.
     */
    public function getTaxSystemInfo(): array
    {
        if (! $this->country_code) {
            return [];
        }

        return $this->country_code->getTaxSystemInfo();
    }

    /**
     * The organization's PAN, from wherever it was entered: the tax number,
     * the bank details, or characters 3-12 of the primary location's GSTIN.
     */
    public function pan(): ?string
    {
        $candidates = [
            $this->tax_number,
            $this->bank_details?->pan,
            substr((string) $this->primaryLocation?->tax_id, 2, 10),
        ];

        foreach ($candidates as $candidate) {
            $pan = strtoupper(trim((string) $candidate));

            if (preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) {
                return $pan;
            }
        }

        return null;
    }

    /**
     * Check if the organization has bank details configured.
     */
    public function hasBankDetails(): bool
    {
        return $this->bank_details?->isConfigured() ?? false;
    }

    /**
     * Check if the organization setup is complete.
     */
    public function isSetupComplete(): bool
    {
        return ! is_null($this->setup_completed_at);
    }

    /**
     * Mark the organization setup as complete.
     */
    public function markSetupComplete(): void
    {
        $this->update([
            'setup_completed_at' => now(),
        ]);
    }

    /**
     * Check if the organization needs setup completion.
     */
    public function needsSetup(): bool
    {
        return is_null($this->setup_completed_at);
    }

    /**
     * Register media collections for the organization.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')
            ->singleFile();
    }

    /**
     * Register media conversions for optimized logo sizes.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        if (! extension_loaded('gd')) {
            return;
        }

        $this->addMediaConversion('thumb')
            ->width(100)
            ->height(100)
            ->nonQueued();

        $this->addMediaConversion('medium')
            ->width(200)
            ->height(200)
            ->nonQueued();
    }

    /**
     * Get the organization's logo URL.
     */
    public function getLogoUrlAttribute(): ?string
    {
        return $this->resolveLogoUrl();
    }

    /**
     * Get the organization's logo thumbnail URL.
     */
    public function getLogoThumbUrlAttribute(): ?string
    {
        return $this->resolveLogoUrl('thumb');
    }

    /**
     * Resolve a logo URL, using a short-lived temporary URL on disks that
     * support them (e.g. S3) and falling back to a regular URL on disks that
     * do not (e.g. the local disk in dev/testing).
     */
    private function resolveLogoUrl(string $conversion = ''): ?string
    {
        $logo = $this->getFirstMedia('logo');

        if (! $logo) {
            return null;
        }

        if (Storage::disk($logo->disk)->providesTemporaryUrls()) {
            return $logo->getTemporaryUrl(null, $conversion);
        }

        return $logo->getUrl($conversion);
    }

    /**
     * Get the organization's logo as base64 for PDF embedding.
     */
    public function getLogoBase64Attribute(): ?string
    {
        $logo = $this->getFirstMedia('logo');

        if (! $logo) {
            return null;
        }

        $disk = Storage::disk($logo->disk);
        $path = $logo->getPathRelativeToRoot();

        if (! $disk->exists($path)) {
            return null;
        }

        return 'data:'.$logo->mime_type.';base64,'.base64_encode($disk->get($path));
    }

    /**
     * Get the setup completion percentage.
     */
    public function getSetupCompletionPercentage(): int
    {
        if ($this->isSetupComplete()) {
            return 100;
        }

        $requiredFields = [
            'company_name' => ! empty($this->company_name),
            'emails' => $this->emails && $this->emails->count() > 0,
            'primary_location' => $this->primary_location_id && $this->primaryLocation,
            'currency' => ! empty($this->currency),
            'country_code' => ! empty($this->country_code),
            'financial_year_type' => ! empty($this->financial_year_type),
        ];

        $completedCount = count(array_filter($requiredFields));
        $totalCount = count($requiredFields);

        return (int) round(($completedCount / $totalCount) * 100);
    }

    /**
     * Get missing setup fields.
     */
    public function getMissingSetupFields(): array
    {
        if ($this->isSetupComplete()) {
            return [];
        }

        $missingFields = [];

        if (empty($this->company_name)) {
            $missingFields[] = 'Company Information';
        }

        if (! $this->emails || $this->emails->count() === 0) {
            $missingFields[] = 'Contact Emails';
        }

        if (! $this->primary_location_id || ! $this->primaryLocation) {
            $missingFields[] = 'Primary Location';
        }

        if (empty($this->currency)) {
            $missingFields[] = 'Currency';
        }

        if (empty($this->country_code)) {
            $missingFields[] = 'Country';
        }

        if (empty($this->financial_year_type)) {
            $missingFields[] = 'Financial Year Configuration';
        }

        return $missingFields;
    }
}
