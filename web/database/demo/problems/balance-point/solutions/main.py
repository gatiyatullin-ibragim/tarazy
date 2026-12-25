import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
m = list(map(int, data[1 : n + 1]))
total = sum(m)
left = 0
best = None
k = 1
for i in range(n - 1):
    left += m[i]
    d = abs(total - 2 * left)
    if best is None or d < best:
        best, k = d, i + 1
print(k)
