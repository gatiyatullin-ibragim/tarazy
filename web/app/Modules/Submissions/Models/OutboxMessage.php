<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $stream
 * @property array<string, mixed> $payload
 * @property Carbon|null $published_at
 */
final class OutboxMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'published_at' => 'datetime'];
    }
}
