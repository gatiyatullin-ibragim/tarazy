#include <cstdio>
#include <vector>

int main() {
    int n, q;
    if (std::scanf("%d %d", &n, &q) != 2) return 1;
    std::vector<long long> a(n + 1), fen(n + 1, 0);
    auto add = [&](int i, long long d) {
        for (; i <= n; i += i & -i) fen[i] += d;
    };
    auto prefix = [&](int i) {
        long long s = 0;
        for (; i > 0; i -= i & -i) s += fen[i];
        return s;
    };
    for (int i = 1; i <= n; i++) {
        std::scanf("%lld", &a[i]);
        add(i, a[i]);
    }
    while (q--) {
        int kind;
        long long u, v;
        std::scanf("%d %lld %lld", &kind, &u, &v);
        if (kind == 1) {
            add(static_cast<int>(u), v - a[u]);
            a[u] = v;
        } else {
            std::printf("%lld\n", prefix(static_cast<int>(v)) - prefix(static_cast<int>(u) - 1));
        }
    }
}
