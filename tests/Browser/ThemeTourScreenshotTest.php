<?php

use App\Ai\Agents\Inky;
use App\Ai\Agents\InvoiceDrafter;
use App\Ai\Agents\PaymentReader;
use App\Enums\InvoiceStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\PaymentService;
use App\ValueObjects\ContactCollection;
use Carbon\Carbon;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Screenshot tour of every page, for the dark-mode before/after review.
 *
 * Opt-in: THEME_TOUR=before|after, THEME_TOUR_SCHEME=light|dark.
 * Output: tests/Browser/Screenshots/theme-tour/{THEME_TOUR}-{scheme}/NN-name.png
 */
require_once __DIR__.'/DemoScreenshotTest.php';

function tourEnabled(): bool
{
    return (bool) env('THEME_TOUR');
}

function tourDir(): string
{
    return 'theme-tour/'.env('THEME_TOUR', 'adhoc').'-'.env('THEME_TOUR_SCHEME', 'light');
}

function tourVisit(string $path, bool $mobile = false)
{
    $pending = visit($path);

    // Device first: every call on the `on()` builder opens a fresh page, so
    // the colour scheme is what turns it into one page the tour can drive.
    if ($mobile) {
        $pending = $pending->on()->mobile();
    }

    return env('THEME_TOUR_SCHEME') === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
}

function tourShot($page, string $name, bool $fullPage = true): void
{
    $dir = base_path('tests/Browser/Screenshots/'.tourDir());
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    // Let fonts, images and transitions settle so before/after pairs are
    // comparable. An avatar can come from another host, and a shot taken
    // before it arrives differs from the next run's. Lazy images load too,
    // as a full-page shot shows the ones below the fold. Capped well inside
    // the 5s Pest allows a script.
    $page->script(<<<'JS'
        Promise.race([
            Promise.all([
                document.fonts.ready,
                ...Array.from(document.images, (image) => {
                    image.loading = 'eager';

                    return image.complete ? null : new Promise((resolve) => {
                        image.addEventListener('load', resolve, { once: true });
                        image.addEventListener('error', resolve, { once: true });
                    });
                }),
            ]),
            new Promise((resolve) => setTimeout(resolve, 3000)),
        ]).then(() => true)
        JS);
    $page->wait(0.6);
    $page->screenshot(fullPage: $fullPage, filename: tourDir().'/'.$name);

    expect("{$dir}/{$name}.png")->toBeFile();
}

/**
 * @return array{user: User, org: Organization, customers: array, invoices: array, estimates: array}
 */
function seedTourData(): array
{
    $data = seedDemoData();

    $emails = [
        'indian' => 'accounts@brightcare.example.test',
        'uae' => 'billing@sandline.example.test',
        'generic' => 'ap@acme.example.test',
    ];
    foreach ($data['customers'] as $key => $customer) {
        $customer->update(['emails' => new ContactCollection([
            ['name' => 'Accounts', 'email' => $emails[$key]],
        ])]);
    }

    $data['org']->update([
        'emails' => new ContactCollection([
            ['name' => 'Billing', 'email' => 'billing@clarity.example.test'],
        ]),
        'website' => 'https://clarity.example.test',
        'phone' => '+919876543210',
        'phone_country' => 'IN',
    ]);

    $service = new PaymentService;
    $paid = $data['invoices']['paid'];
    $paid->update(['status' => InvoiceStatus::SENT]);
    $service->recordPayment($paid, [
        'amount' => $paid->total,
        'payment_date' => now()->subMonth()->toDateString(),
        'payment_method' => 'bank_transfer',
        'reference' => 'NEFT-20260915-001',
    ]);

    $paid2 = $data['invoices']['paid2'];
    $paid2->update(['status' => InvoiceStatus::SENT]);
    $service->recordPayment($paid2, [
        'amount' => $paid2->total,
        'payment_date' => now()->subMonths(2)->toDateString(),
        'payment_method' => 'bank_transfer',
        'reference' => 'NEFT-20260815-002',
    ]);

    $sent = $data['invoices']['sent'];
    $service->recordPayment($sent, [
        'amount' => (int) ($sent->total * 0.5),
        'payment_date' => now()->subDays(3)->toDateString(),
        'payment_method' => 'card',
        'reference' => 'STRIPE-PAY-001',
    ]);

    $data['user']->switchTeam($data['org']);

    return $data;
}

