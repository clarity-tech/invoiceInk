<?php

namespace App\Ai\Inky;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Everything one answer works from. Built for the request and handed to the
 * agent and its tools, never held in a container singleton or a static: under
 * Octane a second request would otherwise see the first one's customers.
 */
final class InkyRun
{
    public function __construct(
        public readonly Organization $organization,
        public readonly User $user,
        public readonly Masker $masker,
        public readonly FigureCollector $figures,
        public readonly Carbon $today,
    ) {}
}
