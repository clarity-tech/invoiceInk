---
paths:
  - 'app/**'
---

# App

## OrganizationScope does not filter when unauthenticated
`app/Models/Scopes/OrganizationScope.php` returns early and applies NO filter when `auth()->check()` is false. Any code path without an authenticated user (console commands, queued jobs, the stdio MCP server) therefore reads every organization's rows, not zero. Scope explicitly with `->forOrganization($id)` in those paths; treat the global scope as a second layer only.

Separately, the scope is opt-in per model and most models do not have it. Never assume a model is scoped — check with `grep -rl OrganizationScope app/Models` (the scoped set grows as models are added, so any list written here rots). Known to lack it: `Payment`, `InvoiceItem`, `Location`, `Organization` — and `Payment` has no `organization_id` column at all, only `invoice_id`. Reach them through an already-scoped parent, or join explicitly: `Payment::whereHas('invoice', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', $id))`. A bare `Payment` aggregate silently totals every organization while returning a plausible-looking number.

Also note `Invoice::unpaid()` means `amount_paid = 0`, so it excludes partially paid invoices. For "what is still owed" use `whereColumn('amount_paid', '<', 'total')` instead.

## Customer locations live only on the detail page
Since `b1c3b564` the only place a location can be added is `Customers/Show.vue` (`LocationModal`); the listing has no such affordance. Any controller flashing "add a location" must `redirect()->route('customers.show', ...)`, never `back()` — `store()` did the latter and left new customers reading "0 locations" with nothing to click. Nothing enforces >=1 location at creation: `cannot_delete_last_location` is a don't-go-backwards guard that only fires once one exists, so zero-location customers are a legitimate state the UI has to handle.

## Assert the redirect target, not just that one happened
A bare `assertRedirect()` passes for `back()` and for the correct destination alike. That is exactly how the customer-create redirect bug shipped past a test that looked like it covered the path. Pass the expected URL: `assertRedirect(route('customers.show', $customer))`.

## Inky's tools never put a customer's name in what they return to the model
Inky (`app/Ai/Agents/Inky.php`, tools in `app/Ai/Tools`) is promised not to send Anthropic a customer's name, contact or address. The model only ever sees "Customer 3": `App\Ai\Inky\Masker` swaps names for aliases on the way out and back on the way to the browser, and `MaskOutgoing` re-masks every step as a last check. Two habits keep that true when you add or change a tool:

- **Two outputs, never one.** The string a tool returns goes to the model: aliases (`$run->masker->aliasFor($customer)`), invoice numbers, amounts and dates only. The real name belongs in a figure, `$run->figures->add([...])`, which only the controller reads and sends to the browser. Do not return `$customer->name`, an invoice's `subject`, `notes`, line descriptions, a contact or an address in the string, even "just for context".
- **Per request, never shared.** `InkyRun`, `Masker` and `FigureCollector` are built in the controller for one request and passed down. Under Octane a singleton or a static would carry one person's customers into the next request.

`tests/Feature/Inky/InkyPrivacyTest.php` fakes only the HTTP call and fails if any marker name reaches a request body. A new tool that reads text columns needs a marker in that test's fixture.

