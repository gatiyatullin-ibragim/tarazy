<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\Role;
use App\Modules\Identity\Contracts\Roles;
use App\Modules\Problems\Contracts\PackageSpec;
use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Problems\Models\Problem;
use App\Modules\Problems\Models\ProblemSolution;
use App\Modules\Problems\Models\ProblemSubtask;
use App\Modules\Problems\Models\ProblemTest;
use App\Modules\Problems\Models\ProblemVersion;
use App\Modules\Problems\Services\Package\Package;
use App\Support\ObjectStore;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Everything a teacher does to a problem. Only drafts change; a published version is frozen (also by triggers).
 * Every change is audited with the acting user, the problem's public id and the version number.
 */
final class Authoring implements ProblemAuthoring
{
    public const DEFAULT_STATEMENT = "Условие задачи.\n\n## Входные данные\n\n…\n\n## Выходные данные\n\n…\n";

    public function __construct(
        private readonly AuditLog $audit,
        private readonly Roles $roles,
        private readonly ObjectStore $store,
        private readonly StatementRenderer $renderer,
    ) {}

    public function canManage(Authenticatable $user, int $problemId): bool
    {
        if ($this->roles->has($user, Role::Admin)) {
            return true;
        }
        if (! $this->roles->has($user, Role::Teacher)) {
            return false;
        }

        return Problem::query()->whereKey($problemId)->where('author_id', $user->getAuthIdentifier())->exists();
    }

    public function isAdmin(Authenticatable $user): bool
    {
        return $this->roles->has($user, Role::Admin);
    }

    public function canAuthor(Authenticatable $user): bool
    {
        return $this->roles->has($user, Role::Teacher) || $this->roles->has($user, Role::Admin);
    }

    public function create(Authenticatable $actor, string $slug, string $title, ?string $ip): Problem
    {
        return DB::transaction(function () use ($actor, $slug, $title, $ip): Problem {
            $problem = Problem::query()->create(['slug' => $slug, 'author_id' => $this->id($actor)]);
            $version = $problem->versions()->create([
                'number' => 1,
                'status' => 'draft',
                'title' => $title,
                'statement_md' => self::DEFAULT_STATEMENT,
                'statement_html' => $this->renderer->render(self::DEFAULT_STATEMENT),
                'created_by' => $this->id($actor),
            ]);
            $this->record($actor, 'problem.created', $problem, $version, ['slug' => $slug], $ip);

            return $problem;
        });
    }

    /** The problem's draft, or a new draft copied from the published version. */
    public function draft(Problem $problem, ?Authenticatable $actor, ?string $ip): ProblemVersion
    {
        return DB::transaction(function () use ($problem, $actor, $ip): ProblemVersion {
            Problem::query()->whereKey($problem->id)->lockForUpdate()->first();
            $existing = ProblemVersion::query()->where('problem_id', $problem->id)->where('status', 'draft')->first();
            if ($existing !== null) {
                return $existing;
            }
            $base = ProblemVersion::query()->where('problem_id', $problem->id)->orderByDesc('number')->firstOrFail();
            $copy = $base->replicate(['status', 'published_by', 'published_at', 'created_at', 'updated_at']);
            $copy->number = $base->number + 1;
            $copy->status = 'draft';
            $copy->created_by = $this->id($actor);
            $copy->save();
            foreach ($base->tests as $t) {
                $copy->tests()->create($t->replicate(['version_id'])->getAttributes());
            }
            foreach ($base->subtasks as $s) {
                $copy->subtasks()->create(['number' => $s->number, 'points' => $s->points, 'title' => $s->title, 'tests' => $s->tests]);
            }
            foreach ($base->solutions as $s) {
                $copy->solutions()->create($s->replicate(['version_id'])->getAttributes());
            }
            $this->record($actor, 'problem.draft_created', $problem, $copy, ['from_version' => $base->number], $ip);

            return $copy;
        });
    }

