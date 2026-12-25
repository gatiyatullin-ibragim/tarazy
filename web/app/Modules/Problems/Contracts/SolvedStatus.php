<?php

declare(strict_types=1);

namespace App\Modules\Problems\Contracts;

/**
 * Per-user status of problems for the catalogue. Implemented by the module that owns submissions (dependency
 * inversion: Problems does not depend on Submissions).
 */
interface SolvedStatus
{
    /**
     * @param  list<int>  $problemIds
     * @return array<int, 'solved'|'tried'> problems without submissions are absent
     */
    public function statuses(int $userId, array $problemIds): array;
}
