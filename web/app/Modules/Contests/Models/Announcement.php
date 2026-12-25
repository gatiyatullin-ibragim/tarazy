<?php

declare(strict_types=1);

namespace App\Modules\Contests\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $contest_id
 * @property int $author_id
 * @property string $body
 * @property Carbon $created_at
 */
final class Announcement extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'contest_announcements';

    protected $guarded = ['id'];
}
