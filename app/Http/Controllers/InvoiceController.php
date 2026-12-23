<?php

namespace App\Http\Controllers;

use App\Contracts\Services\InvoiceNumberingServiceInterface;
use App\Contracts\Services\PdfServiceInterface;
use App\Enums\Country;
use App\Enums\EmailDeliveryStatus;
use App\Enums\EmailTemplateType;
use App\Enums\IndianState;
use App\Enums\InvoiceStatus;
use App\Enums\NumberingMode;
use App\Exceptions\ExchangeRateUnavailable;
use App\Jobs\SendDocumentEmail;
use App\Mail\DocumentMailer;
use App\Models\Customer;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentActivity;
use App\Services\CustomerReminders;
use App\Services\DocumentTermsResolver;
use App\Services\EstimateToInvoiceConverter;
use App\Services\InvoiceCreator;
use App\Services\InvoiceDraftBuilder;
use App\Services\PaymentService;
use App\Services\TdsTcsCalculator;
use App\Support\EmailRecipients;
use App\Support\InvoiceListFilters;
use App\Support\InvoiceListSort;
use App\Support\InvoiceListSummary;
use App\ValueObjects\ContactCollection;
use App\ValueObjects\InvoiceInput;
use App\ValueObjects\InvoiceLineInput;
use App\ValueObjects\InvoiceTotals;
use App\ValueObjects\SuggestedTerms;
use App\ValueObjects\TdsPreset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class InvoiceController extends Controller
{
    /**
     * Page sizes the list offers. Anything else in `per_page` -- a hand-edited
     * URL, an old bookmark -- falls back to the default rather than letting a
     * request page through thousands of documents at once.
     */
    private const LIST_PAGE_SIZES = [10, 25, 50];

    private const LIST_DEFAULT_PAGE_SIZE = 25;

    public function __construct(
        private readonly InvoiceCreator $invoiceCreator,
        private readonly InvoiceNumberingServiceInterface $numberingService,
        private readonly TdsTcsCalculator $tdsTcsCalculator,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Invoice::class);

        $query = Invoice::with([
            'customer',
            'organizationLocation.locatable',
            'customerLocation.locatable',
            'latestEmailDelivery',
        ]);

        $type = in_array($request->type, ['invoice', 'estimate'], true) ? $request->type : null;

        if ($type) {
            $query->where('type', $type);
        }

        // Only a status the tab offers is applied. Anything else -- Paid on the
        // Estimates tab, say, from an old link -- would leave the list empty
        // under a select that shows nothing chosen, so it is dropped instead.
        $status = $request->string('status')->value();
        $status = array_key_exists($status, InvoiceStatus::options($type)) ? $status : null;

        if ($status) {
            $query->where('status', $status);
        }

        $listFilters = InvoiceListFilters::fromRequest($request, $request->user()->currentTeam);
        $listFilters->apply($query);

        $sort = InvoiceListSort::fromRequest($request);
        $sort->apply($query);

        // `remaining_balance` is an accessor and `is_overdue` is derived, so
        // neither is serialised by default. The list needs both per row: Total
        // alone overstates what is collectable on a part-paid document, and
        // without the overdue age an invoice months late is indistinguishable
        // from one sent yesterday, since "overdue" is not a status.
        $invoices = $query->paginate($this->listPageSize($request))->withQueryString()
            ->through(fn (Invoice $invoice) => array_merge($invoice->toArray(), [
                'remaining_balance' => $invoice->remaining_balance,
                'is_overdue' => $invoice->isOverdue(),
                'days_overdue' => $invoice->daysOverdue(),
                'is_due_today' => $invoice->isDueToday(),
                'can_remind' => $invoice->canBeReminded(),
            ]));

        return Inertia::render('Invoices/Index', [
            'invoices' => $invoices,
            'filters' => [
                'type' => $type,
                'status' => $status,
                ...$listFilters->toArray(),
                ...$sort->toArray(),
                // The size actually used, so a rejected value does not linger
                // in the picker.
                'per_page' => $invoices->perPage(),
            ],
            'pageSizes' => [
                'options' => self::LIST_PAGE_SIZES,
                'default' => self::LIST_DEFAULT_PAGE_SIZE,
            ],
            'filterOptions' => $listFilters->options(),
            // The whole organization, not the filtered list: the strip is the
            // overview the filters drill into, so it holds still as they change.
            'summary' => InvoiceListSummary::for($request->user()->currentTeam),
            // All three at once, so switching tabs can swap the filter's
            // options -- and clear a status the new tab does not have -- before
            // the request rather than after it. "All" lists both types, so it
            // offers every status either can have.
            'statusOptionsByTab' => [
                'all' => InvoiceStatus::options(),
                'invoice' => InvoiceStatus::options('invoice'),
                'estimate' => InvoiceStatus::options('estimate'),
            ],
            'aiDrafting' => InvoiceDraftBuilder::isAvailableFor($request->user()->currentTeam),
            // Trash is linked from under the list, and only when it holds
            // something, so the page says how much is in it. Both types, as
            // Trash opens on "All".
            'trashedCount' => Invoice::onlyTrashed()->count(),
        ]);
    }

    /**
     * The page size asked for, if it is one the list offers.
     *
     * A bad value is ignored the way a bad `type` filter is, not rejected: this
     * is a GET for a list, and an error page is a worse answer to a stale
     * bookmark than the default page size.
     */
    private function listPageSize(Request $request): int
    {
        $requested = $request->query('per_page');

        if (is_string($requested) && ctype_digit($requested) && in_array((int) $requested, self::LIST_PAGE_SIZES, true)) {
            return (int) $requested;
        }

        return self::LIST_DEFAULT_PAGE_SIZE;
    }

    /**
     * The document as a page in its own right.
     *
     * Until now the only way to read an invoice was to open the edit form —
     * a form built for changing a document, used to answer questions that
     * only require looking at one: what is still owed, whether it ever
     * reached the customer, what was paid and when.
     */
    public function show(Invoice $invoice, CustomerReminders $reminders): Response
    {
        $this->authorize('view', $invoice);

        $invoice->load([
            'items',
            'customer',
            'organization',
            'organizationLocation',
            'customerLocation',
            'customerShippingLocation',
            // Newest first in both cases: the page is read top-down and the
            // most recent payment and send attempt are what gets looked up.
            'payments' => fn ($query) => $query->orderByDesc('payment_date')->orderByDesc('id'),
            'emailDeliveries' => fn ($query) => $query->latest(),
        ]);

        return Inertia::render('Invoices/Show', [
            // The same three derived values the listing needs, for the same
            // reason: `remaining_balance` is an accessor and the overdue age is
            // computed, so neither is serialised, and "overdue" is not a status.
            'invoice' => array_merge($invoice->toArray(), [
                'remaining_balance' => $invoice->remaining_balance,
                'is_overdue' => $invoice->isOverdue(),
                'days_overdue' => $invoice->daysOverdue(),
                'is_due_today' => $invoice->isDueToday(),
                'can_remind' => $invoice->canBeReminded(),
                // Both are methods, so neither survives toArray(), and the tax
                // one rounds. Recomputing them in the browser would risk a line
                // that disagrees by a paisa with the PDF of the same document.
                'items' => $invoice->items
                    ->map(fn (InvoiceItem $item): array => array_merge($item->toArray(), [
                        'line_total' => $item->getLineTotal(),
                        'tax_amount' => $item->getTaxAmount(),
                    ]))
                    ->all(),
            ]),
            'attachments' => $invoice->attachmentsForDisplay(),
            // Who recorded, edited or deleted a payment, newest first and
            // capped: the page shows the latest few, not the whole table.
            'paymentActivity' => $invoice->paymentActivities()
                ->forOrganization($invoice->organization_id)
                ->with('organization')
                ->newestFirst()
                ->limit(PaymentActivity::SHOWN)
                ->get()
                ->map(fn (PaymentActivity $entry): array => $entry->forPage())
                ->all(),
            // Signed and expiring, so it is minted here rather than built from
            // the ULID in the browser. The lifetime is for the email history,
            // which says how long the links it sent last.
            'shareLink' => $invoice->shareLink()->toArray(),
            'shareLinkDays' => config('app.share_link_days'),
            // A send lands here before the worker has done anything. While this
            // holds, the page asks InvoiceEmailStatusController until it settles.
            'emailSending' => $invoice->hasEmailInProgress(),
            // Record payment is offered only where PaymentService would take it.
            'acceptsPayments' => $invoice->acceptsPayments(),
            // Offered from the reminder dialog when the customer owes on others too.
            'customerReminder' => $invoice->canBeReminded() && $invoice->customer
                ? $reminders->draft($invoice->customer, minimum: 2)
                : null,
            // Model methods rather than attributes, so they do not survive
            // toArray() and have to be passed explicitly.
            //
            // hasShippingAddress() is specifically "a shipping address that is
            // not the billing one". Most documents ship where they bill, and
            // without this the page prints the same address twice under two
            // headings, which reads as a second fact when it is not one.
            'hasShippingAddress' => $invoice->hasShippingAddress(),
            'paymentTermsLabel' => $invoice->paymentTermsLabel(),
            'placeOfSupplyLabel' => $invoice->placeOfSupplyLabel(),
            // Whether the state is a fact this document can carry at all --
            // the same terms the form offers it on. The label above is null
            // both when it does not apply and when it was simply never set,
            // and the page says different things about the two.
            'placeOfSupplyApplies' => $invoice->organization?->country_code === Country::IN
                && ! $invoice->customer?->isOverseas(),
            'tdsLabel' => $invoice->tdsLabel(),
            'tcsLabel' => $invoice->tcsLabel(),
            'tdsPresets' => $this->tdsPresets($invoice),
            'taxLabels' => Country::taxLabels(),
            // Addresses render through formatLocationLine(), which resolves a
            // country code to its name from this map.
            'countryNames' => Country::names(),
        ]);
    }

    public function create(Request $request, InvoiceDraftBuilder $drafts, DocumentTermsResolver $terms): Response
    {
        $this->authorize('create', Invoice::class);

        $user = $request->user();
        $organization = $user->currentTeam;
        $type = $request->routeIs('estimates.create') ? 'estimate' : 'invoice';

        // "Duplicate" lands here with ?from={invoice}. The source is only a
        // template for the form — nothing is persisted until the user saves,
        // so the number is minted by store() from the numbering series like
        // any other new document. The global scope keeps this org-scoped.
        $source = $request->filled('from')
            ? Invoice::with('items')->findOrFail($request->integer('from'))
            : null;

        $customers = $organization
            ? Customer::where('organization_id', $organization->id)->with('primaryLocation', 'locations')->get()
            : collect();

        $organizationLocations = $organization
            ? Location::where('locatable_type', Organization::class)->where('locatable_id', $organization->id)->get()
            : collect();

        $taxOptions = $organization?->country_code?->taxOptions() ?? [];

        $numberingSeries = collect();
        if ($organization && $type === 'invoice') {
            $numberingSeries = $this->numberingService->getSeriesForOrganization($organization);
        }

        $defaultSeriesId = $numberingSeries->where('is_default', true)->first()?->id
            ?? $numberingSeries->first()?->id;

        $defaults = [
            'organization_id' => $organization?->id,
            'organization_location_id' => $organization?->primary_location_id,
            'invoice_numbering_series_id' => $defaultSeriesId,
            'issued_at' => now()->format('Y-m-d'),
            // An invoice is due when it is raised ("Due on Receipt") unless the
            // user picks a term; an estimate's date is how long it stays valid.
            'due_at' => now()->addDays($type === 'estimate' ? 30 : 0)->format('Y-m-d'),
            'currency' => $organization?->currency?->value ?? 'INR',
            ...(new SuggestedTerms((string) $organization?->default_terms))->toArray(),
        ];

        if ($source) {
            $defaults = array_merge($defaults, $this->buildDuplicateDefaults($source, $customers));
        }

        // "New invoice" on a customer's page lands here with ?customer={id}.
        // Only a live customer of this organization is taken; any other id is
        // ignored and the form opens blank, as it would without one.
        $customer = ! $source && ! $request->filled('draft') && $request->filled('customer')
            ? $customers->firstWhere('id', $request->integer('customer'))
            : null;

        if ($customer && $organization) {
            $defaults = array_merge($defaults, $this->buildCustomerDefaults($customer), $terms->for($organization, $type, $customer)->toArray());
        }

        // Drafted from a document by InvoiceDraftController. A customer
        // archived since then is dropped, as the form only offers live ones.
        $draft = $request->filled('draft')
            ? $drafts->recall($user, $request->string('draft')->value())
            : null;

        if ($draft) {
            $draftDefaults = $customers->contains('id', $draft->defaults['customer_id'] ?? null)
                ? $draft->defaults
                : Arr::except($draft->defaults, ['customer_id', 'customer_location_id', 'customer_shipping_location_id', 'place_of_supply', 'email_recipients', 'currency', 'terms', 'terms_from']);

            $defaults = array_merge($defaults, $draftDefaults);
        }

        // A duplicated or drafted document's location or numbering series
        // archived or switched off since gives way to the usual one, as the
        // form's selects only offer live records.
        if (! $organizationLocations->contains('id', $defaults['organization_location_id'])) {
            $defaults['organization_location_id'] = $organization?->primary_location_id;
        }

        if (! $numberingSeries->contains('id', $defaults['invoice_numbering_series_id'])) {
            $defaults['invoice_numbering_series_id'] = $defaultSeriesId;
        }

        return Inertia::render('Invoices/Create', [
            'type' => $type,
            'attachments' => [],
            'customers' => $customers,
            'organizationLocations' => $organizationLocations,
            'taxOptions' => $taxOptions,
            'numberingSeries' => $numberingSeries,
            'statusOptions' => InvoiceStatus::options($type),
            'taxLabels' => Country::taxLabels(),
            'indianStates' => $organization?->country_code === Country::IN
                ? IndianState::options()
                : [],
            'defaults' => $defaults,
            'aiDrafting' => InvoiceDraftBuilder::isAvailableFor($organization),
            'draft' => $draft ? ['source' => $draft->source, 'warnings' => $draft->warnings] : null,
        ]);
    }

    /**
     * Pre-fill values for a create form opened for a customer.
     *
     * Everything the form would fill in had the customer been picked from
     * its select. It fills them in only when the select changes, not from the
     * value it opens with, so a customer passed in without them would leave
     * the billing address empty and Save failing on a field it hides.
     *
     * @return array<string, mixed>
     */
    private function buildCustomerDefaults(Customer $customer): array
    {
        $locationId = $customer->locations->firstWhere('id', $customer->primary_location_id)?->id
            ?? $customer->locations->first()?->id;

        return [
            'customer_id' => $customer->id,
            'customer_location_id' => $locationId,
            'customer_shipping_location_id' => $locationId,
            'place_of_supply' => $customer->place_of_supply ?? '',
            'email_recipients' => EmailRecipients::normalize($customer->emails?->getEmails() ?? []),
            ...($customer->currency ? ['currency' => $customer->currency->value] : []),
        ];
    }

    /**
     * Pre-fill values for a create form seeded from an existing document.
     *
     * Only the parts of the document a user would retype are carried over.
     * Deliberately excluded: the invoice number and its series sequence (minted
     * on save), the status (a copy starts as a draft), the issue and due dates
     * (a copy is a new document issued today), and the totals, currency and
     * exchange rate (all recomputed by store() from the items, the customer and
     * the save date).
     *
     * References to archived customers and locations are dropped rather than
     * pre-filled, because the form's selects only offer live records.
     *
     * @param  Collection<int, Customer>  $customers
     * @return array<string, mixed>
     */
    private function buildDuplicateDefaults(Invoice $source, Collection $customers): array
    {
        $customer = $customers->firstWhere('id', $source->customer_id);
        $customerLocationIds = $customer?->locations->pluck('id') ?? collect();

        $keepLocation = fn (?int $id) => $id !== null && $customerLocationIds->contains($id)
            ? $id
            : null;

        return [
            'customer_id' => $customer?->id,
            'customer_location_id' => $keepLocation($source->customer_location_id),
            'customer_shipping_location_id' => $keepLocation($source->customer_shipping_location_id),
            'subject' => $source->subject ?? '',
            'order_number' => $source->order_number ?? '',
            'place_of_supply' => $source->place_of_supply ?? '',
            ...$source->carriedDefaults(),
            ...SuggestedTerms::fromInvoice($source)->toArray(),
            'items' => $source->items->map(fn (InvoiceItem $item) => [
                'description' => $item->description,
                'sac_code' => $item->sac_code,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'tax_rate' => $item->tax_rate,
            ])->all(),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Invoice::class);

        $user = $request->user();
        $organizationId = $request->input('organization_id');

        abort_unless(
            $user->allTeams()->contains('id', $organizationId),
            403,
            'Unauthorized organization access.'
        );

        $validated = $request->validate(array_merge($this->sharedInvoiceRules($request), [
            'organization_id' => ['required', 'exists:teams,id'],
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')->where('organization_id', $organizationId),
            ],
            'organization_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Organization::class)
                    ->where('locatable_id', $organizationId),
            ],
            'customer_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Customer::class)
                    ->where('locatable_id', $request->input('customer_id')),
            ],
            'customer_shipping_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Customer::class)
                    ->where('locatable_id', $request->input('customer_id')),
            ],
            'invoice_numbering_series_id' => ['nullable', 'exists:invoice_numbering_series,id'],
        ]), $this->sharedInvoiceMessages($request));

        $this->guardAttachmentsTotalSize($request->file('attachments', []));

        try {
            $invoice = $this->invoiceCreator->create(InvoiceInput::fromValidated($validated), NumberingMode::Lenient);
        } catch (ExchangeRateUnavailable $e) {
            throw $this->exchangeRateUnavailableError($e);
        }

        $this->syncInvoiceAttachments($invoice, $request);

        // "Save & Send" from the create form posts with ?send=1. Carry the flag
        // onto the edit redirect so the form reopens the email composer there.
        return redirect()->route('invoices.edit', array_merge(
            ['invoice' => $invoice->id],
            $request->boolean('send') ? ['send' => 1] : [],
        ))->with('success', "{$invoice->typeLabel()} created successfully.");
    }

    public function edit(Request $request, Invoice $invoice, CustomerReminders $reminders): Response
    {
        $this->authorize('update', $invoice);

        $invoice->load(['items', 'organizationLocation', 'customerLocation', 'customerShippingLocation', 'customer.locations', 'organization', 'payments']);

        $user = $request->user();
        $organization = $invoice->organization ?? $user->currentTeam;
        abort_unless($organization, 403, __('messages.authorization.no_organization_context'));

        $customers = Customer::where('organization_id', $organization->id)
            ->with('primaryLocation', 'locations')
            ->get();

        if ($invoice->customer_id && ! $customers->contains('id', $invoice->customer_id)) {
            $archivedCustomer = Customer::withTrashed()
                ->where('organization_id', $organization->id)
                ->where('id', $invoice->customer_id)
                ->with('primaryLocation', 'locations')
                ->first();

            if ($archivedCustomer) {
                $customers->push($archivedCustomer);
            }
        }

        $referencedLocationIds = array_filter([
            $invoice->customer_location_id,
            $invoice->customer_shipping_location_id,
        ]);

        if ($invoice->customer_id && $referencedLocationIds) {
            $archived = Location::onlyTrashed()
                ->whereIn('id', $referencedLocationIds)
                ->where('locatable_type', Customer::class)
                ->where('locatable_id', $invoice->customer_id)
                ->get();

            if ($archived->isNotEmpty()) {
                $invoiceCustomer = $customers->firstWhere('id', $invoice->customer_id);
                if ($invoiceCustomer) {
                    $invoiceCustomer->setRelation(
                        'locations',
                        $invoiceCustomer->locations->concat($archived)
                    );
                }
            }
        }

        $organizationLocations = Location::where('locatable_type', Organization::class)
            ->where('locatable_id', $organization->id)
            ->get();

        $taxOptions = $organization->country_code?->taxOptions() ?? [];

        $numberingSeries = collect();
        if ($invoice->type === 'invoice') {
            $numberingSeries = $this->numberingService->getSeriesForOrganization($organization);
        }

        $correctedStatus = $invoice->correctedStatus();

        return Inertia::render('Invoices/Edit', [
            'invoice' => $invoice,
            'attachments' => $invoice->attachmentsForDisplay(),
            'shareLink' => $invoice->shareLink()->toArray(),
            // Remind, as on the detail page. It emails the saved invoice.
            'reminder' => $invoice->canBeReminded() ? [
                'template_type' => ($invoice->isOverdue() ? EmailTemplateType::InvoiceOverdue : EmailTemplateType::InvoiceReminder)->value,
                'customer' => $invoice->customer ? $reminders->draft($invoice->customer, minimum: 2) : null,
            ] : null,
            // Record Payment is offered only where PaymentService would take it.
            'acceptsPayments' => $invoice->acceptsPayments(),
            'customers' => $customers,
            'organizationLocations' => $organizationLocations,
            'taxOptions' => $taxOptions,
            'numberingSeries' => $numberingSeries,
            'statusOptions' => InvoiceStatus::options($invoice->type),
            // A saved status the select no longer offers (an invoice left
            // "Accepted") would render as a blank select and fail validation
            // on the next save. The form opens on this one instead and says
            // what it replaced; nothing changes until the user saves.
            'statusCorrection' => $correctedStatus ? [
                'from' => $invoice->status->value,
                'from_label' => $invoice->status->label(),
                'to' => $correctedStatus->value,
                'to_label' => $correctedStatus->label(),
            ] : null,
            'taxLabels' => Country::taxLabels(),
            'indianStates' => $organization?->country_code === Country::IN
                ? IndianState::options()
                : [],
            'tdsPresets' => $this->tdsPresets($invoice),
            // Save & Send and Remind wait while this holds; the page then asks
            // InvoiceEmailStatusController until the send settles.
            'emailSending' => $invoice->hasEmailInProgress(),
        ]);
    }

    /**
     * One-click TDS rates for the payment dialog, for the same customers the
     * invoice form offers TDS on.
     *
     * @return list<array{section: string, label: string, rate: int}>
     */
    private function tdsPresets(Invoice $invoice): array
    {
        $organization = $invoice->organization;

        if ($organization?->country_code !== Country::IN || $invoice->customer?->isOverseas()) {
            return [];
        }

        return array_map(
            fn (TdsPreset $preset): array => $preset->toArray(),
            TdsPreset::forPayeePan($organization->pan()),
        );
    }

    public function update(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('update', $invoice);

        // The form posts the document's own type with every save, so a
        // different one only comes from a request built by hand. Relabelling
        // an estimate as an invoice would skip the numbering series and leave
        // no estimate behind; the converter creates a new invoice instead.
        if ($request->filled('type') && $request->input('type') !== $invoice->type) {
            throw ValidationException::withMessages([
                'type' => $invoice->isEstimate()
                    ? 'An estimate can\'t be changed into an invoice. Use Convert to invoice, which creates a new invoice from it.'
                    : 'An invoice can\'t be changed into an estimate.',
            ]);
        }

        $organizationId = $invoice->organization_id;

        $validated = $request->validate(array_merge($this->sharedInvoiceRules($request), [
            'customer_id' => [
                'required',
                Rule::exists('customers', 'id')->where('organization_id', $organizationId),
            ],
            'organization_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Organization::class)
                    ->where('locatable_id', $organizationId),
            ],
            'customer_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Customer::class)
                    ->where('locatable_id', $request->input('customer_id')),
            ],
            'customer_shipping_location_id' => [
                'required',
                Rule::exists('locations', 'id')
                    ->where('locatable_type', Customer::class)
                    ->where('locatable_id', $request->input('customer_id')),
            ],
        ]), $this->sharedInvoiceMessages($request));

        if (($validated['tds_rate'] ?? 0) > 0 && $invoice->payments()->where('tds_amount', '>', 0)->exists()) {
            throw ValidationException::withMessages([
                'tds_rate' => 'The TDS is already recorded on a payment. Remove it there before adding it to the invoice.',
            ]);
        }

        $this->guardAttachmentsTotalSize($request->file('attachments', []));

        DB::transaction(function () use ($invoice, $validated) {
            $totals = $this->calculateTotals($validated['items']);

            $customer = Customer::find($validated['customer_id']);
            $currency = $customer?->currency?->value;
            $issuedAt = ! empty($validated['issued_at']) ? now()->parse($validated['issued_at']) : now();
            $orgCurrency = $invoice->organization?->currency?->value;
            // Only re-resolve when something that determines the rate actually
            // moved. Re-resolving on every edit would make changing a
            // description fail for an old invoice whose date has no stored
            // rate, and would overwrite a rate someone had corrected by hand.
            $rateInputsChanged = $currency !== $invoice->currency?->value
                || $invoice->issued_at === null
                || ! $issuedAt->isSameDay($invoice->issued_at);

            $exchangeRate = $rateInputsChanged
                ? $this->resolveExchangeRate($currency, $orgCurrency, $issuedAt)
                : $invoice->exchange_rate;

            $sourceTaxes = $this->tdsTcsCalculator->compute(
                $totals->subtotal,
                $totals->tax,
                $validated['tds_rate'] ?? null,
                $validated['tcs_rate'] ?? null,
            );

            $invoice->update([
                'customer_id' => $validated['customer_id'],
                'organization_location_id' => $validated['organization_location_id'],
                'customer_location_id' => $validated['customer_location_id'],
                'customer_shipping_location_id' => $validated['customer_shipping_location_id'],
                'status' => $validated['status'],
                'issued_at' => ! empty($validated['issued_at']) ? now()->parse($validated['issued_at']) : null,
                'due_at' => ! empty($validated['due_at']) ? now()->parse($validated['due_at']) : null,
                'subtotal' => $totals->subtotal,
                'tax' => $totals->tax,
                'total' => $sourceTaxes['total'],
                'currency' => $currency,
                'place_of_supply' => $customer?->isOverseas() ? null : ($validated['place_of_supply'] ?? null),
                'tds_rate' => $validated['tds_rate'] ?? null,
                'tds_amount' => $sourceTaxes['tds_amount'],
                'tds_section' => $validated['tds_section'] ?? null,
                'tcs_rate' => $validated['tcs_rate'] ?? null,
                'tcs_amount' => $sourceTaxes['tcs_amount'],
                'tcs_section' => $validated['tcs_section'] ?? null,
                'exchange_rate' => $exchangeRate,
                'subject' => $validated['subject'] ?? null,
                'order_number' => $validated['order_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'email_recipients' => EmailRecipients::normalize($validated['email_recipients'] ?? []),
            ]);

            // Sync items: delete all, recreate
            $invoice->items()->delete();

            $this->persistItems($invoice, $validated['items']);
            $this->applyGstBreakdown($invoice);

            // An edit can move the total past what has been paid; the form's
            // status would otherwise keep reading "Partially Paid".
            if ($invoice->status !== InvoiceStatus::VOID && $invoice->payments()->exists()) {
                $invoice->recalculatePaymentStatus();
            }
        });

        $this->syncInvoiceAttachments($invoice, $request);

        return back()->with('success', "{$invoice->typeLabel()} updated successfully.");
    }

    public function sendEmail(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('send', $invoice);

        $validated = $request->validate([
            'recipients' => ['required', 'array', 'min:1'],
            'recipients.*' => ['required', 'email'],
            'cc' => ['nullable', 'array'],
            'cc.*' => ['nullable', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'attach_pdf' => ['boolean'],
            'include_view_online_button' => ['boolean'],
            'template_type' => ['nullable', Rule::enum(EmailTemplateType::class)->only(EmailTemplateType::forDocumentType($invoice->type))],
            'attachment_ids' => ['nullable', 'array'],
            'attachment_ids.*' => ['integer'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => self::ATTACHMENT_FILE_RULES,
        ], [
            'attachments.max' => 'You may attach at most 10 files.',
            'attachments.*.max' => 'Each attachment must be 10MB or smaller.',
            'attachments.*.mimes' => 'Unsupported file type.',
        ]);

        $this->guardAttachmentsTotalSize($request->file('attachments', []));

        $extraAttachments = $this->resolveEmailAttachments($invoice, $request, $validated['attachment_ids'] ?? []);

        $contacts = collect($validated['recipients'])->map(fn ($email) => [
            'name' => '',
            'email' => trim($email),
        ])->toArray();

        $contactCollection = new ContactCollection($contacts);
        $ccEmails = array_map('trim', $validated['cc'] ?? []);

        $mailable = new DocumentMailer(
            $invoice,
            $contactCollection,
            $validated['subject'],
            $ccEmails,
            $validated['body'],
            (bool) ($validated['attach_pdf'] ?? config('app.invoice_email.attach_pdf')),
            $extraAttachments,
            (bool) ($validated['include_view_online_button'] ?? config('app.invoice_email.include_view_online_button')),
        );

        // The send is queued, so nothing has actually gone out yet. Record the
        // attempt now and let SendDocumentEmail write the outcome; the invoice
        // is promoted to SENT there, on success only.
        $delivery = EmailDelivery::create([
            'organization_id' => $invoice->organization_id,
            'invoice_id' => $invoice->id,
            'mailable_type' => DocumentMailer::class,
            'mode' => 'platform',
            'template_type' => $validated['template_type'] ?? null,
            'status' => EmailDeliveryStatus::QUEUED,
            'recipients' => $contactCollection->getEmails(),
            'queued_at' => now(),
        ]);

        SendDocumentEmail::dispatch($delivery, $mailable);

        // Merge the sent addresses into the invoice's remembered recipients:
        // everything sent becomes a checked entry (new addresses appended), and
        // anything remembered but not sent this time is kept but unchecked — so
        // the next send and the invoice form both pre-select who this went to.
        $invoice->email_recipients = EmailRecipients::merge(
            $invoice->email_recipients ?? [],
            $validated['recipients'],
        );

        $invoice->save();

        // The document page, not back: the editor shows nothing of a send, so
        // the person was left on an unchanged form while the worker started.
        // The page shows the send in progress and updates once it settles.
        return redirect()
            ->route('invoices.show', $invoice)
            ->with('success', "Sending the {$invoice->type}.");
    }

    /**
     * Persist any newly uploaded files onto the invoice, then resolve the set of
     * attachments to send: the kept invoice attachments (by id) plus the new
     * uploads. Excluding an existing attachment in the email editor only omits
     * it from this send — it stays on the invoice.
     *
     * @param  array<int, int|string>  $keepIds
     * @return array<int, array{disk: string, path: string, name: string, mime: string}>
     */
    private function resolveEmailAttachments(Invoice $invoice, Request $request, array $keepIds): array
    {
        $keepIds = array_map('intval', $keepIds);

        $kept = $invoice->getMedia('attachments')
            ->whereIn('id', $keepIds);

        $added = collect($request->file('attachments', []))
            ->map(fn (UploadedFile $file) => $invoice->addMedia($file)->toMediaCollection('attachments'));

        return $kept->concat($added)
            ->map(fn (Media $media) => [
                'disk' => $media->disk,
                'path' => $media->getPathRelativeToRoot(),
                'name' => $media->file_name,
                'mime' => $media->mime_type ?? 'application/octet-stream',
            ])
            ->values()
            ->all();
    }

    /**
     * Stream/redirect to an invoice attachment for viewing, guarding that the
     * media belongs to this invoice's attachments collection.
     */
    public function showAttachment(Invoice $invoice, Media $media): RedirectResponse
    {
        $this->authorize('view', $invoice);

        abort_unless(
            $media->model_type === Invoice::class
                && (int) $media->model_id === $invoice->id
                && $media->collection_name === 'attachments',
            404
        );

        $disk = Storage::disk($media->disk);

        $url = $disk->providesTemporaryUrls()
            ? $media->getTemporaryUrl(now()->addMinutes(5))
            : $media->getUrl();

        return redirect($url);
    }

    /**
     * Move a document to Trash, and offer the way back in the same message.
     *
     * A soft delete is reversible, but the only route back used to be a visit
     * to Trash. The `restore` flash carries the restore URL so the message can
     * undo it in place. It is left out when the user could not use it: restoring
     * is authorized separately from deleting, and a button that answers 403
     * would be worse than none.
     */
    public function destroy(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('delete', $invoice);

        $invoice->delete();

        // Not back(): the only place a document is deleted from is its own
        // page, and that page 404s the moment the record is soft-deleted.
        $redirect = redirect()->route('invoices.index')
            ->with('success', "{$invoice->typeLabel()} {$invoice->invoice_number} moved to Trash.");

        if ($request->user()->can('restore', $invoice)) {
            $redirect->with('restore', route('invoices.restore', $invoice, absolute: false));
        }

        return $redirect;
    }

    public function trash(Request $request): Response
    {
        $this->authorize('viewAny', Invoice::class);

        $query = Invoice::onlyTrashed()->with([
            'customer',
            'organizationLocation.locatable',
            'customerLocation.locatable',
        ]);

        if ($request->filled('type') && in_array($request->type, ['invoice', 'estimate'])) {
            $query->where('type', $request->type);
        }

        $invoices = $query->latest('deleted_at')->paginate(10)->withQueryString();

        return Inertia::render('Invoices/Trash', [
            'invoices' => $invoices,
            'filters' => [
                'type' => $request->type,
            ],
        ]);
    }

    public function restore(Invoice $invoice): RedirectResponse
    {
        $this->authorize('restore', $invoice);

        $label = $invoice->typeLabel();

        $invoice->restore();

        return back()->with('success', "{$label} restored successfully.");
    }

    public function forceDestroy(Invoice $invoice): RedirectResponse
    {
        $this->authorize('forceDelete', $invoice);

        $label = $invoice->typeLabel();

        $invoice->items()->delete();
        $invoice->forceDelete();

        return back()->with('success', "{$label} permanently deleted.");
    }

    /**
     * Open a create form seeded from an existing document.
     *
     * Duplicating deliberately persists nothing: it hands the user an unsaved
     * copy to review. The number is therefore minted by store() from the
     * numbering series when they save, so abandoning the form neither leaves a
     * stray draft behind nor burns a sequence number.
     */
    public function duplicate(Invoice $invoice): RedirectResponse
    {
        // Duplicating leads to a new document, so it is a create — not a read.
        // The source is already org-scoped via the global scope.
        $this->authorize('create', Invoice::class);

        $route = $invoice->isEstimate() ? 'estimates.create' : 'invoices.create';

        // The create form looks identical whether it is blank or seeded, so say
        // which document is being copied and that it is not saved yet.
        return redirect()->route($route, ['from' => $invoice->id])
            ->with('info', "Reviewing a copy of {$invoice->invoice_number}. Save to create it.");
    }

    public function convertEstimate(Invoice $invoice, EstimateToInvoiceConverter $converter): RedirectResponse
    {
        $this->authorize('update', $invoice);

        if ($invoice->type !== 'estimate') {
            return back()->with('error', 'Only estimates can be converted to invoices.');
        }

        try {
            $newInvoice = $converter->convert($invoice);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', 'Unable to convert estimate: '.$e->getMessage());
        }

        return redirect()->route('invoices.edit', $newInvoice->id)
            ->with('success', 'Estimate converted to invoice successfully.');
    }

    public function downloadPdf(Invoice $invoice, PdfServiceInterface $pdfService): mixed
    {
        $this->authorize('downloadPdf', $invoice);

        return $invoice->isInvoice()
            ? $pdfService->downloadInvoicePdf($invoice)
            : $pdfService->downloadEstimatePdf($invoice);
    }

    public function recordPayment(Request $request, Invoice $invoice, PaymentService $payments): RedirectResponse
    {
        $this->authorize('update', $invoice);

        // Before the fields: a void invoice or an estimate is refused whatever
        // was typed, and saying why beats a list of field errors.
        $this->assertPayable($payments, $invoice);

        $payments->recordPayment($invoice, $this->validatedPayment($request, $invoice, $payments));

        return back()->with('success', 'Payment recorded.');
    }

    /**
     * Correct a recorded payment: amount, TDS, the amount the bank credited,
     * date, method, reference, notes. The invoice and the currency do not change.
     *
     * Open on a void invoice, like deleting, as a correction to a payment
     * recorded before it was voided; the invoice stays void. Estimates never
     * take payments, so there is nothing on one to edit.
     */
    public function updatePayment(Request $request, Invoice $invoice, Payment $payment, PaymentService $payments): RedirectResponse
    {
        $this->authorize('update', $invoice);

        // Payment is not org-scoped, so ensure it actually belongs to this invoice.
        abort_unless($payment->invoice_id === $invoice->id, 404);

        $this->assertEditable($payments, $invoice);

        $payments->updatePayment($payment, $this->validatedPayment($request, $invoice, $payments));

        return back()->with('success', __('messages.notifications.payment_updated'));
    }

    /**
     * What recording and editing a payment both accept: the same fields, the
     * same limits, and the same two refusals, so the two cannot drift apart.
     *
     * The TDS refusal goes by the invoice's own TDS (`hasTds()`), not by TDS on
     * its payments. InvoiceController::update() refuses invoice TDS once a
     * payment carries it, so an invoice with TDS on a payment has none of its
     * own, and that payment's TDS stays editable.
     *
     * @return array{amount: int, tds_amount: int, tds_section: ?string, received_amount: ?int, payment_date: string, payment_method: ?string, reference: ?string, notes: ?string}
     */
    private function validatedPayment(Request $request, Invoice $invoice, PaymentService $payments): array
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:0'],
            'tds_amount' => ['nullable', 'integer', 'min:0'],
            'tds_section' => ['nullable', 'string', 'max:20'],
            // What the bank credited, in the organization's currency. Whether
            // this invoice can take one is the service's rule, below.
            'received_amount' => ['nullable', 'integer'],
            'payment_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $tdsAmount = (int) ($validated['tds_amount'] ?? 0);
        $receivedAmount = isset($validated['received_amount']) ? (int) $validated['received_amount'] : null;

        if ($tdsAmount > 0 && $invoice->hasTds()) {
            throw ValidationException::withMessages([
                'tds_amount' => 'This invoice already deducts TDS from its total.',
            ]);
        }

        if ($validated['amount'] + $tdsAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Enter the amount received or the TDS deducted.',
            ]);
        }

        try {
            $payments->assertReceivedAmount($invoice, (int) $validated['amount'], $receivedAmount);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['received_amount' => $e->getMessage()]);
        }

        return [
            'amount' => (int) $validated['amount'],
            'tds_amount' => $tdsAmount,
            'tds_section' => $validated['tds_section'] ?? null,
            'received_amount' => $receivedAmount,
            'payment_date' => $validated['payment_date'],
            'payment_method' => $validated['payment_method'] ?? null,
            'reference' => $validated['reference'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];
    }

    /**
     * Deleting stays open on a void invoice, as a correction to a payment
     * recorded before it was voided; the invoice stays void.
     */
    public function deletePayment(Invoice $invoice, Payment $payment, PaymentService $payments): RedirectResponse
    {
        // Deleting a payment is destructive financial data removal → delete perm.
        $this->authorize('delete', $invoice);

        // Payment is not org-scoped, so ensure it actually belongs to this invoice.
        abort_unless($payment->invoice_id === $invoice->id, 404);

        $payments->deletePayment($payment);

        return back()->with('success', 'Payment deleted.');
    }

    /** PaymentService's refusal, as an error the payment form can show. */
    private function assertPayable(PaymentService $payments, Invoice $invoice): void
    {
        try {
            $payments->assertPayable($invoice);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
    }

    /** The same, for an edit. */
    private function assertEditable(PaymentService $payments, Invoice $invoice): void
    {
        try {
            $payments->assertEditable($invoice);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }
    }

    /*
     * update() rewrites an existing invoice through the four helpers below.
     * They delegate to InvoiceCreator so an edited invoice is computed exactly
     * like a new one.
     */

    /** @param array<int, array{description: string, quantity: int|string, unit_price: int|string, tax_rate?: int|string|null}> $items */
    private function calculateTotals(array $items): InvoiceTotals
    {
        return $this->invoiceCreator->totalsFor(InvoiceLineInput::listFromValidated($items));
    }

    private function applyGstBreakdown(Invoice $invoice): void
    {
        $this->invoiceCreator->applyGstBreakdown($invoice);
    }

    private function resolveExchangeRate(?string $from, ?string $to, Carbon $date): float
    {
        try {
            return $this->invoiceCreator->resolveExchangeRate($from, $to, $date);
        } catch (ExchangeRateUnavailable $e) {
            throw $this->exchangeRateUnavailableError($e);
        }
    }

    /** @param array<int, array{description: string, sac_code?: string|null, quantity: int|string, unit_price: int|string, tax_rate?: int|string|null}> $items */
    private function persistItems(Invoice $invoice, array $items): void
    {
        $this->invoiceCreator->persistItems($invoice, InvoiceLineInput::listFromValidated($items));
    }

    /**
     * A missing rate belongs on the form, beside the issue date the user can
     * change, rather than a 500 escaping. Catching it means Laravel's handler
     * never sees it, so report() would never fire and the failure would reach
     * nobody but the one person looking at the form. Report explicitly, then
     * convert.
     */
    private function exchangeRateUnavailableError(ExchangeRateUnavailable $e): ValidationException
    {
        report($e);

        return ValidationException::withMessages([
            'issued_at' => __('forms.validation.exchange_rate_unavailable', [
                'from' => $e->from,
                'to' => $e->to,
                'date' => $e->date,
            ]),
        ]);
    }

    /** @return array<string, array<int, mixed>> */
    private function sharedInvoiceRules(Request $request): array
    {
        $type = $this->postedType($request);

        return [
            'type' => ['required', 'in:invoice,estimate'],
            // Checked against the posted type because that is the type update()
            // writes too: an accepted estimate re-posted as an invoice must not
            // land as an accepted invoice. Without a valid type, the type rule
            // already fails, so any status is let through rather than adding a
            // second error about the same mistake.
            'status' => ['required', 'string', $type
                ? Rule::in(InvoiceStatus::forType($type))
                : Rule::enum(InvoiceStatus::class)],
            'issued_at' => ['required', 'date'],
            'due_at' => ['required', 'date', 'after_or_equal:issued_at'],
            'place_of_supply' => ['nullable', Rule::enum(IndianState::class)],
            'tds_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'tds_section' => ['nullable', 'string', 'max:20'],
            'tcs_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'tcs_section' => ['nullable', 'string', 'max:20'],
            'subject' => ['nullable', 'string', 'max:255'],
            'order_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'email_recipients' => ['nullable', 'array'],
            'email_recipients.*.email' => ['required', 'email'],
            'email_recipients.*.checked' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:2000'],
            'items.*.sac_code' => ['nullable', 'string', 'max:20'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'integer', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => self::ATTACHMENT_FILE_RULES,
            'removed_attachment_ids' => ['nullable', 'array'],
            'removed_attachment_ids.*' => ['integer'],
        ];
    }

    /** @return array<string, string> */
    private function sharedInvoiceMessages(Request $request): array
    {
        $type = $this->postedType($request);

        if (! $type) {
            return [];
        }

        $labels = array_map(fn (InvoiceStatus $status) => $status->label(), InvoiceStatus::forType($type));

        return [
            'status.in' => "An {$type} can only be ".Arr::join($labels, ', ', ' or ').'.',
        ];
    }

    /** @return 'invoice'|'estimate'|null */
    private function postedType(Request $request): ?string
    {
        $type = $request->input('type');

        return in_array($type, ['invoice', 'estimate'], true) ? $type : null;
    }

    /**
     * Validation rules for a single uploaded attachment, shared by the form
     * (store/update) and the email sender.
     *
     * @var array<int, string>
     */
    private const ATTACHMENT_FILE_RULES = [
        'file',
        'max:10240',
        'mimes:pdf,png,jpg,jpeg,gif,webp,doc,docx,xls,xlsx,ppt,pptx,csv,txt',
    ];

    private const ATTACHMENT_MAX_TOTAL_BYTES = 25 * 1024 * 1024;

    /**
     * Reject a batch of uploaded files whose combined size exceeds the limit.
     *
     * @param  array<int, UploadedFile>  $files
     *
     * @throws ValidationException
     */
    private function guardAttachmentsTotalSize(array $files): void
    {
        $totalBytes = collect($files)->sum(fn (UploadedFile $file) => $file->getSize());

        if ($totalBytes > self::ATTACHMENT_MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages([
                'attachments' => 'Total attachments size must not exceed 25MB.',
            ]);
        }
    }

    /**
     * Persist newly uploaded files to the invoice and delete any the user
     * removed. Removals are scoped to this invoice's attachments collection.
     */
    private function syncInvoiceAttachments(Invoice $invoice, Request $request): void
    {
        $removedIds = array_filter((array) $request->input('removed_attachment_ids', []));

        if ($removedIds) {
            $invoice->getMedia('attachments')
                ->whereIn('id', $removedIds)
                ->each(fn (Media $media) => $media->delete());
        }

        foreach ($request->file('attachments', []) as $file) {
            $invoice->addMedia($file)->toMediaCollection('attachments');
        }
    }
}
