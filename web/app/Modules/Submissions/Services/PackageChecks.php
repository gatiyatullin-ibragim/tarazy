<?php

declare(strict_types=1);

namespace App\Modules\Submissions\Services;

use App\Modules\Audit\Contracts\AuditEntry;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Problems\Contracts\ProblemAuthoring;
use App\Modules\Problems\Contracts\ProblemCatalog;
use App\Modules\Submissions\Contracts\SubmissionStatus;
use App\Modules\Submissions\Contracts\Verdict;
use App\Modules\Submissions\Models\Attempt;
use App\Modules\Submissions\Models\OutboxMessage;
use App\Modules\Submissions\Models\PackageCheck;
use App\Modules\Submissions\Models\Submission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Package check before publication (brief §7): the validator must accept every test and every author solution must
 * get its expected verdict. Items are ordinary submissions on the practice queue, so they take the same path,
 * survive the same failures and show up live in the same way. Publishing requires the latest passed check of the
 * draft to have the draft's current fingerprint.
 */
final class PackageChecks
{
    public function __construct(
        private readonly ProblemAuthoring $authoring,
        private readonly ProblemCatalog $problems,
        private readonly SubmissionIntake $intake,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @return PackageCheck|list<string> the started check, or the lint problems that prevent one
     */
    public function start(Authenticatable $user, int $versionId, ?string $ip): PackageCheck|array
    {
        // A statement still being written does not stop a check; a published version may be checked again.
        $lint = array_values(array_filter(
            $this->authoring->lint($versionId),
            fn (string $p): bool => ! in_array($p, ['problems.lint.statement', 'problems.lint.not_draft'], true),
        ));
        if ($lint !== []) {
            return $lint;
        }
        $this->intake->assertCapacity('practice');
        $package = $this->authoring->packageSpec($versionId);
        $spec = $this->problems->judgingSpecForVersion($versionId);
        if ($package->validator === null) {
            throw new LogicException('lint lets no version without a validator through');
        }
        $userId = self::id($user);

        return DB::transaction(function () use ($package, $spec, $userId, $ip): PackageCheck {
            $check = PackageCheck::query()->create([
                'problem_id' => $package->problemId,
                'problem_version_id' => $package->versionId,
                'fingerprint' => $package->fingerprint,
                'requested_by' => $userId,
            ]);
            $items = [['validation', 'validator', $package->validator['language'], $package->validator['source'], null]];
            foreach ($package->solutions as $s) {
                $items[] = ['author_solution', $s['name'], $s['language'], $s['source'], $s['expected']];
            }
            foreach ($items as [$kind, $role, $language, $source, $expected]) {
                $s = Submission::query()->create([
                    'user_id' => $userId,
                    'problem_id' => $package->problemId,
                    'problem_version_id' => $package->versionId,
                    'kind' => $kind,
                    'package_check_id' => $check->id,
                    'package_role' => $role,
                    'expected_verdict' => $expected,
                    'language' => $language,
                    'source' => $source,
                    'source_sha256' => hash('sha256', $source),
                    'status' => SubmissionStatus::Queued,
                    'current_attempt_no' => 1,
                    'idempotency_key' => (string) Str::uuid(),
                    'request_hash' => SubmissionIntake::requestHash($package->problemId, $language, $source),
                ]);
                Attempt::query()->create(['submission_id' => $s->id, 'attempt_no' => 1, 'priority' => 'practice', 'status' => SubmissionStatus::Queued]);
                OutboxMessage::query()->create(['stream' => Streams::JOBS['practice'], 'payload' => JobPayload::for($s, 1, 'practice', $spec)]);
            }
            $this->audit->record(new AuditEntry(
                actorId: $userId,
                actorKind: 'user',
                action: 'problem.package_check_requested',
                subjectType: 'package_check',
                subjectId: $check->public_id,
                diff: ['problem' => $package->slug, 'version_id' => $package->versionId, 'fingerprint' => $package->fingerprint, 'items' => count($items)],
                ip: $ip,
            ));

            return $check;
        });
    }

    /** Whether a finished item got what it had to get. */
    public static function itemPassed(Submission $s): bool
    {
        if ($s->verdict === null || $s->verdict === Verdict::IE || $s->verdict === Verdict::SV) {
            return false;
        }
        if ($s->kind === 'validation') {
            return $s->verdict === Verdict::OK;
        }

        return $s->expected_verdict === 'FAIL' ? $s->verdict !== Verdict::OK : $s->verdict->value === $s->expected_verdict;
    }

    /** Called in the result transaction: closes the check once every item is final. */
    public function settle(int $checkId): void
    {
        $check = PackageCheck::query()->lockForUpdate()->find($checkId);
        if ($check === null || $check->status !== 'running') {
            return;
        }
        $items = Submission::query()->where('package_check_id', $checkId)->get();
        if ($items->contains(fn (Submission $s): bool => ! $s->status->isFinal())) {
            return;
        }
        $check->update([
            'status' => $items->every(fn (Submission $s): bool => self::itemPassed($s)) ? 'passed' : 'failed',
            'finished_at' => Carbon::now(),
        ]);
    }

    public function latest(int $versionId): ?PackageCheck
    {
        return PackageCheck::query()->where('problem_version_id', $versionId)->orderByDesc('id')->first();
    }

    /**
     * @return list<string> why the version cannot be published (empty: it was published)
     */
    public function publish(Authenticatable $user, int $versionId, ?string $ip): array
    {
        $problems = $this->authoring->lint($versionId);
        $check = $this->latest($versionId);
        if ($check === null || $check->status !== 'passed') {
            $problems[] = 'problems.lint.check_not_passed';
        } elseif (! hash_equals($check->fingerprint, $this->authoring->packageSpec($versionId)->fingerprint)) {
            $problems[] = 'problems.lint.changed_since_check';
        }
        if ($problems !== []) {
            return $problems;
        }
        $this->authoring->publish($versionId, self::id($user), $ip);

        return [];
    }

    private static function id(Authenticatable $user): int
    {
        $id = $user->getAuthIdentifier();
        if (! is_int($id)) {
            throw new LogicException('user ids are integers');
        }

        return $id;
    }
}
