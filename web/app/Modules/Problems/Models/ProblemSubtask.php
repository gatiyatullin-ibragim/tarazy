<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * IOI subtask: its points are earned when every test of the subtask passes.
 *
 * @property int $id
 * @property int $version_id
 * @property int $number
 * @property int $points
 * @property string $title
 * @property list<int> $tests test ordinals
 */
final class ProblemSubtask extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'points' => 'integer', 'tests' => PgIntArray::class];
    }
}
