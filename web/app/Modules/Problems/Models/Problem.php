<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property string $slug
 * @property string $title
 * @property string $statement
 * @property int $cpu_ms
 * @property int $wall_ms
 * @property int $memory_kib
 * @property int $output_kib
 * @property string $checker
 * @property float|null $float_epsilon
 * @property bool $is_published
 */
final class Problem extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** @return HasMany<ProblemTest, $this> */
    public function tests(): HasMany
    {
        return $this->hasMany(ProblemTest::class)->orderBy('ordinal');
    }

    protected function casts(): array
    {
        return [
            'cpu_ms' => 'integer', 'wall_ms' => 'integer', 'memory_kib' => 'integer', 'output_kib' => 'integer',
            'float_epsilon' => 'float', 'is_published' => 'boolean',
        ];
    }
}
