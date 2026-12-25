#include <cstdio>
#include <vector>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    std::vector<long long> m(n);
    long long total = 0;
    for (auto& x : m) {
        std::scanf("%lld", &x);
        total += x;
    }
    long long left = 0, best = -1;
    int k = 1;
    for (int i = 0; i + 1 < n; i++) {
        left += m[i];
        long long d = total - 2 * left;
        if (d < 0) d = -d;
        if (best < 0 || d < best) {
            best = d;
            k = i + 1;
        }
    }
    std::printf("%d\n", k);
}
