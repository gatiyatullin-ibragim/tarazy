# Wrong on purpose: assumes the boxes can always be split evenly.
import sys

data = sys.stdin.buffer.read().split()
n, k = int(data[0]), int(data[1])
m = list(map(int, data[2 : 2 + n]))
print(max(max(m), -(-sum(m) // k)))
