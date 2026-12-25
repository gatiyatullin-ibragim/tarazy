#include <cstdio>

int main() {
    unsigned long long a, b;
    if (std::scanf("%llu %llu", &a, &b) != 2) return 1;
    std::printf("%llu\n", a + b);
}
