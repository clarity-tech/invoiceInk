export type Currency =
    'INR' | 'USD' | 'EUR' | 'GBP' | 'AUD' | 'CAD' | 'SGD' | 'JPY' | 'AED';

export type InvoiceStatus =
    'draft' | 'sent' | 'accepted' | 'partially_paid' | 'paid' | 'void';

export type Country =
    'IN' | 'GB' | 'US' | 'AE' | 'AU' | 'CA' | 'SG' | 'JP' | 'DE';

export type FinancialYearType =
    'april_march' | 'january_december' | 'july_june' | 'october_september';

export type ResetFrequency = 'never' | 'yearly' | 'monthly' | 'financial_year';

export interface User {
    id: number;
    name: string;
    email: string;
    profile_photo_url: string;
    two_factor_enabled: boolean;
    current_team_id: number | null;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    all_teams?: Organization[];
    current_team?: Organization;
}

export interface Organization {
    id: number;
    name: string;
    company_name: string | null;
    currency: Currency | null;
    country_code: Country | null;
    financial_year_type: FinancialYearType | null;
    tax_number: string | null;
    registration_number: string | null;
    phone: string | null;
    phone_country: string | null;
    formatted_phone: string | null;
    website: string | null;
    notes: string | null;
    emails: Contact[];
    bank_details: BankDetails | null;
    primary_location_id: number | null;
    primary_location?: Location;
    logo_url: string | null;
    logo_thumb_url: string | null;
    setup_completed_at: string | null;
    ai_drafting_enabled: boolean;
    created_at: string;
    updated_at: string;
}

export interface Contact {
    name: string;
    email: string;
}

// A remembered recipient stored on an invoice: an email plus whether it is
// currently selected to receive the document. Covers both the customer's
// contacts and ad-hoc extras added on the invoice or in the email editor.
export interface EmailRecipient {
    email: string;
    checked: boolean;
}

export interface BankDetails {
    bank_name: string | null;
    account_name: string | null;
    account_number: string | null;
    ifsc_code: string | null;
    swift_code: string | null;
    iban: string | null;
    branch: string | null;
    routing_number: string | null;
}

export interface Location {
    id: number;
    name: string | null;
    tax_id: string | null;
    address_line_1: string;
    address_line_2: string | null;
    city: string;
    state: string;
    country: string;
    postal_code: string;
    locatable_type: string;
    locatable_id: number;
    created_at: string;
    updated_at: string;
    deleted_at?: string | null;
}

export interface Customer {
    id: number;
    name: string;
    phone: string | null;
    phone_country: string | null;
    formatted_phone: string | null;
    currency: Currency | null;
    place_of_supply: string | null;
    gst_treatment: 'domestic' | 'overseas';
    emails: Contact[];
    organization_id: number;
    primary_location_id: number | null;
    primary_location?: Location;
    locations?: Location[];
    archived_locations?: Location[];
    created_at: string;
    updated_at: string;
    deleted_at?: string | null;
}

export interface Invoice {
    id: number;
    ulid: string;
    type: 'invoice' | 'estimate';
    organization_id: number;
    customer_id: number | null;
    invoice_number: string;
    order_number: string | null;
    subject: string | null;
    status: InvoiceStatus;
    issued_at: string;
    due_at: string | null;
    currency: Currency;
    place_of_supply: string | null;
    exchange_rate: number;
    subtotal: number;
    tax: number;
    total: number;
    amount_paid: number;
    tax_type: string | null;
    /** Tax label to amount in cents, e.g. `{'CGST @ (9%)': 1800000}`. */
    tax_breakdown: Record<string, number> | null;
    tds_rate: number | null;
    tds_amount: number;
    tds_section: string | null;
    tcs_rate: number | null;
    tcs_amount: number;
    tcs_section: string | null;
    email_recipients: EmailRecipient[] | null;
    notes: string | null;
    terms: string | null;
    organization?: Organization;
    customer?: Customer;
    items?: InvoiceItem[];
    organization_location?: Location;
    customer_location?: Location;
    customer_shipping_location?: Location;
    formatted_subtotal?: string;
    formatted_tax?: string;
    formatted_total?: string;
    formatted_amount_paid?: string;
    remaining_balance?: number;
    /** Derived for the list; see InvoiceController::index(). */
    is_overdue?: boolean;
    days_overdue?: number | null;
    /** Due today and still owed: not overdue until tomorrow. */
    is_due_today?: boolean;
    /** Sent, still owed, and an invoice; see Invoice::canBeReminded(). */
    can_remind?: boolean;
    formatted_remaining_balance?: string;
    payment_percentage?: number;
    payments?: Payment[];
    latest_email_delivery?: EmailDelivery | null;
    /** Every send attempt, newest first. Loaded by InvoiceController::show(). */
    email_deliveries?: EmailDelivery[];
    created_at: string;
    updated_at: string;
    deleted_at?: string | null;
}

