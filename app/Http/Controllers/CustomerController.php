<?php

namespace App\Http\Controllers;

use App\Currency;
use App\Enums\Country;
use App\Enums\GstTreatment;
use App\Enums\IndianState;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\RecurringInvoice;
use App\Models\Scopes\OrganizationScope;
use App\Services\CustomerAccount;
use App\Services\CustomerReminders;
use App\Services\CustomerStatements;
use App\Support\PhoneNumber;
use App\ValueObjects\ContactCollection;
use App\ValueObjects\CustomerBalance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Customer::class);

        $search = trim((string) $request->input('search', ''));

        $customers = Customer::with(['primaryLocation', 'locations', 'archivedLocations'])
            ->withCount('locations')
            ->when($search !== '', fn ($query) => $query->where(
                // `emails` is a JSON column matched as text: portable across MySQL
                // (local/production) and the SQLite in-memory test connection, unlike
                // JSON_SEARCH. It matches contact names as well as addresses.
                fn ($query) => $query->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('emails', 'like', "%{$search}%")
            ))
            ->latest()
            ->orderBy('id')
            ->paginate(10)
            ->withQueryString()
            ->through(fn (Customer $customer) => $customer->append('whatsapp_url'));

        $organization = $request->user()?->currentTeam;

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'filters' => ['search' => $search],
            // Trash is linked from under the list, and only when it holds
            // something, so the page says how much is in it.
            'trashedCount' => Customer::onlyTrashed()->count(),
            'currencies' => Currency::options(),
            'countries' => Country::options(),
            'countryNames' => Country::names(),
            'taxLabels' => Country::taxLabels(),
            'defaultPhoneCountry' => $organization?->country_code?->value,
            // Only Indian (GST) organizations deal with place of supply.
            'indianStates' => $organization?->country_code === Country::IN
                ? IndianState::options()
                : [],
            'gstTreatments' => $organization?->country_code === Country::IN
                ? GstTreatment::options()
                : [],
        ]);
    }

    public function show(Request $request, Customer $customer, CustomerReminders $reminders, CustomerStatements $statements, CustomerAccount $account): Response
    {
        $this->authorize('view', $customer);

        $customer->load(['primaryLocation', 'locations', 'archivedLocations']);

        $organization = $request->user()?->currentTeam;

        return Inertia::render('Customers/Show', [
            'customer' => $customer,
            // Set by store() so the detail page can open the location modal on
            // arrival. Flashed, not a query param, so a reload does not reopen it.
            'promptLocation' => (bool) $request->session()->get('prompt_location', false),
            'reminder' => $reminders->draft($customer),
            // What the Statement dialog offers: the currencies a statement
            // can be in, and the financial-year periods it can start from.
            'statement' => fn (): array => [
                'currencies' => array_map(fn (Currency $currency): string => $currency->value, $statements->currencies($customer)),
                'periods' => $statements->periods($customer->organization),
            ],
            // Where the account stands. Closures, so paging through the
            // documents reloads only that list (see CustomerAccount).
            'balances' => fn (): array => array_map(
                fn (CustomerBalance $balance): array => $balance->toArray(),
                $account->balances($customer),
            ),
            'documents' => fn () => $account->documents($customer),
            'payments' => fn () => $account->recentPayments($customer),
            'currencies' => Currency::options(),
            'countries' => Country::options(),
            'countryNames' => Country::names(),
            'taxLabels' => Country::taxLabels(),
            'defaultPhoneCountry' => $organization?->country_code?->value,
            // Only Indian (GST) organizations deal with place of supply.
            'indianStates' => $organization?->country_code === Country::IN
                ? IndianState::options()
                : [],
            'gstTreatments' => $organization?->country_code === Country::IN
                ? GstTreatment::options()
                : [],
        ]);
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        $organization = $request->user()->currentTeam;
        abort_unless($organization, 403, __('messages.authorization.no_organization_context'));

        $validated = $request->validated();

        $filteredContacts = array_filter($validated['contacts'], fn ($c) => ! empty(trim($c['email'])));

        if (empty($filteredContacts)) {
            return back()->withErrors(['contacts.0.email' => __('forms.validation.at_least_one_contact_email')]);
        }

        $gstTreatment = $validated['gst_treatment'] ?? GstTreatment::Domestic->value;

        $customer = Customer::create([
            'name' => $validated['name'],
            'phone' => PhoneNumber::normalize($validated['phone'] ?? null, $validated['phone_country'] ?? null),
            'phone_country' => $validated['phone_country'] ?? null,
            'currency' => $validated['currency'],
            // Overseas (export) customers have no Indian place of supply.
            'place_of_supply' => $gstTreatment === GstTreatment::Overseas->value
                ? null
                : ($validated['place_of_supply'] ?? null),
            'gst_treatment' => $gstTreatment,
            'emails' => new ContactCollection($filteredContacts),
            'organization_id' => $organization->id,
        ]);

        // A new customer has no location yet, and locations are managed on the
        // detail page (not the listing). Redirecting there is what makes the
        // "now add a location" prompt actionable -- `back()` returned the user
        // to the listing, which has no way to add one.
        return redirect()
            ->route('customers.show', $customer)
            ->with('success', __('messages.notifications.customer_created_add_location'))
            ->with('prompt_location', true);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validated();

        $filteredContacts = array_filter($validated['contacts'], fn ($c) => ! empty(trim($c['email'])));

        if (empty($filteredContacts)) {
            return back()->withErrors(['contacts.0.email' => __('forms.validation.at_least_one_contact_email')]);
        }

        $gstTreatment = $validated['gst_treatment'] ?? GstTreatment::Domestic->value;

        $customer->update([
            'name' => $validated['name'],
            'phone' => PhoneNumber::normalize($validated['phone'] ?? null, $validated['phone_country'] ?? null),
            'phone_country' => $validated['phone_country'] ?? null,
            'currency' => $validated['currency'],
            // Overseas (export) customers have no Indian place of supply.
            'place_of_supply' => $gstTreatment === GstTreatment::Overseas->value
                ? null
                : ($validated['place_of_supply'] ?? null),
            'gst_treatment' => $gstTreatment,
            'emails' => new ContactCollection($filteredContacts),
        ]);

        return back()->with('success', __('messages.notifications.customer_updated'));
    }

    /**
     * Move a customer to Trash, and offer the way back in the same message.
     *
     * The `restore` flash is the restore URL, left out when the user may delete
     * but not restore: the two abilities are authorized separately, and a button
     * that answers 403 would be worse than none.
     */
    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorizeCustomer($customer, 'delete');

        $customer->delete();

        $redirect = back()->with('success', __('messages.notifications.customer_deleted', ['name' => $customer->name]));

        if ($request->user()->can('restore', $customer)) {
            $redirect->with('restore', route('customers.restore', $customer, absolute: false));
        }

        return $redirect;
    }

    public function trash(): Response
    {
        $this->authorize('viewAny', Customer::class);

        $customers = Customer::onlyTrashed()
            ->with(['primaryLocation', 'locations'])
            ->withCount('locations')
            ->latest('deleted_at')
            ->paginate(10);

        return Inertia::render('Customers/Trash', [
            'customers' => $customers,
        ]);
    }

    public function restore(Customer $customer): RedirectResponse
    {
        $this->authorize('restore', $customer);

        $customer->restore();

        return back()->with('success', __('messages.notifications.customer_restored'));
    }

    public function forceDestroy(Customer $customer): RedirectResponse
    {
        $this->authorize('forceDelete', $customer);

        $invoiceCount = Invoice::withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->count();

        if ($invoiceCount > 0) {
            return back()->with('error', "Cannot permanently delete customer with {$invoiceCount} existing ".Str::plural('invoice', $invoiceCount).'. Delete the invoices first.');
        }

        // Archived profiles count too: they still reference the customer.
        $recurringCount = RecurringInvoice::withoutGlobalScope(OrganizationScope::class)
            ->withTrashed()
            ->where('organization_id', $customer->organization_id)
            ->where('customer_id', $customer->id)
            ->count();

        if ($recurringCount > 0) {
            return back()->with('error', trans_choice('forms.validation.cannot_delete_customer_with_recurring_invoices', $recurringCount, ['count' => $recurringCount]));
        }

        $customer->primary_location_id = null;
        $customer->save();

        Location::withTrashed()
            ->where('locatable_type', Customer::class)
            ->where('locatable_id', $customer->id)
            ->forceDelete();

        $customer->forceDelete();

        return back()->with('success', __('messages.notifications.customer_permanently_deleted'));
    }

    public function storeLocation(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorizeCustomer($customer);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'address_line_1' => ['required', 'string', 'max:500'],
            'address_line_2' => ['nullable', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', Rule::enum(Country::class)],
            'postal_code' => ['nullable', 'string', 'max:20'],
        ]);

        $location = Location::create([
            'name' => $validated['name'],
            'tax_id' => ($validated['tax_id'] ?? null) ?: null,
            'address_line_1' => $validated['address_line_1'],
            'address_line_2' => ($validated['address_line_2'] ?? null) ?: null,
            'city' => $validated['city'],
            'state' => $validated['state'],
            'country' => $validated['country'],
            'postal_code' => ($validated['postal_code'] ?? '') ?: '',
            'locatable_type' => Customer::class,
            'locatable_id' => $customer->id,
        ]);

        // If this is the first location, make it primary automatically
        if ($customer->locations()->count() === 1 || ! $customer->primary_location_id) {
            $customer->update(['primary_location_id' => $location->id]);
        }

        return back()->with('success', __('messages.notifications.location_added'));
    }

    public function updateLocation(Request $request, Customer $customer, Location $location): RedirectResponse
    {
        $this->authorizeCustomer($customer);
        $this->authorizeLocation($customer, $location);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'address_line_1' => ['required', 'string', 'max:500'],
            'address_line_2' => ['nullable', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', Rule::enum(Country::class)],
            'postal_code' => ['nullable', 'string', 'max:20'],
        ]);

        $location->update([
            'name' => $validated['name'],
            'tax_id' => ($validated['tax_id'] ?? null) ?: null,
            'address_line_1' => $validated['address_line_1'],
            'address_line_2' => ($validated['address_line_2'] ?? null) ?: null,
            'city' => $validated['city'],
            'state' => $validated['state'],
            'country' => $validated['country'],
            'postal_code' => ($validated['postal_code'] ?? '') ?: '',
        ]);

        return back()->with('success', __('messages.notifications.location_updated'));
    }

    public function destroyLocation(Request $request, Customer $customer, Location $location): RedirectResponse
    {
        // Removing a location is a delete, mirroring customer soft-delete (delete perm).
        $this->authorizeCustomer($customer, 'delete');
        $this->authorizeLocation($customer, $location);

        if ($customer->locations()->count() <= 1) {
            return back()->with('error', __('forms.validation.cannot_delete_last_location'));
        }

        DB::transaction(function () use ($customer, $location) {
            if ($customer->primary_location_id === $location->id) {
                $newPrimary = $customer->locations()->where('id', '!=', $location->id)->first();
                $customer->update(['primary_location_id' => $newPrimary->id]);
            }

            $location->delete();
        });

        return back()->with('success', __('messages.notifications.location_deleted'));
    }

    public function restoreLocation(Request $request, Customer $customer, Location $location): RedirectResponse
    {
        $this->authorizeCustomer($customer);
        $this->authorizeLocation($customer, $location);

        $location->restore();

        return back()->with('success', __('messages.notifications.location_restored'));
    }

    public function forceDestroyLocation(Request $request, Customer $customer, Location $location): RedirectResponse
    {
        // Permanent deletion of location data requires the delete permission.
        $this->authorizeCustomer($customer, 'delete');
        $this->authorizeLocation($customer, $location);

        $isReferencedByInvoice = Invoice::withoutGlobalScopes()
            ->where(function ($q) use ($location) {
                $q->where('customer_location_id', $location->id)
                    ->orWhere('customer_shipping_location_id', $location->id);
            })
            ->exists();

        if ($isReferencedByInvoice) {
            return back()->with('error', __('forms.validation.cannot_delete_location_with_invoices'));
        }

        $isReferencedByRecurringInvoice = RecurringInvoice::withoutGlobalScope(OrganizationScope::class)
            ->withTrashed()
            ->where('organization_id', $customer->organization_id)
            ->where(function ($q) use ($location) {
                $q->where('customer_location_id', $location->id)
                    ->orWhere('customer_shipping_location_id', $location->id);
            })
            ->exists();

        if ($isReferencedByRecurringInvoice) {
            return back()->with('error', __('forms.validation.cannot_delete_location_with_recurring_invoices'));
        }

        $location->forceDelete();

        return back()->with('success', __('messages.notifications.location_permanently_deleted'));
    }

    public function setPrimaryLocation(Request $request, Customer $customer, Location $location): RedirectResponse
    {
        $this->authorizeCustomer($customer);
        $this->authorizeLocation($customer, $location);

        $customer->update(['primary_location_id' => $location->id]);

        return back()->with('success', __('messages.notifications.primary_location_updated'));
    }

    private function authorizeCustomer(Customer $customer, string $ability = 'update'): void
    {
        abort_unless(
            auth()->user()->can($ability, $customer),
            403
        );
    }

    private function authorizeLocation(Customer $customer, Location $location): void
    {
        abort_unless(
            $location->locatable_type === Customer::class && $location->locatable_id === $customer->id,
            403,
            __('messages.authorization.unauthorized_location')
        );
    }
}
