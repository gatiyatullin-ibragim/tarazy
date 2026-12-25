<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Events;

use Illuminate\Broadcasting\PrivateChannel;

/** Sent synchronously by the result consumer through the broadcasting connection (Reverb). */
interface LiveEvent
{
    public function channel(): PrivateChannel;

    public function name(): string;

    /** @return array<string, mixed> */
    public function payload(): array;
}
