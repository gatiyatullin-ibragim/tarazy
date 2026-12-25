<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A problem's identity and catalogue data. Everything that is judged lives in a {@see ProblemVersion}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $slug
 * @property int|null $author_id
 * @property list<string> $topics
 * @property int $difficulty
 * @property int|null $published_version_id
 * @property bool $listed false: reachable only through contests
 * @property ProblemVersion|null $publishedVersion
 * @property ProblemVersion|null $draft
 */
final class Problem extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** @return HasMany<ProblemVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ProblemVersion::class)->orderBy('number');
    }

    /** @return BelongsTo<ProblemVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(ProblemVersion::class, 'published_version_id');
    }

    /** @return HasOne<ProblemVersion, $this> */
    public function draft(): HasOne
    {
        return $this->hasOne(ProblemVersion::class)->where('status', 'draft');
    }

    public function isPublished(): bool
    {
        return $this->published_version_id !== null;
    }

    protected function casts(): array
    {
        return ['difficulty' => 'integer', 'topics' => PgTextArray::class, 'listed' => 'boolean'];
    }
}
