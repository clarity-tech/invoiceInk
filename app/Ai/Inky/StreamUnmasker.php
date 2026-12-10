<?php

namespace App\Ai\Inky;

/**
 * Unmasks an answer as it streams. A name can arrive split across chunks
 * ("Custo", "mer 1"), so a tail that could still grow into an alias is held
 * back until the next chunk shows what it is.
 */
final class StreamUnmasker
{
    private string $pending = '';

    public function __construct(private readonly Masker $masker) {}

    public function push(string $delta): string
    {
        $this->pending .= $delta;

        if (preg_match('/C(?:u(?:s(?:t(?:o(?:m(?:e(?:r(?: \d*)?)?)?)?)?)?)?)?\z/', $this->pending, $match, PREG_OFFSET_CAPTURE)) {
            $cut = $match[0][1];
        } else {
            $cut = strlen($this->pending);
        }

        $safe = substr($this->pending, 0, $cut);
        $this->pending = substr($this->pending, $cut);

        return $this->masker->unmask($safe);
    }

    /**
     * What was held back, once nothing more is coming.
     */
    public function flush(): string
    {
        $rest = $this->masker->unmask($this->pending);
        $this->pending = '';

        return $rest;
    }
}
