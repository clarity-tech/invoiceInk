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

    /**
     * What the status means, as a colour. Kept in step with StatusBadge.vue,
     * which draws the pill in the app; this one colours the band on the public
     * document.
     *
     * Sent is blue rather than the brand violet, which is also what links are,
     * so a "Sent" pill no longer reads as something to click. Void is muted
     * rather than red: a cancelled document needs nothing done, and red is kept
     * for what does.
     */
    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'gray',
            self::SENT => 'blue',
            self::ACCEPTED => 'teal',
            self::PARTIALLY_PAID => 'amber',
            self::PAID => 'green',
            self::VOID => 'muted',
        };
    }

    public function badge(): string
    {
        $colors = [
            'gray' => 'bg-gray-100 text-gray-800',
            'blue' => 'bg-blue-100 text-blue-800',
            'teal' => 'bg-teal-100 text-teal-800',
            'amber' => 'bg-amber-100 text-amber-800',
            'green' => 'bg-green-100 text-green-800',
            'muted' => 'bg-white text-gray-500 line-through ring-1 ring-inset ring-gray-300',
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
