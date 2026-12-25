<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Contracts\Verdict;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $submission_id
 * @property int $attempt_no
 * @property string $priority
 * @property SubmissionStatus $status
 * @property Verdict|null $verdict
 * @property string|null $compile_log
 * @property string|null $internal_error
 * @property string|null $worker_id
 * @property int|null $score
 * @property int|null $problem_version_id version a rejudge judges against (null: the submission's)
 * @property int|null $rejudge_batch_id set for attempts of a rejudge; current only once the rejudge is applied
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
final class Attempt extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'submission_attempts';

    protected $guarded = ['id'];

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    /** @return HasMany<TestResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(TestResult::class, 'attempt_id')->orderBy('ordinal');
    }

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'verdict' => Verdict::class,
            'attempt_no' => 'integer',
            'score' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
