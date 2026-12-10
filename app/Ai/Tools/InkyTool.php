<?php

namespace App\Ai\Tools;

use App\Ai\Inky\InkyRun;
use App\Currency;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * What every Inky tool shares. A tool answers the model with text that has only
 * aliases and numbers in it, and hands anything showing a customer by name to
 * the figure collector instead, which only the controller reads.
 */
abstract class InkyTool implements Tool
{
    public function __construct(protected readonly InkyRun $run) {}

    /**
     * The name the model calls the tool by.
     */
    abstract public function name(): string;

    /**
     * What the person is told while it runs, such as "Checking who owes you".
     */
    abstract public function label(): string;

    /**
     * @return array<string, mixed>
     */
    abstract protected function lookup(Request $request): array;

    public function handle(Request $request): Stringable|string
    {
        try {
            $result = $this->lookup($request);
        } catch (InkyToolError $error) {
            $result = ['error' => $error->getMessage()];
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    protected function homeCurrency(): Currency
    {
        $currency = $this->run->organization->currency;

        return $currency instanceof Currency ? $currency : (Currency::tryFrom((string) $currency) ?? Currency::default());
    }

    /**
     * The customer a tool call names, as "Customer 2", or null when it names none.
     *
     * @throws InkyToolError when it names one this conversation has not met
     */
    protected function customerId(Request $request, string $key = 'customer'): ?int
    {
        $alias = trim((string) $request->string($key));

        if ($alias === '') {
            return null;
        }

        return $this->run->masker->resolve($alias)
            ?? throw new InkyToolError("There is no customer called \"{$alias}\". Customers are only known by names such as \"Customer 2\", as they appeared earlier in this conversation or in a tool result.");
    }

    /**
     * An amount for the model: quote "display", compare "minor".
     *
     * @return array{display: string, minor: int}
     */
    protected function amount(int $minor, Currency $currency): array
    {
        return ['display' => $currency->formatAmount($minor), 'minor' => $minor];
    }

    /**
     * An amount for a figure, which the browser formats itself.
     *
     * @return array{amount: int, currency: string}
     */
    protected function money(int $minor, Currency $currency): array
    {
        return ['amount' => $minor, 'currency' => $currency->value];
    }
}
