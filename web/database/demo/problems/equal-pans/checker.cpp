// Checker for "equal-pans": argv = input output answer. Exit 0 = OK, 1 = WA, 3 = the jury is wrong (IE).
// The participant's output is untrusted: every token is read with bounds and nothing is assumed about it.
#include <cstdio>
#include <cstring>
#include <vector>

static int wa(const char* why) {
    std::fprintf(stderr, "WA: %s\n", why);
    return 1;
}

static bool word(std::FILE* f, char* buf, int size) {
    return std::fscanf(f, "%15s", buf) == 1 && static_cast<int>(std::strlen(buf)) < size;
}

int main(int argc, char** argv) {
    if (argc != 4) return 3;
    std::FILE* in = std::fopen(argv[1], "r");
    std::FILE* out = std::fopen(argv[2], "r");
    std::FILE* ans = std::fopen(argv[3], "r");
    if (!in || !out || !ans) return 3;

    int n;
    if (std::fscanf(in, "%d", &n) != 1 || n < 1 || n > 100) return 3;
    std::vector<long long> w(n + 1);
    long long total = 0;
    for (int i = 1; i <= n; i++) {
        if (std::fscanf(in, "%lld", &w[i]) != 1) return 3;
        total += w[i];
    }
    char jury[16], got[16];
    if (!word(ans, jury, 16)) return 3;
    if (!word(out, got, 16)) return wa("empty output");
    bool jury_yes = std::strcmp(jury, "YES") == 0;
    if (std::strcmp(got, "NO") == 0) return jury_yes ? wa("a split exists") : 0;
    if (std::strcmp(got, "YES") != 0) return wa("expected YES or NO");

    long long c;
    if (std::fscanf(out, "%lld", &c) != 1 || c < 0 || c > n) return wa("bad count");
    std::vector<bool> used(n + 1, false);
    long long left = 0;
    for (long long k = 0; k < c; k++) {
        long long i;
        if (std::fscanf(out, "%lld", &i) != 1 || i < 1 || i > n) return wa("bad index");
        if (used[i]) return wa("an index repeats");
        used[i] = true;
        left += w[i];
    }
    char extra[16];
    if (std::fscanf(out, "%15s", extra) == 1) return wa("extra output");
    if (2 * left != total) return wa("the pans are not equal");
    // A valid split the jury says does not exist: the jury's answer is wrong.
    return jury_yes ? 0 : 3;
}
