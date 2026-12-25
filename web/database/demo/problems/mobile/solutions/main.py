import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
kids = [None] * (n + 1)
need = [0] * (n + 1)
pos = 1
for i in range(1, n + 1):
    if data[pos] == b"G":
        need[i] = int(data[pos + 1])
        pos += 2
    else:
        kids[i] = (int(data[pos + 1]), int(data[pos + 2]))
        pos += 3
order, stack = [], [1]
while stack:
    v = stack.pop()
    order.append(v)
    if kids[v]:
        stack.extend(kids[v])
for v in reversed(order):
    if kids[v]:
        need[v] = 2 * max(need[kids[v][0]], need[kids[v][1]])
print(need[1])
