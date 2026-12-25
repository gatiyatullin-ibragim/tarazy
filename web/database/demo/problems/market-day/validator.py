import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")


def pair(line, hi_a, hi_b):
    parts = line.split(" ")
    assert len(parts) == 2 and all(NUM.fullmatch(p) for p in parts), f"pair {line!r}"
    a, b = map(int, parts)
    assert a <= hi_a and b <= hi_b, "range"
    return a, b


n, w = pair(lines[0], 100, 10**5)
assert len(lines) == n + 1, "n lines"
for line in lines[1:]:
    pair(line, 10**5, 10**9)
