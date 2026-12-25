// Wrong on purpose: 32-bit overflow.
#include <cstdio>

int main() {
    long long a, b;
    if (std::scanf("%lld %lld", &a, &b) != 2) return 1;
    int s = static_cast<int>(a + b);
    std::printf("%d\n", s);
}
