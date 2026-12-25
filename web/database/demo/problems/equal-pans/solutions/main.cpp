#include <bitset>
#include <cstdio>
#include <vector>

constexpr int MAX = 100 * 1000 / 2 + 1;

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    std::vector<int> w(n);
    int total = 0;
    for (auto& x : w) {
        std::scanf("%d", &x);
        total += x;
    }
    if (total % 2 != 0) {
        std::puts("NO");
        return 0;
    }
    int half = total / 2;
    // reach[i] = sums reachable with the first i weights.
    std::vector<std::bitset<MAX>> reach(n + 1);
    reach[0][0] = true;
    for (int i = 0; i < n; i++) reach[i + 1] = reach[i] | (reach[i] << w[i]);
    if (!reach[n][half]) {
        std::puts("NO");
        return 0;
    }
    std::vector<int> left;
    for (int i = n, s = half; i > 0; i--) {
        if (!reach[i - 1][s]) {
            left.push_back(i);
            s -= w[i - 1];
        }
    }
    std::printf("YES\n%zu\n", left.size());
    for (size_t k = 0; k < left.size(); k++) std::printf(k ? " %d" : "%d", left[k]);
    std::printf("\n");
}
