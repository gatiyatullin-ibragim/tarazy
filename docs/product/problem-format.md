# How to write a problem

A problem in TARAZY is a statement, tests, a way to check answers, a **validator** for the tests and **author
solutions** with the verdict each must get. Nothing is published until a **package check** on the real judges shows
that all of it fits together.

You can build a problem in the browser (**Мои задачи → Новая задача**) or upload a zip package
(**Мои задачи → Импорт пакета**). Both end in the same editor and go through the same check. The twelve demo problems
are packages in [`web/database/demo/problems/`](../../web/database/demo/problems): copy one to start.

## Versions

- A problem has a fixed id (`slug`, e.g. `equal-pans`), topics and a difficulty from 1 to 5. Everything that is judged
  lives in a **version**: title, statement, limits, checker, validator, tests, subtasks, author solutions.
- Only a **draft** can change. A published version is frozen. The database refuses any change to it or its tests, so
  the code cannot change it either.
- To change a published problem, press **Создать новую версию**. The draft starts as a copy of the latest version.
  Students keep seeing the published version until the new one is published.
- Every submission remembers the version it was judged against. Old submissions keep their limits and tests.
- Every teacher action is in the audit log: create, edit, tests, solutions, import, check, publish.

## Statement

Markdown (CommonMark plus tables and ~~strike-through~~), with formulas in TeX:

| Write | Meaning |
|---|---|
| `$a_i \le 10^9$` | inline formula |
| `$$\sum_{i=1}^{n} a_i$$` | displayed formula |
| `\$` | a dollar sign |
| `## Входные данные` | section heading (the page owns the only top-level heading, so `#` becomes level 2) |

HTML is not allowed: it is shown as text. Links may only be `http`, `https` or `mailto`. The server sanitises the
statement with an allow-list (`StatementRenderer`). The browser turns formulas into MathML with Temml, with no
inline styles. A formula Temml cannot read stays visible as red TeX: check the preview.

Typical structure: the story, `## Входные данные`, `## Выходные данные`, optionally `## Подзадачи` (a table) and
`## Замечание`. Samples are added automatically from the tests marked as samples.

## Limits

| Field | Range | Default |
|---|---|---|
| CPU time, ms | 100–20 000 | 1000 |
| wall time, ms | CPU time–60 000 | 3 × CPU time |
| memory, KiB | 16 384–2 097 152 | 262 144 (256 MiB) |
| output, KiB | 1–262 144 | 65 536 |

Set limits from the author solution's time on the largest test. Development timings come from an arm64 machine and are
not comparable with production x86_64 (KNOWN_LIMITATIONS).

## Checking the answer

| Kind | Accepts |
|---|---|
| `tokens` | the same words as the answer, any whitespace between them |
| `exact` | byte-for-byte the same output, including spaces and the final newline |
| `float` | the same words; numbers may differ by `float_epsilon`, absolute or relative |
| `custom` | whatever your checker program says |

### Custom checker

C++20 (`checker-cpp20`). It runs in the sandbox after the participant's program, as

```
./main input.txt output.txt answer.txt
```

| Exit code | Verdict |
|---|---|
| 0 | OK |
| 1 or 2 | WA |
| anything else, a crash, a time-out | IE (the jury is wrong; the reason goes to the log, not to the participant) |

Rules:

- `output.txt` is the participant's output and is **hostile**. Read it with bounds (`%15s`, check every `scanf`),
  never trust its length, and reject extra output.
- `answer.txt` is the jury's answer file. It may hold anything your checker needs (for example `YES` and one valid
  split). It does not have to be the only correct output.
- If the participant's answer is valid but the jury said no answer exists, exit 3: that is a bug in the tests.
- Limits: 5 s CPU, 512 MiB. The first 1 KiB of its log goes into the internal error, which only the platform sees.
- Example: [`equal-pans/checker.cpp`](../../web/database/demo/problems/equal-pans/checker.cpp).

The participant never sees the answer or a path to it. The checker runs in its own sandbox after the participant's
run has finished and been cleaned up.

## Validator

Any supported language. It reads **one test** from standard input and exits with 0 only if the test matches the
statement exactly: ranges, counts, line structure, a final newline, no extra spaces. Its output is ignored. The
package check runs it on every test, and a test it rejects fails the check. Write it strictly. It is the only thing
that stops a wrong test from reaching students.

```python
import re, sys
NUM = re.compile(r"[1-9][0-9]*")
data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n")
lines = data[:-1].split("\n")
assert len(lines) == 2 and NUM.fullmatch(lines[0]) and int(lines[0]) <= 10**5
```

