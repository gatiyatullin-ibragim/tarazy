// Wrong on purpose: puts each weight on the lighter pan.
#include <cstdio>
#include <vector>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    long long l = 0, r = 0;
    std::vector<int> left;
    for (int i = 1; i <= n; i++) {
        long long x;
        std::scanf("%lld", &x);
        if (l <= r) {
            l += x;
            left.push_back(i);
        } else {
            r += x;
        }
    }
    if (l != r) {
        std::puts("NO");
        return 0;
    }
    std::printf("YES\n%zu\n", left.size());
    for (size_t k = 0; k < left.size(); k++) std::printf(k ? " %d" : "%d", left[k]);
    std::printf("\n");
}
