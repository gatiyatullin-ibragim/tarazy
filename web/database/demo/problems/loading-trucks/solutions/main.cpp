#include <algorithm>
#include <cstdio>
#include <vector>

int main() {
    int n, k;
    if (std::scanf("%d %d", &n, &k) != 2) return 1;
    std::vector<long long> m(n);
    long long lo = 0, hi = 0;
    for (auto& x : m) {
        std::scanf("%lld", &x);
        lo = std::max(lo, x);
        hi += x;
    }
    // Trucks needed with load limit L (every box fits since L >= max).
    auto trucks = [&](long long limit) {
        int used = 1;
        long long load = 0;
        for (long long x : m) {
            if (load + x > limit) {
                used++;
                load = 0;
            }
            load += x;
        }
        return used;
    };
    while (lo < hi) {
        long long mid = lo + (hi - lo) / 2;
        if (trucks(mid) <= k) {
            hi = mid;
        } else {
            lo = mid + 1;
        }
    }
    std::printf("%lld\n", lo);
}
