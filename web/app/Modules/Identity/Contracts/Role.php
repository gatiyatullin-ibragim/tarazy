<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Admin = 'admin';

    public function label(): string
    {
        return __('roles.'.$this->value);
    }
}
