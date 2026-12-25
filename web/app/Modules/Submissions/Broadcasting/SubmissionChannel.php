<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Broadcasting;

use App\Modules\Submissions\Models\Submission;
use Illuminate\Contracts\Auth\Authenticatable;

/** `private-submissions.{publicId}`: only the author receives live updates of a submission. */
final class SubmissionChannel
{
    public function join(Authenticatable $user, string $publicId): bool
    {
        return Submission::query()->where('public_id', $publicId)->where('user_id', $user->getAuthIdentifier())->exists();
    }
}
