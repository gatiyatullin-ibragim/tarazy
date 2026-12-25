<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $contest_id
 * @property array<string, mixed> $scope
 * @property string $status running | applied | cancelled
 * @property int $requested_by
 * @property int|null $decided_by
 * @property Carbon $created_at
 * @property Carbon|null $decided_at
 */
final class Rejudge extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    protected $table = 'rejudge_batches';

    protected $guarded = ['id', 'public_id'];

    protected function casts(): array
    {
        return ['scope' => 'array', 'decided_at' => 'datetime'];
    }
}
