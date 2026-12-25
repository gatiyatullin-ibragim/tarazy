# Too slow on purpose: recomputes both sums for every cut.
n = int(input())
m = list(map(int, input().split()))
best = None
k = 1
for cut in range(1, n):
    left = 0
    for i in range(cut):
        left += m[i]
    right = 0
    for i in range(cut, n):
        right += m[i]
    d = abs(left - right)
    if best is None or d < best:
        best, k = d, cut
print(k)
