<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\Directory;
use App\Modules\Identity\Models\User;

final class UserDirectory implements Directory
{
    public function idsByEmail(array $emails): array
    {
        $emails = array_values(array_unique(array_map(fn (string $e): string => mb_strtolower(trim($e)), $emails)));
        if ($emails === []) {
            return [];
        }
        $out = [];
        // citext column: the comparison is case-insensitive in PostgreSQL.
        foreach (User::query()->whereIn('email', $emails)->whereNotNull('email_verified_at')->get(['id', 'email']) as $u) {
            $out[mb_strtolower($u->email)] = $u->id;
        }

        return $out;
    }

    public function people(array $userIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 1000) as $chunk) {
            foreach (User::query()->whereIn('id', $chunk)->get(['id', 'name', 'email']) as $u) {
                $out[$u->id] = ['name' => $u->name, 'email' => $u->email];
            }
        }

        return $out;
    }
}
