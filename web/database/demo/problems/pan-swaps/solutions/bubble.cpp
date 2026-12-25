// Too slow on purpose: O(n^2) pairs. Passes subtask 1 only.
#include <cstdio>
#include <vector>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    std::vector<int> a(n);
    for (auto& x : a) std::scanf("%d", &x);
    long long c = 0;
    for (int i = 0; i < n; i++)
        for (int j = i + 1; j < n; j++)
            if (a[i] > a[j]) c++;
    std::printf("%lld\n", c);
}
