#!/usr/bin/env python3
"""Line coverage from a PHPUnit clover file: the total and the critical paths named in issue #5.

Usage: scripts/ci/coverage-summary.py web/storage/coverage/clover.xml   (prints Markdown)
"""
import sys
import xml.etree.ElementTree as ET

CRITICAL = {
    "Submission intake": ["Modules/Submissions/Services/SubmissionIntake.php", "Modules/Submissions/Services/JobPayload.php",
                          "Modules/Submissions/Http/Controllers/SubmissionController.php"],
    "Outbox relay": ["Modules/Submissions/Services/OutboxRelay.php"],
    "Verdict application": ["Modules/Submissions/Services/ResultApplier.php", "Modules/Submissions/Console/ResultsCommand.php",
                            "Support/MessageValidator.php"],
    "Status transitions": ["Modules/Submissions/Contracts/SubmissionStatus.php"],
    "Roles": ["Modules/Identity/Services/RoleAssignments.php"],
    "Audit log": ["Modules/Audit/"],
}


def main(path: str) -> None:
    root = ET.parse(path).getroot()
    files = {}
    for f in root.iter("file"):
        m = f.find("metrics")
        files[f.get("name")] = (int(m.get("coveredstatements")), int(m.get("statements")))
    covered = sum(c for c, _ in files.values())
    total = sum(s for _, s in files.values())
    print(f"**PHP line coverage: {100 * covered / total:.1f}%** ({covered} of {total} statements)\n")
    print("| Critical path | Covered | Statements | Coverage |")
    print("|---|---:|---:|---:|")
    for name, parts in CRITICAL.items():
        hit = [(c, s) for f, (c, s) in files.items() if any(p in f for p in parts)]
        c, s = sum(h[0] for h in hit), sum(h[1] for h in hit)
        if not hit:
            print(f"| {name} | — | — | not found |")
        else:
            print(f"| {name} | {c} | {s} | {100 * c / s if s else 100:.1f}% |")


if __name__ == "__main__":
    main(sys.argv[1])
