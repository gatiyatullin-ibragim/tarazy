import re
import sys

NUM = re.compile(r"0|[1-9][0-9]*")

data = sys.stdin.buffer.read().decode("ascii")
assert data.endswith("\n") and data.count("\n") == 1, "one line"
parts = data[:-1].split(" ")
assert len(parts) == 2, "two numbers"
for p in parts:
    assert NUM.fullmatch(p), f"not a number: {p!r}"
    assert 0 <= int(p) <= 10**18, "out of range"