/** One unpaid invoice offered in a combined reminder; see CustomerReminders. */
export interface CustomerReminderInvoice {
    id: number;
    invoice_number: string;
    currency: Currency;
    remaining_balance: number;
    due_at: string | null;
    days_overdue: number | null;
    is_due_today: boolean;
}

/** What the combined reminder dialog opens with. */
export interface CustomerReminderDraft {
    invoices: CustomerReminderInvoice[];
    subject: string;
    body: string;
}

/** A date range, both ends inclusive, as `YYYY-MM-DD`. */
export interface DateRange {
    from: string;
    to: string;
}

/**
 * What the customer page's Statement dialog offers; see
 * CustomerStatements::currencies() and periods().
 */
export interface CustomerStatementOptions {
    /** The customer's own currency first. Never empty. */
    currencies: Currency[];
    periods: {
        /** The current financial year to today. */
        this_year: DateRange;
        last_year: DateRange;
    };
}

/**
 * Where a customer stands in one currency; see CustomerAccount::balances().
 * Amounts are minor units and never summed across currencies.
 */
export interface CustomerBalance {
    currency: Currency;
    outstanding: number;
    overdue: number;
    /** Payments in the last twelve months, TDS withheld included. */
    paid_last_12_months: number;
    last_invoice_at: string | null;
}

/** One row of the customer page's document list. */
export interface CustomerDocument {
    id: number;
    type: 'invoice' | 'estimate';
    invoice_number: string;
    status: InvoiceStatus;
    issued_at: string | null;
    due_at: string | null;
    currency: Currency;
    total: number;
    /** Null for an estimate, a draft or a void invoice: nothing is owed. */
    balance_due: number | null;
    days_overdue: number | null;
    is_due_today: boolean;
}

/** A page of a Laravel paginator, as Inertia receives it. */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

/** One of the latest payments on the customer page. */
export interface CustomerPayment {
    id: number;
    payment_date: string;
    amount: number;
    tds_amount: number;
    currency: Currency;
    payment_method: string | null;
    reference: string | null;
    invoice: { id: number; invoice_number: string };
}

/** What the edit page needs to offer Remind; see InvoiceController::edit(). */
export interface InvoiceReminderOffer {
    template_type: string;
    customer: CustomerReminderDraft | null;
}

/** A signed link to a document's public page, and when it stops working. */
export interface ShareLink {
    url: string;
    expires_at: string;
}

export type EmailDeliveryStatus = 'queued' | 'sending' | 'sent' | 'failed';

export interface EmailDelivery {
    id: number;
    status: EmailDeliveryStatus;
    mode: string;
    template_type?: string | null;
    template_label: string;
    recipients: string[];
    error?: string | null;
    attempts: number;
    queued_at?: string | null;
    sent_at?: string | null;
    failed_at?: string | null;
}

export interface InvoiceAttachment {
    id: number;
    name: string;
    size: number;
    mime: string;
    extension: string;
    url: string;
}

/** A one-click TDS rate in the payment dialog; `rate` is basis points. */
export interface TdsPreset {
    section: string;
    label: string;
    rate: number;
}

/** What a document says to put in an invoice's Record Payment form. */
export interface SuggestedPayment {
    /** Minor units. */
    amount: number;
    tds_amount: number;
    tds_section: string | null;
    payment_date: string | null;
    payment_method: string | null;
    reference: string | null;
    notes: string | null;
}

/** Another open invoice a document seems to pay. */
export interface SuggestedOtherInvoice {
    invoice_id: number;
    invoice_number: string;
    /** Minor units, when the document says how much is for it. */
    amount: number | null;
    currency: Currency;
    url: string;
    reason: string;
}

export interface PaymentSuggestion {
    /** Null when nothing in the document is for this invoice. */
    payment: SuggestedPayment | null;
    reason: string | null;
    warnings: string[];
    also: SuggestedOtherInvoice[];
    /** How many payments were found in the document. */
    read: number;
    /** The file's name, or "pasted text". */
    source: string;
}

export interface Payment {
    id: number;
    invoice_id: number;
    amount: number;
    /** TDS the customer withheld; settles the invoice alongside `amount`. */
    tds_amount: number;
    tds_section: string | null;
    /**
     * What the bank credited for `amount`, in the ORGANIZATION's currency and
     * minor units, on an invoice in another currency. Null: not recorded, and
     * the payment is valued at the invoice's rate. Never covers TDS.
     */
    received_amount?: number | null;
    currency: Currency;
    payment_date: string;
    payment_method: string | null;
    reference: string | null;
    notes: string | null;
    created_at: string;
    updated_at: string;
}

