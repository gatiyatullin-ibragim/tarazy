import re
import sys

NUM = re.compile(r"[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n"), "final newline"
lines = data[:-1].split("\n")
assert len(lines) == 2, "two lines"
assert NUM.fullmatch(lines[0]) and 1 <= int(lines[0]) <= 100, "n"
w = lines[1].split(" ")
assert len(w) == int(lines[0]), "n weights"
for x in w:
    assert NUM.fullmatch(x) and int(x) <= 1000, f"weight {x!r}"
