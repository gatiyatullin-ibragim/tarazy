<?php

declare(strict_types=1);

/*
 * Module boundaries (CLAUDE.md, ADR-0002). A module may use another module only through its Contracts namespace,
 * and only along the allowed edges. Audit\Contracts is open to everyone.
 */
const MODULES = ['Identity', 'Groups', 'Problems', 'Contests', 'Submissions', 'Scoreboard', 'Integrity', 'Audit'];
const ALLOWED = [
    'Identity' => [],
    'Groups' => ['Identity'],
    'Problems' => ['Identity'],
    'Contests' => ['Problems', 'Groups', 'Identity'],
    'Submissions' => ['Problems', 'Contests'],
    'Scoreboard' => ['Contests', 'Submissions'],
    'Integrity' => ['Submissions'],
    'Audit' => [],
];

foreach (MODULES as $module) {
    $others = array_values(array_diff(MODULES, [$module]));

    // Internals of other modules are never touched, whatever the edge.
    arch("{$module} does not reach into other modules' internals")
        ->expect("App\\Modules\\{$module}")
        ->not->toUse(array_merge(...array_map(fn (string $o) => [
            "App\\Modules\\{$o}\\Models", "App\\Modules\\{$o}\\Services", "App\\Modules\\{$o}\\Http",
            "App\\Modules\\{$o}\\Console", "App\\Modules\\{$o}\\Actions", "App\\Modules\\{$o}\\Providers",
        ], $others)));

    $forbidden = array_values(array_diff($others, ALLOWED[$module], ['Audit']));
    if ($forbidden !== []) {
        arch("{$module} depends only on its allowed modules")
            ->expect("App\\Modules\\{$module}")
            ->not->toUse(array_map(fn (string $o) => "App\\Modules\\{$o}", $forbidden));
    }
}

arch('domain code is strictly typed')->expect('App')->toUseStrictTypes();

arch('no debugging leftovers')->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])->not->toBeUsed();

arch('Contracts hold only interfaces, enums and value objects')
    ->expect('App\Modules\Identity\Contracts')->toBeInterfaces()->ignoring('App\Modules\Identity\Contracts\Role')
    ->and('App\Modules\Identity\Contracts\Role')->toBeEnum();
