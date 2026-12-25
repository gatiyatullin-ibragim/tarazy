import re
import sys

NUM = re.compile(r"0|[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")


def ints(line, count):
    parts = line.split(" ")
    assert len(parts) == count and all(NUM.fullmatch(p) for p in parts), f"line {line[:40]!r}"
    return list(map(int, parts))


n, q = ints(lines[0], 2)
assert 1 <= n <= 2 * 10**5 and 1 <= q <= 2 * 10**5 and len(lines) == q + 2, "n, q"
assert all(x <= 10**9 for x in ints(lines[1], n)), "masses"
asks = 0
for line in lines[2:]:
    kind, u, v = ints(line, 3)
    if kind == 1:
        assert 1 <= u <= n and v <= 10**9, "update"
    else:
        assert kind == 2 and 1 <= u <= v <= n, "query"
        asks += 1
assert asks >= 1, "at least one query"
