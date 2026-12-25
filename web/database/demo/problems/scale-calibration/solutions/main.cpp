#include <cstdio>

int main() {
    int n;
    if (std::scanf("%d", &n) != 1) return 1;
    long long sx = 0, sy = 0, sxx = 0, sxy = 0;
    for (int i = 0; i < n; i++) {
        long long x, y;
        std::scanf("%lld %lld", &x, &y);
        sx += x;
        sy += y;
        sxx += x * x;
        sxy += x * y;
    }
    // Exact integers up to here: n * sxx <= 10^5 * 10^13.
    long long den = n * sxx - sx * sx;
    long long num = n * sxy - sx * sy;
    long double a = static_cast<long double>(num) / den;
    long double b = (sy - a * sx) / n;
    std::printf("%.10Lf %.10Lf\n", a, b);
}
