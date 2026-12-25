// Too slow on purpose: sums every range directly. Passes subtask 1 only.
#include <cstdio>
#include <vector>

int main() {
    int n, q;
    if (std::scanf("%d %d", &n, &q) != 2) return 1;
    std::vector<long long> a(n + 1);
    for (int i = 1; i <= n; i++) std::scanf("%lld", &a[i]);
    while (q--) {
        int kind;
        long long u, v;
        std::scanf("%d %lld %lld", &kind, &u, &v);
        if (kind == 1) {
            a[u] = v;
        } else {
            long long s = 0;
            for (long long i = u; i <= v; i++) s += a[i];
            std::printf("%lld\n", s);
        }
    }
}
