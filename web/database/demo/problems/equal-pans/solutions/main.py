import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
w = list(map(int, data[1 : n + 1]))
total = sum(w)
if total % 2:
    print("NO")
    sys.exit()
half = total // 2
# Python integers as bitsets: bit s of reach[i] = sum s is reachable with the first i weights.
reach = [1]
for x in w:
    reach.append(reach[-1] | (reach[-1] << x))
if not (reach[n] >> half) & 1:
    print("NO")
    sys.exit()
left, s = [], half
for i in range(n, 0, -1):
    if not (reach[i - 1] >> s) & 1:
        left.append(i)
        s -= w[i - 1]
print("YES")
print(len(left))
print(" ".join(map(str, left)))