beforeEach(function () {
    if (! tourEnabled()) {
        $this->markTestSkipped('Set THEME_TOUR=before|after to capture the theme tour.');
    }

    // Pest allows a page 5s to load, and a fresh phone context on a CI runner,
    // fetching its fonts, can take longer. The tour only takes pictures, so a
    // slow page is not a failure. Set here so other runs keep the 5s.
    pest()->browser()->timeout(15_000);

    // The same data and clock on every run, so two runs of the same code take
    // the same screenshots.
    fake()->seed(20261014);
    $this->travelTo(Carbon::parse('2026-10-14 10:00:00'));
});

it('tours the guest pages', function () {
    tourShot(tourVisit('/'), '01-welcome');
    tourShot(tourVisit('/login'), '02-login');
    tourShot(tourVisit('/register'), '03-register');
    tourShot(tourVisit('/forgot-password'), '04-forgot-password');
    tourShot(tourVisit('/reset-password/tour-token?email=demo%40example.test'), '05-reset-password');
    tourShot(tourVisit('/terms-of-service'), '06-terms-of-service');
    tourShot(tourVisit('/privacy-policy'), '07-privacy-policy');

    $page = tourVisit('/login');
    $page->fill('email', 'nobody@example.test')->fill('password', 'wrong-password')->press('Log in');
    $page->assertSee('These credentials do not match');
    tourShot($page, '08-login-validation-errors');
});

it('tours the two factor challenge', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'two-factor@example.test',
        'password' => 'password',
        'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $page = tourVisit('/login');
    $page->fill('email', $user->email)->fill('password', 'password')->press('Log in');
    $page->assertPathIs('/two-factor-challenge');
    tourShot($page, '09-two-factor-challenge');
});

it('tours the account gate pages', function () {
    $unverified = User::factory()->withPersonalTeam()->unverified()->create();
    $this->actingAs($unverified);
    tourShot(tourVisit('/email/verify'), '10-verify-email');

    $user = User::factory()->withPersonalTeam()->create();
    $this->actingAs($user);
    tourShot(tourVisit('/user/confirm-password'), '11-confirm-password');
});

it('tours the setup wizard', function () {
    $user = User::factory()->withPersonalTeam()->create(['name' => 'Maya Sharma']);
    $org = $user->currentTeam;
    $org->update([
        'company_name' => 'Fresh Start Studio',
        'emails' => new ContactCollection([['name' => '', 'email' => 'hello@fresh.example.test']]),
        'country_code' => 'IN',
        'currency' => 'INR',
        'setup_completed_at' => null,
    ]);
    $this->actingAs($user);

    $page = tourVisit('/organization/setup');
    tourShot($page, '12-setup-step-1-company');

    $page->press('Next');
    $page->assertSee('Your main business address');
    tourShot($page, '13-setup-step-2-location');

    $page->fill('#address_line_1', '42 MG Road')
        ->fill('#city', 'Bangalore')
        ->fill('#state', 'Karnataka')
        ->fill('#postal_code', '560038');
    $page->press('Next');
    $page->assertSee('Currency');
    tourShot($page, '14-setup-step-3-financial');

    // The wizard on a phone, with its navigation stuck to the foot of the
    // screen. The next free numbers, so earlier shots keep their names.
    $page = tourVisit('/organization/setup', mobile: true);
    tourShot($page, '62-setup-step-1-mobile');

    $page->press('Next');
    $page->assertSee('Your main business address');
    tourShot($page, '63-setup-step-2-mobile');
});

