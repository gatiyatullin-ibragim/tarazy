<?php

declare(strict_types=1);

namespace App\Modules\Contests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $contest_id
 * @property string $label
 * @property int $problem_id
 * @property int $problem_version_id
 */
final class ContestProblem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
