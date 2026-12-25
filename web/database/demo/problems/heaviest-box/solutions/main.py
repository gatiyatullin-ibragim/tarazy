n = int(input())
m = list(map(int, input().split()))
best = max(m)
print(m.index(best) + 1, best)
