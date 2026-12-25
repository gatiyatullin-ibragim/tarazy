// Wrong on purpose: halves the coins instead of splitting them in three.
#include <cstdio>

int main() {
    int q;
    if (std::scanf("%d", &q) != 1) return 1;
    while (q--) {
        unsigned long long n;
        std::scanf("%llu", &n);
        int k = 0;
        for (unsigned long long p = 1; p < n; p *= 2) k++;
        std::printf("%d\n", k);
    }
}
