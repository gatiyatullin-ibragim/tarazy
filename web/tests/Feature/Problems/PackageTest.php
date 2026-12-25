<?php

declare(strict_types=1);

use App\Modules\Problems\Services\Package\InvalidPackage;
use App\Modules\Problems\Services\Package\PackageArchive;
use App\Modules\Problems\Services\Package\PackageFormat;

/** Brief §9: archive import is safe against path traversal, links and zip bombs. */
function refused(string $zip, string $contains = '', int $maxFile = PackageArchive::MAX_FILE_BYTES, int $maxTotal = PackageArchive::MAX_TOTAL_BYTES): void
{
    try {
        PackageArchive::read($zip, $maxFile, $maxTotal);
    } catch (InvalidPackage $e) {
        expect($e->getMessage())->toContain($contains);

        return;
    }
    test()->fail('the archive was accepted');
}

dataset('bad names', [
    'parent' => ['../evil.txt'],
    'nested parent' => ['tests/../../evil.txt'],
    'absolute' => ['/etc/cron.d/evil'],
    'backslash' => ['..\\evil.txt'],
    'drive letter' => ['C:/evil.txt'],
    'dot segment' => ['tests/./01.in'],
    'hidden file' => ['.htaccess'],
    'too deep' => ['a/b/c/d/e.txt'],
    'space' => ['my file.txt'],
    'unicode' => ['тесты/01.in'],
]);

it('refuses entry names that could leave the package', function (string $name): void {
    refused(zipOf([$name => 'x']), 'entry name not allowed');
})->with('bad names');

it('refuses symlinks and other non-regular entries', function (): void {
    $zip = zipOf(['statement.md' => '/etc/passwd'], function (ZipArchive $z): void {
        $z->setExternalAttributesName('statement.md', ZipArchive::OPSYS_UNIX, (0120777 << 16));
    });
    refused($zip, 'not a regular file');
    $fifo = zipOf(['statement.md' => ''], function (ZipArchive $z): void {
        $z->setExternalAttributesName('statement.md', ZipArchive::OPSYS_UNIX, (0010644 << 16));
    });
    refused($fifo, 'not a regular file');
});

it('refuses zip bombs by compression ratio and by size', function (): void {
    refused(zipOf(['tests/01.in' => str_repeat('0', 8 * 1024 * 1024)]), 'zip bomb');
    refused(zipOf(['tests/01.in' => random_bytes(4096)]), 'larger than', maxFile: 1024);
    refused(zipOf(['a.txt' => random_bytes(3000), 'b.txt' => random_bytes(3000)]), 'more than the allowed size', maxTotal: 5000);
});

it('refuses an archive whose headers lie about sizes', function (): void {
    $path = zipOf(['statement.md' => str_repeat('x', 1000)], function (ZipArchive $z): void {
        $z->setCompressionName('statement.md', ZipArchive::CM_STORE);
    });
    $bytes = (string) file_get_contents($path);
    // Uncompressed size: local header offset 22, central directory header offset 24 (both little-endian).
    $local = strpos($bytes, "PK\x03\x04");
    $central = strpos($bytes, "PK\x01\x02");
    $bytes = substr_replace($bytes, pack('V', 10), $local + 22, 4);
    $bytes = substr_replace($bytes, pack('V', 10), $central + 24, 4);
    file_put_contents($path, $bytes);
    refused($path);
});

it('refuses encrypted entries, too many entries and things that are not zips', function (): void {
    refused(zipOf(['a.txt' => 'secret'], fn (ZipArchive $z) => $z->setEncryptionName('a.txt', ZipArchive::EM_AES_256, 'pw')), 'encrypted');
    $many = [];
    for ($i = 0; $i <= PackageArchive::MAX_ENTRIES; $i++) {
        $many["f{$i}.txt"] = '';
    }
    refused(zipOf($many), 'too many entries');
    $junk = tempnam(sys_get_temp_dir(), 'junk');
    file_put_contents($junk, random_bytes(2048));
    refused($junk, 'not a valid zip');
});

it('strips one wrapping folder and ignores macOS metadata', function (): void {
    $files = PackageArchive::read(zipOf(['pkg/problem.json' => '{}', 'pkg/tests/01.in' => '1', '__MACOSX/pkg/._x' => 'junk', 'pkg/.DS_Store' => 'x']));
    expect(array_keys($files))->toEqualCanonicalizing(['problem.json', 'tests/01.in']);
});

it('never fails with anything but InvalidPackage on corrupted archives (fuzz)', function (): void {
    $valid = (string) file_get_contents(zipOf(demoFiles('two-weights')));
    mt_srand(424242);
    $path = tempnam(sys_get_temp_dir(), 'fuzz');
    $accepted = 0;
    for ($i = 0; $i < 200; $i++) {
        $bytes = $valid;
        for ($k = 0, $n = mt_rand(1, 8); $k < $n; $k++) {
            $bytes[mt_rand(0, strlen($bytes) - 1)] = chr(mt_rand(0, 255));
        }
        if (mt_rand(0, 4) === 0) {
            $bytes = substr($bytes, 0, mt_rand(0, strlen($bytes)));
        }
        file_put_contents($path, $bytes);
        try {
            $files = PackageArchive::read($path);
            app(PackageFormat::class)->parse($files);
            $accepted++;
        } catch (InvalidPackage) {
            // Expected for most mutations.
        }
    }
    // Some mutations hit bytes nobody reads (e.g. timestamps); nothing else may escape.
    expect($accepted)->toBeLessThan(200);
});