it('tours the dashboard and documents', function () {
    $data = seedTourData();
    $this->actingAs($data['user']);

    tourShot(tourVisit('/dashboard'), '15-dashboard');

    $page = tourVisit('/dashboard');
    $page->click('[data-user-dropdown] > button');
    tourShot($page, '16-user-menu-open');

    $page = tourVisit('/dashboard', mobile: true);
    // Inertia's first `navigate` event closes the menu, so a tap that lands
    // before it is undone.
    $page->wait(0.5);
    $page->click('[aria-label="Toggle navigation menu"]')->assertVisible('#mobile-nav-panel');
    tourShot($page, '17-mobile-menu-open');

    // New shots take the next free numbers rather than a slot in sequence:
    // a run is compared with the one before it by file name, so renumbering
    // the rest would compare every later screen with a different one.
    $page = tourVisit('/dashboard', mobile: true);
    $page->wait(0.5);
    $page->click('[aria-label="Create new"]')->assertVisible('#tab-bar-new-menu');
    tourShot($page, '61-mobile-new-menu-open');

    tourShot(tourVisit('/invoices'), '18-invoices-list');
    tourShot(tourVisit('/invoices?type=estimate'), '19-estimates-list');
    tourShot(tourVisit('/invoices', mobile: true), '20-invoices-list-mobile');

    $data['invoices']['draft']->delete();
    tourShot(tourVisit('/invoices/trash'), '21-invoices-trash');

    tourShot(tourVisit('/invoices/create'), '22-invoice-create');
    tourShot(tourVisit('/estimates/create'), '23-estimate-create');

    $sent = $data['invoices']['sent'];
    tourShot(tourVisit("/invoices/{$sent->id}"), '24-invoice-show');

    // Sending lives in the editor; its "Save & Send" lands on ?send=1.
    $page = tourVisit("/invoices/{$sent->id}/edit?send=1");
    $page->wait(0.5);
    tourShot($page, '25-invoice-email-modal');

    $page = tourVisit("/invoices/{$sent->id}");
    $page->click('Record payment');
    $page->wait(0.5);
    tourShot($page, '26-invoice-payment-modal');

    $page = tourVisit("/invoices/{$sent->id}");
    $page->click("[aria-label=\"Delete invoice {$sent->invoice_number}\"]");
    $page->wait(0.5);
    tourShot($page, '27-invoice-delete-confirmation');

    tourShot(tourVisit("/invoices/{$data['estimates']['sent']->id}"), '28-estimate-show');
    tourShot(tourVisit("/invoices/{$data['invoices']['paid']->id}"), '29-invoice-show-paid');
    tourShot(tourVisit("/invoices/{$sent->id}/edit"), '30-invoice-edit');
    tourShot(tourVisit("/invoices/{$sent->id}", mobile: true), '31-invoice-show-mobile');

    // On a phone that has a share sheet, Copy link becomes Share. Headless
    // browsers have none, and the button decides once as the page renders,
    // so a stand-in goes in on the list and the invoice is opened from there
    // with a client-side visit. Numbered after the rest; see 61.
    $page = tourVisit('/invoices', mobile: true);
    $page->script(<<<'JS'
        (() => {
            Object.defineProperty(navigator, 'share', {
                configurable: true,
                value: () => Promise.resolve(),
            });

            return true;
        })()
        JS);
    $page->click("[aria-label=\"Open invoice {$sent->invoice_number}\"]");
    $shareShown = $page->script(<<<'JS'
        new Promise((resolve) => {
            const started = Date.now();
            (function check() {
                const shown = Array.from(document.querySelectorAll('button'))
                    .some((button) => button.textContent.trim() === 'Share');
                if (shown || Date.now() - started > 4000) {
                    resolve(shown);
                } else {
                    setTimeout(check, 50);
                }
            })();
        })
        JS);
    expect($shareShown)->toBeTrue('the invoice page did not offer Share');
    tourShot($page, '64-invoice-show-mobile-share');
});

it('tours customers', function () {
    $data = seedTourData();
    $this->actingAs($data['user']);

    tourShot(tourVisit('/customers'), '32-customers-list');
    // Numbered after the rest; see 61.
    tourShot(tourVisit('/customers', mobile: true), '60-customers-list-mobile');

    $page = tourVisit('/customers');
    $page->click('Add Customer');
    $page->wait(0.5);
    tourShot($page, '33-customer-add-dialog');

    $customer = $data['customers']['indian'];
    tourShot(tourVisit("/customers/{$customer->id}"), '34-customer-show');

    $page = tourVisit("/customers/{$customer->id}");
    $page->click('button:has-text("Add location")');
    $page->wait(0.5);
    tourShot($page, '35-customer-location-modal');

    $data['customers']['generic']->delete();
    tourShot(tourVisit('/customers/trash'), '36-customers-trash');
});

it('tours organizations and settings', function () {
    $data = seedTourData();
    $this->actingAs($data['user']);
    $org = $data['org'];

    tourShot(tourVisit('/organizations'), '37-organizations-list');
    tourShot(tourVisit("/organizations/{$org->id}"), '38-organization-show');

    foreach (['basics', 'location', 'bank', 'logo', 'numbering'] as $i => $tab) {
        tourShot(tourVisit("/organizations/{$org->id}/edit?tab={$tab}"), sprintf('%02d-organization-edit-%s', 39 + $i, $tab));
    }

    tourShot(tourVisit('/settings'), '44-settings');
    // The endpoint shown is the test server's own address, on a random port.
    $page = tourVisit('/settings/ai-connection');
    $page->script(<<<'JS'
        (() => {
            const text = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            while (text.nextNode()) {
                text.currentNode.nodeValue = text.currentNode.nodeValue.replace(/127\.0\.0\.1:\d+/g, '127.0.0.1:8000');
            }
        })()
        JS);
    tourShot($page, '45-ai-connection');
    tourShot(tourVisit('/email-templates'), '46-email-templates');
    tourShot(tourVisit('/email-templates/invoice_initial'), '47-email-template-edit');
    tourShot(tourVisit('/user/profile'), '48-profile');
    tourShot(tourVisit('/teams/create'), '49-team-create');
    tourShot(tourVisit("/teams/{$org->id}"), '50-team-show');
});

