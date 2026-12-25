<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $attempt_id
 * @property int $ordinal
 * @property string $verdict
 * @property int $cpu_ms
 * @property int $wall_ms
 * @property int $memory_kib
 * @property int|null $exit_code
 * @property int|null $signal
 * @property int $reruns
 */
final class TestResult extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'submission_test_results';

    protected $primaryKey = 'attempt_id';

    protected $guarded = [];
}
