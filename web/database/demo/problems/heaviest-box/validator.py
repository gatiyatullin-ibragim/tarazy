import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert len(lines) == 2, "two lines"
assert NUM.fullmatch(lines[0]), "n"
n = int(lines[0])
assert 1 <= n <= 10**5, "n range"
m = lines[1].split(" ")
assert len(m) == n, "n masses"
for x in m:
    assert NUM.fullmatch(x) and int(x) <= 10**9, f"mass {x!r}"
