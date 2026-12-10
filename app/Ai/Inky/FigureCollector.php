<?php

namespace App\Ai\Inky;

use Illuminate\Support\Str;

/**
 * Where a tool leaves the figure it built, for the controller to send to the
 * browser. A figure carries real names and so is kept out of what the tool
 * returns to the model; this is the only way out of the tool for it.
 */
final class FigureCollector
{
    /** @var list<array<string, mixed>> */
    private array $figures = [];

    /**
     * @param  array<string, mixed>  $figure
     */
    public function add(array $figure): void
    {
        $this->figures[] = ['id' => (string) Str::ulid(), 'note' => null, ...$figure];
    }

    /**
     * The figures added since the last call.
     *
     * @return list<array<string, mixed>>
     */
    public function drain(): array
    {
        $figures = $this->figures;
        $this->figures = [];

        return $figures;
    }
}
