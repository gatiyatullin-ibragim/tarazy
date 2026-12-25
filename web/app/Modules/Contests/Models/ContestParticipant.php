<?php

declare(strict_types=1);

namespace App\Modules\Contests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $contest_id
 * @property int $user_id
 * @property int $extra_minutes
 */
final class ContestParticipant extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'user_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['extra_minutes' => 'integer'];
    }
}
