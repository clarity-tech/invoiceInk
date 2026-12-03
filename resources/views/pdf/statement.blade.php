{{--
    Statement of account (PDF only), in the invoice's house style: the same
    font, colours, header and footer as partials/document-template.

    Expected variables:
        $statement  - App\ValueObjects\CustomerStatement
        $fillPages  - pages to stretch the sheet across so the footer pins to
                      the bottom of the last one; see PdfService::renderDocument()
--}}
@php
    $fillPages = $fillPages ?? null;

    $organization = $statement->organization;
    $customer = $statement->customer;
    $senderName = $organization->company_name ?? $organization->name;
    $logoUrl = $organization->logo_base64;
    $orgLocation = $organization->primaryLocation;
    $custLocation = $customer->primaryLocation;

    $money = fn (int $amount): string => $statement->formatMoney($amount);
    // Columns of figures drop the symbol; the currency is named once, above.
    $plain = fn (int $amount): string => ($amount < 0 ? '-' : '').ltrim(preg_replace('/[^\d,\.]+/', '', $statement->formatMoney(abs($amount))));

    $closing = $statement->closingBalance();
    $closingLabel = $closing < 0 ? __('documents.statement.credit_balance') : __('documents.statement.balance_due');

    $period = __('documents.statement.period', [
        'from' => $statement->from->format('d/m/Y'),
        'to' => $statement->to->format('d/m/Y'),
    ]);

    $brandLogoFile = public_path(config('branding.logo'));
    $brandLogo = is_file($brandLogoFile)
        ? 'data:image/png;base64,'.base64_encode(file_get_contents($brandLogoFile))
        : (config('branding.logo_url') ?: asset(config('branding.logo')));
    $brandUrl = \App\Support\Branding::poweredByUrl('pdf');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ __('documents.statement.title') }} {{ $customer->name }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Open+Sans:ital,wght@0,300..700;1,300..700&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        /* The document's own colours, as in partials/document-template. */
        :root {
            --card: #fff;
            --soft-foreground: #374151;
            --muted-foreground: #6b7280;
            --faint-foreground: #9ca3af;
            --border: #e5e7eb;
            --brand: #7A5A9E;
            --brand-foreground: #fff;
            --document-ink: #000;
            --document-text: #333333;
            --document-label: #333319;
            --document-rule: #f3f4f6;
            --document-stripe: #fafafa;
            --document-total: #f3f4f6;
        }

        /* Wider than the invoice's 1mm top margin: a long statement repeats
           the table head at the top of every page, and it needs room there. */
        @page { size: A4; margin: 8mm 6mm; }

        body {
            font-family: 'Open Sans', 'Segoe UI', system-ui, sans-serif;
            font-size: 12px;
            line-height: 1.5;
            color: var(--document-text);
            background: var(--card);
            -webkit-font-smoothing: antialiased;
        }

        .nums { font-variant-numeric: tabular-nums; color: var(--document-ink); white-space: nowrap; }
        .text-right { text-align: right; }

        /* The footer is pinned to the bottom of the last page the same way
           the invoice's is; see the note on .document-card there. The
           invisible copy in the flow keeps the first pass's page count
           honest, so a footer that does not fit spills onto a new page
           instead of printing over the last rows. */
        .document-card {
            background: var(--card);
            {{ $fillPages ? 'position: relative; min-height: '.((int) $fillPages * 100).'vh;' : '' }}
        }
@if($fillPages)
        .doc-bottom-reserve { visibility: hidden; }
        .doc-bottom { position: absolute; bottom: 0; left: 0; right: 0; }
@endif

        .doc-header { display: flex; justify-content: space-between; align-items: flex-start; padding-bottom: 14px; }
        .company-logo { max-height: 52px; max-width: 180px; object-fit: contain; margin-bottom: 10px; }
        .company-name { font-size: 14px; font-weight: 700; margin-bottom: 2px; }
        .company-meta, .address-text { font-size: 12px; line-height: 1.3; }
        .tax-id { font-weight: 500; margin-top: 2px; }

        .doc-title-block { text-align: right; flex-shrink: 0; padding-left: 16px; }
        .doc-title { font-size: 20px; font-weight: 500; letter-spacing: 0.01em; color: var(--brand); }
        .doc-period { font-size: 12px; font-weight: 700; margin-top: 2px; }

        .meta-row { display: flex; gap: 32px; padding: 10px 0 16px; align-items: flex-start; }
        .meta-col { flex: 1; }
        .section-label { font-size: 10px; color: var(--document-label); }
        .customer-name { font-size: 14px; font-weight: 700; margin-bottom: 4px; }

        .summary { margin-left: auto; width: 300px; border: 1px solid var(--border); border-radius: 2px; }
        .summary-title { padding: 5px 10px; font-size: 11px; font-weight: 600; background: var(--document-total); }
        .summary-row { display: flex; justify-content: space-between; gap: 24px; padding: 4px 10px; font-size: 12px; }
        .summary-row .label { color: var(--document-label); }
        .summary-row.total { border-top: 1px solid var(--border); font-weight: 700; padding-top: 6px; padding-bottom: 6px; }
        .summary-note { padding: 0 10px 6px; font-size: 10px; color: var(--muted-foreground); }

        .ledger { width: 100%; border-collapse: collapse; }
        /* Repeated at the top of every page a long statement runs onto. */
        .ledger thead { display: table-header-group; }
        .ledger thead th {
            padding: 6px 8px;
            font-size: 12px;
            font-weight: 500;
            text-align: left;
            color: var(--brand-foreground);
            background: var(--brand);
        }
        .ledger thead th.text-right { text-align: right; }
        .ledger tbody td {
            padding: 6px 8px;
            font-size: 12px;
            border-bottom: 1px solid var(--document-rule);
            vertical-align: top;
        }
        .ledger tbody tr { break-inside: avoid; }
        .ledger tbody tr:nth-child(even) td { background: var(--document-stripe); }
        .ledger .col-date { width: 78px; white-space: nowrap; }
        .ledger .col-transaction { width: 120px; }
        .ledger .col-money { width: 92px; text-align: right; }
        .ledger .invoice-number { font-weight: 600; }
        .ledger .details { color: var(--muted-foreground); font-size: 11px; }
        .ledger .opening td { font-style: italic; }
        .ledger .empty td { padding: 14px 8px; text-align: center; color: var(--muted-foreground); }
        .ledger tbody tr.closing td {
            padding: 7px 8px;
            font-weight: 700;
            border-bottom: none;
            background: var(--document-total);
        }

        .bank { margin-top: 18px; font-size: 12px; line-height: 1.3; }
        .bank-name { font-weight: 600; }

        .doc-footer { margin-top: 12px; padding-top: 8px; border-top: 1px solid var(--border); text-align: center; color: var(--faint-foreground); }
        .footer-note { font-size: 10px; color: var(--muted-foreground); margin-bottom: 6px; }
        .powered-label { font-size: 9px; text-transform: uppercase; letter-spacing: 0.08em; }
        .brand-logo { height: 20px; width: auto; display: inline-block; margin-top: 2px; }
    </style>
</head>
<body>
    <div class="document-card">
        <div class="doc-header">
            <div>
                @if($logoUrl)
                    <img src="{{ $logoUrl }}" alt="{{ $organization->name }}" class="company-logo">
                @endif
                <div class="company-name">{{ $senderName }}</div>
                @if($orgLocation)
                    <div class="company-meta">
                        {{ $orgLocation->address_line_1 }}@if($orgLocation->address_line_2), {{ $orgLocation->address_line_2 }}@endif<br>
                        {{ $orgLocation->city }} {{ $orgLocation->state }} {{ $orgLocation->postal_code }}<br>
                        {{ $orgLocation->countryName() }}
                        @if($orgLocation->tax_id)
                            <div class="tax-id">{{ $orgLocation->taxIdLabel() }} {{ $orgLocation->tax_id }}</div>
                        @endif
                    </div>
                @endif
            </div>
            <div class="doc-title-block">
                <div class="doc-title">{{ __('documents.statement.title_upper') }}</div>
                <div class="doc-period nums">{{ $period }}</div>
            </div>
        </div>

        <div class="meta-row">
            <div class="meta-col">
                <div class="section-label">{{ __('documents.statement.to') }}</div>
                <div class="customer-name">{{ $customer->name }}</div>
                {{-- A customer may have no address yet; the name stands alone then. --}}
                @if($custLocation)
                    <div class="address-text">
                        {{ $custLocation->address_line_1 }}<br>
                        @if($custLocation->address_line_2)
                            {{ $custLocation->address_line_2 }}<br>
                        @endif
                        {{ $custLocation->city }}<br>
                        {{ $custLocation->postal_code }} {{ $custLocation->state }}<br>
                        {{ $custLocation->countryName() }}
                        @if($custLocation->tax_id)
                            <div class="tax-id">{{ $custLocation->taxIdLabel() }} {{ $custLocation->tax_id }}</div>
                        @endif
                    </div>
                @endif
            </div>
            <div class="meta-col">
                <div class="summary">
                    <div class="summary-title">{{ __('documents.statement.account_summary') }}</div>
                    <div class="summary-row">
                        <span class="label">{{ __('documents.statement.opening_balance') }}</span>
                        <span class="nums">{{ $money($statement->openingBalance) }}</span>
                    </div>
                    <div class="summary-row">
                        <span class="label">{{ __('documents.statement.invoiced') }}</span>
                        <span class="nums">{{ $money($statement->invoiced()) }}</span>
                    </div>
                    <div class="summary-row">
                        <span class="label">{{ __('documents.statement.received') }}</span>
                        <span class="nums">{{ $money($statement->received()) }}</span>
                    </div>
                    <div class="summary-row total">
                        <span>{{ $closingLabel }}</span>
                        <span class="nums">{{ $money(abs($closing)) }}</span>
                    </div>
                    <div class="summary-note">{{ __('documents.statement.amounts_in', ['currency' => $statement->currency->value]) }}</div>
                </div>
            </div>
        </div>

        <table class="ledger">
            <thead>
                <tr>
                    <th class="col-date">{{ __('documents.statement.columns.date') }}</th>
                    <th class="col-transaction">{{ __('documents.statement.columns.transaction') }}</th>
                    <th>{{ __('documents.statement.columns.details') }}</th>
                    <th class="col-money text-right">{{ __('documents.statement.columns.debit') }}</th>
                    <th class="col-money text-right">{{ __('documents.statement.columns.credit') }}</th>
                    <th class="col-money text-right">{{ __('documents.statement.columns.balance') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr class="opening">
                    <td class="col-date nums">{{ $statement->from->format('d/m/Y') }}</td>
                    <td colspan="2">{{ __('documents.statement.opening_balance') }}</td>
                    <td class="col-money"></td>
                    <td class="col-money"></td>
                    <td class="col-money nums">{{ $plain($statement->openingBalance) }}</td>
                </tr>
                @forelse($statement->lines as $line)
                    <tr>
                        <td class="col-date nums">{{ $line->date->format('d/m/Y') }}</td>
                        <td class="col-transaction">{{ $line->type->label() }}</td>
                        <td>
                            <span class="invoice-number">{{ $line->invoiceNumber }}</span>
                            @if($line->details !== '')
                                <div class="details">{{ $line->details }}</div>
                            @endif
                        </td>
                        <td class="col-money nums">{{ $line->debit ? $plain($line->debit) : '' }}</td>
                        <td class="col-money nums">{{ $line->credit ? $plain($line->credit) : '' }}</td>
                        <td class="col-money nums">{{ $plain($line->balance) }}</td>
                    </tr>
                @empty
                    <tr class="empty">
                        <td colspan="6">{{ __('documents.statement.no_activity') }}</td>
                    </tr>
                @endforelse
                {{-- In the body, not a <tfoot>: Chromium repeats a footer
                     group at the bottom of every page, and a closing balance
                     on page one of three reads as the answer. --}}
                <tr class="closing">
                    <td colspan="5" class="text-right">{{ $closingLabel }}</td>
                    <td class="col-money nums">{{ $money(abs($closing)) }}</td>
                </tr>
            </tbody>
        </table>

        @foreach($fillPages ? ['doc-bottom-reserve', 'doc-bottom'] : ['doc-bottom'] as $bottomClass)
            <div class="{{ $bottomClass }}">
                @if($organization->hasBankDetails())
                    @php $bank = $organization->bank_details; @endphp
                    <div class="bank">
                        <div class="bank-name">{{ $bank->accountName ?: $senderName }}</div>
                        @if($bank->accountNumber)
                            <div>{{ __('forms.labels.bank_account_number') }}: {{ $bank->accountNumber }}</div>
                        @endif
                        @if($bank->bankName)
                            <div>{{ $bank->bankName }}</div>
                        @endif
                        @if($bank->ifsc || $bank->branch)
                            <div>{{ $bank->formattedBranchLine() }}</div>
                        @endif
                        @if($bank->swift)
                            <div>{{ __('forms.labels.bank_swift') }} {{ $bank->swift }}</div>
                        @endif
                    </div>
                @endif
                <div class="doc-footer">
                    <div class="footer-note">{{ __('documents.statement.footer') }}</div>
                    <span class="powered-label">{{ __('messages.email.powered_by') }}</span><br>
                    <a href="{{ $brandUrl }}">
                        <img src="{{ $brandLogo }}" alt="{{ config('app.name', 'InvoiceInk') }}" class="brand-logo">
                    </a>
                </div>
            </div>
        @endforeach
    </div>
</body>
</html>
