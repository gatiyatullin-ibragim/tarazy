<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

/** Looking people up for groups, contests and scoreboards (other modules never read the users table). */
interface Directory
{
    /**
     * Verified accounts by e-mail (case-insensitive). Unknown or unverified addresses are absent.
     *
     * @param  list<string>  $emails
     * @return array<string, int> lower-cased e-mail => user id
     */
    public function idsByEmail(array $emails): array;

    /**
     * @param  list<int>  $userIds
     * @return array<int, array{name: string, email: string}>
     */
    public function people(array $userIds): array;
}
