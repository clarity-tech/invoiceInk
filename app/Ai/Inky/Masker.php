<?php

namespace App\Ai\Inky;

use App\Models\Customer;
use App\Models\Organization;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Keeps customers' identities from Anthropic. Everything bound for the model
 * passes through mask(): customers become "Customer N", and contact names,
 * email addresses and phone numbers are removed. Everything shown to the person
 * passes back through unmask().
 *
 * This is pseudonymization, not anonymization: invoice numbers, amounts and
 * dates still go, and a name the person types that is not one of the
 * organization's customers cannot be recognised. One instance serves one
 * request, as it holds the conversation's alias book.
 */
final class Masker
{
    private const ALIAS = '/Customer (\d+)/';

    private const EMAIL = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    private const PHONE = '/(?<![\w.])\+?\d(?:[\s().\-]?\d){8,}(?![\w])/';

    /** Words that name no one on their own, so a customer's first word is not masked when it is one. */
    private const COMMON_WORDS = [
        'global', 'first', 'united', 'international', 'general', 'national', 'royal', 'premier', 'digital',
        'systems', 'solutions', 'services', 'industries', 'enterprises', 'group', 'trading', 'consulting',
        'studio', 'studios', 'technologies', 'technology', 'associates', 'partners', 'company', 'holdings',
        'express', 'prime', 'smart', 'green', 'blue', 'bright', 'summit', 'pacific', 'atlantic', 'central',
    ];

    private const LEGAL_SUFFIX = '/[\s,]+(?:pvt\.?\s+ltd\.?|private\s+limited|ltd\.?|limited|llc|l\.l\.c\.?|inc\.?|incorporated|corp\.?|corporation|gmbh|co\.?|llp|plc|fze|fzco|pte\.?\s+ltd\.?|s\.a\.|b\.v\.)\s*$/i';

    /** Names tried in one pattern, kept well inside what a single pattern can hold. */
    private const BATCH = 150;

    /** @var list<array{pattern: string, owners: array<string, array{id: int, name: string}>}>|null */
    private ?array $customerMatchers = null;

    /** @var list<string>|null */
    private ?array $contactPatterns = null;

    /** @var array<int, string>|null */
    private ?array $currentNames = null;

    /**
     * @param  array<int, string>|null  $customerNames  the organization's customers by id, when the caller already has them
     */
    public function __construct(
        private readonly Organization $organization,
        private readonly AliasBook $book,
        ?array $customerNames = null,
    ) {
        $this->currentNames = $customerNames;
    }

    public function book(): AliasBook
    {
        return $this->book;
    }

    /**
     * Text on its way to the model.
     */
    public function mask(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }

        // Invalid bytes would make every pattern below fail; drop them first.
        $text = mb_scrub($text, 'UTF-8');

        // Addresses and numbers first, so a customer's name inside an address is
        // removed with it rather than half replaced.
        $text = $this->replaced(preg_replace(self::EMAIL, '[email]', $text));
        $text = $this->replaced(preg_replace(self::PHONE, '[phone]', $text));

        foreach ($this->customerMatchers() as $matcher) {
            $text = $this->replaced(preg_replace_callback(
                $matcher['pattern'],
                function (array $match) use ($matcher): string {
                    $owner = $matcher['owners'][$this->key($match[0])] ?? null;

                    // A name the pattern found but the table cannot place is still
                    // removed: failing to alias it must not mean sending it.
                    return $owner === null ? '[customer]' : $this->book->aliasFor($owner['id'], $owner['name']);
                },
                $text,
            ));
        }

        foreach ($this->contactPatterns() as $pattern) {
            $text = $this->replaced(preg_replace($pattern, '[contact]', $text));
        }

