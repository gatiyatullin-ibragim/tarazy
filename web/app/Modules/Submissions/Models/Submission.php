<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Contracts\Verdict;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property int $problem_id
 * @property int $problem_version_id
 * @property string $kind solution | author_solution | validation
 * @property int|null $contest_id
 * @property string $scoring verdict | points (IOI: every test runs and the score counts)
 * @property int|null $score
 * @property int|null $package_check_id
 * @property string|null $package_role solution name (author_solution) or "validator"
 * @property string|null $expected_verdict
 * @property string $language
 * @property string $source
 * @property string $source_sha256
 * @property SubmissionStatus $status
 * @property Verdict|null $verdict
 * @property int $current_attempt_no
 * @property string $idempotency_key
 * @property string $request_hash
 * @property Carbon $created_at
 * @property-read Attempt|null $currentAttempt
 */
final class Submission extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    /** @return HasMany<Attempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class)->orderBy('attempt_no');
    }

    /** The attempt whose result the submission shows (fencing: only its result is ever applied). */
    public function currentAttempt(): ?Attempt
    {
        return Attempt::query()->with('results')->where('submission_id', $this->id)
            ->where('attempt_no', $this->current_attempt_no)->first();
    }

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'verdict' => Verdict::class,
            'current_attempt_no' => 'integer',
            'score' => 'integer',
            'contest_id' => 'integer',
        ];
    }
}
