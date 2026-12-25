<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One version of a problem. Drafts are edited; a published version is frozen by database triggers.
 *
 * @property int $id
 * @property int $problem_id
 * @property int $number
 * @property string $status
 * @property string $title
 * @property string $statement_md
 * @property string $statement_html
 * @property int $cpu_ms
 * @property int $wall_ms
 * @property int $memory_kib
 * @property int $output_kib
 * @property string $checker
 * @property float|null $float_epsilon
 * @property string|null $checker_language
 * @property string|null $checker_source
 * @property string|null $checker_source_sha256
 * @property string|null $validator_language
 * @property string|null $validator_source
 * @property int|null $created_by
 * @property int|null $published_by
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Problem $problem
 */
final class ProblemVersion extends Model
{
    protected $guarded = ['id'];

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** @return BelongsTo<Problem, $this> */
    public function problem(): BelongsTo
    {
        return $this->belongsTo(Problem::class);
    }

    /** @return HasMany<ProblemTest, $this> */
    public function tests(): HasMany
    {
        return $this->hasMany(ProblemTest::class, 'version_id')->orderBy('ordinal');
    }

    /** @return HasMany<ProblemSubtask, $this> */
    public function subtasks(): HasMany
    {
        return $this->hasMany(ProblemSubtask::class, 'version_id')->orderBy('number');
    }

    /** @return HasMany<ProblemSolution, $this> */
    public function solutions(): HasMany
    {
        return $this->hasMany(ProblemSolution::class, 'version_id')->orderBy('name');
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer', 'cpu_ms' => 'integer', 'wall_ms' => 'integer', 'memory_kib' => 'integer',
            'output_kib' => 'integer', 'float_epsilon' => 'float', 'published_at' => 'datetime',
        ];
    }
}
