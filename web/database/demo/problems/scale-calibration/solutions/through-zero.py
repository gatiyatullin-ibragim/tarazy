# Wrong on purpose: assumes b = 0 (the scale has no offset).
import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
xs = list(map(int, data[1::2][: n]))
ys = list(map(int, data[2::2][: n]))
a = sum(x * y for x, y in zip(xs, ys)) / sum(x * x for x in xs)
print(f"{a:.10f} 0")
