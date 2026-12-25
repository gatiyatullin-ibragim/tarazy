<?php

declare(strict_types=1);

namespace App\Modules\Groups\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $group_id
 * @property int $user_id
 */
final class GroupMember extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'group_id';

    protected $guarded = [];
}
