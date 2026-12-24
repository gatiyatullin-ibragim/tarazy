# Threat model

Status: **phase 0 draft**. Method: STRIDE per trust boundary. Each threat has a mitigation and the test that proves
it; "planned" means the test is scheduled in the named phase and does not exist yet.

## Assets
1. Hidden tests and answers (their leak breaks a contest).
2. Integrity of verdicts, scores and the scoreboard, including frozen results.
3. Participants' source code (other students must not read it).
4. Personal data: name, e-mail, group. Password hashes and 2FA secrets.
5. Availability during a contest.
6. The judge host itself (a foothold for attacks on the web VM).

## Trust boundaries

```mermaid
flowchart LR
  internet([Internet: students, teachers]) -- "B1: HTTPS, WebSocket" --> web[Web VM: web, reverb, relay, consumer]
  web -- "B2: SQL" --> pg[(PostgreSQL)]
  web -- "B3: Redis ACL user 'web'" --> redis[(Redis)]
  judge[Judge VM: worker] -- "B3: Redis ACL user 'judge'" --> redis
  judge -- "B4: S3 key judge-ro" --> s3[(Object storage)]
  web -- "B4: S3 key web-rw" --> s3
  judge -- "B5: unix socket, RunSpec" --> runner[sandbox-runner]
  runner -- "B6: namespaces, seccomp, cgroups" --> box[[Untrusted process]]
```

B5 and B6 are the boundaries hostile code attacks directly. B1 is where hostile users attack.

## STRIDE

| # | Boundary | Threat | Category | Mitigation | Proof |
|---|---|---|---|---|---|
| S1 | B1 | Account takeover by credential stuffing | Spoofing | rate limit per account and per IP, optional TOTP 2FA, Argon2id hashes | access test suite, phase 2 |
| S2 | B3 | Compromised judge forges results for any submission | Spoofing, Tampering | judge ACL may only `XADD results`/`progress`, read `jobs.*`; consumer accepts results only for attempts that exist, are current and not final, and a score not above the problem's maximum; a judge lying about jobs it did receive is residual risk 2 | contract tests, phase 4 |
| S3 | B4 | Judge credential used to overwrite tests | Tampering | judge key is read-only; hashes verified after download | integration test, phase 4 |
| T1 | B6 | Submission rewrites checker output or the answer file | Tampering | answer never mounted into the participant box; checker runs in a separate box after the participant tree is dead; checker verdict read from its own exit code and a file in its own tmpfs | hostile suite "checker forgery", phase 3 |
| T2 | B1 | Client sets submission time | Tampering | `submitted_at` is server `now()`, not accepted from input | unit test, phase 4 |
| T3 | B1 | Problem import with `../` paths, symlinks, zip bomb | Tampering, DoS | normalise and reject paths, reject links, cap entries, total uncompressed size and ratio | fuzz + unit, phase 5 |
| T4 | B1 | Stored XSS via Markdown statements or clarifications | Tampering | server-side sanitiser with an allow-list, CSP without `unsafe-inline` | XSS corpus test, phase 5 |
| R1 | B1 | Teacher denies changing limits or rejudging | Repudiation | append-only `audit_log` (INSERT-only grant), actor, IP, diff | test that UPDATE/DELETE fails, phase 7 |
| I1 | B1 | Student reads another's submission, a hidden test or a draft problem | Information disclosure | policies per resource, IDs non-enumerable, 404 not 403 for others' objects | access matrix test (every role × resource), phases 2, 4, 5 |
| I2 | B1 | Frozen results leak through API, WebSocket or HTML props | Information disclosure | single `Standings::forAudience()` path; public snapshot contains only frozen fields | test that scans page props, API and broadcast payloads during freeze, phase 6 |
| I3 | B6 | Submission reads other solutions, `/proc` of the host, environment, host files | Information disclosure | pid and mount namespaces, `pivot_root` into a minimal read-only rootfs, fresh `/proc` of the new pid namespace, clean environment, closed fds | hostile suite, phase 3 |
| I4 | B6 | Exfiltration over the network | Information disclosure | network namespace with only loopback down; judge VM egress firewall | hostile suite, phase 3; deploy check, phase 10 |
| I5 | B1 | Timing or error messages reveal hidden test contents | Information disclosure | only the sample tests show input/output; WA on hidden tests shows the test number only | policy test, phase 4 |
| D1 | B6 | Fork bomb, memory or disk exhaustion, infinite output | Denial of service | `pids.max`, `memory.max`, `memory.swap.max=0`, tmpfs `size`/`nr_inodes`, output caps, `cgroup.kill` | hostile suite, phase 3 |
| D2 | B6 | Compile-time bombs (template explosion, huge diagnostics) | Denial of service | compilation runs in the sandbox with its own limits; diagnostics truncated | hostile suite, phase 3 |
| D3 | B1 | Submission flood during a contest | Denial of service | per-user and per-IP rate limits, practice backpressure before contest | load test, phase 8 |
| D4 | B3 | Poison message crashes workers in a loop | Denial of service | delivery count limit → `jobs.dead`, `IE`, alert | chaos test, phase 8 |
| E1 | B6 | Escape to the host via a kernel bug | Elevation of privilege | user namespace mapped to an unprivileged host UID per slot, all caps dropped, `no_new_privs`, short seccomp allow-list, no `ptrace`/`mount`/`bpf`/`userfaultfd`/`io_uring` | hostile suite; **residual risk** |
| E2 | B5 | Worker compromise leads to arbitrary privileged actions | Elevation of privilege | runner accepts only a validated `RunSpec` schema; paths must be inside allowed roots; no shell | fuzz of the RunSpec parser, phase 3 |
| E3 | B1 | Student uses a personal access token beyond its rights | Elevation of privilege | token abilities and expiry checked on every request | access tests, phase 7 |

## Residual risks (accepted, stated plainly)
1. **Shared kernel.** Container-style isolation shares the kernel with the judge VM. A kernel exploit reachable from
   the allow-listed syscalls breaks out of the box. The judge VM therefore holds no data and no credentials beyond
   the judge Redis user and the read-only storage key, and has no outbound network beyond Redis, storage and telemetry.
2. **A compromised judge can lie about verdicts** for jobs it receives (S2). It cannot touch other attempts or other
   data, and the jury can rejudge on a clean worker. Signing results would not help: the key would live on the same host.
3. **Teachers are trusted** with the problems they own, including custom checkers; a checker is still sandboxed, so a
   malicious checker can corrupt verdicts of its own problem but not escape.
4. **Timing side channels** between concurrent boxes on SMT siblings are not addressed beyond dedicated cores.
