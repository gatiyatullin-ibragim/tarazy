<?php

declare(strict_types=1);

namespace App\Modules\Groups\Models;

use App\Support\HasPublicId;
use App\Support\Num;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A teacher's list of students (a course group). Contests copy its members when the group is added.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property int $owner_id
 * @property Carbon $created_at
 */
final class Group extends Model
{
    use HasPublicId;

    protected $guarded = ['id', 'public_id'];

    /** @return list<int> */
    public function memberIds(): array
    {
        /** @var list<int> */
        return GroupMember::query()->where('group_id', $this->id)->orderBy('user_id')->pluck('user_id')->map(Num::int(...))->all();
    }
}