it('tours the empty states', function () {
    $user = User::factory()->withPersonalTeam()->create(['name' => 'New User']);
    $user->currentTeam->update([
        'company_name' => 'Empty Co',
        'currency' => 'INR',
        'country_code' => 'IN',
        'setup_completed_at' => now(),
    ]);
    $this->actingAs($user);

    tourShot(tourVisit('/dashboard'), '51-dashboard-empty');
    tourShot(tourVisit('/invoices'), '52-invoices-empty');
    tourShot(tourVisit('/customers'), '53-customers-empty');
});

it('tours the public documents', function () {
    $data = seedTourData();

    tourShot(tourVisit(sharePath($data['invoices']['sent'])), '54-public-invoice');
    tourShot(tourVisit(sharePath($data['estimates']['sent'])), '55-public-estimate');
});

it('tours drafting with AI', function () {
    $data = seedTourData();
    config(['ai.providers.anthropic.key' => 'tour-key']);
    $data['org']->update(['ai_drafting_enabled' => true]);
    $this->actingAs($data['user']);

    InvoiceDrafter::fake([[
        'customer' => ['name' => $data['customers']['indian']->name, 'tax_number' => null, 'email' => null],
        'subject' => 'October development',
        'order_number' => 'PO-4512',
        'due_date' => null,
        'payment_terms_days' => 15,
        'currency' => 'INR',
        'items' => [
            ['description' => 'Backend development', 'sac_code' => '998314', 'quantity' => 37.5, 'unit_price' => '2400.00', 'tax_rate_percent' => 18],
            ['description' => 'Hosting setup', 'sac_code' => null, 'quantity' => 1, 'unit_price' => '15000.00', 'tax_rate_percent' => null],
        ],
        'stated_total' => '123900.00',
    ]]);

    // Draft with AI sits in the menu beside New invoice on the list.
    tourShot(tourVisit('/invoices')->click('[aria-label="More ways to create"]'), '56-invoices-list-draft-with-ai');

    $page = tourVisit('/invoices/create');
    $page->click('Draft with AI')->assertSee('Draft from a document');
    $page->fill('#draft-text', 'Please invoice us for 37.5 hours of backend development at 2,400 an hour, plus the hosting setup fee of 15,000. PO-4512, payment in 15 days.');
    tourShot($page, '57-invoice-draft-dialog');

    $page->click('[role="dialog"] button:has-text("Draft invoice")')->assertSee('Drafted from pasted text');
    tourShot($page, '58-invoice-drafted');

    $page = tourVisit('/estimates/create');
    $page->click('Draft with AI')->assertSee('AI fills in the estimate');
    tourShot($page, '59-estimate-draft-dialog');
});

