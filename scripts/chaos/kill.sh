#!/usr/bin/env bash
# Phase 4 acceptance (brief §14): "kill -9 of a worker does not lose a submission".
#
# Submits N slow but correct solutions, sends SIGKILL to a service while they are being judged, starts it
# again and waits until every submission is final. Then checks, in the database:
#   - every new submission is judged OK (not lost, not failed, not stuck);
#   - each has exactly one attempt and exactly one set of test results (no duplicates);
#   - tarazy:reconcile reports zero for every check.
# Usage: scripts/chaos/kill.sh [service] [count] [kill-after-seconds]
#   service: judge-worker (default), sandbox-runner, result-consumer, outbox-relay
set -euo pipefail
cd "$(dirname "$0")/../.."

SERVICE=${1:-judge-worker}
COUNT=${2:-6}
KILL_AFTER=${3:-4}
TIMEOUT=${TIMEOUT:-240}
EMAIL=${EMAIL:-demo-student@example.test}
compose() { docker compose "$@"; }
sql() { compose exec -T postgres psql -U tarazy -d tarazy -tAqc "$1"; }

case "$SERVICE" in
  judge-worker|sandbox-runner|result-consumer|outbox-relay) ;;
  *) echo "unknown service: $SERVICE" >&2; exit 2 ;;
esac

compose cp scripts/chaos/slow-two-weights.py web:/tmp/slow-two-weights.py >/dev/null 2>&1
started_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)
since=$(sql "SELECT COALESCE(max(id), 0) FROM submissions")
echo "chaos: submitting $COUNT slow solutions, SIGKILL to $SERVICE after ${KILL_AFTER}s"
compose exec -T web php artisan tarazy:demo-submit "$EMAIL" two-weights python3 /tmp/slow-two-weights.py --count="$COUNT" >/dev/null

sleep "$KILL_AFTER"
running=$(sql "SELECT count(*) FROM submissions WHERE id > $since AND status IN ('compiling', 'running')")
echo "chaos: $running submission(s) in progress at the kill"
compose kill -s KILL "$SERVICE" >/dev/null 2>&1
sleep 2
compose start "$SERVICE" >/dev/null 2>&1
echo "chaos: $SERVICE started again"

deadline=$((SECONDS + TIMEOUT))
while :; do
  open=$(sql "SELECT count(*) FROM submissions WHERE id > $since AND status NOT IN ('judged', 'failed')")
  [ "$open" = 0 ] && break
  if [ "$SECONDS" -ge "$deadline" ]; then
    echo "chaos: FAILED, $open submission(s) not final after ${TIMEOUT}s" >&2
    exit 1
  fi
  sleep 2
done

fail=0
check() { # name, query, expected
  local got; got=$(sql "$2")
  if [ "$got" = "$3" ]; then echo "  ok    $1 = $got"; else echo "  FAIL  $1 = $got (expected $3)"; fail=1; fi
}
echo "chaos: checks"
check "new submissions" "SELECT count(*) FROM submissions WHERE id > $since" "$COUNT"
check "judged OK" "SELECT count(*) FROM submissions WHERE id > $since AND status = 'judged' AND verdict = 'OK'" "$COUNT"
check "attempts per submission > 1" "SELECT count(*) FROM (SELECT submission_id FROM submission_attempts WHERE submission_id > $since GROUP BY submission_id HAVING count(*) <> 1) x" "0"
# Every attempt has one result row per test of the version it was judged against.
check "attempts without one row per test" "SELECT count(*) FROM (SELECT a.id FROM submission_attempts a JOIN submissions s ON s.id = a.submission_id LEFT JOIN submission_test_results t ON t.attempt_id = a.id WHERE a.submission_id > $since GROUP BY a.id, s.problem_version_id HAVING count(t.ordinal) <> (SELECT count(*) FROM problem_tests pt WHERE pt.version_id = s.problem_version_id)) x" "0"
if compose exec -T web php artisan tarazy:reconcile --idle=0 >/dev/null; then echo "  ok    tarazy:reconcile"; else echo "  FAIL  tarazy:reconcile"; fail=1; fi
redelivered=$(compose logs --since "$started_at" judge-worker 2>/dev/null | grep '"msg":"judged"' | grep -vc '"deliveries":1,' || true)
echo "chaos: judged after a redelivery (worker log, this run): $redelivered"
[ "$fail" = 0 ] && echo "chaos: PASS ($SERVICE)" || { echo "chaos: FAIL ($SERVICE)"; exit 1; }
