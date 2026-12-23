<?php

namespace App\Enums;

/** The files the Reports page offers for download. */
enum TaxExportFile: string
{
    case SALES = 'sales';
    case ITEMS = 'items';
    case PAYMENTS = 'payments';

    public function filename(): string
    {
        return match ($this) {
            self::SALES => 'sales-register',
            self::ITEMS => 'invoice-lines',
            self::PAYMENTS => 'payments',
        };
    }
}
