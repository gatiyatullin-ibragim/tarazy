import sys
from fractions import Fraction

data = sys.stdin.buffer.read().split()
n = int(data[0])
xs = list(map(int, data[1::2][: n]))
ys = list(map(int, data[2::2][: n]))
sx, sy = sum(xs), sum(ys)
sxx = sum(x * x for x in xs)
sxy = sum(x * y for x, y in zip(xs, ys))
a = Fraction(n * sxy - sx * sy, n * sxx - sx * sx)
b = (sy - a * sx) / n
print(f"{float(a):.10f} {float(b):.10f}")
