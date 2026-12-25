<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One run of a problem version's package: the validator on every test and every author solution, each a
 * submission of its own. Passed when every item got what it had to get.
 *
 * @property int $id
 * @property string $public_id
 * @property int $problem_id
 * @property int $problem_version_id
 * @property string $fingerprint
 * @property int $requested_by
 * @property string $status running | passed | failed
 * @property Carbon $created_at
 * @property Carbon|null $finished_at
 */
final class PackageCheck extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'public_id'];

    /** @return HasMany<Submission, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(Submission::class)->orderByRaw("kind = 'author_solution', package_role");
    }

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }
}
