<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions\Fortify;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /** @return array<int, Rule|array<mixed>|string> */
    protected function passwordRules(): array
    {
        return ['required', 'string', Password::min(10)->max(128), 'confirmed'];
    }
}
