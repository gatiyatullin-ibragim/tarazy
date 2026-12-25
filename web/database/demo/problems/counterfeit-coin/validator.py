import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert NUM.fullmatch(lines[0]), "q"
q = int(lines[0])
assert 1 <= q <= 10**5 and len(lines) == q + 1, "q lines"
for x in lines[1:]:
    assert NUM.fullmatch(x) and int(x) <= 10**18, f"n {x!r}"
