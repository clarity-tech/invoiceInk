<?php

namespace App\Ai\Inky;

/**
 * Which customer each "Customer N" stands for, within one conversation.
 *
 * Numbers are handed out in the order customers first come up and never reused,
 * so an answer stored last week still means the same customer today. The name
 * kept beside each id is only a fallback for a customer deleted since.
 */
final class AliasBook
{
    private bool $changed = false;

    /**
     * @param  array<int|string, array{id: int, name: string}>  $entries  keyed by number
     */
    public function __construct(private array $entries = []) {}

    /**
     * @param  array<int|string, array{id: int, name: string}>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        return new self($data ?? []);
    }

    /**
     * @return array<int|string, array{id: int, name: string}>
     */
    public function toArray(): array
    {
        return $this->entries;
    }

    public function aliasFor(int $customerId, string $name): string
    {
        foreach ($this->entries as $number => $entry) {
            if ($entry['id'] === $customerId) {
                return self::label((int) $number);
            }
        }

        $number = $this->entries === [] ? 1 : max(array_map('intval', array_keys($this->entries))) + 1;
        $this->entries[$number] = ['id' => $customerId, 'name' => $name];
        $this->changed = true;

        return self::label($number);
    }

    public function customerId(int $number): ?int
    {
        return $this->entries[$number]['id'] ?? null;
    }

    public function fallbackName(int $number): ?string
    {
        return $this->entries[$number]['name'] ?? null;
    }

    /**
     * @return list<int>
     */
    public function customerIds(): array
    {
        return array_values(array_map(fn (array $entry): int => $entry['id'], $this->entries));
    }

    /**
     * Whether an alias was added since this was loaded, so it needs saving.
     */
    public function changed(): bool
    {
        return $this->changed;
    }

    public static function label(int $number): string
    {
        return "Customer {$number}";
    }
}
