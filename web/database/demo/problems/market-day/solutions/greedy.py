# Wrong on purpose: takes bags by price per kilogram.
import sys

data = sys.stdin.buffer.read().split()
n, cap = int(data[0]), int(data[1])
bags = [(int(data[2 + 2 * i]), int(data[3 + 2 * i])) for i in range(n)]
bags.sort(key=lambda b: b[1] / b[0], reverse=True)
total = 0
for w, c in bags:
    if w <= cap:
        cap -= w
        total += c
print(total)
