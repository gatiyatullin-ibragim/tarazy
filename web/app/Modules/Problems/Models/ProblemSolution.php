<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An author's solution with the verdict it must get before the version may be published (`FAIL` = anything but OK).
 *
 * @property int $id
 * @property int $version_id
 * @property string $name
 * @property string $language
 * @property string $source
 * @property string $expected
 */
final class ProblemSolution extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
