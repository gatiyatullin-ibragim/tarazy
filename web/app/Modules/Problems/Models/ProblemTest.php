<?php

declare(strict_types=1);

namespace App\Modules\Problems\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Test files live in object storage under their SHA-256; the database keeps the hashes.
 *
 * @property int $id
 * @property int $version_id
 * @property int $ordinal
 * @property string $input_sha256
 * @property string $answer_sha256
 * @property int $input_bytes
 * @property int $answer_bytes
 * @property bool $is_sample
 */
final class ProblemTest extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ordinal' => 'integer', 'input_bytes' => 'integer', 'answer_bytes' => 'integer',
            'is_sample' => 'boolean',
        ];
    }
}