    /**
     * @param  array{title?: string, statement_md?: string, cpu_ms?: int, wall_ms?: int, memory_kib?: int,
     *     output_kib?: int, checker?: string, float_epsilon?: float|null, checker_source?: string|null,
     *     validator_language?: string|null, validator_source?: string|null}  $data
     */
    public function update(ProblemVersion $version, array $data, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        if (array_key_exists('statement_md', $data)) {
            $data['statement_html'] = $this->renderer->render($data['statement_md']);
        }
        if (array_key_exists('checker', $data)) {
            $custom = $data['checker'] === 'custom';
            $source = $custom ? ($data['checker_source'] ?? $version->checker_source) : null;
            $data['float_epsilon'] = $data['checker'] === 'float' ? ($data['float_epsilon'] ?? null) : null;
            $data['checker_source'] = $source;
            $data['checker_language'] = $custom ? 'checker-cpp20' : null;
            $data['checker_source_sha256'] = $custom && $source !== null ? $this->store->put($source) : null;
        }
        if (array_key_exists('validator_source', $data) && ($data['validator_source'] === null || $data['validator_source'] === '')) {
            $data['validator_source'] = null;
            $data['validator_language'] = null;
        }
        $version->fill($data);
        $changed = array_keys($version->getDirty());
        if ($changed === []) {
            return;
        }
        $version->save();
        $this->record($actor, 'problem.updated', $version->problem, $version, ['fields' => array_values(array_diff($changed, ['statement_html', 'checker_source_sha256']))], $ip);
    }

    /** @param  list<string>  $topics */
    public function updateCatalogue(Problem $problem, array $topics, int $difficulty, Authenticatable $actor, ?string $ip, ?bool $listed = null): void
    {
        $listed ??= $problem->listed;
        $before = ['topics' => $problem->topics, 'difficulty' => $problem->difficulty, 'listed' => $problem->listed];
        $problem->update(['topics' => $topics, 'difficulty' => $difficulty, 'listed' => $listed]);
        $this->record($actor, 'problem.catalogue_updated', $problem, null, ['before' => $before, 'after' => ['topics' => $topics, 'difficulty' => $difficulty, 'listed' => $listed]], $ip);
    }

    /**
     * Replaces all tests of a draft. Files go to object storage first (content-addressed, so a retry is harmless).
     *
     * @param  list<array{input: string, answer: string, sample: bool}>  $tests
     */
    public function replaceTests(ProblemVersion $version, array $tests, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        $rows = [];
        foreach ($tests as $i => $t) {
            $rows[] = [
                'ordinal' => $i + 1,
                'input_sha256' => $this->store->put($t['input']),
                'answer_sha256' => $this->store->put($t['answer']),
                'input_bytes' => strlen($t['input']),
                'answer_bytes' => strlen($t['answer']),
                'is_sample' => $t['sample'],
            ];
        }
        DB::transaction(function () use ($version, $rows, $actor, $ip): void {
            $version->tests()->delete();
            foreach ($rows as $row) {
                $version->tests()->create($row);
            }
            // Subtasks refer to test numbers; keep only the ones that still exist.
            foreach ($version->subtasks as $s) {
                $kept = array_values(array_filter($s->tests, fn (int $t): bool => $t <= count($rows)));
                $kept === [] ? $s->delete() : $s->update(['tests' => $kept]);
            }
            $version->touch();
            $this->record($actor, 'problem.tests_replaced', $version->problem, $version, ['tests' => count($rows)], $ip);
        });
    }

    public function appendTest(ProblemVersion $version, string $input, string $answer, bool $sample, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        $row = [
            'input_sha256' => $this->store->put($input),
            'answer_sha256' => $this->store->put($answer),
            'input_bytes' => strlen($input),
            'answer_bytes' => strlen($answer),
            'is_sample' => $sample,
        ];
        DB::transaction(function () use ($version, $row, $actor, $ip): void {
            ProblemVersion::query()->whereKey($version->id)->lockForUpdate()->first();
            $max = $version->tests()->max('ordinal');
            $ordinal = (is_numeric($max) ? (int) $max : 0) + 1;
            if ($ordinal > 1000) {
                throw new InvalidArgumentException('at most 1000 tests');
            }
            $version->tests()->create($row + ['ordinal' => $ordinal]);
            $version->touch();
            $this->record($actor, 'problem.test_added', $version->problem, $version, ['ordinal' => $ordinal, 'input_sha256' => $row['input_sha256']], $ip);
        });
    }

    /** @param  list<int>  $samples  test ordinals shown in the statement */
    public function setSamples(ProblemVersion $version, array $samples, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        DB::transaction(function () use ($version, $samples, $actor, $ip): void {
            $version->tests()->update(['is_sample' => false]);
            $version->tests()->whereIn('ordinal', $samples)->update(['is_sample' => true]);
            $version->touch();
            $this->record($actor, 'problem.samples_set', $version->problem, $version, ['samples' => $samples], $ip);
        });
    }

