<?php

declare(strict_types=1);

namespace App\Modules\Contests\Models;

use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A participant's question to the jury. The answer goes to the asker, or to everyone when the jury marks it public.
 *
 * @property int $id
 * @property string $public_id
 * @property int $contest_id
 * @property int $user_id
 * @property int|null $contest_problem_id
 * @property string $question
 * @property string|null $answer
 * @property int|null $answered_by
 * @property Carbon|null $answered_at
 * @property bool $public
 * @property Carbon $created_at
 */
final class Clarification extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $table = 'contest_clarifications';

    protected $guarded = ['id', 'public_id'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'public' => 'boolean'];
    }
}
