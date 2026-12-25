<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Package;

use App\Support\MessageValidator;
use JsonException;

/**
 * Files of a package → {@see Package}. The manifest is checked against contracts/v1/problem-package.schema.json,
 * then everything the schema cannot express: referenced files exist, tests are numbered 1…n without gaps, every
 * file is used, subtasks cover every test and give 100 points, languages are known.
 */
final class PackageFormat
{
    public const MAX_TESTS = 1000;

    public const MAX_SOURCE_BYTES = 65536;

    public const MAX_STATEMENT_BYTES = 131072;

    /** @param  array<string, string>  $languages  id → label of the languages solutions may use */
    public function __construct(private readonly MessageValidator $validator, private readonly array $languages) {}

    /**
     * @param  array<string, string>  $files  path → bytes
     *
     * @throws InvalidPackage
     */
    public function parse(array $files): Package
    {
        if (! isset($files['problem.json'])) {
            throw InvalidPackage::because('problem.json is missing');
        }
        try {
            $manifest = json_decode($files['problem.json'], false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw InvalidPackage::because('problem.json is not valid JSON: '.$e->getMessage());
        }
        $error = $this->validator->check('problem-package', $manifest);
        if ($error !== null) {
            throw InvalidPackage::because('problem.json does not match the format: '.$error);
        }
        /**
         * Shape guaranteed by the schema check above.
         *
         * @var array{slug: string, title: string, topics?: list<string>, difficulty?: int, statement?: string,
         *     limits: array{cpu_ms: int, wall_ms?: int, memory_kib: int, output_kib?: int},
         *     checker: array{kind: string, float_epsilon?: float|int, language?: string, source?: string},
         *     validator: array{language: string, source: string}, samples?: list<int>,
         *     subtasks?: list<array{title?: string, points: int, tests: string}>,
         *     solutions: list<array{language: string, source: string, expected: string}>} $m
         */
        $m = json_decode($files['problem.json'], true, 32, JSON_THROW_ON_ERROR);

        $used = ['problem.json' => true];
        $problems = [];
        $text = function (string $path, int $max, string $what) use ($files, &$used, &$problems): string {
            if (! isset($files[$path])) {
                $problems[] = "{$what}: {$path} is missing";

                return '';
            }
            $used[$path] = true;
            $bytes = $files[$path];
            if ($bytes === '' || strlen($bytes) > $max) {
                $problems[] = "{$what}: {$path} must be 1…{$max} bytes";
            } elseif (! mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
                $problems[] = "{$what}: {$path} must be UTF-8 text";
            }

            return $bytes;
        };

        $statement = $text($m['statement'] ?? 'statement.md', self::MAX_STATEMENT_BYTES, 'statement');

        $tests = $this->tests($files, $used, $problems);
        $n = count($tests);
        foreach ($m['samples'] ?? [1] as $s) {
            if (isset($tests[$s - 1])) {
                $tests[$s - 1]['sample'] = true;
            } else {
                $problems[] = "samples: there is no test {$s}";
            }
        }

        $c = $m['checker'];
        $checker = ['kind' => $c['kind'], 'float_epsilon' => null, 'language' => null, 'source' => null];
        if ($c['kind'] === 'float' && isset($c['float_epsilon'])) {
            $checker['float_epsilon'] = (float) $c['float_epsilon'];
        }
        if ($c['kind'] === 'custom' && isset($c['language'], $c['source'])) {
            $checker['language'] = $c['language'];
            $checker['source'] = $text($c['source'], self::MAX_SOURCE_BYTES, 'checker');
        }

        $v = $m['validator'];
        $this->knownLanguage($v['language'], 'validator', $problems);
        $validator = ['language' => $v['language'], 'source' => $text($v['source'], self::MAX_SOURCE_BYTES, 'validator')];

        $solutions = [];
        $names = [];
        foreach ($m['solutions'] as $s) {
            $name = basename($s['source']);
            if (isset($names[$name])) {
                $problems[] = "solutions: two solutions are named {$name}";
            }
            $names[$name] = true;
            $this->knownLanguage($s['language'], "solution {$name}", $problems);
            $solutions[] = [
                'name' => $name,
                'language' => $s['language'],
                'source' => $text($s['source'], self::MAX_SOURCE_BYTES, "solution {$name}"),
                'expected' => $s['expected'],
            ];
        }
        if (! in_array('OK', array_column($solutions, 'expected'), true)) {
            $problems[] = 'solutions: at least one solution must be expected to get OK';
        }

        $subtasks = $this->subtasks($m['subtasks'] ?? [], $n, $problems);

        foreach (array_keys($files) as $path) {
            if (! isset($used[$path])) {
                $problems[] = "unexpected file {$path} (every file must be referenced)";
            }
        }
        $cpu = $m['limits']['cpu_ms'];
        $wall = $m['limits']['wall_ms'] ?? min(60000, 3 * $cpu);
        if ($wall < $cpu) {
            $problems[] = 'limits: wall_ms must be at least cpu_ms';
        }
        if ($problems !== []) {
            throw new InvalidPackage(array_values(array_unique($problems)));
        }

        return new Package(
            slug: $m['slug'],
            title: trim($m['title']),
            topics: $m['topics'] ?? [],
            difficulty: $m['difficulty'] ?? 1,
            statement: $statement,
            cpuMs: $cpu,
            wallMs: $wall,
            memoryKib: $m['limits']['memory_kib'],
            outputKib: $m['limits']['output_kib'] ?? 65536,
            checker: $checker,
            validator: $validator,
            tests: $tests,
            subtasks: $subtasks,
            solutions: $solutions,
        );
    }

    /**
     * @param  array<string, string>  $files
     * @param  array<string, bool>  $used
     * @param  list<string>  $problems
     * @return list<array{input: string, answer: string, sample: bool}>
     */
    private function tests(array $files, array &$used, array &$problems): array
    {
        $found = [];
        foreach (array_keys($files) as $path) {
            if (preg_match('#^tests/(\d{1,4})\.(in|ans)$#', $path, $mm) === 1) {
                $no = (int) $mm[1];
                if (isset($found[$no][$mm[2]])) {
                    $problems[] = "tests: test {$no} has two .{$mm[2]} files ({$found[$no][$mm[2]]}, {$path})";

                    continue;
                }
                $found[$no][$mm[2]] = $path;
            }
        }
        ksort($found);
        $tests = [];
        $expected = 1;
        foreach ($found as $no => $pair) {
            if ($no !== $expected) {
                $problems[] = "tests: test {$expected} is missing (tests are numbered 1…n without gaps)";

                break;
            }
            $expected++;
            foreach (['in', 'ans'] as $ext) {
                if (! isset($pair[$ext])) {
                    $problems[] = "tests: test {$no} has no .{$ext} file";
                }
            }
            if (isset($pair['in'], $pair['ans'])) {
                $used[$pair['in']] = $used[$pair['ans']] = true;
                $tests[] = ['input' => $files[$pair['in']], 'answer' => $files[$pair['ans']], 'sample' => false];
            }
        }
        if ($tests === []) {
            $problems[] = 'tests: there are no tests (tests/01.in + tests/01.ans, …)';
        }
        if (count($tests) > self::MAX_TESTS) {
            $problems[] = 'tests: at most '.self::MAX_TESTS.' tests';
        }

        return $tests;
    }

    /**
     * @param  list<array{title?: string, points: int, tests: string}>  $raw
     * @param  list<string>  $problems
     * @return list<array{title: string, points: int, tests: list<int>}>
     */
    private function subtasks(array $raw, int $n, array &$problems): array
    {
        if ($raw === []) {
            return [];
        }
        $subtasks = [];
        $covered = [];
        $points = 0;
        foreach ($raw as $i => $s) {
            $tests = [];
            foreach (explode(',', $s['tests']) as $range) {
                [$from, $to] = array_map(intval(...), array_pad(explode('-', $range, 2), 2, $range));
                if ($from < 1 || $to > $n || $from > $to) {
                    $problems[] = 'subtask '.($i + 1).": test range {$range} is outside 1…{$n}";

                    continue;
                }
                for ($t = $from; $t <= $to; $t++) {
                    $tests[$t] = $t;
                    $covered[$t] = true;
                }
            }
            ksort($tests);
            $points += $s['points'];
            $subtasks[] = ['title' => trim($s['title'] ?? ''), 'points' => $s['points'], 'tests' => array_values($tests)];
        }
        if ($points !== 100) {
            $problems[] = "subtasks: points add up to {$points}, not 100";
        }
        if (count($covered) !== $n) {
            $problems[] = 'subtasks: every test must belong to at least one subtask';
        }

        return $subtasks;
    }

    /** @param  list<string>  $problems */
    private function knownLanguage(string $language, string $what, array &$problems): void
    {
        if (! isset($this->languages[$language])) {
            $problems[] = "{$what}: unknown language {$language}";
        }
    }
}