        return $text;
    }

    /**
     * A failed pattern returns null. Passing the text on unmasked would send
     * the very names this exists to keep back, so it stops the request instead.
     */
    private function replaced(?string $text): string
    {
        return $text ?? throw new RuntimeException('Text could not be checked for customer names, so it was not sent.');
    }

    /**
     * Text on its way to the person: "Customer 3" becomes that customer's name.
     */
    public function unmask(string $text): string
    {
        return preg_replace_callback(
            self::ALIAS,
            fn (array $match): string => $this->nameFor((int) $match[1]) ?? $match[0],
            $text,
        ) ?? $text;
    }

    /**
     * The customer an alias such as "Customer 3" stands for, only if it is one
     * this conversation has handed out and the customer is still the
     * organization's.
     */
    public function resolve(string $alias): ?int
    {
        if (! preg_match('/^\s*Customer\s+(\d+)\s*$/i', $alias, $match)) {
            return null;
        }

        $id = $this->book->customerId((int) $match[1]);

        return $id !== null && array_key_exists($id, $this->customerNames()) ? $id : null;
    }

    public function aliasFor(Customer $customer): string
    {
        return $this->book->aliasFor($customer->id, $customer->name);
    }

    public function aliasForId(int $customerId): string
    {
        return $this->book->aliasFor($customerId, $this->customerNames()[$customerId] ?? '');
    }

    public function streamUnmasker(): StreamUnmasker
    {
        return new StreamUnmasker($this);
    }

    private function nameFor(int $number): ?string
    {
        $id = $this->book->customerId($number);

        if ($id === null) {
            return null;
        }

        return $this->customerNames()[$id] ?? $this->book->fallbackName($number);
    }

    /**
     * The names of the customers this conversation has aliased, as they are now.
     *
     * @return array<int, string>
     */
    private function customerNames(): array
    {
        return $this->currentNames ??= Customer::withTrashed()
            ->withoutGlobalScopes()
            ->where('organization_id', $this->organization->id)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The ways customers are named, as a few large patterns rather than one per
     * name, so an organization with thousands of customers is no slower to mask
     * than one with ten. A customer is named by their full name, by the name
     * without its company suffix ("Sandline Pharmacy LLC" and "Sandline
     * Pharmacy"), and by a distinctive first word when no other customer shares
     * it. Longest first, so "Acme Industries" is replaced before "Acme".
     *
     * @return list<array{pattern: string, owners: array<string, array{id: int, name: string}>}>
     */
    private function customerMatchers(): array
    {
        if ($this->customerMatchers !== null) {
            return $this->customerMatchers;
        }

        $customers = Customer::withTrashed()
            ->withoutGlobalScopes()
            ->where('organization_id', $this->organization->id)
            ->get(['id', 'name']);

        $needles = [];
        $firstWords = [];

        foreach ($customers as $customer) {
            $name = trim(preg_replace('/\s+/', ' ', (string) $customer->name) ?? '');

            if ($name === '') {
                continue;
            }

            $variants = [$name];
            $stripped = trim(preg_replace(self::LEGAL_SUFFIX, '', $name) ?? $name);

            if ($stripped !== $name) {
                $variants[] = $stripped;
            }

            foreach ($variants as $variant) {
                if (Str::length($variant) >= 3) {
                    $needles[$this->key($variant)] ??= ['id' => $customer->id, 'name' => $customer->name, 'needle' => $variant];
                }
            }

            $first = Str::before($stripped, ' ');
            $firstWords[$this->key($first)][] = ['id' => $customer->id, 'name' => $customer->name, 'needle' => $first];
        }

        foreach ($firstWords as $word => $owners) {
            if (count($owners) === 1 && Str::length($word) >= 5 && ! in_array($word, self::COMMON_WORDS, true)) {
                $needles[$word] ??= $owners[0];
            }
        }

        uasort($needles, fn (array $a, array $b): int => Str::length($b['needle']) <=> Str::length($a['needle']));

        $matchers = [];

        foreach (array_chunk($needles, self::BATCH, preserve_keys: true) as $batch) {
            $matchers[] = [
                'pattern' => $this->patternFor(array_column($batch, 'needle')),
                'owners' => array_map(fn (array $entry): array => ['id' => $entry['id'], 'name' => $entry['name']], $batch),
            ];
        }

        return $this->customerMatchers = $matchers;
    }

    /**
     * Contacts' names, which are people rather than companies and need no alias.
     *
     * @return list<string>
     */
    private function contactPatterns(): array
    {
        if ($this->contactPatterns !== null) {
            return $this->contactPatterns;
        }

        $names = [];

        foreach (Customer::withTrashed()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->get(['id', 'emails']) as $customer) {
            foreach ($customer->emails?->getNames() ?? [] as $name) {
                $name = trim((string) $name);

                if (Str::length($name) >= 4) {
                    $names[$this->key($name)] = $name;
                }
            }
        }

        uasort($names, fn (string $a, string $b): int => Str::length($b) <=> Str::length($a));

        return $this->contactPatterns = array_map($this->patternFor(...), array_chunk(array_values($names), self::BATCH));
    }

    /**
     * How a name is compared: lower case, single spaces.
     */
    private function key(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }

    /**
     * One pattern that matches any of the names, whole words only, whatever the
     * case or the spacing between their words.
     *
     * @param  list<string>  $needles
     */
    private function patternFor(array $needles): string
    {
        $alternatives = array_map(
            fn (string $needle): string => preg_replace('/\\\\? +/', '\\s+', preg_quote($needle, '/')),
            $needles,
        );

        return '/(?<![\p{L}\p{N}])(?:'.implode('|', $alternatives).')(?![\p{L}\p{N}])/iu';
    }
}