function manifestWith(array $files, callable $change): array
{
    $m = json_decode($files['problem.json'], true);
    $change($m);
    $files['problem.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);

    return $files;
}

function formatProblems(array $files): array
{
    try {
        app(PackageFormat::class)->parse($files);
    } catch (InvalidPackage $e) {
        return $e->problems;
    }

    return [];
}

it('accepts the demo package and reads everything from it', function (): void {
    $p = app(PackageFormat::class)->parse(demoFiles('equal-pans'));
    expect($p->slug)->toBe('equal-pans')
        ->and($p->checker['kind'])->toBe('custom')->and($p->checker['source'])->toContain('int main')
        ->and($p->tests)->toHaveCount(14)->and($p->tests[0]['sample'])->toBeTrue()->and($p->tests[2]['sample'])->toBeFalse()
        ->and($p->subtasks)->toBe([
            ['title' => 'n ≤ 18', 'points' => 30, 'tests' => range(1, 7)],
            ['title' => 'n ≤ 100', 'points' => 70, 'tests' => range(1, 14)],
        ])
        ->and($p->wallMs)->toBe(3000)
        ->and(array_column($p->solutions, 'expected', 'name'))->toBe(['main.cpp' => 'OK', 'main.py' => 'OK', 'brute.py' => 'TLE', 'greedy.cpp' => 'WA']);
});

it('explains what is wrong with a package', function (): void {
    $f = demoFiles('equal-pans');
    expect(formatProblems(array_diff_key($f, ['problem.json' => 1])))->toBe(['problem.json is missing']);
    expect(formatProblems(['problem.json' => '{'] + $f)[0])->toStartWith('problem.json is not valid JSON');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['limits']['cpu_ms'] = 1))[0])->toStartWith('problem.json does not match the format');
    expect(formatProblems(array_diff_key($f, ['checker.cpp' => 1])))->toContain('checker: checker.cpp is missing');
    expect(formatProblems(array_diff_key($f, ['tests/03.in' => 1, 'tests/03.ans' => 1])))->toContain('tests: test 3 is missing (tests are numbered 1…n without gaps)');
    expect(formatProblems(array_diff_key($f, ['tests/14.ans' => 1])))->toContain('tests: test 14 has no .ans file');
    expect(formatProblems($f + ['notes.txt' => 'x']))->toContain('unexpected file notes.txt (every file must be referenced)');
    expect(formatProblems($f + ['tests/1.in' => 'x']))->toContain('tests: test 1 has two .in files (tests/01.in, tests/1.in)');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['subtasks'][0]['points'] = 20)))->toContain('subtasks: points add up to 90, not 100');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['subtasks'][1]['tests'] = '1-13')))->toContain('subtasks: every test must belong to at least one subtask');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['subtasks'][1]['tests'] = '1-15')))->toContain('subtask 2: test range 1-15 is outside 1…14');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['samples'] = [40])))->toContain('samples: there is no test 40');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['validator']['language'] = 'cobol')))->toContain('validator: unknown language cobol');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['solutions'] = [['language' => 'python3', 'source' => 'solutions/brute.py', 'expected' => 'TLE']])))
        ->toContain('solutions: at least one solution must be expected to get OK');
    expect(formatProblems(manifestWith($f, fn (&$m) => $m['limits']['wall_ms'] = 500)))->toContain('limits: wall_ms must be at least cpu_ms');
    expect(formatProblems(['statement.md' => "\xff\xfe"] + $f))->toContain('statement: statement.md must be UTF-8 text');
});

it('never fails with anything but InvalidPackage on mutated manifests (fuzz)', function (): void {
    $files = demoFiles('equal-pans');
    $base = json_decode($files['problem.json'], true);
    $values = [null, true, 0, -1, 1.5, 1e308, '', 'x', '../../etc/passwd', [], ['a' => 1], [[]], str_repeat('a', 300)];
    $paths = [];
    $walk = function (array $node, array $path) use (&$walk, &$paths): void {
        foreach ($node as $k => $v) {
            $paths[] = [...$path, $k];
            if (is_array($v)) {
                $walk($v, [...$path, $k]);
            }
        }
    };
    $walk($base, []);
    mt_srand(77);
    for ($i = 0; $i < 400; $i++) {
        $m = $base;
        $path = $paths[mt_rand(0, count($paths) - 1)];
        $ref = &$m;
        foreach (array_slice($path, 0, -1) as $k) {
            $ref = &$ref[$k];
        }
        if (mt_rand(0, 3) === 0) {
            unset($ref[end($path)]);
        } else {
            $ref[end($path)] = $values[mt_rand(0, count($values) - 1)];
        }
        unset($ref);
        try {
            app(PackageFormat::class)->parse(['problem.json' => json_encode($m)] + $files);
        } catch (InvalidPackage) {
            // Expected.
        }
    }
    expect(true)->toBeTrue();
});
