<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Problems\Contracts\SolvedStatus;
use Illuminate\Support\Facades\DB;

/** Solved = some solution of the user got OK on any version; tried = submitted, never OK. Package checks do not count. */
final class SubmissionSolvedStatus implements SolvedStatus
{
    public function statuses(int $userId, array $problemIds): array
    {
        if ($problemIds === []) {
            return [];
        }
        $rows = DB::table('submissions')
            ->where('user_id', $userId)->where('kind', 'solution')->whereIn('problem_id', $problemIds)
            ->groupBy('problem_id')
            ->selectRaw("problem_id, bool_or(verdict = 'OK') AS solved")
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->problem_id] = $r->solved ? 'solved' : 'tried';
        }

        return $out;
    }
}
