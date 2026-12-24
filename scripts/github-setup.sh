#!/usr/bin/env bash
# Idempotent GitHub repository setup for Tarazy (brief §13.1).
# Safe to re-run: creates what is missing, updates what differs, never touches other repositories.
#
#   scripts/github-setup.sh            # repo settings, labels, milestones, ruleset for main
#   scripts/github-setup.sh --public   # additionally: security features free only for public repos (after the owner agreed)
set -euo pipefail

OWNER="gatiyatullin-ibragim"
REPO="tarazy"
FULL="$OWNER/$REPO"
DESCRIPTION="Online judge for university programming courses: Laravel monolith, Rust sandbox on cgroups v2 and seccomp, live verdicts."
TOPICS=(online-judge competitive-programming sandbox seccomp cgroups-v2 laravel rust redis-streams postgresql inertiajs)

login="$(gh api user --jq .login)"
[ "$login" = "$OWNER" ] || { echo "logged in as '$login', expected '$OWNER'; stopping" >&2; exit 1; }

# ------------------------------------------------------------------ repository
if ! gh repo view "$FULL" >/dev/null 2>&1; then
  gh repo create "$FULL" --private --description "$DESCRIPTION" --disable-wiki
fi
gh api -X PATCH "repos/$FULL" \
  -f description="$DESCRIPTION" \
  -F has_wiki=false -F has_projects=false -F has_discussions=false \
  -F allow_squash_merge=true -F allow_merge_commit=false -F allow_rebase_merge=false \
  -F delete_branch_on_merge=true -F allow_auto_merge=false \
  -f squash_merge_commit_title=PR_TITLE -f squash_merge_commit_message=PR_BODY >/dev/null
topic_args=(); for t in "${TOPICS[@]}"; do topic_args+=(-f "names[]=$t"); done
gh api -X PUT "repos/$FULL/topics" "${topic_args[@]}" >/dev/null

# ------------------------------------------------------------------ labels
# name|color|description
LABELS=(
  "type:feature|1f6feb|New capability"
  "type:bug|d73a4a|Something works incorrectly"
  "type:security|b60205|Security issue or hardening"
  "type:docs|0e8a16|Documentation"
  "type:chore|c5def5|Build, CI, dependencies, tooling"
  "type:perf|fbca04|Performance and measurements"
  "area:web|5319e7|Laravel app and modules"
  "area:ui|e99695|Interface, design system, accessibility"
  "area:judge|0052cc|judge-worker and job lifecycle"
  "area:sandbox|b08430|sandbox-runner and isolation"
  "area:similarity|bfd4f2|similarity-worker"
  "area:infra|7f8c8d|Compose, deploy, observability"
  "area:ci|ededed|GitHub Actions and repository settings"
  "priority:p0|b60205|Blocks the current phase"
  "priority:p1|d93f0b|Needed for the current phase"
  "priority:p2|fef2c0|Can wait"
)
wanted=()
for l in "${LABELS[@]}"; do
  IFS='|' read -r name color desc <<<"$l"; wanted+=("$name")
  if gh api "repos/$FULL/labels/$(jq -rn --arg s "$name" '$s|@uri')" >/dev/null 2>&1; then
    gh api -X PATCH "repos/$FULL/labels/$(jq -rn --arg s "$name" '$s|@uri')" -f color="$color" -f description="$desc" >/dev/null
  else
    gh api -X POST "repos/$FULL/labels" -f name="$name" -f color="$color" -f description="$desc" >/dev/null
  fi
done
# remove GitHub's default labels that are not part of the scheme
gh api --paginate "repos/$FULL/labels" --jq '.[].name' | while read -r existing; do
  keep=0; for w in "${wanted[@]}"; do [ "$w" = "$existing" ] && keep=1; done
  [ $keep = 1 ] || gh api -X DELETE "repos/$FULL/labels/$(jq -rn --arg s "$existing" '$s|@uri')" >/dev/null
done

