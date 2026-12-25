#include <cstdio>

int main() {
    int q;
    if (std::scanf("%d", &q) != 1) return 1;
    while (q--) {
        unsigned long long n;
        std::scanf("%llu", &n);
        int k = 0;
        // 3^38 > 10^18 and 3^38 < 2^64: no overflow.
        for (unsigned long long p = 1; p < n; p *= 3) k++;
        std::printf("%d\n", k);
    }
}
