<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case DRAFT = 'draft';
    case SENT = 'sent';
    case ACCEPTED = 'accepted';
    case PARTIALLY_PAID = 'partially_paid';
    case PAID = 'paid';
    case VOID = 'void';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::SENT => 'Sent',
            self::ACCEPTED => 'Accepted',
            self::PARTIALLY_PAID => 'Partially Paid',
            self::PAID => 'Paid',
            self::VOID => 'Void',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'gray',
            self::SENT => 'brand',
            self::ACCEPTED => 'yellow',
            self::PARTIALLY_PAID => 'amber',
            self::PAID => 'green',
            self::VOID => 'red',
        };
    }

    public function badge(): string
    {
        $colors = [
            'gray' => 'bg-gray-100 text-gray-800',
            'brand' => 'bg-brand-100 text-brand-800',
            'yellow' => 'bg-yellow-100 text-yellow-800',
            'amber' => 'bg-amber-100 text-amber-800',
            'green' => 'bg-green-100 text-green-800',
            'red' => 'bg-red-100 text-red-800',
        ];

        $color = $this->color();

        return $colors[$color];
    }

    /**
     * The statuses a document of this type can have.
     *
     * Invoices and estimates share the column, not the meaning: an estimate is
     * accepted, never paid, and an invoice is paid, never accepted. One list
     * for both is how invoices came to be saved as "Accepted", which then
     * counted as overdue but could never be reminded about.
     *
     * @param  'invoice'|'estimate'  $type
     * @return list<self>
     */
    public static function forType(string $type): array
    {
        return match ($type) {
            'invoice' => [self::DRAFT, self::SENT, self::PARTIALLY_PAID, self::PAID, self::VOID],
            'estimate' => [self::DRAFT, self::SENT, self::ACCEPTED, self::VOID],
        };
    }

    /** @param  'invoice'|'estimate'  $type */
    public function appliesTo(string $type): bool
    {
        return in_array($this, self::forType($type), true);
    }

    /**
     * What an invoice's payments say its status is once it has gone out.
     *
     * Invoice::recalculatePaymentStatus() applies the same rule after every
     * payment; this is it without the save, for proposing a status.
     */
    public static function fromPayments(int $amountPaid, int $total): self
    {
        return match (true) {
            $amountPaid >= $total => self::PAID,
            $amountPaid > 0 => self::PARTIALLY_PAID,
            default => self::SENT,
        };
    }

    /**
     * Value => label for a select, for one type or, without one, every status.
     *
     * @param  'invoice'|'estimate'|null  $type
     * @return array<string, string>
     */
    public static function options(?string $type = null): array
    {
        return collect($type === null ? self::cases() : self::forType($type))
            ->mapWithKeys(fn ($status) => [
                $status->value => $status->label(),
            ])
            ->toArray();
    }
}