# ------------------------------------------------------------------ milestones
MILESTONES=(
  "Phase 0: plan and architecture|Private repo, plan, make doctor, diagrams, ADR drafts, threat model, risks"
  "Phase 1: design directions|Three directions of the submission page; owner chooses"
  "Phase 2: skeleton|Compose, CI, auth, roles, design tokens; clean clone runs with one command"
  "Phase 3: sandbox|sandbox-runner and judge CLI; full hostile suite passes with no leftovers"
  "Phase 4: end-to-end path|Submit, queue, verdict on screen; kill -9 of a worker loses nothing"
  "Phase 5: problems|Editor, versions, checkers, package validation; publish without a console"
  "Phase 6: contests|ICPC/IOI scoreboard, freeze, rejudge; property test and contest E2E pass"
  "Phase 7: integrity and admin|Similarity, admin, audit; verified on synthetic sets"
  "Phase 8: observability and load|Load, chaos, one real optimisation; report built from raw data"
  "Phase 9: polish|Design, accessibility, docs; brief section 16 checklist closed"
  "Phase 10: pilot|Two-VM deployment, pilot guide, trial contest"
)
existing_ms="$(gh api "repos/$FULL/milestones?state=all&per_page=100" --jq '.[].title')"
for m in "${MILESTONES[@]}"; do
  IFS='|' read -r title desc <<<"$m"
  grep -qxF "$title" <<<"$existing_ms" || gh api -X POST "repos/$FULL/milestones" -f title="$title" -f description="$desc" >/dev/null
done

# ------------------------------------------------------------------ ruleset for main
# No deletion, no force push, linear history, changes only through PRs merged by squash, 0 approvals
# (one developer: no fake reviewers). The required check "ci-gate" is added once the workflow that
# reports it exists; requiring a check that never reports would block every merge.
checks='[]'
[ -f .github/workflows/ci-gate.yml ] && checks='[{"type":"required_status_checks","parameters":{"strict_required_status_checks_policy":true,"required_status_checks":[{"context":"ci-gate"}]}}]'
ruleset="$(jq -n --argjson checks "$checks" '{
  name: "main-protection", target: "branch", enforcement: "active",
  conditions: { ref_name: { include: ["~DEFAULT_BRANCH"], exclude: [] } },
  rules: ([
    { type: "deletion" }, { type: "non_fast_forward" }, { type: "required_linear_history" },
    { type: "pull_request", parameters: {
        required_approving_review_count: 0, dismiss_stale_reviews_on_push: false,
        require_code_owner_review: false, require_last_push_approval: false,
        required_review_thread_resolution: false, allowed_merge_methods: ["squash"] } }
  ] + $checks) }')"
rs_id="$(gh api "repos/$FULL/rulesets" --jq '.[] | select(.name=="main-protection") | .id')"
if [ -n "$rs_id" ]; then gh api -X PUT "repos/$FULL/rulesets/$rs_id" --input - <<<"$ruleset" >/dev/null
else gh api -X POST "repos/$FULL/rulesets" --input - <<<"$ruleset" >/dev/null; fi

# ------------------------------------------------------------------ public-only features
if [ "${1:-}" = "--public" ]; then
  visibility="$(gh api "repos/$FULL" --jq .visibility)"
  [ "$visibility" = public ] || { echo "repository is $visibility; --public applies only after it was opened" >&2; exit 1; }
  # Nested objects must be sent as JSON: with -f the API accepted the call but left both features disabled.
  echo '{"security_and_analysis":{"secret_scanning":{"status":"enabled"},"secret_scanning_push_protection":{"status":"enabled"}}}' |
    gh api -X PATCH "repos/$FULL" --input - >/dev/null
  scanning="$(gh api "repos/$FULL" --jq .security_and_analysis.secret_scanning.status)"
  [ "$scanning" = enabled ] || { echo "secret scanning is $scanning after the update" >&2; exit 1; }
  gh api -X PUT "repos/$FULL/vulnerability-alerts" >/dev/null
  gh api -X PUT "repos/$FULL/private-vulnerability-reporting" >/dev/null
fi

echo "github-setup: $FULL configured ($(gh api "repos/$FULL" --jq .visibility))"