/** One line of the payment audit trail; see PaymentActivity::forPage(). */
export interface PaymentActivityEntry {
    id: number;
    event: 'recorded' | 'edited' | 'deleted';
    /** Who did it, or "System" when nobody was signed in. */
    actor_name: string;
    /** The whole line, plain text: "Priya edited a payment: Amount ₹500.00 → ₹700.00". */
    description: string;
    created_at: string | null;
}

export interface InvoiceItem {
    id: number;
    invoice_id: number;
    description: string;
    sac_code: string | null;
    quantity: number;
    unit_price: number;
    tax_rate: number;
    /**
     * Computed server-side; see InvoiceController::show(). Both are model
     * methods rather than attributes, and the tax one rounds, so they are sent
     * rather than recomputed in the browser.
     */
    line_total?: number;
    tax_amount?: number;
    created_at: string;
    updated_at: string;
}

export interface TaxRateOption {
    key: string;
    name: string;
    rate: number;
}

export interface Payment {
    id: number;
    invoice_id: number;
    amount: number;
    /** TDS the customer withheld; settles the invoice alongside `amount`. */
    tds_amount: number;
    tds_section: string | null;
    currency: Currency;
    payment_date: string;
    payment_method: string | null;
    reference: string | null;
    notes: string | null;
    formatted_amount?: string;
    created_at: string;
    updated_at: string;
}

export interface InvoiceNumberingSeries {
    id: number;
    organization_id: number;
    location_id: number | null;
    name: string;
    prefix: string;
    format_pattern: string;
    current_number: number;
    reset_frequency: ResetFrequency;
    is_active: boolean;
    is_default: boolean;
    last_reset_at: string | null;
    location?: Location;
    created_at: string;
    updated_at: string;
}

export interface TeamSummary {
    id: number;
    name: string;
    company_name: string | null;
}

/**
 * A saved status that does not belong to the document's type -- an invoice
 * left "Accepted" from before statuses were per type -- and the one the edit
 * form proposes in its place. Sent by InvoiceController::edit(), null when
 * the saved status is fine.
 */
export interface StatusCorrection {
    from: InvoiceStatus;
    from_label: string;
    to: InvoiceStatus;
    to_label: string;
}

/**
 * Server-supplied seed values for a create-mode invoice form.
 *
 * The first block is always present. The rest is only sent when the form was
 * opened as a duplicate (`/invoices/{id}/duplicate`), in which case it carries
 * the source document's content. Everything the server recomputes on save —
 * the number, the totals, the currency and the exchange rate — is absent by
 * design.
 */
export interface InvoiceFormDefaults {
    organization_id: number | null;
    organization_location_id: number | null;
    invoice_numbering_series_id: number | null;
    issued_at: string;
    due_at: string;
    currency: string;
    customer_id?: number | null;
    customer_location_id?: number | null;
    customer_shipping_location_id?: number | null;
    subject?: string;
    order_number?: string;
    place_of_supply?: string;
    tds_rate?: number | null;
    tds_section?: string;
    tcs_rate?: number | null;
    tcs_section?: string;
    notes?: string;
    terms?: string;
    /** The document the terms were taken from; null for the saved default. */
    terms_from?: string | null;
    email_recipients?: EmailRecipient[];
    items?: InvoiceItemInput[];
}

/** A line item as the form holds it, before the server assigns it an id. */
export interface InvoiceItemInput {
    description: string;
    sac_code: string | null;
    quantity: number;
    unit_price: number;
    tax_rate: number;
}

/** Shared page props from HandleInertiaRequests */
export interface SharedProps {
    auth: {
        user:
            | (Pick<
                  User,
                  | 'id'
                  | 'name'
                  | 'email'
                  | 'profile_photo_url'
                  | 'two_factor_enabled'
              > & { all_teams: TeamSummary[] })
            | null;
        currentTeam:
            | (Pick<
                  Organization,
                  'id' | 'name' | 'company_name' | 'currency'
              > & {
                  /** AI drafting is switched on and configured. */
                  ai?: boolean;
              })
            | null;
    };
    flash: {
        success: string | null;
        error: string | null;
        info: string | null;
        message: string | null;
        /** URL to POST to undo what `success` reports, e.g. a restore route. */
        restore: string | null;
    };
}

/**
 * Inertia v3 resolves shared props through `InertiaConfig['sharedPageProps']`
 * on @inertiajs/core, not through a PageProps interface on @inertiajs/vue3.
 * The previous augmentation targeted the latter, so it compiled cleanly while
 * having no effect -- `usePage().props` stayed `{}` and every access to it had
 * to be cast. Declaring it here is what actually types the shared props.
 */
declare module '@inertiajs/core' {
    interface InertiaConfig {
        sharedPageProps: SharedProps;
    }
}
