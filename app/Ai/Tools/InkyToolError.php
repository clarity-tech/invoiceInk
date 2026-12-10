<?php

namespace App\Ai\Tools;

use RuntimeException;

/**
 * A lookup Inky's tool cannot do, in words fit to give back to the model.
 */
final class InkyToolError extends RuntimeException {}
