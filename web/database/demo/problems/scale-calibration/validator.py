import re
import sys

NUM = re.compile(r"0|[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert NUM.fullmatch(lines[0]), "n"
n = int(lines[0])
assert 2 <= n <= 10**5 and len(lines) == n + 1, "n lines"
xs = set()
for line in lines[1:]:
    parts = line.split(" ")
    assert len(parts) == 2 and all(NUM.fullmatch(p) for p in parts), f"pair {line!r}"
    x, y = map(int, parts)
    assert 1 <= x <= 10**4 and 0 <= y <= 2 * 10**4, "range"
    xs.add(x)
assert len(xs) >= 2, "not all x equal"
