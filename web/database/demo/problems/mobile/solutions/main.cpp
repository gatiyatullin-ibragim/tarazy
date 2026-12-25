#include <algorithm>
#include <cstdio>
#include <vector>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    std::vector<int> l(n + 1, 0), r(n + 1, 0);
    std::vector<long long> need(n + 1, 0);
    for (int i = 1; i <= n; i++) {
        char kind;
        std::scanf(" %c", &kind);
        if (kind == 'G') {
            std::scanf("%lld", &need[i]);
        } else {
            std::scanf("%d %d", &l[i], &r[i]);
        }
    }
    // Children first: order by an explicit stack, then process in reverse.
    std::vector<int> order, stack{1};
    while (!stack.empty()) {
        int v = stack.back();
        stack.pop_back();
        order.push_back(v);
        if (l[v]) {
            stack.push_back(l[v]);
            stack.push_back(r[v]);
        }
    }
    for (int i = n - 1; i >= 0; i--) {
        int v = order[i];
        if (l[v]) need[v] = 2 * std::max(need[l[v]], need[r[v]]);
    }
    std::printf("%lld\n", need[1]);
}
