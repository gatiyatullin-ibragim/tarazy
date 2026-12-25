# Correct for "two-weights", but spends ~0.6 s of CPU per test so that a judge run lasts several seconds
# and a kill lands in the middle of it. Used only by the chaos scripts.
import time

a, b = map(int, input().split())
start = time.process_time()
while time.process_time() - start < 0.6:
    pass
print(a + b)
