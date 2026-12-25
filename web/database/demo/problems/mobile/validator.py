import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert NUM.fullmatch(lines[0]), "n"
n = int(lines[0])
assert 1 <= n <= 2 * 10**5 and len(lines) == n + 1, "n lines"
children = [None] * (n + 1)
parent = [0] * (n + 1)
for i in range(1, n + 1):
    parts = lines[i].split(" ")
    assert parts[0] in ("G", "S"), f"kind {parts[0]!r}"
    assert all(NUM.fullmatch(p) for p in parts[1:]), f"line {i}"
    if parts[0] == "G":
        assert len(parts) == 2 and int(parts[1]) <= 10**9, f"weight {i}"
    else:
        assert len(parts) == 3, f"rod {i}"
        l, r = int(parts[1]), int(parts[2])
        for c in (l, r):
            assert 2 <= c <= n and parent[c] == 0, f"child {c}"
            parent[c] = i
        assert l != r, "distinct children"
        children[i] = (l, r)
assert all(parent[i] != 0 for i in range(2, n + 1)), "every element hangs"
depth = [0] * (n + 1)
stack, seen = [1], 0
while stack:
    v = stack.pop()
    seen += 1
    if children[v] is not None:
        for c in children[v]:
            depth[c] = depth[v] + 1
            assert depth[c] <= 30, "depth"
            stack.append(c)
assert seen == n, "connected, no cycles"
