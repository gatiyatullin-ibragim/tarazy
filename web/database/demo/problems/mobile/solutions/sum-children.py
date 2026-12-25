# Wrong on purpose: adds the parts instead of evening them out.
import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
total, pos = 0, 1
for i in range(n):
    if data[pos] == b"G":
        total += int(data[pos + 1])
        pos += 2
    else:
        pos += 3
print(total)