it('tours Inky, the assistant', function () {
    $data = seedTourData();
    config(['ai.providers.anthropic.key' => 'tour-key']);
    $data['org']->update(['ai_drafting_enabled' => true]);
    $this->actingAs($data['user']);

    // Four questions, each a lookup and then the words. The faked model answers
    // in the order it is given, so this list follows the order they are asked in.
    Inky::fake([
        new ToolCall('tour-1', 'customers_owing', ['limit' => 5]),
        "**Customer 1** owes you the most right now. The table above ranks everyone with an open invoice, largest first.\n\n- Start with the ones already past their due date.\n- A reminder usually lands better in the first week.",
        new ToolCall('tour-2', 'monthly_trend', ['months' => 6]),
        'Collections have kept up with invoicing over the last six months: the green bars follow the purple ones, a payment or two behind.',
        new ToolCall('tour-3', 'customer_payment_habits', ['customer' => 'Customer 1']),
        'Going by the invoices **Customer 1** has settled so far, they tend to pay close to the due date. The table shows the evidence, invoice by invoice.',
        new ToolCall('tour-4', 'outstanding_aging', []),
        'Most of what is owed is **not yet due**. The bars show how the rest ages, by days past the due date.',
    ]);

    // The panel is fixed to the window, so each shot is the window and not the
    // whole page, which is what a person sees.
    // The launcher sits in the nav; the panel opens beside the page.
    $page = tourVisit('/dashboard');
    $page->click('[aria-label="Ask Inky"]:visible')->assertVisible('[role="dialog"][aria-label="Inky"]');
    tourShot($page, '65-inky-panel-open', fullPage: false);

    $page->fill('[aria-label="Message Inky"]', 'Who owes me the most right now?')->click('[aria-label="Send"]');
    $page->assertSee('ranks everyone with an open invoice');
    tourShot($page, '66-inky-who-owes-you', fullPage: false);

    $page->fill('[aria-label="Message Inky"]', 'How did the last six months go?')->click('[aria-label="Send"]');
    $page->assertSee('green bars follow the purple ones');
    tourShot($page, '67-inky-trend-chart', fullPage: false);

    // On an invoice it knows which customer "they" means.
    $page = tourVisit('/invoices/'.$data['invoices']['paid']->id);
    $page->click('[aria-label="Ask Inky"]:visible')->assertVisible('[role="dialog"][aria-label="Inky"]');
    $page->fill('[aria-label="Message Inky"]', 'Does this customer usually pay late?')->click('[aria-label="Send"]');
    $page->assertSee('tend to pay close to the due date');
    tourShot($page, '68-inky-on-an-invoice', fullPage: false);

    // On a phone the panel is a sheet above the tab bar.
    $page = tourVisit('/dashboard', mobile: true);
    $page->wait(0.5);
    $page->click('[aria-label="Ask Inky"]:visible')->assertVisible('[role="dialog"][aria-label="Inky"]');
    $page->fill('[aria-label="Message Inky"]', 'How is what I am owed aging?')->click('[aria-label="Send"]');
    $page->assertSee('not yet due');
    tourShot($page, '69-inky-mobile', fullPage: false);
})->skip(fn () => ! tourEnabled(), 'Set THEME_TOUR=before|after to capture the theme tour.');

it('tours filling a payment from a document', function () {
    $data = seedTourData();
    config(['ai.providers.anthropic.key' => 'tour-key']);
    $data['org']->update(['ai_drafting_enabled' => true]);
    $this->actingAs($data['user']);

    $overdue = $data['invoices']['overdue']->load('customer');
    $sent = $data['invoices']['sent'];

    // A remittance advice that pays two invoices at once, each for its balance.
    $remittance = [['payments' => [[
        'payer' => $overdue->customer->name,
        'amount' => '87910.00',
        'tds_amount' => null,
        'tds_section' => null,
        'currency' => 'INR',
        'date' => '2026-10-12',
        'method' => 'bank_transfer',
        'reference' => 'RTGS-26101200417',
        'invoices' => [
            ['number' => $overdue->invoice_number, 'amount' => '37760.00'],
            ['number' => $sent->invoice_number, 'amount' => '50150.00'],
        ],
        'narration' => 'RTGS/'.$overdue->customer->name.'/'.$overdue->invoice_number.' '.$sent->invoice_number,
    ]]]];
    PaymentReader::fake([...$remittance, ...$remittance]);

    $page = tourVisit("/invoices/{$overdue->id}")->resize(1280, 1500);
    $page->click('button:has-text("Record payment")')->assertSee('Fill from a statement');
    tourShot($page, '70-record-payment-with-ai', fullPage: false);

    $page->click('button:has-text("Fill from a statement")')
        ->fill('textarea[aria-label="Payment message"]', 'Remittance advice RTGS-26101200417: 87,910.00 received against '.$overdue->invoice_number.' and '.$sent->invoice_number.'.');
    tourShot($page, '71-record-payment-paste', fullPage: false);

    $page->click('button:has-text("Read it")')->waitForText('Filled in from pasted text.');
    tourShot($page, '72-record-payment-filled', fullPage: false);

    $page = tourVisit("/invoices/{$overdue->id}", mobile: true);
    $page->click('button:has-text("Record payment")')->click('button:has-text("Fill from a statement")')
        ->fill('textarea[aria-label="Payment message"]', 'RTGS-26101200417 87,910.00')
        ->click('button:has-text("Read it")')->waitForText('Filled in from pasted text.');
    tourShot($page, '73-record-payment-filled-phone', fullPage: false);
});
