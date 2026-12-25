#include <algorithm>
#include <cstdio>
#include <vector>

int main() {
    int n, cap;
    if (std::scanf("%d %d", &n, &cap) != 2) return 1;
    std::vector<long long> best(cap + 1, 0);
    for (int i = 0; i < n; i++) {
        int w;
        long long c;
        std::scanf("%d %lld", &w, &c);
        for (int m = cap; m >= w; m--) best[m] = std::max(best[m], best[m - w] + c);
    }
    std::printf("%lld\n", best[cap]);
}
