import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert len(lines) == 2, "two lines"
first = lines[0].split(" ")
assert len(first) == 2 and all(NUM.fullmatch(p) for p in first), "n k"
n, k = map(int, first)
assert 1 <= k <= n <= 2 * 10**5, "range n k"
m = lines[1].split(" ")
assert len(m) == n, "n masses"
for x in m:
    assert NUM.fullmatch(x) and int(x) <= 10**9, f"mass {x!r}"
