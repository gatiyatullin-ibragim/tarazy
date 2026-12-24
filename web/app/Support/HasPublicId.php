<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Gives an Eloquent model a random public_id, used in URLs instead of the internal key.
 *
 * @mixin Model
 */
trait HasPublicId
{
    public static function bootHasPublicId(): void
    {
        static::creating(function (Model $model): void {
            if (empty($model->getAttribute('public_id'))) {
                $model->setAttribute('public_id', PublicId::generate());
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
