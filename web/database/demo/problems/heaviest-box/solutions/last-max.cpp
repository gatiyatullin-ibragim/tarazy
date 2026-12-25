// Wrong on purpose: takes the last of the heaviest boxes.
#include <cstdio>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    long long best = -1;
    int at = 0;
    for (int i = 1; i <= n; i++) {
        long long x;
        std::scanf("%lld", &x);
        if (x >= best) {
            best = x;
            at = i;
        }
    }
    std::printf("%d %lld\n", at, best);
}