(A failed `assert` exits with 1.)

## Tests and samples

- Tests are numbered 1…n without gaps: `tests/01.in` + `tests/01.ans`, `tests/02.in` + …, at most 1000.
- Mark the tests shown in the statement as samples (usually the first one or two).
- In the editor, tests come from a zip (`01.in`, `01.ans`, …, optionally inside `tests/`), which replaces them all,
  or one at a time by hand.
- Files are stored in object storage by their SHA-256. Hidden tests never leave storage except into the sandbox.

## Subtasks

Optional. Each subtask has points and a list of tests (`1-5,7`). A test may count for several subtasks, and samples
usually count for all of them. The points add up to 100 and every test belongs to at least one subtask. (Scoring by
subtasks is shown in contests, phase 6.)

## Author solutions

At least one solution must expect `OK`. Add the solutions a student might plausibly write and say what they must get:

| Expected | Means |
|---|---|
| `OK`, `WA`, `TLE`, `MLE`, `RE`, `CE`, `OLE` | exactly this verdict on the whole problem (the first failing test decides) |
| `FAIL` | anything except OK |

A too-slow solution expected to get `TLE` proves that the limits separate the intended complexity. A plausible wrong
solution expected to get `WA` proves that the tests catch it. Author solutions run on **every** test.

## Package check and publication

**Запустить проверку** sends the validator and every author solution to the judges as ordinary submissions (practice
queue, the same sandbox). The check passes only if the validator accepts every test and every solution gets its
expected verdict. An internal error fails the check.

**Опубликовать** is allowed only if:

- the latest check of the draft passed, and
- nothing judged has changed since that check: limits, checker, validator, tests, subtasks and solutions are
  fingerprinted. Fixing a typo in the title or statement does not need a new check.

## Zip package

```
problem.json
statement.md
checker.cpp            (custom checker only)
validator.py
solutions/main.cpp
solutions/slow.py
tests/01.in
tests/01.ans
…
```

`problem.json` (schema: [`contracts/v1/problem-package.schema.json`](../../contracts/v1/problem-package.schema.json)):

```json
{
  "schema": "tarazy.problem-package/1",
  "slug": "equal-pans",
  "title": "Равные чаши",
  "topics": ["dp", "constructive"],
  "difficulty": 5,
  "limits": { "cpu_ms": 1000, "memory_kib": 262144 },
  "checker": { "kind": "custom", "language": "checker-cpp20", "source": "checker.cpp" },
  "validator": { "language": "python3", "source": "validator.py" },
  "samples": [1, 2],
  "subtasks": [
    { "title": "n ≤ 18", "points": 30, "tests": "1-7" },
    { "title": "n ≤ 100", "points": 70, "tests": "1-14" }
  ],
  "solutions": [
    { "language": "cpp20-gcc", "source": "solutions/main.cpp", "expected": "OK" },
    { "language": "python3", "source": "solutions/brute.py", "expected": "TLE" }
  ]
}
```

- `checker` for built-ins: `{ "kind": "tokens" }`, `{ "kind": "exact" }`, `{ "kind": "float", "float_epsilon": 1e-6 }`.
- Optional fields: `topics`, `difficulty` (1), `statement` (`statement.md`), `wall_ms`, `output_kib`, `samples` (`[1]`),
  `subtasks`.
- Languages: `cpp20-gcc`, `python3`.
- Every file in the zip must be referenced. A misnamed test (`tests/1.in` next to `tests/01.in`) is reported, not
  silently ignored. A single top-level folder (from zipping a folder) and `__MACOSX/` are fine.

The importer reads the zip in memory and never extracts it. It refuses names with `..`, absolute paths, backslashes
or anything outside `[A-Za-z0-9._-]` (at most three levels). It also refuses links and devices, encrypted entries,
more than 2100 entries, files over 32 MiB, more than 128 MiB in total, entries compressed more than 200:1, and
headers that lie about sizes. Every refusal comes with a reason. If a problem with the same slug is already yours,
the import becomes its new draft; someone else's slug is refused.

### Demo packages

Each demo directory is a package without `tests/`. Instead, `tests.php` generates the tests with a seeded random
generator and computes every answer with a reference implementation in PHP. The package check then compares that
reference with the C++ and Python author solutions on the real judges.

```
make seed                                   # installs the demo problems (unchecked, audited as such)
make demo-check                             # package check of all twelve through the running judges
docker compose exec web php artisan tarazy:demo-problems --export=/tmp/pkgs   # zips for import
```
