<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use RuntimeException;

/** The same Idempotency-Key was used before with a different request body. */
final class IdempotencyConflict extends RuntimeException {}