    /** @param  list<array{title: string, points: int, tests: list<int>}>  $subtasks */
    public function setSubtasks(ProblemVersion $version, array $subtasks, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        DB::transaction(function () use ($version, $subtasks, $actor, $ip): void {
            $version->subtasks()->delete();
            foreach ($subtasks as $i => $s) {
                $version->subtasks()->create(['number' => $i + 1, 'title' => $s['title'], 'points' => $s['points'], 'tests' => $s['tests']]);
            }
            $version->touch();
            $this->record($actor, 'problem.subtasks_set', $version->problem, $version, ['points' => array_column($subtasks, 'points')], $ip);
        });
    }

    public function saveSolution(ProblemVersion $version, string $name, string $language, string $source, string $expected, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        $version->solutions()->updateOrCreate(['name' => $name], ['language' => $language, 'source' => $source, 'expected' => $expected]);
        $version->touch();
        $this->record($actor, 'problem.solution_saved', $version->problem, $version, ['name' => $name, 'language' => $language, 'expected' => $expected, 'source_sha256' => hash('sha256', $source)], $ip);
    }

    public function deleteSolution(ProblemVersion $version, string $name, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        if ($version->solutions()->where('name', $name)->delete() > 0) {
            $version->touch();
            $this->record($actor, 'problem.solution_deleted', $version->problem, $version, ['name' => $name], $ip);
        }
    }

    /** Drops a draft that has a published predecessor (version 1 of an unpublished problem stays). */
    public function discardDraft(ProblemVersion $version, Authenticatable $actor, ?string $ip): void
    {
        $this->assertDraft($version);
        if ($version->number === 1) {
            throw new LogicException('the first version cannot be discarded');
        }
        $version->delete();
        $this->record($actor, 'problem.draft_discarded', $version->problem, $version, [], $ip);
    }

    /**
     * Imports a package as a new problem, or as the new draft of an existing problem the actor manages.
     * Files go to storage before the transaction; the database changes are all-or-nothing.
     * A null actor is the console (demo data), which may update any problem.
     */
    public function import(Package $package, ?Authenticatable $actor, ?string $ip, string $source = 'zip'): ProblemVersion
    {
        $existing = Problem::query()->where('slug', $package->slug)->first();
        if ($existing !== null && $actor !== null && ! $this->canManage($actor, $existing->id)) {
            throw new AuthorizationException('a problem with this slug belongs to someone else');
        }
        $tests = [];
        foreach ($package->tests as $i => $t) {
            $tests[] = [
                'ordinal' => $i + 1,
                'input_sha256' => $this->store->put($t['input']),
                'answer_sha256' => $this->store->put($t['answer']),
                'input_bytes' => strlen($t['input']),
                'answer_bytes' => strlen($t['answer']),
                'is_sample' => $t['sample'],
            ];
        }
        $checkerSha = $package->checker['source'] !== null ? $this->store->put($package->checker['source']) : null;

        return DB::transaction(function () use ($package, $existing, $actor, $ip, $tests, $checkerSha, $source): ProblemVersion {
            $problem = $existing ?? Problem::query()->create(['slug' => $package->slug, 'author_id' => $this->id($actor)]);
            $problem->update(['topics' => $package->topics, 'difficulty' => $package->difficulty]);
            $version = $existing === null ? null : $this->draft($problem, $actor, $ip);
            $attributes = [
                'title' => $package->title,
                'statement_md' => $package->statement,
                'statement_html' => $this->renderer->render($package->statement),
                'cpu_ms' => $package->cpuMs, 'wall_ms' => $package->wallMs,
                'memory_kib' => $package->memoryKib, 'output_kib' => $package->outputKib,
                'checker' => $package->checker['kind'],
                'float_epsilon' => $package->checker['float_epsilon'],
                'checker_language' => $package->checker['language'],
                'checker_source' => $package->checker['source'],
                'checker_source_sha256' => $checkerSha,
                'validator_language' => $package->validator['language'],
                'validator_source' => $package->validator['source'],
            ];
            if ($version === null) {
                $version = $problem->versions()->create($attributes + ['number' => 1, 'status' => 'draft', 'created_by' => $this->id($actor)]);
            } else {
                $version->update($attributes);
                $version->tests()->delete();
                $version->subtasks()->delete();
                $version->solutions()->delete();
            }
            foreach ($tests as $row) {
                $version->tests()->create($row);
            }
            foreach ($package->subtasks as $i => $s) {
                $version->subtasks()->create(['number' => $i + 1] + $s);
            }
            foreach ($package->solutions as $s) {
                $version->solutions()->create($s);
            }
            $this->record($actor, 'problem.imported', $problem, $version, ['source' => $source, 'tests' => count($tests), 'solutions' => count($package->solutions)], $ip);

            return $version;
        });
    }

