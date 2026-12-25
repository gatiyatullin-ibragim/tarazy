# Too slow on purpose: tries every subset (in Gray-code order, one weight moves per step). Passes subtask 1 only.
import sys

data = sys.stdin.buffer.read().split()
n = int(data[0])
w = list(map(int, data[1 : n + 1]))
total = sum(w)
if total % 2 == 0:
    s, gray = 0, 0
    for k in range(1, 1 << n):
        bit = (k & -k).bit_length() - 1
        gray ^= 1 << bit
        s += w[bit] if gray >> bit & 1 else -w[bit]
        if 2 * s == total:
            left = [i + 1 for i in range(n) if gray >> i & 1]
            print("YES")
            print(len(left))
            print(" ".join(map(str, left)))
            sys.exit()
print("NO")
