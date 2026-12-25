<?php

declare(strict_types=1);

namespace App\Modules\Contests\Models;

use App\Support\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property string $title
 * @property int $owner_id
 * @property string $rules icpc | ioi
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $freeze_at
 * @property CarbonImmutable|null $unfrozen_at
 * @property int $penalty_minutes
 * @property bool $penalize_ce
 * @property-read Collection<int, ContestProblem> $problems
 */
final class Contest extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    /** @return HasMany<ContestProblem, $this> */
    public function problems(): HasMany
    {
        return $this->hasMany(ContestProblem::class)->orderBy('label');
    }

    public function hasStarted(): bool
    {
        return now()->greaterThanOrEqualTo($this->starts_at);
    }

    public function hasEnded(): bool
    {
        return now()->greaterThanOrEqualTo($this->ends_at);
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'freeze_at' => 'immutable_datetime',
            'unfrozen_at' => 'immutable_datetime',
            'penalty_minutes' => 'integer',
            'penalize_ce' => 'boolean',
        ];
    }
}