    /** @return array{0: int, 1: int}|null */
    public function draftOf(string $slug): ?array
    {
        $row = DB::table('problem_versions')->join('problems', 'problems.id', '=', 'problem_versions.problem_id')
            ->where('problems.slug', $slug)->where('problem_versions.status', 'draft')
            ->first(['problems.id as problem_id', 'problem_versions.id as version_id']);
        if ($row === null) {
            return null;
        }

        return [(int) $row->problem_id, (int) $row->version_id];
    }

    public function currentVersionOf(string $slug): ?int
    {
        $problem = Problem::query()->where('slug', $slug)->first(['id', 'published_version_id']);
        if ($problem === null) {
            return null;
        }
        $draft = ProblemVersion::query()->where('problem_id', $problem->id)->where('status', 'draft')->value('id');

        return is_int($draft) ? $draft : $problem->published_version_id;
    }

    public function packageSpec(int $versionId): PackageSpec
    {
        $v = ProblemVersion::query()->with(['problem', 'solutions'])->findOrFail($versionId);

        return new PackageSpec(
            problemId: $v->problem_id,
            versionId: $v->id,
            slug: $v->problem->slug,
            title: $v->title,
            fingerprint: $this->fingerprint($v),
            validator: $v->validator_source !== null && $v->validator_language !== null
                ? ['language' => $v->validator_language, 'source' => $v->validator_source] : null,
            solutions: array_values($v->solutions->map(fn (ProblemSolution $s): array => [
                'name' => $s->name, 'language' => $s->language, 'source' => $s->source, 'expected' => $s->expected,
            ])->all()),
        );
    }

    /**
     * Hash of everything that affects verdicts: limits, checker, validator, tests, subtasks, solutions.
     * The statement and title are left out: fixing a typo does not need a new package check.
     */
    public function fingerprint(ProblemVersion $v): string
    {
        return self::hashParts(
            [$v->cpu_ms, $v->wall_ms, $v->memory_kib, $v->output_kib],
            [$v->checker, $v->float_epsilon, $v->checker_language, $v->checker_source],
            [$v->validator_language, $v->validator_source],
            $v->tests()->get()->map(fn (ProblemTest $t): array => [$t->ordinal, $t->input_sha256, $t->answer_sha256])->all(),
            $v->subtasks()->get()->map(fn (ProblemSubtask $s): array => [$s->number, $s->points, $s->tests])->all(),
            $v->solutions()->get()->map(fn (ProblemSolution $s): array => [$s->name, $s->language, $s->source, $s->expected])->all(),
        );
    }

