<?php

declare(strict_types=1);

namespace App\Modules\Scoreboard\Broadcasting;

use App\Modules\Contests\Contracts\ContestDirectory;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * `private-contests.{id}.public`: participants and jury. `private-contests.{id}.jury`: the jury only.
 * Events carry no results, only "reload"; the reload goes through the audience rules.
 */
final class ContestChannel
{
    public function __construct(private readonly ContestDirectory $contests) {}

    public function join(Authenticatable $user, string $publicId, string $audience): bool
    {
        $contest = $this->contests->infoByPublicId($publicId);
        if ($contest === null) {
            return false;
        }

        return match ($audience) {
            'jury' => $this->contests->isJury($user, $contest->id),
            'public' => $this->contests->canView($user, $contest->id),
            default => false,
        };
    }
}
