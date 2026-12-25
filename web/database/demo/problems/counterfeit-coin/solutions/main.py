import sys


def main():
    data = sys.stdin.buffer.read().split()
    out = []
    for token in data[1:]:
        n = int(token)
        k, p = 0, 1
        while p < n:
            p *= 3
            k += 1
        out.append(str(k))
    sys.stdout.write("\n".join(out) + "\n")


main()