    /** The fingerprint a package would have once imported (same parts as {@see fingerprint()}). */
    public function packageFingerprint(Package $p): string
    {
        $solutions = $p->solutions;
        usort($solutions, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return self::hashParts(
            [$p->cpuMs, $p->wallMs, $p->memoryKib, $p->outputKib],
            [$p->checker['kind'], $p->checker['float_epsilon'], $p->checker['language'], $p->checker['source']],
            [$p->validator['language'], $p->validator['source']],
            array_map(fn (int $i, array $t): array => [$i + 1, hash('sha256', $t['input']), hash('sha256', $t['answer'])], array_keys($p->tests), $p->tests),
            array_map(fn (int $i, array $s): array => [$i + 1, $s['points'], $s['tests']], array_keys($p->subtasks), $p->subtasks),
            array_map(fn (array $s): array => [$s['name'], $s['language'], $s['source'], $s['expected']], $solutions),
        );
    }

    /**
     * @param  list<int>  $limits
     * @param  array{0: string, 1: float|null, 2: string|null, 3: string|null}  $checker
     * @param  array{0: string|null, 1: string|null}  $validator
     * @param  array<array-key, array{int, string, string}>  $tests
     * @param  array<array-key, array{int, int, list<int>}>  $subtasks
     * @param  array<array-key, array{string, string, string, string}>  $solutions
     */
    private static function hashParts(array $limits, array $checker, array $validator, array $tests, array $subtasks, array $solutions): string
    {
        $sha = fn (?string $s): ?string => $s === null ? null : hash('sha256', $s);
        $data = [
            'limits' => $limits,
            'checker' => [$checker[0], $checker[1], $checker[2], $sha($checker[3])],
            'validator' => [$validator[0], $sha($validator[1])],
            'tests' => array_values($tests),
            'subtasks' => array_values($subtasks),
            'solutions' => array_values(array_map(fn (array $s): array => [$s[0], $s[1], hash('sha256', $s[2]), $s[3]], $solutions)),
        ];

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return list<string> */
    public function lint(int $versionId): array
    {
        $v = ProblemVersion::query()->findOrFail($versionId);
        $problems = [];
        if (! $v->isDraft()) {
            $problems[] = 'problems.lint.not_draft';
        }
        if (trim($v->statement_md) === '' || $v->statement_md === self::DEFAULT_STATEMENT) {
            $problems[] = 'problems.lint.statement';
        }
        $tests = $v->tests()->count();
        if ($tests === 0) {
            $problems[] = 'problems.lint.no_tests';
        }
        if ($v->validator_source === null) {
            $problems[] = 'problems.lint.no_validator';
        }
        if (! $v->solutions()->where('expected', 'OK')->exists()) {
            $problems[] = 'problems.lint.no_ok_solution';
        }
        if ($v->checker === 'custom' && $v->checker_source === null) {
            $problems[] = 'problems.lint.no_checker';
        }
        $subtasks = $v->subtasks()->get();
        if ($subtasks->isNotEmpty()) {
            if (array_sum($subtasks->map(fn (ProblemSubtask $s): int => $s->points)->all()) !== 100) {
                $problems[] = 'problems.lint.subtask_points';
            }
            $covered = array_unique(array_merge(...$subtasks->map(fn (ProblemSubtask $s): array => $s->tests)->all()));
            if (count(array_filter($covered, fn (int $t): bool => $t >= 1 && $t <= $tests)) !== $tests) {
                $problems[] = 'problems.lint.subtask_coverage';
            }
        }

        return $problems;
    }

    public function publish(int $versionId, int $userId, ?string $ip): void
    {
        DB::transaction(function () use ($versionId, $userId, $ip): void {
            $v = ProblemVersion::query()->lockForUpdate()->findOrFail($versionId);
            $this->assertDraft($v);
            $lint = $this->lint($v->id);
            if ($lint !== []) {
                throw new InvalidArgumentException('version is not ready: '.implode(', ', $lint));
            }
            $v->update(['status' => 'published', 'published_by' => $userId, 'published_at' => Carbon::now()]);
            $previous = $v->problem->published_version_id;
            $v->problem->update(['published_version_id' => $v->id]);
            $this->audit->record(new AuditEntry(
                actorId: $userId,
                actorKind: 'user',
                action: 'problem.published',
                subjectType: 'problem',
                subjectId: $v->problem->public_id,
                diff: ['version' => $v->number, 'previous_version_id' => $previous, 'fingerprint' => $this->fingerprint($v)],
                ip: $ip,
            ));
        });
    }

    /** Console only (demo data and recovery): publishes without a package check, audited as such. */
    public function publishUnchecked(ProblemVersion $v, string $reason): void
    {
        DB::transaction(function () use ($v, $reason): void {
            $this->assertDraft($v);
            $v->update(['status' => 'published', 'published_at' => Carbon::now()]);
            $v->problem->update(['published_version_id' => $v->id]);
            $this->audit->record(new AuditEntry(
                actorId: null,
                actorKind: 'console',
                action: 'problem.published',
                subjectType: 'problem',
                subjectId: $v->problem->public_id,
                diff: ['version' => $v->number, 'checked' => false, 'reason' => $reason, 'fingerprint' => $this->fingerprint($v)],
            ));
        });
    }

    private function assertDraft(ProblemVersion $version): void
    {
        if (! $version->isDraft()) {
            throw new LogicException("version {$version->id} is published and cannot change");
        }
    }

    private function id(?Authenticatable $user): ?int
    {
        if ($user === null) {
            return null;
        }
        $id = $user->getAuthIdentifier();
        if (! is_int($id)) {
            throw new LogicException('user ids are integers');
        }

        return $id;
    }

    /** @param  array<string, mixed>  $diff */
    private function record(?Authenticatable $actor, string $action, Problem $problem, ?ProblemVersion $version, array $diff, ?string $ip): void
    {
        $this->audit->record(new AuditEntry(
            actorId: $this->id($actor),
            actorKind: $actor === null ? 'console' : 'user',
            action: $action,
            subjectType: 'problem',
            subjectId: $problem->public_id,
            diff: $version === null ? $diff : ['version' => $version->number] + $diff,
            ip: $ip,
        ));
    }
}
